<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Enum\AgentBookingSkip;

use function array_any;
use function array_filter;
use function array_map;
use function array_merge;
use function array_sum;
use function array_values;
use function count;

/**
 * The agent bookings of a person on one day before and after their recalculation (ADR-031).
 */
final readonly class RecalculatedDay
{
    /**
     * @param list<RecalculatedUnit> $units
     * @param list<SkippedEntry>     $skipped      entries outside of every unit
     * @param int                    $agentEntries the number of agent entries of the day
     * @param list<SkippedEntry>     $failures     entries of the units that a run had to leave
     */
    public function __construct(
        public array $units,
        public array $skipped,
        public int $agentEntries,
        public array $failures = [],
    ) {
    }

    public function needsWork(): bool
    {
        return array_any($this->units, static fn (RecalculatedUnit $unit): bool => $unit->needsWork());
    }

    /**
     * @return list<SkippedEntry>
     */
    public function allSkipped(): array
    {
        return [...$this->skipped, ...$this->failures];
    }

    /**
     * @return array{int, int} the number of human entries and their minutes before
     */
    public function before(): array
    {
        return $this->countWith(array_merge(...array_map(static fn (RecalculatedUnit $unit): array => $unit->old, $this->units)));
    }

    /**
     * @return array{int, int} the number of human entries and their minutes after
     */
    public function after(): array
    {
        return $this->countWith(array_merge(...array_map(static fn (RecalculatedUnit $unit): array => [$unit->new, ...$unit->notJoined], $this->units)));
    }

    /**
     * @param array<EntryValues> $entries the human entries of the units
     *
     * @return array{int, int}
     */
    private function countWith(array $entries): array
    {
        $outside = array_filter($this->skipped, static fn (SkippedEntry $skipped): bool => AgentBookingSkip::NO_HUMAN_ENTRY !== $skipped->reason);
        $entries = [...array_values($entries), ...array_map(static fn (SkippedEntry $skipped): EntryValues => $skipped->entry, array_values($outside))];

        return [count($entries), array_sum(array_map(static fn (EntryValues $entry): int => $entry->minutes, $entries))];
    }
}
