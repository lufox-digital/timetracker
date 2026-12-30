<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Dto\EntrySaveDto;

/**
 * The human entry of one agent booking as it has to be saved (ADR-031), and what the agent is told.
 */
final readonly class HumanShare
{
    /**
     * @param int      $humanMinutes the minutes of the human entry
     * @param int      $agentMinutes the agent minutes they are calculated from
     * @param int|null $joinedWith   the stored human entry the booking joins; null for a new one
     * @param bool     $dayIsClosed  whether the day is too old to change a stored entry
     */
    public function __construct(
        public EntrySaveDto $entry,
        public int $humanMinutes,
        public int $agentMinutes,
        public ?int $joinedWith,
        public bool $textShortened,
        public bool $dayIsClosed,
    ) {
    }
}
