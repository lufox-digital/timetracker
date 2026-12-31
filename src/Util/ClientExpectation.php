<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Util;

use Symfony\Component\HttpFoundation\Request;

use function in_array;
use function str_contains;
use function strtolower;

/**
 * Tells a person who opens a page in the browser from a program that asks for
 * data. A page can answer with a redirect to a form, a program needs a status
 * code and JSON.
 */
final class ClientExpectation
{
    /** @var list<string> the routes that a person opens in the browser or posts a form to */
    private const array PAGE_ROUTES = ['_login', 'login_check', '_start', 'ui_spa', 'jiraConnect', 'jiraOAuthCallback', 'oauth_authorize', '2fa_login', '2fa_login_check'];

    /**
     * The first rule that matches decides. Without a preference the route does,
     * and a route that is not named as a page answers with data.
     */
    public static function isPage(Request $request): bool
    {
        $accept = strtolower((string) $request->headers->get('Accept', ''));

        return match (true) {
            $request->isXmlHttpRequest(), str_contains($accept, 'json') => false,
            // Each browser sends this when it opens an address or posts a form.
            str_contains($accept, 'text/html') => true,
            str_contains(strtolower((string) $request->headers->get('Content-Type', '')), 'json') => false,
            default => in_array($request->attributes->get('_route'), self::PAGE_ROUTES, true),
        };
    }
}
