<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Enum;

/**
 * State of an open worklog create (#1110). A create whose outcome is known leaves no row, so
 * only open states exist.
 */
enum WorklogCreateAttemptState: string
{
    /** Sent, or being checked: the next reconcile decides. */
    case PENDING = 'pending';

    /** Checked, and a person has to act (the reason says why); every reconcile checks again. */
    case UNRESOLVED = 'unresolved';
}
