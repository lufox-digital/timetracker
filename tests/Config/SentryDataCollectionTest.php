<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\ClientBuilder;
use Sentry\DataCollection\HttpMessageType;
use Sentry\Event;
use Sentry\Integration\RequestIntegration;
use Sentry\Options;
use Sentry\SentryBundle\Integration\RequestFetcher;
use Sentry\SentryBundle\Sentry;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Yaml\Yaml;

use function dirname;

/**
 * The defaults of the SDK collect personal data. config/packages/sentry.yaml turns that off.
 *
 * @internal
 *
 * @coversNothing
 */
final class SentryDataCollectionTest extends TestCase
{
    /**
     * An error during a token request must not carry the refresh token to Sentry: after
     * the rollback it is still valid, and the clients have no secret.
     */
    public function testAnErrorReportHasNoRequestBody(): void
    {
        $request = $this->reportedEvent()->getRequest();

        self::assertSame('https://tt.example/oauth/token', $request['url'] ?? null);
        self::assertArrayNotHasKey('data', $request);
    }

    public function testAnErrorReportDoesNotIdentifyTheUser(): void
    {
        $event = $this->reportedEvent();
        $request = $event->getRequest();

        self::assertNull($event->getUser());
        self::assertArrayNotHasKey('env', $request);
        self::assertArrayNotHasKey('cookies', $request);
        self::assertIsArray($request['headers'] ?? null);
        self::assertArrayNotHasKey('cookie', $request['headers']);
        self::assertSame(['[Filtered]'], $request['headers']['authorization'] ?? null);
        self::assertSame(['a-browser'], $request['headers']['user-agent'] ?? null);
    }

    #[DataProvider('headersWithTheClientAddress')]
    public function testAnErrorReportHidesTheClientAddressInProxyHeaders(string $header): void
    {
        $headers = $this->reportedEvent()->getRequest()['headers'] ?? null;

        self::assertIsArray($headers);
        self::assertSame(['[Filtered]'], $headers[$header] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function headersWithTheClientAddress(): iterable
    {
        yield 'Forwarded' => ['forwarded'];
        yield 'X-Forwarded-For' => ['x-forwarded-for'];
        yield 'X-Real-IP' => ['x-real-ip'];
        yield 'X-Client-IP' => ['x-client-ip'];
        yield 'True-Client-IP' => ['true-client-ip'];
        yield 'CF-Connecting-IP' => ['cf-connecting-ip'];
    }

    /**
     * The body of the incoming request is a part of error reports; max_request_body_size keeps
     * it out as well. The other categories matter as soon as tracing is turned on.
     */
    public function testBodiesResponseHeadersAndQueryParametersAreNotCollected(): void
    {
        $dataCollection = $this->options()->getDataCollection();

        self::assertSame([], array_filter(HttpMessageType::TYPES, static fn (string $type): bool => $dataCollection->shouldCollectHttpBody(HttpMessageType::from($type))));
        self::assertTrue($dataCollection->getHttpHeaders()['response']->isOff());
        self::assertFalse($dataCollection->shouldCollectDatabaseQueryData());
        self::assertFalse($dataCollection->shouldCollectQueues());
        self::assertSame(['inputs' => false, 'outputs' => false], $dataCollection->getGenAi());
    }

    public function testLongValuesAreCut(): void
    {
        self::assertSame(1024, $this->options()->getMaxValueLength());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function options(array $options = []): Options
    {
        /** @var array{sentry: array{options: array<string, mixed>}} $config */
        $config = Yaml::parseFile(dirname(__DIR__, 2) . '/config/packages/sentry.yaml');

        return new Options($config['sentry']['options'] + $options);
    }

    private function reportedEvent(): Event
    {
        $request = Request::create('https://tt.example/oauth/token', 'POST', ['refresh_token' => 'a-refresh-token'], ['PHPSESSID' => 'a-session', 'theme' => 'dark'], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'CONTENT_LENGTH' => '29',
            'REMOTE_ADDR' => '198.51.100.7',
            'HTTP_AUTHORIZATION' => 'Bearer a-token',
            'HTTP_COOKIE' => 'PHPSESSID=a-session; theme=dark',
            'HTTP_USER_AGENT' => 'a-browser',
            'HTTP_FORWARDED' => 'for=203.0.113.9',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
            'HTTP_X_REAL_IP' => '203.0.113.9',
            'HTTP_X_CLIENT_IP' => '203.0.113.9',
            'HTTP_TRUE_CLIENT_IP' => '203.0.113.9',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.9',
        ]);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $reported = null;
        $options = $this->options([
            'dsn' => 'https://public@sentry.example/1',
            'default_integrations' => false,
            'integrations' => [new RequestIntegration(new RequestFetcher($requestStack, new PsrHttpFactory()))],
            'before_send' => static function (Event $event) use (&$reported): ?Event {
                $reported = $event;

                return null;
            },
        ]);

        $sentry = new Sentry();
        $previousClient = $sentry->getClient();
        $sentry->bindClient(new ClientBuilder($options)->getClient());

        try {
            $sentry->captureException(new RuntimeException('Lock wait timeout'));
        } finally {
            $sentry->bindClient($previousClient);
        }

        self::assertInstanceOf(Event::class, $reported);

        return $reported;
    }
}
