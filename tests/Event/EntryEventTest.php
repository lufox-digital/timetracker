<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Event;

use App\Entity\Entry;
use App\Enum\WorklogNotBookedReason;
use App\Event\EntryEvent;
use App\Event\WorklogNotBooked;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Unit tests for EntryEvent.
 *
 * @internal
 */
#[CoversClass(EntryEvent::class)]
final class EntryEventTest extends TestCase
{
    public function testGetEntryReturnsEntry(): void
    {
        $entry = new Entry();
        $event = new EntryEvent($entry);

        self::assertSame($entry, $event->getEntry());
    }

    public function testGetContextReturnsNullByDefault(): void
    {
        $entry = new Entry();
        $event = new EntryEvent($entry);

        self::assertNull($event->getContext());
    }

    public function testGetContextReturnsContextWhenProvided(): void
    {
        $entry = new Entry();
        $context = ['key' => 'value', 'nested' => ['data' => 123]];
        $event = new EntryEvent($entry, $context);

        self::assertSame($context, $event->getContext());
    }

    /**
     * @return iterable<string, array{string, int, bool}>
     */
    public static function secondSendProvider(): iterable
    {
        yield 'the entry is as before' => ['', 42, true];
        yield 'the entry has a ticket again' => ['ABC-1', 42, false];
        yield 'the entry names another worklog' => ['', 43, false];
    }

    /** A worklog that a removed ticket left is told as long as the entry still names it without a ticket. */
    #[DataProvider('secondSendProvider')]
    public function testASecondSendKeepsWhatIsStillLeft(string $ticket, int $worklogId, bool $isStillLeft): void
    {
        $entry = new Entry()->setTicket('')->setWorklogId(42);
        $event = new EntryEvent($entry);
        $left = new WorklogNotBooked($entry, null, WorklogNotBookedReason::WORKLOG_LEFT, 'ABC-1');
        $event->reportWorklogNotBooked($left);
        $event->setWorklogFailure('Jira did not delete it.');
        $entry->setTicket($ticket)->setWorklogId($worklogId);

        $event->startSend();

        self::assertSame($isStillLeft ? [$left] : [], $event->getWorklogsNotBooked());
        self::assertSame($isStillLeft ? 'Jira did not delete it.' : null, $event->getWorklogFailure());
    }

    public function testEventConstantsExist(): void
    {
        // Reflection (not the literals directly) so the assertions are real
        // runtime checks that the event-name constants are defined.
        $constants = new ReflectionClass(EntryEvent::class)->getConstants();

        self::assertArrayHasKey('CREATED', $constants);
        self::assertArrayHasKey('UPDATED', $constants);
        self::assertArrayHasKey('DELETED', $constants);
        self::assertArrayHasKey('SYNCED', $constants);
        self::assertArrayHasKey('SYNC_FAILED', $constants);
    }
}
