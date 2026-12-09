<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Enum;

/**
 * Lifecycle status of a worklog sync run (ADR-023).
 */
enum SyncRunStatus: string
{
    case RUNNING = 'running';
    /**
     * Reserved by ADR-023 §4 for chunked execution: part of the window was processed
     * and the caller re-invokes the run to continue. No code path sets it yet.
     */
    case PARTIAL = 'partial';
    case COMPLETED = 'completed';
    /** The run went to its end, but some items failed (counters.errors > 0, #1095). */
    case COMPLETED_WITH_ERRORS = 'completed_with_errors';
    case FAILED = 'failed';
}
