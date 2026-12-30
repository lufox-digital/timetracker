<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service;

use App\Service\ExportCapacity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

use function ini_get;
use function ini_set;

/**
 * Each case changes the memory limit of its process, so it runs in its own.
 *
 * @internal
 */
#[CoversClass(ExportCapacity::class)]
final class ExportCapacityTest extends TestCase
{
    #[DataProvider('limits')]
    #[RunInSeparateProcess]
    public function testReserve(string $limit, ?int $maxEntries, string $limitAfter): void
    {
        ini_set('memory_limit', $limit);

        self::assertSame($maxEntries, new ExportCapacity()->reserve());
        self::assertSame($limitAfter, ini_get('memory_limit'));
    }

    /** Where the limit cannot be raised (php_admin_value), fewer entries fit. */
    public function testFewerEntriesFitIntoLessMemory(): void
    {
        self::assertSame(ExportCapacity::MAX_ENTRIES, ExportCapacity::entriesFor(ExportCapacity::MEMORY));
        self::assertSame(2222, ExportCapacity::entriesFor(128 * 1024 * 1024));
        self::assertSame(0, ExportCapacity::entriesFor(64 * 1024 * 1024));
    }

    /** @return iterable<string, array{0: string, 1: int|null, 2: string}> */
    public static function limits(): iterable
    {
        yield 'the default of PHP is raised' => ['128M', ExportCapacity::MAX_ENTRIES, (string) ExportCapacity::MEMORY];
        yield 'the memory of an export is enough' => ['512M', ExportCapacity::MAX_ENTRIES, '512M'];
        yield 'an operator with more memory gets no limit' => ['1G', null, '1G'];
        yield 'an operator without a memory limit gets no limit' => ['-1', null, '-1'];
    }
}
