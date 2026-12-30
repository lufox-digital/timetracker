<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Exception;

use App\Enum\AgentBookingSkip;
use RuntimeException;

/**
 * Thrown when the recalculation of a day (ADR-031) has to leave an entry as it is.
 */
final class AgentBookingSkippedException extends RuntimeException
{
    public function __construct(public readonly AgentBookingSkip $reason, string $message)
    {
        parent::__construct($message);
    }
}
