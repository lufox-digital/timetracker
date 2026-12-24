<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Security\ApiToken;

use App\Service\ApiToken\ApiTokenService;
use App\Service\Oauth\Entity\AccessTokenEntity;
use App\Service\Oauth\OAuthMetadata;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

/**
 * Claims a request for the stateless `api` firewall (ADR-021) iff it carries an
 * `Authorization: Bearer` header with one of our tokens, or goes to the MCP
 * endpoint, which serves tokens only and answers everybody else with the OAuth
 * challenge (ADR-030). Everything else falls through to the session-based `main`
 * firewall, so the SPA is untouched.
 */
final readonly class ApiTokenRequestMatcher implements RequestMatcherInterface
{
    /** RFC 7235 auth-scheme names are case-insensitive; the token itself is exact. */
    public const string SCHEME = 'bearer ';

    public function matches(Request $request): bool
    {
        return OAuthMetadata::isResource($request)
            || self::hasBearerToken((string) $request->headers->get('Authorization'));
    }

    /**
     * Whether the header is a `Bearer` (any case) carrying a personal access token
     * (`tt_pat_`) or an OAuth access token (`tt_oat_`).
     */
    public static function hasBearerToken(string $authorization): bool
    {
        if (!str_starts_with(strtolower($authorization), self::SCHEME)) {
            return false;
        }

        $token = substr($authorization, strlen(self::SCHEME));

        return str_starts_with($token, ApiTokenService::PREFIX) || str_starts_with($token, AccessTokenEntity::PREFIX);
    }
}
