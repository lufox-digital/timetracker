<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\AgentBooking;

use App\Entity\Entry;
use App\Entity\WorklogSyncState;
use App\Service\AgentBooking\SerialWorklogSender;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;
use Tests\AbstractWebTestCase;

use function count;
use function is_string;

/**
 * The sends of an entry that several bookings share (ADR-031), against the database.
 *
 * @internal
 */
#[CoversClass(SerialWorklogSender::class)]
final class SerialWorklogSenderTest extends AbstractWebTestCase
{
    /** A fixture entry of version 1. */
    private const int ENTRY = 4;

    /** @var list<string> the descriptions sent, in order */
    private array $sent = [];

    public function testAnUnchangedEntryIsSentOnceAsItIsStored(): void
    {
        $entry = $this->entry();
        $this->change('stored after this request read it');
        $previous = clone $entry;

        $this->sender()->send($entry, $previous, function (?Entry $sentBefore) use ($entry, $previous): void {
            self::assertSame($previous, $sentBefore);
            $this->sent[] = $entry->getDescription();
        });

        self::assertSame(['stored after this request read it'], $this->sent);
    }

    /** Another request can send the entry while this one waits, and the push compares with the state. */
    public function testTheSyncStateIsReadAfterTheWait(): void
    {
        $entry = $this->entry();
        $this->database()->executeStatement("INSERT INTO worklog_sync_state (entry_id, ticket_system_id, status, base_payload, base_updated_at, last_synced_at) VALUES (?, 1, 'in_sync', '{}', 'before', NOW())", [self::ENTRY]);
        $states = $this->entityManager()->getRepository(WorklogSyncState::class);
        self::assertSame('before', $states->findOneBy(['entry' => $entry])?->getBaseUpdatedAt());
        $this->database()->executeStatement("UPDATE worklog_sync_state SET base_updated_at = 'after' WHERE entry_id = ?", [self::ENTRY]);

        $this->sender()->send($entry, null, function () use ($entry, $states): void {
            $this->sent[] = (string) $states->findOneBy(['entry' => $entry])?->getBaseUpdatedAt();
        });

        self::assertSame(['after'], $this->sent);
    }

    public function testAnEntryChangedDuringTheSendIsSentAgain(): void
    {
        $entry = $this->entry();
        $previous = [];

        $this->sender()->send($entry, null, function (?Entry $sentBefore) use ($entry, &$previous): void {
            $this->sent[] = $entry->getDescription();
            $previous[] = $sentBefore?->getDescription();
            if (count($this->sent) < 3) {
                $this->change('change ' . count($this->sent));
            }
        });

        self::assertSame(['testGetDataAction', 'change 1', 'change 2'], $this->sent);
        self::assertSame([null, 'testGetDataAction', 'change 1'], $previous, 'each send gets the entry as it was sent before');
    }

    public function testAnEntryThatChangesDuringEverySendIsLeftAfterFiveSendsWithAnError(): void
    {
        $entry = $this->entry();
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $logged = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->logged[] = (is_string($level) ? $level : '') . ': ' . $message;
            }
        };

        new SerialWorklogSender($this->entityManager(), $logger, 0)->send($entry, null, function () use ($entry): void {
            $this->sent[] = $entry->getDescription();
            $this->change('change ' . count($this->sent));
        });

        self::assertCount(5, $this->sent);
        self::assertSame(['error: Worklog may hold old values: every send met another change of the entry'], $logger->logged);
    }

    public function testAnEntryThatIsGoneIsNotSent(): void
    {
        $entry = $this->entry();
        $this->database()->executeStatement('DELETE FROM entries WHERE id = ?', [self::ENTRY]);

        $this->sender()->send($entry, null, function (): void {
            $this->sent[] = 'sent';
        });

        self::assertSame([], $this->sent);
    }

    public function testAnEntryDeletedDuringTheSendIsNotSentAgain(): void
    {
        $entry = $this->entry();

        $this->sender()->send($entry, null, function (): void {
            $this->sent[] = 'sent';
            $this->database()->executeStatement('DELETE FROM entries WHERE id = ?', [self::ENTRY]);
        });

        self::assertSame(['sent'], $this->sent);
    }

    /** A send that lost a race sent nothing: the same version is sent again. */
    public function testASendThatLostARaceIsRepeated(): void
    {
        $entry = $this->entry();
        $sender = $this->sender();

        $sender->send($entry, null, function () use ($entry, $sender): void {
            $this->sent[] = $entry->getDescription();
            if (1 === count($this->sent)) {
                $race = OptimisticLockException::lockFailed($entry);
                self::assertTrue($sender->repeatsAfter($race));

                throw $race;
            }
        });

        self::assertSame(['testGetDataAction', 'testGetDataAction'], $this->sent);
        self::assertFalse($sender->repeatsAfter(OptimisticLockException::lockFailed($entry)), 'outside send() a caller handles the failure');
    }

    public function testAnyOtherFailureEndsTheSendAndFreesTheEntry(): void
    {
        $entry = $this->entry();

        try {
            $this->sender()->send($entry, null, static fn () => throw new RuntimeException('failed'));
            self::fail('expected the failure of the send');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('failed', $runtimeException->getMessage());
        }

        $this->sendFromAnotherConnection($entry);
        self::assertSame(['sent by the other request'], $this->sent);
    }

    public function testASecondRequestLeavesTheEntryToTheOneThatSends(): void
    {
        $entry = $this->entry();

        $this->sender()->send($entry, null, function () use ($entry): void {
            $this->sent[] = 'sent';
            $this->sendFromAnotherConnection($entry);
        });
        self::assertSame(['sent'], $this->sent, 'only the first request sends');

        $this->sendFromAnotherConnection($entry);
        self::assertSame(['sent', 'sent by the other request'], $this->sent, 'the entry is free again after the send');
    }

    /** What another request does: its lock belongs to another connection. */
    private function sendFromAnotherConnection(Entry $entry): void
    {
        $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
        self::assertIsString($url);
        $connection = DriverManager::getConnection(new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql'])->parse($url));
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('isOpen')->willReturn(true);

        new SerialWorklogSender($entityManager, new NullLogger(), 0)->send($entry, null, function (): void {
            $this->sent[] = 'sent by the other request';
        });
        $connection->close();
    }

    private function sender(): SerialWorklogSender
    {
        return new SerialWorklogSender($this->entityManager(), new NullLogger(), 0);
    }

    private function entry(): Entry
    {
        $entry = $this->entityManager()->find(Entry::class, self::ENTRY);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry;
    }

    private function change(string $description): void
    {
        $this->database()->executeStatement('UPDATE entries SET description = ?, version = version + 1 WHERE id = ?', [$description, self::ENTRY]);
    }

    private function database(): Connection
    {
        self::assertInstanceOf(Connection::class, $this->connection);

        return $this->connection;
    }

    private function entityManager(): EntityManagerInterface
    {
        $manager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }
}
