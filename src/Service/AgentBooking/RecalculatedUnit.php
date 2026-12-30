<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

/**
 * One unit of the booking rule before and after the recalculation of its day (ADR-031).
 */
final readonly class RecalculatedUnit
{
    /**
     * @param string                      $window        when the window of the unit starts
     * @param non-empty-list<EntryValues> $old           the human entries as they were, first the one that stays
     * @param bool                        $changed       whether an entry of the unit gets other values
     * @param bool                        $worklogUnsent whether an earlier run left without sending the right values
     * @param list<EntryValues>           $notJoined     the other human entries that had to stay too
     */
    public function __construct(
        public string $customer,
        public string $project,
        public string $ticket,
        public string $window,
        public array $old,
        public EntryValues $new,
        public bool $textShortened,
        public bool $changed,
        public bool $worklogUnsent,
        public array $notJoined = [],
    ) {
    }

    public function needsWork(): bool
    {
        return $this->changed || $this->worklogUnsent;
    }

    /**
     * The unit after a run.
     *
     * @param list<EntryValues> $notJoined
     */
    public function after(EntryValues $new, bool $textShortened, bool $changed, array $notJoined): self
    {
        return new self($this->customer, $this->project, $this->ticket, $this->window, $this->old, $new, $textShortened, $changed, $this->worklogUnsent, $notJoined);
    }
}
