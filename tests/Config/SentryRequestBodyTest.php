<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Config;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\Integration\RequestIntegration;
use Sentry\Options;
use Sentry\SentryBundle\Integration\RequestFetcher;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Yaml\Yaml;

use function dirname;

/**
 * An error during a token request must not carry the refresh token to Sentry: after
 * the rollback it is still valid, and the clients have no secret.
 *
 * @internal
 *
 * @coversNothing
 */
final class SentryRequestBodyTest extends TestCase
{
    public function testAnErrorReportHasNoRequestBody(): void
    {
        /** @var array{sentry: array{options: array<string, mixed>}} $config */
        $config = Yaml::parseFile(dirname(__DIR__, 2) . '/config/packages/sentry.yaml');

        $request = Request::create('https://tt.example/oauth/token', 'POST', ['refresh_token' => 'a-refresh-token'], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'CONTENT_LENGTH' => '29',
        ]);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $reported = null;
        $options = new Options($config['sentry']['options'] + [
            'dsn' => 'https://public@sentry.example/1',
            'default_integrations' => false,
            'integrations' => [new RequestIntegration(new RequestFetcher($requestStack, new PsrHttpFactory()))],
            'before_send' => static function (Event $event) use (&$reported): ?Event {
                $reported = $event->getRequest();

                return null;
            },
        ]);

        $previousHub = SentrySdk::getCurrentHub();
        SentrySdk::setCurrentHub(new Hub(new ClientBuilder($options)->getClient()));

        try {
            SentrySdk::getCurrentHub()->captureException(new RuntimeException('Lock wait timeout'));
        } finally {
            SentrySdk::setCurrentHub($previousHub);
        }

        self::assertIsArray($reported);
        self::assertSame('https://tt.example/oauth/token', $reported['url'] ?? null);
        self::assertArrayNotHasKey('data', $reported);
    }
}
