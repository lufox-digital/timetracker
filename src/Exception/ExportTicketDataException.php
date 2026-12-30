<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;
use Throwable;

use function sprintf;

/**
 * The export needs the Jira data of every ticket, and a search for it failed.
 */
final class ExportTicketDataException extends RuntimeException
{
    public function __construct(public readonly string $ticketSystem, Throwable $previous)
    {
        parent::__construct(sprintf('Could not read the tickets of the export from "%s".', $ticketSystem), 0, $previous);
    }
}
