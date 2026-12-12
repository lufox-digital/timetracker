<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Exception\Integration\Jira;

use App\Enum\WorklogCreateAttemptReason;

/**
 * The refusal to book an entry while another worklog create of it is open (#1110), or after
 * another request's create linked it meanwhile: Jira may hold that create's worklog. A 409 as
 * before; the row and the reason, when known, let a caller answer the refusal itself (#1142,
 * #1144).
 */
final class JiraWorklogCreateOpenException extends JiraApiException
{
    /**
     * @param int|null                        $attemptId the open row of worklog_create_attempts, when known
     * @param WorklogCreateAttemptReason|null $reason    why the row is open, when known
     */
    public function __construct(
        string $message,
        public readonly ?int $attemptId = null,
        public readonly ?WorklogCreateAttemptReason $reason = null,
    ) {
        parent::__construct($message, 409);
    }
}
