<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Event;

use App\Entity\Entry;
use App\Entity\TicketSystem;
use App\Enum\WorklogNotBookedReason;

/**
 * A saved entry whose worklog a ticket system did not take (#1251). A refused token is not one: the
 * answer of the save names it as an authorization to renew (#911).
 */
final readonly class WorklogNotBooked
{
    /** The ticket the worklog was sent for; a remap or a later save can give the entry another one. */
    public string $ticket;

    public ?int $worklogId;

    /**
     * @param TicketSystem|null $ticketSystem null when nothing names the one that has the worklog
     * @param string|null       $ticket       null for the ticket of the entry
     */
    public function __construct(
        public Entry $entry,
        public ?TicketSystem $ticketSystem,
        public WorklogNotBookedReason $reason,
        ?string $ticket = null,
    ) {
        $this->ticket = $ticket ?? $entry->getTicket();
        $this->worklogId = $entry->getWorklogId();
    }

    /**
     * What the answer of a save tells; never the words of the ticket system, which can hold an address.
     *
     * @return array{entryId: int|null, reason: string, ticket: string, ticketSystemId: int|null, ticketSystemName: string}
     */
    public function toArray(): array
    {
        return [
            'entryId' => $this->entry->getId(),
            'reason' => $this->reason->value,
            'ticket' => $this->ticket,
            'ticketSystemId' => $this->ticketSystem?->getId(),
            'ticketSystemName' => $this->ticketSystem?->getName() ?? '',
        ];
    }
}
