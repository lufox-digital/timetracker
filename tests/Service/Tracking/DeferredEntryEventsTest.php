<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Tracking;

use App\Entity\TicketSystem;
use App\Service\Tracking\DeferredEntryEvents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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
        self::assertFalse(new DeferredEntryEvents()->defer(static function (): void {}));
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
        self::assertFalse($events->defer(static function (): void {}), 'collecting ends with the work');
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
            $events->defer(static function (): void {});
        });

        self::assertSame([$ticketSystem], $events->ticketSystemsNeedingAuthorization());

        $events->collect(static function () use ($events): void {
            $events->defer(static fn (): array => []);
        });

        self::assertSame([], $events->ticketSystemsNeedingAuthorization());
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
        self::assertFalse($events->defer(static function (): void {}));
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
