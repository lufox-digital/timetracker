<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Tracking;

use App\Entity\Entry;
use App\Entity\TicketSystem;
use App\Enum\WorklogNotBookedReason;
use App\Event\EntryEvent;
use App\Event\WorklogNotBooked;
use App\Service\Tracking\DeferredEntryEvents;
use Error;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use RuntimeException;
use Stringable;

/**
 * #1110: entry events of writes inside an outer transaction wait for its commit.
 *
 * @internal
 */
#[CoversClass(DeferredEntryEvents::class)]
final class DeferredEntryEventsTest extends TestCase
{
    public function testOutsideCollectNothingIsHeldBack(): void
    {
        self::assertFalse(new DeferredEntryEvents()->defer(static function (): void {
            // A dispatch that reports no ticket system.
        }));
    }

    public function testHeldBackDispatchesRunAfterTheWorkReturned(): void
    {
        $events = new DeferredEntryEvents();
        $log = [];

        $result = $events->collect(static function () use ($events, &$log): string {
            self::assertTrue($events->defer(static function () use (&$log): void {
                $log[] = 'dispatch';
            }));
            $log[] = 'work done';

            return 'result';
        });

        self::assertSame('result', $result);
        self::assertSame(['work done', 'dispatch'], $log);
        self::assertFalse($events->defer(static function (): void {
            // A dispatch that reports no ticket system.
        }), 'collecting ends with the work');
    }

    /**
     * The ticket systems that refused a token come from the dispatches of the last collect(),
     * each once; a later collect starts afresh.
     */
    public function testTheTicketSystemsNeedingAuthorizationAreThoseOfTheLastCollect(): void
    {
        $events = new DeferredEntryEvents();
        $ticketSystem = new TicketSystem();
        $refuse = static fn (): EntryEvent => self::refusedBy($ticketSystem);

        $events->collect(static function () use ($events, $refuse): void {
            $events->defer($refuse);
            $events->defer($refuse);
            $events->defer(static function (): void {
                // A dispatch that reports no ticket system.
            });
        });

        self::assertSame([$ticketSystem], $events->ticketSystemsNeedingAuthorization());

        $events->collect(static function () use ($events): void {
            $events->defer(static fn (): EntryEvent => new EntryEvent(new Entry()));
        });

        self::assertSame([], $events->ticketSystemsNeedingAuthorization());
    }

    /**
     * #1251: the worklogs not booked are those of the last collect() too. An entry a unit sends twice
     * counts as the second send left it; another entry keeps its own.
     */
    public function testTheWorklogsNotBookedAreThoseOfTheLastSendOfEachEntry(): void
    {
        $events = new DeferredEntryEvents();
        [$first, $second] = [new Entry()->setTicket('ABC-1'), new Entry()->setTicket('ABC-2')];

        $events->collect(static function () use ($events, $first, $second): void {
            $events->defer(static fn (): EntryEvent => self::notBooked($first));
            $events->defer(static fn (): EntryEvent => self::notBooked($second));
        });
        self::assertSame(['ABC-1', 'ABC-2'], self::ticketsOf($events));

        $events->collect(static function () use ($events, $first, $second): void {
            $events->defer(static fn (): EntryEvent => self::notBooked($first));
            $events->defer(static fn (): EntryEvent => self::notBooked($second));
            $events->defer(static fn (): EntryEvent => new EntryEvent($first));
        });
        self::assertSame(['ABC-2'], self::ticketsOf($events));

        $events->collect(static function (): void {
            // Work without an entry event.
        });
        self::assertSame([], $events->worklogsNotBooked());
    }

    private static function refusedBy(TicketSystem $ticketSystem): EntryEvent
    {
        $entryEvent = new EntryEvent(new Entry());
        $entryEvent->requireJiraAuthorization($ticketSystem);

        return $entryEvent;
    }

    private static function notBooked(Entry $entry): EntryEvent
    {
        $entryEvent = new EntryEvent($entry);
        $entryEvent->reportWorklogNotBooked(new WorklogNotBooked($entry, new TicketSystem(), WorklogNotBookedReason::FAILED));

        return $entryEvent;
    }

    /**
     * @return list<string>
     */
    private static function ticketsOf(DeferredEntryEvents $events): array
    {
        return array_map(static fn (WorklogNotBooked $notBooked): string => $notBooked->ticket, $events->worklogsNotBooked());
    }

    /**
     * #1110 review 3: the work is committed when the dispatches run. One that throws (here an
     * Error the entry subscriber does not catch) is logged; the others still run, their refused
     * ticket systems are still collected, and the work's result reaches the caller.
     */
    public function testADispatchThatThrowsIsLoggedAndTheOthersStillRun(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message];
            }
        };
        $events = new DeferredEntryEvents($logger);
        $ticketSystem = new TicketSystem();
        $log = [];

        $result = $events->collect(static function () use ($events, $ticketSystem, &$log): string {
            $events->defer(static function (): never {
                throw new Error('the subscriber failed');
            });
            $events->defer(static function () use ($ticketSystem, &$log): EntryEvent {
                $log[] = 'second dispatch';

                return self::refusedBy($ticketSystem);
            });

            return 'committed';
        });

        self::assertSame('committed', $result);
        self::assertSame(['second dispatch'], $log);
        self::assertSame([$ticketSystem], $events->ticketSystemsNeedingAuthorization());
        self::assertSame([[LogLevel::ERROR, 'Entry event after a committed write failed']], $logger->records);
    }

    public function testANestedCollectDispatchesWithTheOuterOne(): void
    {
        $events = new DeferredEntryEvents();
        $log = [];

        $events->collect(static function () use ($events, &$log): void {
            $events->collect(static function () use ($events, &$log): void {
                $events->defer(static function () use (&$log): void {
                    $log[] = 'dispatch';
                });
            });
            $log[] = 'outer work done';
        });

        self::assertSame(['outer work done', 'dispatch'], $log);
    }

    public function testWorkThatThrowsDiscardsItsDispatches(): void
    {
        $events = new DeferredEntryEvents();
        $log = [];
        $thrown = false;

        try {
            $events->collect(static function () use ($events, &$log): void {
                self::deferThenFail($events, $log);
            });
        } catch (RuntimeException) {
            $thrown = true;
        }

        self::assertTrue($thrown, 'The work must throw');
        self::assertSame([], $log);
        self::assertFalse($events->defer(static function (): void {
            // A dispatch that reports no ticket system.
        }));
    }

    /**
     * Defers a dispatch, then fails as a rolled-back transaction does.
     *
     * @param list<string> $log
     */
    private static function deferThenFail(DeferredEntryEvents $events, array &$log): void
    {
        $events->defer(static function () use (&$log): void {
            $log[] = 'dispatch';
        });

        throw new RuntimeException('rolled back');
    }
}
