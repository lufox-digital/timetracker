<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Exception\Integration\Jira;

/**
 * A request was not sent because the time for the requests to Jira is used up.
 */
final class JiraRequestDeadlineException extends JiraApiException
{
}
