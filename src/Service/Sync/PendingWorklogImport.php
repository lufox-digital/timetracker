<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Sync;

use App\Dto\Jira\JiraWorkLog;
use App\Entity\Project;
use App\Entity\User;
use App\ValueObject\Sync\WorklogSnapshot;
use DateTime;

/**
 * A worklog the import books once Jira was asked again whether it still holds it (#1139,
 * #1155): everything the entry is created from.
 */
final readonly class PendingWorklogImport
{
    /**
     * @param array{day: DateTime, start: DateTime, end: DateTime} $times
     */
    public function __construct(
        public string $issueKey,
        public int $worklogId,
        public User $user,
        public Project $project,
        public JiraWorkLog $jiraWorkLog,
        public WorklogSnapshot $worklogSnapshot,
        public array $times,
    ) {
    }
}
