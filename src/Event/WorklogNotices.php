<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Event;

use App\Entity\TicketSystem;

/**
 * What the answer of a save tells about the worklogs it sent: nothing when all went well.
 */
final readonly class WorklogNotices
{
    /**
     * @param list<TicketSystem>     $ticketSystemsNeedingAuthorization those that refused the user's token (#911)
     * @param list<WorklogNotBooked> $worklogsNotBooked                 the worklogs not booked for another reason (#1251)
     */
    public function __construct(
        public array $ticketSystemsNeedingAuthorization = [],
        public array $worklogsNotBooked = [],
    ) {
    }
}
