<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Enum;

/**
 * Why the recalculation of a day (ADR-031) leaves an entry as it is.
 */
enum AgentBookingSkip: string
{
    case NO_HUMAN_ENTRY = 'no_human_entry';
    case CHANGED = 'changed_by_somebody';
    case PARKED = 'worklog_parked';
    case ELSEWHERE = 'other_day_or_person';
    case SEVERAL_TICKETS = 'several_tickets';
    case REFUSED = 'worklog_refused';
    case FAILED = 'failed';

    /** Whether a later run can finish what this one left. */
    public function isError(): bool
    {
        return self::REFUSED === $this || self::FAILED === $this;
    }

    public function label(): string
    {
        return match ($this) {
            self::NO_HUMAN_ENTRY => 'agent entry without a human entry',
            self::CHANGED => 'changed by somebody',
            self::PARKED => 'worklog parked for a decision',
            self::ELSEWHERE => 'linked with an entry of another day or person',
            self::SEVERAL_TICKETS => 'agent entries on several tickets, projects or customers',
            self::REFUSED => 'refused by the ticket system',
            self::FAILED => 'failed',
        };
    }
}
