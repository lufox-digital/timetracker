<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Enum;

/**
 * The three secrets the OAuth server hands to a client (ADR-030).
 */
enum OAuthTokenKind: string
{
    case AuthorizationCode = 'code';
    case AccessToken = 'access';
    case RefreshToken = 'refresh';
}
