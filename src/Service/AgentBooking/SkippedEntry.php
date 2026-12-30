<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Enum\AgentBookingSkip;

/**
 * An entry that the recalculation of a day (ADR-031) leaves as it is.
 */
final readonly class SkippedEntry
{
    public string $message;

    public function __construct(public AgentBookingSkip $reason, public EntryValues $entry, ?string $message = null)
    {
        $this->message = $message ?? $reason->label();
    }
}
