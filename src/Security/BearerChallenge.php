<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Security;

/**
 * The WWW-Authenticate value that RFC 9110 demands with a 401, outside the MCP
 * endpoint. It is never "Basic": a browser would answer that one with its own
 * password window, also for a fetch() of the web interface.
 */
final class BearerChallenge
{
    public const string LOGIN_REQUIRED = 'Bearer realm="TimeTracker"';

    public const string INVALID_TOKEN = 'Bearer realm="TimeTracker", error="invalid_token"';
}
