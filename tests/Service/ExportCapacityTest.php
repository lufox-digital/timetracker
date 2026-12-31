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
use Symfony\Component\Process\Process;

use function dirname;
use function ini_get;
use function ini_set;
use function json_decode;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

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

    /**
     * PHP reads max_memory_limit only when it starts, so the case needs a process of its own.
     *
     * @param int $limitAfter in bytes
     */
    #[DataProvider('ceilings')]
    public function testReserveStaysBelowMaxMemoryLimit(string $ceiling, int $maxEntries, int $limitAfter): void
    {
        $code = 'require $argv[1]; echo json_encode([new ' . ExportCapacity::class . '()->reserve(), ini_parse_quantity(ini_get("memory_limit"))]);';
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'max_memory_limit=' . $ceiling, '-d', 'display_errors=stderr', '-r', $code, '--', dirname(__DIR__, 2) . '/vendor/autoload.php']);
        $process->mustRun();

        self::assertSame([$maxEntries, $limitAfter], json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('memory_limit', $process->getErrorOutput());
    }

    /** @return iterable<string, array{0: string, 1: int, 2: int}> */
    public static function ceilings(): iterable
    {
        yield 'below the memory of an export' => ['256M', 8148, 256 * 1024 * 1024];
        yield 'above it' => ['1G', ExportCapacity::MAX_ENTRIES, ExportCapacity::MEMORY];
        yield 'none' => ['-1', ExportCapacity::MAX_ENTRIES, ExportCapacity::MEMORY];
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
