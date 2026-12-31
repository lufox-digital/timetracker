<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Exception\Integration\Jira;

use function sprintf;

/**
 * Jira itself answered that it has no such ticket (#1251). It answers the same for a ticket the
 * user may not see. A 404 of something else, such as a proxy without a Jira behind it, is a plain
 * JiraApiInvalidResourceException.
 */
final class JiraTicketNotFoundException extends JiraApiInvalidResourceException
{
    public function __construct(string $ticket, JiraApiInvalidResourceException $answer)
    {
        // Guzzle's exception stays the previous one: a sync run reads Jira's words from it.
        parent::__construct(sprintf('404 - The ticket %s does not exist, or the user may not see it.', $ticket), 404, null, $answer->getPrevious());
    }
}
