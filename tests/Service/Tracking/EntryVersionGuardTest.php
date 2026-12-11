<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Tracking;

use App\Entity\Entry;
use App\Service\Tracking\EntryVersionGuard;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Tests\AbstractWebTestCase;

/**
 * The version check of a change made after a network call (#1118): it writes the
 * change only while the entry is as read, and leaves everything else of the
 * request alone when it does not.
 *
 * @internal
 *
 * @coversNothing
 */
final class EntryVersionGuardTest extends AbstractWebTestCase
{
    private bool $mutated = false;

    public function testAChangeIsStoredWhileTheEntryIsAsRead(): void
    {
        $entry = $this->entry(1);

        $applied = EntryVersionGuard::applyUnlessChanged($this->entityManager(), $entry, $this->mutate($entry));

        self::assertTrue($applied);
        self::assertSame('guarded', $this->storedDescription(1));
    }

    /**
     * Another writer moved the entry's version: the change is not made, and no other
     * pending change of the request is written with the check.
     */
    public function testAMismatchWritesNothingOfTheRequest(): void
    {
        $entry = $this->entry(1);
        $stored = $this->storedDescription(2);
        $this->entry(2)->setDescription('pending elsewhere');
        $this->connection()->executeStatement('UPDATE entries SET version = version + 1 WHERE id = 1');

        $applied = EntryVersionGuard::applyUnlessChanged($this->entityManager(), $entry, $this->mutate($entry));

        self::assertFalse($applied);
        self::assertFalse($this->mutated);
        self::assertSame($stored, $this->storedDescription(2), 'the other pending change is not flushed');
        self::assertTrue($this->entityManager()->isOpen());
    }

    /**
     * Another writer linked the entry to another worklog (a sync run's relink), which
     * leaves the version as it is: a change read for the old worklog is not made.
     */
    public function testAWorklogLinkChangedMeanwhileWritesNothing(): void
    {
        $entry = $this->entry(1);
        $loaded = $entry->getDescription();
        $this->connection()->executeStatement('UPDATE entries SET worklog_id = 777 WHERE id = 1');

        $applied = EntryVersionGuard::applyUnlessChanged($this->entityManager(), $entry, $this->mutate($entry));

        self::assertFalse($applied);
        self::assertFalse($this->mutated);
        self::assertSame($loaded, $this->storedDescription(1));
    }

    /**
     * Another transaction holds the entry's row past the lock wait: the change is left
     * for later, and the entity manager stays usable for the rest of the request.
     */
    public function testARowLockedPastTheLockWaitLeavesTheChangeAndKeepsTheEntityManagerOpen(): void
    {
        $entry = $this->entry(1);
        $loaded = $entry->getDescription();
        $other = $this->otherConnection();
        $other->beginTransaction();
        $other->fetchOne('SELECT id FROM entries WHERE id = 1 FOR UPDATE');
        $this->connection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $applied = EntryVersionGuard::applyUnlessChanged($this->entityManager(), $entry, $this->mutate($entry));
        } finally {
            $this->connection()->executeStatement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $other->rollBack();
            $other->close();
        }

        self::assertFalse($applied);
        self::assertFalse($this->mutated);
        self::assertSame($loaded, $entry->getDescription());
        self::assertTrue($this->entityManager()->isOpen());
    }

    /** @return callable(): void */
    private function mutate(Entry $entry): callable
    {
        return function () use ($entry): void {
            $this->mutated = true;
            $entry->setDescription('guarded');
        };
    }

    private function entry(int $id): Entry
    {
        $entry = $this->entityManager()->find(Entry::class, $id);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry;
    }

    private function storedDescription(int $id): mixed
    {
        return $this->connection()->fetchOne('SELECT description FROM entries WHERE id = ?', [$id]);
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    /** A connection of another request: its own session, its own transactions. */
    private function otherConnection(): Connection
    {
        $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
        self::assertIsString($url);

        return DriverManager::getConnection(new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql'])->parse($url));
    }

    private function connection(): Connection
    {
        return $this->entityManager()->getConnection();
    }
}
