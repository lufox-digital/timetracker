<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;
use Tests\AbstractWebTestCase;

use function array_diff_key;
use function array_flip;
use function assert;
use function count;
use function is_array;
use function json_decode;
use function preg_replace_callback;
use function sprintf;
use function str_starts_with;

/**
 * What a request without a login gets. The test walks over every route of the
 * router, so a new one is covered without a change here.
 *
 * @internal
 *
 * @coversNothing
 */
final class AnonymousAccessTest extends AbstractWebTestCase
{
    /** Routes that answer without a login. */
    private const array PUBLIC_ROUTES = [
        '_login',
        'login_check',
        '_logout',
        'check_status',
        'status_page',
        'llms_txt',
        'oauth_token',
        'well_known_api_catalog',
        'well_known_change_password',
        'well_known_mcp_server',
        'well_known_oauth_authorization_server',
        'well_known_oauth_protected_resource',
        'well_known_oauth_protected_resource_mcp',
        'well_known_security_txt',
        '_getTicketTimeSummaryJs_attr',
        '_getTicketTimeSummaryUserJs_attr',
        'Webauthn\Bundle\Controller\AllowedOriginsController',
        'webauthn.controller.security.main.request.options',
        'webauthn.controller.security.main.request.result',
    ];

    /** Routes with an answer of their own for a caller without a login (ADR-030). */
    private const array OWN_ANSWER_ROUTES = ['_mcp_endpoint_timetracker', 'oauth_authorize'];

    /** Protected routes that a person opens in the browser. */
    private const array PAGE_ROUTES = ['_start', 'ui_spa', 'jiraConnect', 'jiraOAuthCallback', '2fa_login', '2fa_login_check'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->client->getCookieJar()->clear();
    }

    public function testEveryProtectedRouteAnswersAProgramWith401(): void
    {
        $wrong = [];
        foreach ($this->protectedRoutes() as $name => $route) {
            $response = $this->requestRoute($route, 'application/json');
            if (!$this->isUnauthorizedJson($response)) {
                $wrong[$name] = $response->getStatusCode();
            }
        }

        self::assertSame([], $wrong);
    }

    public function testEveryProtectedRouteSendsABrowserToTheLoginPage(): void
    {
        $wrong = [];
        foreach ($this->protectedRoutes() as $name => $route) {
            $response = $this->requestRoute($route, 'text/html,application/xhtml+xml,*/*;q=0.8');
            if (!$response->isRedirect('/login')) {
                $wrong[$name] = $response->getStatusCode();
            }
        }

        self::assertSame([], $wrong);
    }

    /**
     * curl accepts any type, other programs send no header at all.
     */
    #[DataProvider('noPreferenceProvider')]
    public function testWithoutAPreferenceOnlyAPageRedirects(string $accept): void
    {
        $redirected = [];
        foreach ($this->protectedRoutes() as $name => $route) {
            $response = $this->requestRoute($route, $accept);
            if (!$this->isUnauthorizedJson($response)) {
                self::assertTrue($response->isRedirect('/login'), $name);
                $redirected[] = $name;
            }
        }

        self::assertEqualsCanonicalizing(self::PAGE_ROUTES, $redirected);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noPreferenceProvider(): iterable
    {
        yield 'any type' => ['*/*'];
        yield 'empty header' => [''];
    }

    /**
     * The switch to another user fails before the access check when nobody is signed in.
     */
    public function testTheSwitchToAnotherUserNeedsALogin(): void
    {
        foreach (['application/json', '*/*'] as $accept) {
            foreach (['/getUsers?simulateUserId=2', '/api/v2/day?simulateUserId=x'] as $path) {
                $this->client->request(Request::METHOD_GET, $path, [], [], ['HTTP_ACCEPT' => $accept]);
                self::assertTrue($this->isUnauthorizedJson($this->client->getResponse()), $accept . ' ' . $path);
            }
        }

        $this->client->request(Request::METHOD_GET, '/getUsers?simulateUserId=2', [], [], ['HTTP_ACCEPT' => 'text/html']);
        self::assertResponseRedirects('/login');

        // This address has an answer of its own, the redirect of the entry point (ADR-030).
        $this->client->request(Request::METHOD_GET, '/oauth/authorize?simulateUserId=2', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertTrue($this->client->getResponse()->isRedirect('http://localhost/login'), (string) $this->client->getResponse()->getContent());
    }

    /**
     * A script manager downloads the userscript for Jira Cloud without a session,
     * and what it accepts must not matter.
     */
    #[TestWith(['/scripts/timeSummaryForJira'])]
    #[TestWith(['/scripts/timeSummaryForJira.user.js'])]
    public function testTheUserscriptNeedsNoLogin(string $path): void
    {
        foreach (['application/json', 'text/html', '*/*', ''] as $accept) {
            $this->client->request(Request::METHOD_GET, $path, [], [], ['HTTP_ACCEPT' => $accept]);

            $this->assertStatusCode(200);
            self::assertStringStartsWith('text/javascript', (string) $this->client->getResponse()->headers->get('Content-Type'));
        }
    }

    public function testTheAnswerMayNotBeStoredByASharedCache(): void
    {
        $this->client->request(Request::METHOD_GET, '/getUsers', [], [], ['HTTP_ACCEPT' => 'application/json']);

        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('private'));
        self::assertFalse($this->client->getResponse()->isCacheable());
    }

    private function isUnauthorizedJson(Response $response): bool
    {
        $body = json_decode((string) $response->getContent(), true);

        return Response::HTTP_UNAUTHORIZED === $response->getStatusCode()
            && 'Bearer realm="TimeTracker"' === $response->headers->get('WWW-Authenticate')
            && is_array($body)
            && ['error' => 'Unauthorized', 'message' => 'You need to login.'] === $body;
    }

    /**
     * @return array<string, Route>
     */
    private function protectedRoutes(): array
    {
        $router = self::getContainer()->get('router');
        assert($router instanceof RouterInterface);

        $routes = array_diff_key(
            $router->getRouteCollection()->all(),
            array_flip(self::PUBLIC_ROUTES),
            array_flip(self::OWN_ANSWER_ROUTES),
        );
        self::assertGreaterThan(80, count($routes), 'the router must know the routes of the application');

        return $routes;
    }

    private function requestRoute(Route $route, string $accept): Response
    {
        $path = preg_replace_callback(
            '/\{(\w+)\}/',
            static fn (array $match): string => match (true) {
                'action' === $match[1] => 'activate',
                'path' === $match[1] => 'worklog',
                default => '1',
            },
            $route->getPath(),
        );
        assert(null !== $path && str_starts_with($path, '/'), sprintf('no path for %s', $route->getPath()));

        $this->client->request($route->getMethods()[0] ?? Request::METHOD_GET, $path, [], [], ['HTTP_ACCEPT' => $accept]);

        return $this->client->getResponse();
    }
}
