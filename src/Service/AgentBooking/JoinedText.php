<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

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

    /**
     * Adds a text to the present one unless that one holds it already. Above the limit both are
     * shortened at a word; what one of them leaves of its half goes to the other.
     */
    public static function of(string $present, string $added, int $limit): self
    {
        if ('' === $added || str_contains(self::SEPARATOR . $present . self::SEPARATOR, self::SEPARATOR . $added . self::SEPARATOR)) {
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
