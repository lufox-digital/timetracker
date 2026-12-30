<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use function array_filter;
use function count;
use function explode;
use function implode;
use function in_array;
use function intdiv;
use function max;
use function mb_strlen;
use function mb_substr;
use function min;
use function preg_match;
use function preg_replace;
use function str_contains;

/**
 * The text of a human entry that several agent bookings share (ADR-031).
 */
final readonly class JoinedText
{
    private const string SEPARATOR = '; ';

    private function __construct(public string $text, public bool $shortened)
    {
    }

    /** Whether a text is another one, or holds it between separators. */
    public static function holds(string $text, string $part): bool
    {
        return str_contains(self::SEPARATOR . $text . self::SEPARATOR, self::SEPARATOR . $part . self::SEPARATOR);
    }

    /**
     * Adds a text to the present one unless that one holds it already. Above the limit both are
     * shortened at a word; what one of them leaves of its half goes to the other.
     */
    public static function of(string $present, string $added, int $limit): self
    {
        if ('' === $added || self::holds($present, $added)) {
            return new self($present, false);
        }

        if ('' === $present) {
            return new self($added, false);
        }

        $room = $limit - mb_strlen(self::SEPARATOR);
        if (mb_strlen($present) + mb_strlen($added) <= $room) {
            return new self($present . self::SEPARATOR . $added, false);
        }

        $presentRoom = max(intdiv($room, 2), $room - mb_strlen($added));
        $addedRoom = $room - min($presentRoom, mb_strlen($present));

        return new self(self::shorten($present, $presentRoom) . self::SEPARATOR . self::shorten($added, $addedRoom), true);
    }

    /**
     * Adds texts one after the other. One of $known is in this text already, though it may be
     * shortened here; the agent entries keep the full texts.
     *
     * @param list<string> $added
     * @param list<string> $known
     */
    public function with(array $added, array $known, int $limit): self
    {
        $joined = $this;
        foreach ($added as $text) {
            if (!in_array($text, $known, true)) {
                $known[] = $text;
                $next = self::of($joined->text, $text, $limit);
                $joined = new self($next->text, $joined->shortened || $next->shortened);
            }
        }

        return $joined;
    }

    /**
     * Puts a new text in the place of an old one, or takes the old one out for an empty new one. A
     * present text that does not hold the old one, because somebody wrote or shortened it, stays.
     */
    public static function replace(string $present, string $old, string $new, int $limit): self
    {
        if ('' === $old) {
            return self::of($present, $new, $limit);
        }

        $texts = explode(self::SEPARATOR . $old . self::SEPARATOR, self::SEPARATOR . $present . self::SEPARATOR, 2);
        if (1 === count($texts)) {
            return new self($present, false);
        }

        $before = mb_substr($texts[0], mb_strlen(self::SEPARATOR));
        $after = mb_substr($texts[1], 0, -mb_strlen(self::SEPARATOR));
        $rest = self::join($before, $after);
        $added = self::of($rest, $new, $limit);
        $inPlace = self::join($before, $new, $after);

        return $added->text === $rest || mb_strlen($inPlace) > $limit ? $added : new self($inPlace, false);
    }

    private static function join(string ...$texts): string
    {
        return implode(self::SEPARATOR, array_filter($texts, static fn (string $text): bool => '' !== $text));
    }

    private static function shorten(string $text, int $room): string
    {
        if (mb_strlen($text) <= $room) {
            return $text;
        }

        $cut = mb_substr($text, 0, $room - 1);
        if (1 === preg_match('/^[\p{L}\p{N}]/u', mb_substr($text, $room - 1, 1))) {
            // A word that alone takes more than half of the room is cut inside.
            $words = (string) preg_replace('/\s+\S*$/u', '', $cut);
            $cut = mb_strlen($words) * 2 >= $room ? $words : $cut;
        }

        return preg_replace('/[\s;,…]+$/u', '', $cut) . '…';
    }
}
