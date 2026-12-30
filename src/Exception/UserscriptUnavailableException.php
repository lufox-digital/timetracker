<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Exception;

use Exception;

/**
 * Thrown when the userscript for Jira Cloud cannot be served with a working address.
 */
final class UserscriptUnavailableException extends Exception
{
}
