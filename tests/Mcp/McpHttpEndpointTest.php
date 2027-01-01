<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Mcp;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\ApiToken\ApiTokenService;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Tests\AbstractWebTestCase;
use Tests\Traits\SetsTheBookingRule;

use function basename;
use function glob;
use function sprintf;
use function str_starts_with;
use function time;
use function touch;

use const JSON_THROW_ON_ERROR;

/**
 * Functional tests for the /mcp HTTP endpoint (ADR-021 Phase 5), driving the full
 * stack — the Bearer-PAT firewall, the bundle's McpController, and the SDK's
 * Streamable-HTTP transport middleware (incl. the DNS-rebinding Host guard the
 * direct tool tests bypass). Regression cover for the localhost-only default that
 * 403'd a real domain until mcp.http.allowed_hosts allowlisted the host.
 */
final class McpHttpEndpointTest extends AbstractWebTestCase
{
    use SetsTheBookingRule;

    /** The stateless revision the SDK serves next to the handshake era since mcp/sdk 0.8. */
    private const string MODERN_REVISION = '2026-07-28';

    private const string INITIALIZE = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"phpunit","version":"1"}}}';

    public function testInitializeSucceedsForAnAllowedHost(): void
    {
        // MCP_ALLOWED_HOSTS in the test env includes localhost (the test client's
        // host), so the DNS-rebinding guard must let the handshake through.
        $this->client->request('POST', '/mcp', server: $this->mcpServer('localhost'), content: self::INITIALIZE);

        $status = $this->client->getResponse()->getStatusCode();
        self::assertNotSame(403, $status, 'the request was rejected before reaching the MCP transport');
        self::assertSame(200, $status);
    }

    public function testDisallowedHostIsForbidden(): void
    {
        // A host not in MCP_ALLOWED_HOSTS must still be rejected — the guard stays active.
        $this->client->request('POST', '/mcp', server: $this->mcpServer('evil.example.com'), content: self::INITIALIZE);

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testOnlyLocalHostsAreAllowedWhenTheVariableIsMissing(): void
    {
        $this->removeEnvironmentVariables(['MCP_ALLOWED_HOSTS']);

        try {
            $this->client->request('POST', '/mcp', server: $this->mcpServer('localhost'), content: self::INITIALIZE);
            self::assertSame(200, $this->client->getResponse()->getStatusCode());

            $this->client->request('POST', '/mcp', server: $this->mcpServer('evil.example.com'), content: self::INITIALIZE);
            self::assertSame(403, $this->client->getResponse()->getStatusCode());
        } finally {
            $this->restoreEnvironmentVariables();
        }
    }

    public function testToolsListExposesTheRegisteredTools(): void
    {
        // The SDK loads its element registry lazily since v0.7.0, so the tools only
        // materialise on the first registry read — tools/list, not the handshake.
        // The direct tool tests fetch the services from the container and would not
        // notice an empty registry here.
        $server = $this->mcpServer('localhost');
        $this->client->request('POST', '/mcp', server: $server, content: self::INITIALIZE);
        $sessionId = $this->client->getResponse()->headers->get('Mcp-Session-Id');
        self::assertNotNull($sessionId, 'the handshake did not open a session');

        $server['HTTP_MCP_SESSION_ID'] = $sessionId;
        $this->client->request('POST', '/mcp', server: $server, content: '{"jsonrpc":"2.0","id":2,"method":"tools/list"}');

        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());

        /** @var array{result: array{tools: list<array{name: string}>}} $payload */
        $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $names = array_column($payload['result']['tools'], 'name');
        self::assertContains('get_day', $names);
        self::assertContains('log_time', $names);
    }

    public function testInitializeSendsAgentInstructions(): void
    {
        $this->setBookingRule([]);

        self::assertSame(<<<'TEXT'
            TimeTracker records working time. Book for the person behind the token; never guess project or activity ids.

            Before booking a day, call get_day for it: it shows what is already booked, so you neither overlap nor double-book.
            Prefer explicit start and end (HH:MM, 24h). A duration without start begins at 09:00, which often collides with existing entries.
            Resolve project and activity names with list_projects and list_activities, or copy them from list_recent_entries. Pass source "human" to list_recent_entries to see each booking once; without it every agent booking appears twice, once per side.
            Descriptions are limited to 255 characters.
            For an agent session, pass agentWalltimeMinutes and humanMinutes to log_time: it writes the agent entry and the delegated human entry together, and delete_entry removes both halves.
            log_time returns the booked day, the ticket totals and the time balance. Tell the user about any balance warnings it contains.
            Tools marked "admin only" need an administrator account and a token with the matching scope; a missing scope is reported by name.

            TEXT, $this->instructions());
    }

    /** ADR-031: the agent reads the values of the installation, not the defaults. */
    public function testInitializeNamesTheBookingRuleWhileItIsOn(): void
    {
        $this->setBookingRule(['AGENT_BOOKING_RULE' => 'on', 'AGENT_BOOKING_PERCENT' => '20', 'AGENT_BOOKING_MINIMUM' => '3', 'AGENT_BOOKING_WINDOW' => '45']);

        $instructions = $this->instructions();

        self::assertStringContainsString('20 percent, at least 3 minutes, per ticket and 45 minutes', $instructions);
        self::assertStringContainsString('Pass agentWalltimeMinutes and end (HH:MM, the local time of the person now) to log_time, or start (when the agent began).', $instructions);
        self::assertStringContainsString('humanMinutes is not needed', $instructions);
        self::assertStringContainsString('A plain booking without agentWalltimeMinutes is only for work that a person reports.', $instructions);
        self::assertStringNotContainsString('removes both halves', $instructions);
        self::assertStringNotContainsString('once per side', $instructions);
        self::assertStringContainsString("Descriptions are limited to 255 characters.\n", $instructions, 'the rest is the same text');
        self::assertDoesNotMatchRegularExpression('/[{}]/', $instructions, 'every placeholder is filled');
    }

    /** A wrong setting refuses agent bookings only: the endpoint still answers, and says why. */
    public function testInitializeNamesAWrongSettingOfTheBookingRule(): void
    {
        $this->setBookingRule(['AGENT_BOOKING_RULE' => 'on', 'AGENT_BOOKING_WINDOW' => '0']);

        $instructions = $this->instructions();

        self::assertStringContainsString('log_time refuses agent sessions now: AGENT_BOOKING_WINDOW must be a whole number from 1 to 1440, not "0".', $instructions);
        self::assertStringNotContainsString('agentWalltimeMinutes', $instructions);
        self::assertDoesNotMatchRegularExpression('/[{}]/', $instructions);
    }

    private function instructions(): string
    {
        try {
            $this->client->request('POST', '/mcp', server: $this->mcpServer('localhost'), content: self::INITIALIZE);
        } finally {
            $this->restoreEnvironmentVariables();
        }

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        /** @var array{result: array{instructions?: string}} $payload */
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $payload['result']['instructions'] ?? '';
    }

    public function testEveryListedToolCarriesConsistentAnnotations(): void
    {
        $server = $this->mcpServer('localhost');
        $this->client->request('POST', '/mcp', server: $server, content: self::INITIALIZE);
        $sessionId = $this->client->getResponse()->headers->get('Mcp-Session-Id');
        self::assertNotNull($sessionId, 'the handshake did not open a session');

        $server['HTTP_MCP_SESSION_ID'] = $sessionId;
        $this->client->request('POST', '/mcp', server: $server, content: '{"jsonrpc":"2.0","id":2,"method":"tools/list"}');

        /** @var array{result: array{tools: list<array{name: string, annotations?: array<string, mixed>}>}} $payload */
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $tools = $payload['result']['tools'];
        self::assertNotSame([], $tools);

        foreach ($tools as $tool) {
            $name = $tool['name'];
            $annotations = $tool['annotations'] ?? [];
            self::assertIsString($annotations['title'] ?? null, sprintf('%s has no title', $name));

            // Clients run read-only tools without asking, so every list_* and
            // get_* tool must claim it and every other tool must state it.
            self::assertIsBool($annotations['readOnlyHint'] ?? null, sprintf('%s has no readOnlyHint', $name));
            if (str_starts_with($name, 'list_') || str_starts_with($name, 'get_')) {
                self::assertTrue($annotations['readOnlyHint'], sprintf('%s must be read-only', $name));
            }

            if (false === $annotations['readOnlyHint']) {
                self::assertIsBool($annotations['destructiveHint'] ?? null, sprintf('%s has no destructiveHint', $name));
            }
        }

        $byName = array_column($tools, 'annotations', 'name');
        foreach (['log_time', 'update_entry', 'delete_entry', 'set_user_active'] as $writer) {
            self::assertFalse($byName[$writer]['readOnlyHint'] ?? null, sprintf('%s writes', $writer));
        }

        // Without an id the save_* tools create a record, so a retry is not harmless.
        foreach (['save_contract', 'save_team', 'save_ticketsystem'] as $creator) {
            self::assertFalse($byName[$creator]['idempotentHint'] ?? null, sprintf('%s is not idempotent', $creator));
        }

        self::assertTrue($byName['delete_entry']['destructiveHint'] ?? null);
        self::assertFalse($byName['log_time']['destructiveHint'] ?? null);
        // Saving an entry books or removes its Jira worklog in the same request.
        self::assertTrue($byName['log_time']['openWorldHint'] ?? null);
    }

    public function testInitializeDoesNotAnnouncePromptsOrResources(): void
    {
        // The server has neither. mcp/sdk 0.8.1 announced both (as listChanged),
        // so clients listed them in parallel with the tools on every (re)connect,
        // and Claude Code lost its tool list in that race. Guards the next
        // SDK/bundle upgrade against bringing them back.
        $this->client->request('POST', '/mcp', server: $this->mcpServer('localhost'), content: self::INITIALIZE);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        /** @var array{result: array{capabilities: array<string, mixed>}} $payload */
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $capabilities = $payload['result']['capabilities'];

        self::assertArrayHasKey('tools', $capabilities);
        self::assertArrayNotHasKey('prompts', $capabilities);
        self::assertArrayNotHasKey('resources', $capabilities);
    }

    public function testSessionSurvivesTwoIdleHours(): void
    {
        $server = $this->mcpServer('localhost');
        $this->client->request('POST', '/mcp', server: $server, content: self::INITIALIZE);
        $sessionId = $this->client->getResponse()->headers->get('Mcp-Session-Id');
        self::assertNotNull($sessionId, 'the handshake did not open a session');

        // The file store expires a session by the mtime of its file; age it by two
        // hours, past the bundle's one-hour default.
        $cacheDir = self::getContainer()->getParameter('kernel.cache_dir');
        self::assertIsString($cacheDir);
        // Pick the session file from the store's directory listing rather than
        // building a path from the response header.
        $sessionFile = null;
        $candidates = glob($cacheDir . '/mcp-sessions/timetracker/*');
        foreach (false === $candidates ? [] : $candidates as $candidate) {
            if (basename($candidate) === $sessionId) {
                $sessionFile = $candidate;
            }
        }

        self::assertNotNull($sessionFile, 'the session store holds no file for the session');
        self::assertTrue(touch($sessionFile, time() - 7200));

        $server['HTTP_MCP_SESSION_ID'] = $sessionId;
        $this->client->request('POST', '/mcp', server: $server, content: '{"jsonrpc":"2.0","id":2,"method":"tools/list"}');

        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('Session not found', (string) $response->getContent());
        self::assertStringContainsString('"get_day"', (string) $response->getContent());
    }

    public function testBogusTokenIsUnauthorized(): void
    {
        // A tt_pat_ Bearer is claimed by the stateless api firewall; an invalid one
        // is rejected before the request reaches the MCP transport.
        $server = $this->mcpServer('localhost');
        $server['HTTP_AUTHORIZATION'] = 'Bearer tt_pat_bogus';
        $this->client->request('POST', '/mcp', server: $server, content: self::INITIALIZE);

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    public function testMissingTokenIsNotServed(): void
    {
        // An MCP client learns from this 401 how to get a token (ADR-030).
        $server = $this->mcpServer('localhost');
        unset($server['HTTP_AUTHORIZATION']);
        $this->client->getCookieJar()->clear();
        $this->forgetToken();
        $this->client->request('POST', '/mcp', server: $server, content: self::INITIALIZE);

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('resource_metadata=', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testHandshakeToolCallIsRefusedWithoutTheToolScope(): void
    {
        $result = $this->handshakeToolCall(['projects:read'], 'get_day');

        self::assertTrue($result['isError'] ?? false, 'a token without entries:read must not run get_day');
        self::assertStringContainsString('missing the required scope "entries:read"', $result['content'][0]['text'] ?? '');
    }

    public function testHandshakeToolCallRunsWithTheToolScope(): void
    {
        $result = $this->handshakeToolCall(['entries:read'], 'get_day');

        self::assertFalse($result['isError'] ?? false, 'a token with entries:read must run get_day');
    }

    public function testModernEraRequestWithoutTokenIsNotServed(): void
    {
        // The 2026-07-28 revision is stateless and has no handshake, so the
        // firewall is the only gate in front of a tools/call on that leg.
        $server = $this->modernServer('get_day', $this->readToken());
        unset($server['HTTP_AUTHORIZATION']);
        $this->client->getCookieJar()->clear();
        $this->forgetToken();
        $this->client->request('POST', '/mcp', server: $server, content: $this->modernToolCall('get_day'));

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('resource_metadata=', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testModernEraToolCallWithOnlyASessionCookieIsRefused(): void
    {
        // setUp() logged a user in through the session firewall. The endpoint is
        // behind the token firewall, which does not look at that cookie.
        $server = $this->modernServer('get_day', $this->readToken());
        unset($server['HTTP_AUTHORIZATION']);
        $this->forgetToken();
        $this->client->request('POST', '/mcp', server: $server, content: $this->modernToolCall('get_day'));

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    /**
     * The test keeps one kernel, and the stateless firewall does not clear what the
     * previous request (or loginUser) left in the token storage. PHP-FPM starts empty.
     */
    private function forgetToken(): void
    {
        $tokenStorage = self::getContainer()->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $tokenStorage->setToken(null);
    }

    public function testModernEraToolCallIsRefusedWithoutTheToolScope(): void
    {
        $this->client->request('POST', '/mcp', server: $this->modernServer('get_day', $this->readToken(['projects:read'])), content: $this->modernToolCall('get_day'));
        $result = $this->toolResult();

        self::assertTrue($result['isError'] ?? false, 'a token without entries:read must not run get_day');
        self::assertStringContainsString('missing the required scope "entries:read"', $result['content'][0]['text'] ?? '');
    }

    public function testModernEraToolCallRunsWithTheToolScope(): void
    {
        $this->client->request('POST', '/mcp', server: $this->modernServer('get_day', $this->readToken(['entries:read'])), content: $this->modernToolCall('get_day'));
        $result = $this->toolResult();

        self::assertFalse($result['isError'] ?? false, 'a token with entries:read must run get_day');
    }

    /**
     * Opens a handshake-era session with a token holding $scopes and calls $tool.
     *
     * @param list<string> $scopes
     *
     * @return array{isError?: bool, content?: list<array{text?: string}>}
     */
    private function handshakeToolCall(array $scopes, string $tool): array
    {
        $server = $this->mcpServer('localhost', $this->readToken($scopes));
        $this->client->request('POST', '/mcp', server: $server, content: self::INITIALIZE);
        $sessionId = $this->client->getResponse()->headers->get('Mcp-Session-Id');
        self::assertNotNull($sessionId, 'the handshake did not open a session');

        $server['HTTP_MCP_SESSION_ID'] = $sessionId;
        $this->client->request('POST', '/mcp', server: $server, content: '{"jsonrpc":"2.0","method":"notifications/initialized"}');
        $this->client->request('POST', '/mcp', server: $server, content: sprintf('{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"%s","arguments":{}}}', $tool));

        return $this->toolResult();
    }

    /**
     * The `result` of the last JSON-RPC response, read from a JSON body or from
     * the `data:` line of a single-event SSE stream.
     *
     * @return array{isError?: bool, content?: list<array{text?: string}>}
     */
    private function toolResult(): array
    {
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $body = (string) $response->getContent();
        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/event-stream')) {
            self::assertSame(1, preg_match('/^data: (.+)$/m', $body, $match), $body);
            $body = $match[1];
        }

        /** @var array{result?: array{isError?: bool, content?: list<array{text?: string}>}} $payload */
        $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('result', $payload, $body);

        return $payload['result'];
    }

    private function modernToolCall(string $tool): string
    {
        return sprintf(
            '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"%s","arguments":{},"_meta":{"io.modelcontextprotocol/protocolVersion":"%s","io.modelcontextprotocol/clientCapabilities":{},"io.modelcontextprotocol/clientInfo":{"name":"phpunit","version":"1"}}}}',
            $tool,
            self::MODERN_REVISION,
        );
    }

    /**
     * @return array<string, string>
     */
    private function modernServer(string $tool, string $token): array
    {
        return [
            'HTTP_HOST' => 'localhost',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_MCP_PROTOCOL_VERSION' => self::MODERN_REVISION,
            'HTTP_MCP_METHOD' => 'tools/call',
            'HTTP_MCP_NAME' => $tool,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function mcpServer(string $host, ?string $token = null): array
    {
        return [
            'HTTP_HOST' => $host,
            'HTTP_AUTHORIZATION' => 'Bearer ' . ($token ?? $this->readToken()),
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18',
        ];
    }

    /**
     * @param list<string> $scopes
     */
    private function readToken(array $scopes = ['entries:read']): string
    {
        $container = self::getContainer();
        $user = $container->get(UserRepository::class)->find(1);
        self::assertInstanceOf(User::class, $user);

        [, $plaintext] = $container->get(ApiTokenService::class)->create($user, 'mcp-http-test', $scopes, null);

        return $plaintext;
    }
}
