<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto\Response;

use App\Entity\Entry;
use JsonSerializable;

/**
 * One time entry as the v2 API returns it (ADR-022): ISO date, minutes as a
 * number, relations as *_id. Entry::toArray() is the row of the tracking grid
 * and has other names and formats.
 */
final readonly class EntryDto implements JsonSerializable
{
    public function __construct(
        public int $id,
        public string $date,
        public string $start,
        public string $end,
        public int $durationMinutes,
        public string $description,
        public string $ticket,
        public ?string $extTicket,
        public ?int $userId,
        public ?int $customerId,
        public ?int $projectId,
        public ?int $activityId,
        public ?int $worklogId,
        public string $source,
        public bool $estimated,
        public ?int $pairedEntryId,
        /** Whether the booking rule still owns the entry, null when it never did (ADR-031). */
        public ?bool $ruleOwned,
        public int $version,
    ) {
    }

    public static function fromEntity(Entry $entry): self
    {
        $project = $entry->getProject();

        return new self(
            id: (int) $entry->getId(),
            date: $entry->getDay()->format('Y-m-d'),
            start: $entry->getStart()->format('H:i'),
            end: $entry->getEnd()->format('H:i'),
            durationMinutes: $entry->getDuration(),
            description: $entry->getDescription(),
            ticket: $entry->getTicket(),
            extTicket: $entry->hasInternalJiraTicketOriginalKey() ? $entry->getInternalJiraTicketOriginalKey() : null,
            userId: $entry->getUser()?->getId(),
            // An imported entry can lack a customer; the grid shows the one of its project then.
            customerId: ($entry->getCustomer() ?? $project?->getCustomer())?->getId(),
            projectId: $project?->getId(),
            activityId: $entry->getActivity()?->getId(),
            worklogId: $entry->getWorklogId(),
            source: $entry->getSource()->value,
            estimated: $entry->isEstimated(),
            pairedEntryId: $entry->getPairedEntryId(),
            ruleOwned: null === $entry->getRuleVersion() ? null : $entry->isOwnedByRule(),
            version: $entry->getVersion(),
        );
    }

    /**
     * @return array{id: int, date: string, start: string, end: string, duration_minutes: int, description: string, ticket: string, ext_ticket: string|null, user_id: int|null, customer_id: int|null, project_id: int|null, activity_id: int|null, worklog_id: int|null, source: string, estimated: bool, paired_entry_id: int|null, rule_owned: bool|null, version: int}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'date' => $this->date,
            'start' => $this->start,
            'end' => $this->end,
            'duration_minutes' => $this->durationMinutes,
            'description' => $this->description,
            'ticket' => $this->ticket,
            'ext_ticket' => $this->extTicket,
            'user_id' => $this->userId,
            'customer_id' => $this->customerId,
            'project_id' => $this->projectId,
            'activity_id' => $this->activityId,
            'worklog_id' => $this->worklogId,
            'source' => $this->source,
            'estimated' => $this->estimated,
            'paired_entry_id' => $this->pairedEntryId,
            'rule_owned' => $this->ruleOwned,
            'version' => $this->version,
        ];
    }
}
