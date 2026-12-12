<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Tracking;

use App\Entity\TicketSystem;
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
        $refuse = static fn (): array => [$ticketSystem];

        $events->collect(static function () use ($events, $refuse): void {
            $events->defer($refuse);
            $events->defer($refuse);
            $events->defer(static function (): void {
                // A dispatch that reports no ticket system.
            });
        });

        self::assertSame([$ticketSystem], $events->ticketSystemsNeedingAuthorization());

        $events->collect(static function () use ($events): void {
            $events->defer(static fn (): array => []);
        });

        self::assertSame([], $events->ticketSystemsNeedingAuthorization());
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
            $events->defer(static function () use ($ticketSystem, &$log): array {
                $log[] = 'second dispatch';

                return [$ticketSystem];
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
