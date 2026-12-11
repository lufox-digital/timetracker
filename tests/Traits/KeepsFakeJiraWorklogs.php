<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Traits;

use App\Dto\Jira\JiraWorkLog;

use function array_keys;

/**
 * The worklogs of an in-memory Jira for sync tests: a test stores worklogs here,
 * and the stubbed Jira API answers its issue search and worklog reads from them.
 */
trait KeepsFakeJiraWorklogs
{
    /** @var array<int, array{issueKey: string, worklog: JiraWorkLog}> the fake Jira's worklogs by id */
    private array $jiraWorklogs = [];

    /**
     * @return list<JiraWorkLog>
     */
    private function worklogsOnIssue(string $issueKey): array
    {
        $worklogs = [];
        foreach ($this->jiraWorklogs as $stored) {
            if ($stored['issueKey'] === $issueKey) {
                $worklogs[] = $stored['worklog'];
            }
        }

        return $worklogs;
    }

    /**
     * @return list<string>
     */
    private function issueKeys(): array
    {
        $keys = [];
        foreach ($this->jiraWorklogs as $stored) {
            $keys[$stored['issueKey']] = true;
        }

        return array_keys($keys);
    }
}
