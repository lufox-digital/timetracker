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

    /**
     * @return iterable<string, array{string, list<string>, list<string>, int, string, bool}>
     */
    public static function severalTextsProvider(): iterable
    {
        yield 'one after the other' => ['one', ['two', 'three'], ['one'], 40, 'one; two; three', false];
        yield 'none' => ['one', [], ['one'], 40, 'one', false];
        yield 'each only once' => ['', ['one', 'one'], [], 40, 'one', false];
        yield 'one that is shortened in it already' => ['alpha…; one', ['alpha beta gamma', 'two'], ['alpha beta gamma', 'one'], 40, 'alpha…; one; two', false];
        yield 'one of the new texts that was shortened just now' => ['', ['alpha beta gamma delta', 'one', 'alpha beta gamma delta'], [], 22, 'alpha beta gamma…; one', true];
        yield 'shortened before the last one' => ['', ['alpha beta gamma delta', 'one', 'one'], [], 22, 'alpha beta gamma…; one', true];
    }

    /**
     * @param list<string> $added
     * @param list<string> $known
     */
    #[DataProvider('severalTextsProvider')]
    public function testWith(string $present, array $added, array $known, int $limit, string $expected, bool $shortened): void
    {
        $joined = JoinedText::of($present, '', $limit)->with($added, $known, $limit);

        self::assertSame([$expected, $shortened], [$joined->text, $joined->shortened]);
    }

    /**
     * @return iterable<string, array{string, string, string, int, string}>
     */
    public static function replacementProvider(): iterable
    {
        yield 'the first text' => ['one; two; three', 'one', 'ONE', 40, 'ONE; two; three'];
        yield 'a text in the middle' => ['one; two; three', 'two', 'TWO', 40, 'one; TWO; three'];
        yield 'the last text' => ['one; two; three', 'three', 'THREE', 40, 'one; two; THREE'];
        yield 'the only text' => ['one', 'one', 'ONE', 40, 'ONE'];
        yield 'the first text goes' => ['one; two; three', 'one', '', 40, 'two; three'];
        yield 'a text in the middle goes' => ['one; two; three', 'two', '', 40, 'one; three'];
        yield 'the last text goes' => ['one; two; three', 'three', '', 40, 'one; two'];
        yield 'the only text goes' => ['one', 'one', '', 40, ''];
        yield 'a text somebody wrote stays' => ['all of it', 'one', 'ONE', 40, 'all of it'];
        yield 'a part of another text is no text' => ['one two', 'two', 'TWO', 40, 'one two'];
        yield 'a new text that stands there already is not added again' => ['one; two', 'one', 'two', 40, 'two'];
        yield 'an entry that had no text adds its new one' => ['two', '', 'one', 40, 'two; one'];
        yield 'above the limit' => ['one; alpha beta gamma delta', 'one', 'one two three four five', 26, 'alpha beta…; one two…'];
    }

    #[DataProvider('replacementProvider')]
    public function testReplace(string $present, string $old, string $new, int $limit, string $expected): void
    {
        self::assertSame($expected, JoinedText::replace($present, $old, $new, $limit)->text);
    }

    public function testCountsCharactersAndNotBytes(): void
    {
        $joined = JoinedText::of(str_repeat('ä', 200), str_repeat('ö', 200), 255);

        self::assertSame(255, mb_strlen($joined->text));
        self::assertSame(str_repeat('ä', 125) . '…; ' . str_repeat('ö', 126) . '…', $joined->text);
    }
}
