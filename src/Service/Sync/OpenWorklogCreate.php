<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Sync;

use App\Enum\WorklogCreateAttemptReason;
use App\Enum\WorklogCreateAttemptState;

use function sprintf;
use function strcasecmp;

/**
 * One row of worklog_create_attempts (#1110), as read for a decision.
 */
final readonly class OpenWorklogCreate
{
    public function __construct(
        public int $id,
        public int $entryRef,
        public int $ticketSystemId,
        public string $issueKey,
        public ?string $issueId,
        public ?int $sentByUserId,
        public ?int $authorUserId,
        public WorklogCreateAttemptState $state,
        public ?int $answeredWorklogId,
        public ?int $linkBefore,
        public ?WorklogCreateAttemptReason $reason,
        public ?string $decidedFor,
        public ?string $ownWrite = null,
        public ?string $lastTriedAt = null,
    ) {
    }

    /** The reason a sync run item gives for a worklog this create holds back from import. */
    public function heldReason(): string
    {
        return sprintf('held back from import: carries the marker of entry %d, whose earlier worklog create may have booked it without an answer and is not resolved', $this->entryRef);
    }

    /** The issue the create named: its id when Jira reported one (it survives a move), else its key. */
    public function issueRef(): string
    {
        return $this->issueId ?? $this->issueKey;
    }

    /**
     * Whether a worklog read on an issue is on the issue the create named: by id when both are
     * known, else by key.
     */
    public function isOnIssue(string $issueKey, ?string $issueId): bool
    {
        if (null !== $this->issueId && null !== $issueId) {
            return $this->issueId === $issueId;
        }

        return 0 === strcasecmp($this->issueKey, $issueKey);
    }
}
