<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Exception\Integration\Jira;

/**
 * Jira refused the token for the delete of a worklog a push booked for an entry that
 * another request linked to another worklog meanwhile (#1118). The worklog stays in
 * Jira; a sync run names it in its report, since its failure item keeps no message.
 */
final class JiraWorklogLeftUnauthorizedException extends JiraApiUnauthorizedException
{
    public function __construct(
        public readonly string $issueKey,
        public readonly int $worklogId,
        JiraApiUnauthorizedException $previous,
    ) {
        parent::__construct($previous->getMessage(), (int) $previous->getCode(), $previous->getRedirectUrl(), $previous);
    }
}
