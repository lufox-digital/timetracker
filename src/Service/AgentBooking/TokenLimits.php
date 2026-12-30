<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Entity\Entry;
use App\Enum\EntrySource;
use App\Exception\InvalidBookingRuleException;
use DateTimeInterface;

use function in_array;

/**
 * What an agent may not do with a token while the booking rule is on (ADR-031): the rule sets the
 * human share, and a person corrects it in the web UI.
 */
final readonly class TokenLimits
{
    private const string UNIT = 'The booking rule of this server does not allow a token to change the source, estimate, day or times of this entry; a person can correct it in the web UI.';

    private const string ESTIMATE = 'The booking rule of this server allows only log_time to write an estimated human entry; a person can correct an entry in the web UI.';

    public function __construct(private BookingRule $bookingRule)
    {
    }

    /**
     * The message that refuses a change, or a new entry without $previous; null when it is allowed.
     *
     * @throws InvalidBookingRuleException when the rule decides and one of its settings is wrong
     */
    public function refusal(?Entry $previous, Entry $entry): ?string
    {
        $refusal = match (true) {
            $previous?->getUnitEntry() instanceof Entry && (self::ruledValues($previous) !== self::ruledValues($entry) || self::hasOtherMinutes($previous, $entry)) => self::UNIT,
            self::isHumanEstimate($entry) && (!$previous instanceof Entry || !self::isHumanEstimate($previous)) => self::ESTIMATE,
            default => null,
        };

        return null !== $refusal && $this->bookingRule->isOn() ? $refusal : null;
    }

    /**
     * Without seconds: a worklog of the ticket system can have them, and a client that sends back
     * the hours and minutes it read does not.
     *
     * @return list<bool|string>
     */
    private static function ruledValues(Entry $entry): array
    {
        return [$entry->getSource()->value, $entry->isEstimated(), $entry->getDay()->format('Y-m-d'), $entry->getStart()->format('H:i'), $entry->getEnd()->format('H:i')];
    }

    /**
     * Whether the minutes changed though the hours and minutes of both times did not: the sent times
     * can have an offset or seconds. Stored times with seconds lose them when a client sends the
     * hours and minutes of both, which is no change.
     */
    private static function hasOtherMinutes(Entry $previous, Entry $entry): bool
    {
        $minutes = static fn (DateTimeInterface $time): int => (int) $time->format('G') * 60 + (int) $time->format('i');

        return !in_array($entry->getDuration(), [$previous->getDuration(), $minutes($previous->getEnd()) - $minutes($previous->getStart())], true);
    }

    private static function isHumanEstimate(Entry $entry): bool
    {
        return EntrySource::HUMAN === $entry->getSource() && $entry->isEstimated();
    }
}
