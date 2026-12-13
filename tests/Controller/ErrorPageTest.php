<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An unknown URL outside /ui/ answers with the app's own error page, not with
 * the runtime's bare "Oops! An Error Occurred" page. Debug off, as in
 * production: with debug on, Symfony shows its exception page instead.
 *
 * @internal
 */
final class ErrorPageTest extends WebTestCase
{
    public function testAnUnknownUrlRendersTheBrandedNotFoundPage(): void
    {
        $client = self::createClient(['debug' => false]);
        $client->request('GET', '/does-not-exist', server: ['HTTP_ACCEPT' => 'text/html']);

        self::assertResponseStatusCodeSame(404);
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('<title>Page Not Found - TimeTracker</title>', $html);
        self::assertMatchesRegularExpression('#<h1 class="error-header">\s*Page Not Found\s*</h1>#', $html);
        self::assertStringContainsString('<main class="error-container">', $html);
        self::assertStringNotContainsString('Oops! An Error Occurred', $html);
    }

    /**
     * The 403 page prints no exception message: it comes from the security
     * layer (here the CSRF check) and is not written for visitors.
     */
    public function testTheAccessDeniedPagePrintsNoExceptionMessage(): void
    {
        $client = self::createClient(['debug' => false]);
        $client->request('GET', '/logout', server: ['HTTP_ACCEPT' => 'text/html']);

        self::assertResponseStatusCodeSame(403);
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('<title>Access Denied - TimeTracker</title>', $html);
        self::assertStringNotContainsString('Invalid CSRF token', $html);
    }
}
