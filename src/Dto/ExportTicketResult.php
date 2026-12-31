<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto;

use App\Entity\Entry;

/**
 * The entries of a billing export with what Jira told about their tickets.
 */
final readonly class ExportTicketResult
{
    public function __construct(
        /** @var Entry[] */
        public array $entries,
        /** Tickets without Jira data because Jira gave no answer in time. Not those that Jira does not know. */
        public int $unansweredTickets = 0,
    ) {
    }
}
