<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Event;

use App\Entity\Entry;
use App\Entity\TicketSystem;
use App\Enum\WorklogNotBookedReason;
use Symfony\Contracts\EventDispatcher\Event;

use function in_array;

/**
 * Event dispatched for entry-related operations.
 */
class EntryEvent extends Event
{
    public const string CREATED = 'entry.created';

    public const string UPDATED = 'entry.updated';

    public const string DELETED = 'entry.deleted';

    public const string SYNCED = 'entry.synced';

    public const string SYNC_FAILED = 'entry.sync_failed';

    /**
     * Ticket systems whose Jira refused the user's token while this event was
     * handled, keyed by id — the save response tells the user to connect them.
     *
     * @var array<int, TicketSystem>
     */
    private array $ticketSystemsNeedingAuthorization = [];

    /**
     * Worklogs of the entry that a ticket system did not take during the last send, keyed by the
     * id of the ticket system.
     *
     * @var array<int, WorklogNotBooked>
     */
    private array $worklogsNotBooked = [];

    /** Why the worklog did not follow the entry; null when nothing failed. */
    private ?string $worklogFailure = null;

    /**
     * @param array<string, mixed>|null $context
     */
    public function __construct(
        private readonly Entry $entry,
        private readonly ?array $context = null,
    ) {
    }

    public function requireJiraAuthorization(TicketSystem $ticketSystem): void
    {
        $this->ticketSystemsNeedingAuthorization[(int) $ticketSystem->getId()] = $ticketSystem;
    }

    /**
     * @return list<TicketSystem>
     */
    public function getTicketSystemsNeedingAuthorization(): array
    {
        return array_values($this->ticketSystemsNeedingAuthorization);
    }

    /** The first reason of a ticket system stays: what fails after it is a consequence. */
    public function reportWorklogNotBooked(WorklogNotBooked $worklogNotBooked): void
    {
        $this->worklogsNotBooked[(int) $worklogNotBooked->ticketSystem?->getId()] ??= $worklogNotBooked;
    }

    /**
     * @return list<WorklogNotBooked>
     */
    public function getWorklogsNotBooked(): array
    {
        return array_values($this->worklogsNotBooked);
    }

    public function getWorklogNotices(): WorklogNotices
    {
        return new WorklogNotices($this->getTicketSystemsNeedingAuthorization(), $this->getWorklogsNotBooked());
    }

    /**
     * One event can send its entry several times (ADR-031); what an earlier send left is settled by the next,
     * except a worklog left on a removed ticket: an entry without a ticket is not sent.
     */
    public function startSend(): void
    {
        $this->worklogsNotBooked = array_filter($this->worklogsNotBooked, static fn (WorklogNotBooked $left): bool => WorklogNotBookedReason::WORKLOG_LEFT === $left->reason && in_array($left->entry->getTicket(), ['', '0'], true) && $left->entry->getWorklogId() === $left->worklogId);
        $this->worklogFailure = [] === $this->worklogsNotBooked ? null : $this->worklogFailure;
    }

    /** For a caller that goes on only when the ticket system confirmed the change (ADR-031). */
    public function setWorklogFailure(?string $worklogFailure): void
    {
        $this->worklogFailure = $worklogFailure;
    }

    public function getWorklogFailure(): ?string
    {
        return $this->worklogFailure;
    }

    public function getEntry(): Entry
    {
        return $this->entry;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getContext(): ?array
    {
        return $this->context;
    }
}
