<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Sync;

use App\Entity\Entry;
use App\Enum\WorklogCreateAttemptState;
use App\Service\Sync\OpenWorklogCreate;
use App\Service\Sync\WorklogCreateAttempts;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

use function array_unique;
use function array_values;
use function count;
use function str_contains;

/**
 * #1110 review 4: every transaction that locks rows of both entries and worklog_create_attempts
 * locks the entry first, as WorklogWriteService::storeLink() does, so two of them never wait for
 * each other.
 */
final class WorklogCreateAttemptsLockOrderTest extends TestCase
{
    /** @var list<string> the statements in the order they ran */
    private array $statements = [];

    public function testOpenLocksTheEntryBeforeItTouchesTheOutbox(): void
    {
        $this->attempts(['worklog_id' => null], false)->open($this->entry(), 1, 'TIM-1', null, 2, null);

        $this->assertEntryLockedBeforeTheOutbox();
    }

    public function testLinkAndResolveLocksTheEntryBeforeTheOutboxRow(): void
    {
        $linked = $this->attempts(['worklog_id' => null, 'ticket' => 'TIM-1', 'version' => 3], 1)->linkAndResolve($this->openCreate(), 'token', 9001, 'TIM-1', 3);

        self::assertTrue($linked);
        $this->assertEntryLockedBeforeTheOutbox();
    }

    public function testResolveUnlessEntryReturnedLocksTheEntryBeforeTheOutboxRow(): void
    {
        $resolved = $this->attempts(['ticket' => 'TIM-2', 'version' => 3], 1)->resolveUnlessEntryReturned($this->openCreate(), 'token', 3);

        self::assertTrue($resolved);
        $this->assertEntryLockedBeforeTheOutbox();
    }

    public function testForgetLinkedTouchesTheEntryBeforeTheOutbox(): void
    {
        $this->attempts(['worklog_id' => 9001], false)->forgetLinked(7);

        self::assertSame(['entries', 'worklog_create_attempts'], $this->tablesInOrder());
    }

    /**
     * The entry's row lock is taken before the first statement that locks or writes an outbox
     * row; a read of either table without a lock may come earlier.
     */
    private function assertEntryLockedBeforeTheOutbox(): void
    {
        $entryLock = null;
        $outbox = null;
        foreach ($this->statements as $at => $sql) {
            self::assertFalse(str_contains($sql, 'worklog_create_attempts') && 1 === preg_match('/\bentries\b/', $sql), 'one statement touches both tables: ' . $sql);
            if (null === $entryLock && 1 === preg_match('/\bentries\b.*\bFOR UPDATE\b/s', $sql)) {
                $entryLock = $at;
            }

            if (null === $outbox && str_contains($sql, 'worklog_create_attempts') && 1 === preg_match('/\bFOR UPDATE\b|\bLOCK IN SHARE MODE\b|^\s*(INSERT|UPDATE|DELETE)\b/i', $sql)) {
                $outbox = $at;
            }
        }

        self::assertNotNull($entryLock, 'the entry is never locked');
        self::assertNotNull($outbox, 'no outbox row is locked or written');
        self::assertLessThan($outbox, $entryLock, 'the entry is locked after an outbox row: ' . $this->statements[$outbox]);
    }

    /**
     * The tables in the order the statements first touch them; a statement naming both counts
     * as touching both at once, which this order does not allow.
     *
     * @return list<string>
     */
    private function tablesInOrder(): array
    {
        $tables = [];
        foreach ($this->statements as $sql) {
            $touched = [];
            if (str_contains($sql, 'worklog_create_attempts')) {
                $touched[] = 'worklog_create_attempts';
            }

            if (1 === preg_match('/\bentries\b/', $sql)) {
                $touched[] = 'entries';
            }

            self::assertLessThan(2, count($touched), 'one statement touches both tables: ' . $sql);
            $tables = [...$tables, ...$touched];
        }

        return array_values(array_unique($tables));
    }

    /**
     * @param array<string, mixed> $entryRow
     */
    private function attempts(array $entryRow, mixed $outboxRow): WorklogCreateAttempts
    {
        $connection = self::createStub(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->method('transactional')->willReturnCallback(static fn (Closure $work): mixed => $work($connection));
        $connection->method('fetchAssociative')->willReturnCallback(function (string $sql) use ($entryRow): array|false {
            $this->statements[] = $sql;

            return str_contains($sql, 'entries') ? $entryRow : false;
        });
        $connection->method('fetchOne')->willReturnCallback(function (string $sql) use ($entryRow, $outboxRow): mixed {
            $this->statements[] = $sql;

            return str_contains($sql, 'worklog_create_attempts') ? $outboxRow : ($entryRow['worklog_id'] ?? false);
        });
        $connection->method('fetchAllAssociative')->willReturnCallback(function (string $sql): array {
            $this->statements[] = $sql;

            return [];
        });
        $connection->method('executeStatement')->willReturnCallback(function (string $sql): int {
            $this->statements[] = $sql;

            return 1;
        });
        $connection->method('insert')->willReturnCallback(function (string $table): int {
            $this->statements[] = 'INSERT INTO ' . $table;

            return 1;
        });
        $connection->method('lastInsertId')->willReturn(1);

        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-11 12:00:00');
            }
        };

        return new WorklogCreateAttempts($entityManager, $clock);
    }

    private function entry(): Entry
    {
        $entry = new Entry();
        $entry->setId(7);

        return $entry;
    }

    private function openCreate(): OpenWorklogCreate
    {
        return new OpenWorklogCreate(
            id: 3,
            entryRef: 7,
            ticketSystemId: 1,
            issueKey: 'TIM-1',
            issueId: null,
            sentByUserId: 2,
            authorUserId: 2,
            state: WorklogCreateAttemptState::PENDING,
            answeredWorklogId: null,
            linkBefore: null,
            reason: null,
            decidedFor: null,
        );
    }
}
