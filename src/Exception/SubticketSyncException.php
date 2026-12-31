<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Exception;

use Exception;
use Throwable;

use function strtr;

/**
 * Thrown when the subtickets of a project cannot be synchronized from Jira.
 *
 * The code is the HTTP status that a route answers with. The message is a fixed text that
 * people may read: what Jira or the database said is only in the previous exception.
 * $messageId and $parameters let a route translate it (domain "messages").
 */
final class SubticketSyncException extends Exception
{
    /**
     * @param array<string, string> $parameters
     */
    public function __construct(
        public readonly string $messageId,
        int $code,
        public readonly array $parameters = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct(strtr($messageId, $parameters), $code, $previous);
    }
}
