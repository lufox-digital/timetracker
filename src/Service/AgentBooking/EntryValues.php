<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Entity\Entry;

use function array_map;

/**
 * What the recalculation of a day (ADR-031) shows of an entry.
 */
final readonly class EntryValues
{
    /**
     * @param list<int> $agentEntries the ids of the agent entries that point to a human entry
     */
    public function __construct(
        public int $id,
        public string $start,
        public string $end,
        public int $minutes,
        public ?int $worklogId,
        public string $text,
        public array $agentEntries,
    ) {
    }

    /**
     * @param list<Entry> $agentEntries
     */
    public static function of(Entry $entry, array $agentEntries = []): self
    {
        return new self(
            (int) $entry->getId(),
            $entry->getStart()->format('H:i'),
            $entry->getEnd()->format('H:i'),
            $entry->getDuration(),
            $entry->getWorklogId(),
            $entry->getDescription(),
            array_map(static fn (Entry $agentEntry): int => (int) $agentEntry->getId(), $agentEntries),
        );
    }

    /**
     * @return array{id: int, start: string, end: string, minutes: int, worklog_id: int|null, text: string, agent_entries: list<int>}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'start' => $this->start,
            'end' => $this->end,
            'minutes' => $this->minutes,
            'worklog_id' => $this->worklogId,
            'text' => $this->text,
            'agent_entries' => $this->agentEntries,
        ];
    }
}
