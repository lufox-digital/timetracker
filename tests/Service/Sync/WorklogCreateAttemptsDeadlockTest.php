<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Sync;

use App\Enum\WorklogCreateAttemptState;
use App\Service\Sync\OpenWorklogCreate;
use App\Service\Sync\WorklogCreateAttempts;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Process\Process;
use Throwable;

use function dirname;
use function is_numeric;
use function str_contains;
use function trim;

use const PHP_BINARY;

/**
 * #1110 review 4, finding 3, against the database: another request stores the entry's link
 * as WorklogWriteService::storeLink() does (the entry row, then the outbox row) while
 * linkAndResolve() links the same entry. With both locking the entry first, one waits for the
 * other and both finish; with linkAndResolve() locking the outbox row first, each holds the
 * row the other waits for, and MariaDB ends one of them as a deadlock.
 */
final class WorklogCreateAttemptsDeadlockTest extends TestCase
{
    private const int ENTRY = 4;

    /**
     * The other request, run by "php -r" in its own process with its own connection: it locks
     * the entry, says so, waits until the test's connection waits for the entry's lock (its
     * statement locking the entry is still running), then deletes the outbox row and commits.
     */
    private const string OTHER_REQUEST = <<<'PHP'
        require $argv[1];
        $connection = Doctrine\DBAL\DriverManager::getConnection(new Doctrine\DBAL\Tools\DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql'])->parse($argv[2]));
        $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 10');
        $connection->beginTransaction();
        $connection->fetchOne('SELECT id FROM entries WHERE id = ? FOR UPDATE', [(int) $argv[4]]);
        echo "locked\n";
        $waited = 0;
        while (0 === (int) $connection->fetchOne("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ? AND INFO LIKE '%FROM entries%FOR UPDATE%'", [(int) $argv[5]])) {
            if (++$waited > 1000) {
                echo "the test never waited for the entry\n";
                break;
            }
            usleep(10000);
        }
        try {
            $deleted = $connection->executeStatement('DELETE FROM worklog_create_attempts WHERE id = ?', [(int) $argv[3]]);
            $connection->commit();
            echo 'deleted ' . $deleted;
        } catch (Throwable $throwable) {
            echo 'failed: ' . $throwable->getMessage();
        }
        PHP;

    public function testLinkingALostCreateWhileAnotherRequestStoresTheLinkDoesNotDeadlock(): void
    {
        $connection = $this->connection();
        $fixture = $connection->fetchAssociative('SELECT * FROM entries WHERE id = ?', [self::ENTRY]);
        self::assertIsArray($fixture, 'fixture entry 4');
        self::assertIsString($fixture['ticket']);
        self::assertIsNumeric($fixture['version']);
        $connection->insert('worklog_create_attempts', [
            'entry_ref' => self::ENTRY, 'ticket_system_id' => 1, 'issue_key' => 'TIM-1', 'state' => 'pending',
            'link_before' => $fixture['worklog_id'], 'lease_token' => 'held', 'lease_until' => '2099-01-01 00:00:00',
        ]);
        $attemptId = (int) $connection->lastInsertId();
        $thread = $connection->fetchOne('SELECT CONNECTION_ID()');
        self::assertIsNumeric($thread);
        $other = new Process([PHP_BINARY, '-r', self::OTHER_REQUEST, '--', dirname(__DIR__, 3) . '/vendor/autoload.php', $this->url(), (string) $attemptId, (string) self::ENTRY, (string) $thread]);

        try {
            $other->start();
            $other->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'locked'));
            $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 10');
            $failure = null;
            $linked = null;
            try {
                $linked = $this->attempts($connection)->linkAndResolve($this->openCreate($attemptId, $fixture['worklog_id']), 'held', 9001, $fixture['ticket'], (int) $fixture['version']);
            } catch (Throwable $throwable) {
                $failure = $throwable->getMessage();
            }

            $other->wait();
            $said = trim($other->getOutput() . $other->getErrorOutput());
            self::assertNull($failure, 'linkAndResolve() failed: ' . $failure . ' / the other request: ' . $said);
            self::assertSame("locked\ndeleted 1", $said, 'the other request');
            // The other request deleted the row before this one could lock it: nothing is linked.
            self::assertFalse($linked);
        } finally {
            $other->stop();
            $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $connection->delete('worklog_create_attempts', ['id' => $attemptId]);
            $connection->update('entries', $fixture, ['id' => self::ENTRY]);
            $connection->close();
        }
    }

    private function attempts(Connection $connection): WorklogCreateAttempts
    {
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        return new WorklogCreateAttempts($entityManager, new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable();
            }
        });
    }

    private function openCreate(int $attemptId, mixed $linkBefore): OpenWorklogCreate
    {
        return new OpenWorklogCreate(
            id: $attemptId,
            entryRef: self::ENTRY,
            ticketSystemId: 1,
            issueKey: 'TIM-1',
            issueId: null,
            sentByUserId: null,
            authorUserId: null,
            state: WorklogCreateAttemptState::PENDING,
            answeredWorklogId: null,
            linkBefore: is_numeric($linkBefore) ? (int) $linkBefore : null,
            reason: null,
            decidedFor: null,
        );
    }

    /** A connection of its own: its own session, no transaction around the test. */
    private function connection(): Connection
    {
        return DriverManager::getConnection(new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql'])->parse($this->url()));
    }

    private function url(): string
    {
        $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
        self::assertIsString($url);

        return $url;
    }
}
