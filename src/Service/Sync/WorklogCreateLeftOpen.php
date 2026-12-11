<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Sync;

use App\Enum\WorklogCreateAttemptReason;
use App\Enum\WorklogCreateAttemptState;
use RuntimeException;

/**
 * A step of WorklogCreateReconciler found that an open worklog create stays open; carries the
 * state and reason it is released with. Never leaves the reconciler.
 */
final class WorklogCreateLeftOpen extends RuntimeException
{
    public function __construct(
        public readonly WorklogCreateAttemptState $state,
        public readonly WorklogCreateAttemptReason $reason,
    ) {
        parent::__construct($reason->message());
    }
}
