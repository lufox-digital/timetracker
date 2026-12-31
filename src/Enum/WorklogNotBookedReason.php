<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Enum;

/**
 * Why the push of a saved entry booked no worklog (#1251), as the answer of the save names it.
 */
enum WorklogNotBookedReason: string
{
    /** The ticket system has no such ticket, or does not show it to the user. */
    case TICKET_NOT_FOUND = 'ticket_not_found';

    /**
     * The ticket system refused a request or gave no usable answer. It can hold the worklog all the
     * same: a request without an answer may have reached it.
     */
    case FAILED = 'failed';

    /**
     * The worklog was changed or removed in the ticket system since the last booking, or is still on the
     * ticket before while the new one does not exist, so the save did not write it (ADR-023).
     */
    case PARKED = 'parked';

    /** The save removed the ticket, but its worklog could not be deleted, so the entry has its ticket back. */
    case TICKET_KEPT = 'ticket_kept';

    /** The save removed the ticket, and TimeTracker cannot delete the worklog, which stays in the ticket system. */
    case WORKLOG_LEFT = 'worklog_left';
}
