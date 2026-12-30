<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Enum;

use App\Enum\EntrySource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntrySourceTest extends TestCase
{
    #[DataProvider('storedValueProvider')]
    public function testStoredValueMapsToCase(string $storedValue, EntrySource $expected): void
    {
        self::assertSame($expected, EntrySource::from($storedValue));
    }

    /**
     * @return iterable<string, array{string, EntrySource}>
     */
    public static function storedValueProvider(): iterable
    {
        yield 'HUMAN' => ['human', EntrySource::HUMAN];
        yield 'AGENT' => ['agent', EntrySource::AGENT];
    }

    public function testLabelNamesWhoDidTheWork(): void
    {
        self::assertSame('Human', EntrySource::HUMAN->label());
        self::assertSame('Agent', EntrySource::AGENT->label());
    }

    public function testIsValidRejectsUnknown(): void
    {
        self::assertTrue(EntrySource::isValid('agent'));
        self::assertFalse(EntrySource::isValid('robot'));
    }
}
