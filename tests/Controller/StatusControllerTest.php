<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use Tests\AbstractWebTestCase;
use Tests\Traits\HttpRequestTestTrait;

/**
 * @internal
 *
 * @coversNothing
 */
final class StatusControllerTest extends AbstractWebTestCase
{
    use HttpRequestTestTrait;

    public function testCheckAction(): void
    {
        $expectedJson = [
            'loginStatus' => true,
        ];
        $this->getJson('/status/check');
        $this->assertStatusCode(200);
        $this->assertJsonStructure($expectedJson, $this->getJsonResponse($this->client->getResponse()));
    }

    public function testPageAction(): void
    {
        $this->get('/status/page');
        $this->assertStatusCode(200);

        // Check that the response contains valid HTML
        $response = $this->client->getResponse();
        $content = $response->getContent();

        // Just verify we got HTML with expected content
        self::assertStringContainsString('<!DOCTYPE HTML>', (string) $content);
        self::assertStringContainsString('Login-Status', (string) $content);
        self::assertStringContainsString('class="status_active"', (string) $content);
    }

    /**
     * WCAG 3.1.1 (language of page) and a usable mobile rendering: the page names
     * its language, its encoding and a device-width viewport.
     */
    public function testPageActionDeclaresLanguageCharsetAndViewport(): void
    {
        $this->get('/status/page');
        $this->assertStatusCode(200);
        $content = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('<html lang="en">', $content);
        self::assertStringContainsString('<meta charset="utf-8">', $content);
        self::assertStringContainsString('<meta name="viewport" content="width=device-width, initial-scale=1">', $content);
    }

    public function testPageActionWithLoggedInUserReturnsActiveStatus(): void
    {
        $this->get('/status/page');
        $this->assertStatusCode(200);
        self::assertStringContainsString('class="status_active"', (string) $this->client->getResponse()->getContent());
    }

    public function testPageActionWithLoggedOutUserReturnsInactiveStatus(): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();

        $this->client->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/status/page');
        $this->assertStatusCode(200);
        self::assertStringContainsString('class="status_inactive"', (string) $this->client->getResponse()->getContent());
    }

    public function testCheckActionWithLoggedInUserReturnsActiveStatus(): void
    {
        $this->client->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/status/check');
        $this->assertStatusCode(200);
        $this->assertJsonStructure([
            'loginStatus' => true,
        ], $this->getJsonResponse($this->client->getResponse()));
    }

    public function testCheckActionWithLoggedOutUserReturnsInactiveStatus(): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();

        $this->client->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/status/check');
        $this->assertStatusCode(200);
        $this->assertJsonStructure([
            'loginStatus' => false,
        ], $this->getJsonResponse($this->client->getResponse()));
    }
}
