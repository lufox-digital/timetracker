<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\AgentBooking;

use App\Service\AgentBooking\JoinedText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function mb_strlen;
use function str_repeat;

/**
 * @internal
 */
#[CoversClass(JoinedText::class)]
final class JoinedTextTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, int, string, bool}>
     */
    public static function textProvider(): iterable
    {
        yield 'joined' => ['one', 'two', 20, 'one; two', false];
        yield 'nothing stored yet' => ['', 'two', 20, 'two', false];
        yield 'nothing new' => ['one', '', 20, 'one', false];
        yield 'the same text' => ['one', 'one', 20, 'one', false];
        yield 'a text that is one of several' => ['one; two; three', 'two', 40, 'one; two; three', false];
        yield 'a text that is only a part of another' => ['one two', 'two', 20, 'one two; two', false];
        yield 'exactly the limit' => ['12345', '1234', 11, '12345; 1234', false];
        yield 'both shortened at a word' => ['alpha beta gamma delta', 'one two three four five', 26, 'alpha beta…; one two…', true];
        yield 'a short text stays, the long one gets its room' => ['alpha', 'one two three four five', 26, 'alpha; one two three four…', true];
        yield 'a short new text stays' => ['alpha beta gamma delta', 'one', 22, 'alpha beta gamma…; one', true];
        yield 'one long word is cut inside' => ['aaaaaaaaaaaaaaaaaaaa', 'bbbbbbbbbbbbbbbbbbbb', 22, 'aaaaaaaaa…; bbbbbbbbb…', true];
        yield 'a long word after a short one is cut inside' => ['a bbbbbbbbbbbbbbbbbbbbb', 'cc', 14, 'a bbbbbbb…; cc', true];
        yield 'no separator and no second ellipsis at the cut' => ['alpha; beta…; gamma', 'one two three four', 26, 'alpha; beta…; one two…', true];
    }

    #[DataProvider('textProvider')]
    public function testOf(string $present, string $added, int $limit, string $expected, bool $shortened): void
    {
        $joined = JoinedText::of($present, $added, $limit);

        self::assertSame($expected, $joined->text);
        self::assertSame($shortened, $joined->shortened);
        self::assertLessThanOrEqual($limit, mb_strlen($joined->text));
    }

    public function testCountsCharactersAndNotBytes(): void
    {
        $joined = JoinedText::of(str_repeat('ä', 200), str_repeat('ö', 200), 255);

        self::assertSame(255, mb_strlen($joined->text));
        self::assertSame(str_repeat('ä', 125) . '…; ' . str_repeat('ö', 126) . '…', $joined->text);
    }
}
