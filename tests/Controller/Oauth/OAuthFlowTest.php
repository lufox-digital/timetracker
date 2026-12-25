<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Oauth;

use App\Entity\ApiToken;
use App\Entity\OAuthClient;
use App\Service\Oauth\ClientRegistry;
use App\ValueObject\ApiScope;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Tests\AbstractWebTestCase;

use function array_filter;
use function array_key_exists;
use function base64_encode;
use function hash;
use function http_build_query;
use function implode;
use function json_decode;
use function json_encode;
use function parse_str;
use function parse_url;
use function rtrim;
use function str_repeat;
use function strtr;
use function time;
use function trim;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_QUERY;

/**
 * The OAuth flow of an MCP client from the challenge to the revoked connection
 * (ADR-030), over HTTP against the real firewall, library and database.
 *
 * @internal
 *
 * @coversNothing
 */
final class OAuthFlowTest extends AbstractWebTestCase
{
    private const string CLIENT_ID = 'https://claude.ai/oauth/mcp-oauth-client-metadata';

    private const string CLI_CLIENT_ID = 'https://claude.ai/oauth/claude-code-client-metadata';

    private const string REDIRECT_URI = 'https://claude.ai/api/mcp/auth_callback';

    private const string INITIALIZE = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"phpunit","version":"1"}}}';

    protected function setUp(): void
    {
        parent::setUp();

        // Stored a moment ago, so the registry does not fetch the documents.
        $entityManager = $this->entityManager();
        $entityManager->persist(new OAuthClient(self::CLIENT_ID, 'Claude', [self::REDIRECT_URI], new DateTimeImmutable()));
        $entityManager->persist(new OAuthClient(self::CLI_CLIENT_ID, 'Claude Code', ['http://localhost/callback', 'http://127.0.0.1/callback'], new DateTimeImmutable()));
        $entityManager->flush();
    }

    public function testChallengeLeadsToTheEndpoints(): void
    {
        $this->signOut();
        $this->client->request('POST', '/mcp', server: ['CONTENT_TYPE' => 'application/json'], content: self::INITIALIZE);

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        $challenge = (string) $this->client->getResponse()->headers->get('WWW-Authenticate');
        self::assertSame('Bearer resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp", scope="' . implode(' ', ApiScope::MCP_DEFAULT) . '"', $challenge);

        $resource = $this->getJson('/.well-known/oauth-protected-resource/mcp');
        self::assertSame('http://localhost/mcp', $resource['resource']);
        self::assertSame(['http://localhost'], $resource['authorization_servers']);
        self::assertSame($resource, $this->getJson('/.well-known/oauth-protected-resource'));

        $server = $this->getJson('/.well-known/oauth-authorization-server');
        self::assertSame('http://localhost', $server['issuer']);
        self::assertSame('http://localhost/oauth/authorize', $server['authorization_endpoint']);
        self::assertSame('http://localhost/oauth/token', $server['token_endpoint']);
        // Claude uses its metadata document only when it finds both of these.
        self::assertTrue($server['client_id_metadata_document_supported']);
        self::assertSame(['none'], $server['token_endpoint_auth_methods_supported']);
        self::assertSame(['S256'], $server['code_challenge_methods_supported']);
        self::assertIsArray($server['scopes_supported']);
        self::assertNotContains('*', $server['scopes_supported']);
    }

    public function testAnEncodedPathIsTheSameEndpoint(): void
    {
        $this->signOut();
        $this->client->request('POST', '/%6Dcp', server: ['CONTENT_TYPE' => 'application/json'], content: self::INITIALIZE);

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertTrue($this->client->getResponse()->headers->has('WWW-Authenticate'));
    }

    public function testAnonymousVisitorReturnsToTheRequestAfterTheLogin(): void
    {
        $this->signOut();
        $url = $this->authorizeUrl();
        $this->client->request('GET', $url);

        self::assertResponseRedirects();
        self::assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));
        $stored = $this->client->getRequest()->getSession()->get('_security.main.target_path');
        self::assertIsString($stored);
        // Symfony sorts the query string.
        self::assertSame(Request::create($url)->getUri(), $stored);
    }

    public function testAnAnswerAfterTheSessionEndedLeadsBackToTheRequest(): void
    {
        $url = $this->authorizeUrl();
        $token = $this->csrfToken($this->client->request('GET', $url));
        $this->signOut();
        $this->client->request('POST', $url, ['_csrf_token' => $token, 'decision' => 'allow', 'scopes' => ApiScope::MCP_DEFAULT]);

        self::assertResponseStatusCodeSame(303);
        // Symfony sorts the query string.
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/oauth/authorize?', $location);
        self::assertSame(Request::create($url)->getUri(), Request::create($location)->getUri());
        self::assertSame([], $this->connections());
    }

    public function testConsentPageNamesClientScopesAndTarget(): void
    {
        $this->client->request('GET', $this->authorizeUrl(['scope' => 'entries:read entries:write']), server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);

        self::assertResponseIsSuccessful();
        $page = $this->client->getCrawler();
        self::assertStringContainsString('Claude', $page->filterXPath('//h1')->text());
        self::assertStringContainsString('https://claude.ai', $page->filterXPath('//form')->text());
        self::assertCount(2, $page->filterXPath('//input[@name="scopes[]"][@checked]'));
        $policy = (string) $this->client->getResponse()->headers->get('Content-Security-Policy');
        self::assertStringContainsString("frame-ancestors 'none'", $policy);
        self::assertStringNotContainsString('form-action', $policy);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testAllowedClientUsesTheMcpEndpointAndNothingElse(): void
    {
        $answer = $this->allow();
        self::assertSame('xyz', $answer['state']);
        self::assertSame('http://localhost', $answer['iss']);

        $tokens = $this->redeem($answer['code']);
        self::assertSame('Bearer', $tokens['token_type']);
        self::assertSame(implode(' ', ApiScope::MCP_DEFAULT), $tokens['scope']);
        self::assertStringStartsWith('tt_oat_', $tokens['access_token']);

        self::assertSame(200, $this->callMcp($tokens['access_token']));

        // Issued for /mcp: the REST API must not take it, although the scope fits.
        $this->client->request('GET', '/getAllProjects', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $tokens['access_token']]);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    public function testUserCanGrantLessThanTheClientAsksFor(): void
    {
        $answer = $this->allow(['scope' => 'entries:read entries:write'], ['entries:read']);
        $tokens = $this->redeem($answer['code']);
        self::assertSame('entries:read', $tokens['scope']);

        // The narrower grant also holds after a refresh.
        $refreshed = $this->refresh($tokens['refresh_token']);
        self::assertSame('entries:read', $refreshed['scope'] ?? null);
        self::assertSame('invalid_scope', $this->refresh($refreshed['refresh_token'] ?? '', ['scope' => 'entries:write'])['error'] ?? null);
    }

    public function testAClientCanRefreshWithFewerScopes(): void
    {
        $tokens = $this->redeem($this->allow(['scope' => 'entries:read projects:read'], ['entries:read', 'projects:read'])['code']);
        $narrowed = $this->refresh($tokens['refresh_token'], ['scope' => 'projects:read']);

        self::assertSame('projects:read', $narrowed['scope'] ?? null);
        self::assertStringContainsString('missing the required scope', $this->callGetDay($narrowed['access_token'] ?? ''));
    }

    public function testAScopeTheClientDidNotAskForCannotBeAdded(): void
    {
        $answer = $this->allow(['scope' => 'entries:read'], ['entries:read', 'users:write']);

        self::assertSame('entries:read', $this->redeem($answer['code'])['scope']);
    }

    public function testDecliningAnswersAccessDenied(): void
    {
        $answer = $this->decide('deny', $this->authorizeUrl(), ['entries:read']);

        self::assertSame('access_denied', $answer['error'] ?? null);
        self::assertSame('xyz', $answer['state'] ?? null);
        self::assertSame('http://localhost', $answer['iss'] ?? null);
        self::assertArrayNotHasKey('code', $answer);
    }

    public function testAllowingNothingAsksAgain(): void
    {
        $url = $this->authorizeUrl();
        $token = $this->csrfToken($this->client->request('GET', $url));
        $this->client->request('POST', $url, ['_csrf_token' => $token, 'decision' => 'allow']);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $this->client->getCrawler()->filterXPath('//*[@role="alert"]'));
    }

    public function testAForgedDecisionIsRefused(): void
    {
        $this->client->request('POST', $this->authorizeUrl(), ['_csrf_token' => 'forged', 'decision' => 'allow', 'scopes' => ['entries:read']]);

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('zu lange', $this->client->getCrawler()->filterXPath('//*[@role="alert"]')->text());
        self::assertSame([], $this->connections());
    }

    /**
     * @param array<string, string|null> $parameters
     */
    #[DataProvider('untrustedRequests')]
    public function testNothingIsSentToAnUntrustedAddress(array $parameters): void
    {
        $this->client->request('GET', $this->authorizeUrl($parameters));

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertFalse($this->client->getResponse()->headers->has('Location'));
        self::assertCount(1, $this->client->getCrawler()->filterXPath('//*[@role="alert"]'));
    }

    /**
     * @return iterable<string, array{array<string, string|null>}>
     */
    public static function untrustedRequests(): iterable
    {
        yield 'client on another host' => [['client_id' => 'https://evil.example/client.json']];
        yield 'no client' => [['client_id' => null]];
        yield 'redirect URI of somebody else' => [['redirect_uri' => 'https://evil.example/callback']];
        yield 'registered redirect URI with a suffix' => [['redirect_uri' => self::REDIRECT_URI . '/more']];
        yield 'localhost, which only the command-line client registered' => [['redirect_uri' => 'http://localhost:4711/callback']];
        yield 'a port that does not exist' => [['client_id' => self::CLI_CLIENT_ID, 'redirect_uri' => 'http://localhost:99999/callback']];
        yield 'implicit flow' => [['response_type' => 'token']];
    }

    public function testThePageSaysWhatThePermissionsReach(): void
    {
        $this->client->request('GET', $this->authorizeUrl(['scope' => 'entries:read entries:write sync:write reporting:read']));

        $labels = $this->client->getCrawler()->filterXPath('//fieldset//label')->each(static fn (Crawler $label): string => trim($label->text()));
        self::assertSame(['Zeiteinträge: Ansehen', 'Zeiteinträge: Anlegen, bearbeiten & löschen (auch ihre Jira-Worklogs; Löschen auch bei Einträgen anderer, wenn Ihr Konto das darf)', 'Jira-Worklog- und Personio-Sync: Anlegen, bearbeiten & löschen (auch für andere, wenn Sie Administrator sind)', 'Berichte & Auswertungen: Ansehen (auch gebuchte Zeiten anderer, wenn Ihr Konto sie sehen darf)'], $labels);
    }

    public function testANewClientIsStored(): void
    {
        $clientId = 'https://claude.ai/oauth/new-client';
        $document = json_encode(['client_id' => $clientId, 'client_name' => 'New', 'redirect_uris' => [self::REDIRECT_URI]], JSON_THROW_ON_ERROR);
        $now = new DateTimeImmutable('2026-12-24 12:00:00');
        $registry = new ClientRegistry(new MockHttpClient(new MockResponse($document)), $this->entityManager(), new MockClock($now), new NullLogger(), ['claude.ai']);

        self::assertTrue($registry->register($clientId));
        $client = $this->entityManager()->find(OAuthClient::class, $clientId);
        self::assertInstanceOf(OAuthClient::class, $client);
        self::assertSame('New', $client->getName());
        self::assertSame([self::REDIRECT_URI], $client->getRedirectUris());
        self::assertEquals($now, $client->getFetchedAt());
    }

    public function testClientDocumentsAreNotReadFromThePrivateNetwork(): void
    {
        $registry = self::getContainer()->get(ClientRegistry::class);

        $httpClient = new ReflectionProperty(ClientRegistry::class, 'httpClient')->getValue($registry);
        self::assertInstanceOf(NoPrivateNetworkHttpClient::class, $httpClient);

        // Refused before a connection is opened, not because nothing listens there.
        $this->expectException(TransportException::class);
        $this->expectExceptionMessageIsOrContains('is blocked for');
        $httpClient->request('GET', 'https://127.0.0.1/client')->getStatusCode();
    }

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('loggedRefusals')]
    public function testEveryRefusalIsLoggedOnce(array $parameters, string $error, string $field, string $value): void
    {
        $records = $this->recordOAuthLog();

        $this->client->request('GET', $this->authorizeUrl($parameters));

        self::assertCount(1, $records->getRecords());
        $context = $records->getRecords()[0]->context;
        self::assertSame(self::CLIENT_ID, $context['client_id']);
        self::assertSame($error, $context['error']);
        self::assertSame($value, $context[$field]);
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string, string}>
     */
    public static function loggedRefusals(): iterable
    {
        yield 'shown to the user' => [['redirect_uri' => 'https://evil.example/callback'], 'invalid_client', 'redirect_uri', 'https://evil.example/callback'];
        yield 'secret in the query string' => [['redirect_uri' => 'https://evil.example/callback?key=secret'], 'invalid_client', 'redirect_uri', 'https://evil.example/callback (shortened)'];
        yield 'secret in the fragment' => [['redirect_uri' => 'https://evil.example/callback#token=secret'], 'invalid_client', 'redirect_uri', 'https://evil.example/callback (shortened)'];
        yield 'credentials in the URL' => [['resource' => 'https://user:secret@localhost:8443/mcp'], 'invalid_target', 'resource', 'https://localhost:8443/mcp (shortened)'];
        yield 'no URL at all' => [['resource' => 'secret'], 'invalid_target', 'resource', '(not an absolute URL)'];
        yield 'sent to the client' => [['resource' => 'https://localhost/mcp'], 'invalid_target', 'resource', 'https://localhost/mcp'];
        yield 'PKCE without hashing' => [['code_challenge_method' => 'plain'], 'invalid_request', 'hint', 'Only S256 is supported.'];
    }

    public function testDecliningIsNotLoggedAsARefusal(): void
    {
        $records = $this->recordOAuthLog();
        $this->decide('deny', $this->authorizeUrl(), []);

        self::assertSame([], $records->getRecords());
    }

    private function recordOAuthLog(): TestHandler
    {
        $logger = self::getContainer()->get('monolog.logger.oauth');
        self::assertInstanceOf(Logger::class, $logger);
        $records = new TestHandler();
        $logger->pushHandler($records);

        return $records;
    }

    public function testExpiredTokensAreRemovedAtTheNextRefresh(): void
    {
        $first = $this->redeem($this->allow()['code']);
        $connection = $this->entityManager()->getConnection();
        $connection->executeStatement("UPDATE oauth_tokens SET expires_at = '2020-01-01 00:00:00' WHERE kind <> 'refresh'");
        $this->entityManager()->clear();
        self::assertArrayHasKey('access_token', $this->refresh($first['refresh_token']));

        self::assertSame(
            ['access', 'refresh', 'refresh'],
            $connection->fetchFirstColumn('SELECT kind FROM oauth_tokens WHERE api_token_id = ? ORDER BY kind', [$this->connections()[0]->getId()]),
        );
    }

    /**
     * @param array<string, string|null> $parameters
     */
    #[DataProvider('refusedRequests')]
    public function testARefusalGoesToTheClient(array $parameters, string $error): void
    {
        $this->client->request('GET', $this->authorizeUrl($parameters));
        $answer = $this->redirectParameters();

        self::assertSame($error, $answer['error'] ?? null);
        self::assertSame('xyz', $answer['state'] ?? null);
        self::assertSame('http://localhost', $answer['iss'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, string|null>, string}>
     */
    public static function refusedRequests(): iterable
    {
        yield 'another resource' => [['resource' => 'https://other.example/mcp'], 'invalid_target'];
        yield 'the wildcard scope' => [['scope' => '*'], 'invalid_scope'];
        yield 'an unknown scope' => [['scope' => 'entries:reed'], 'invalid_scope'];
        yield 'no PKCE' => [['code_challenge' => null, 'code_challenge_method' => null], 'invalid_request'];
        yield 'PKCE without hashing' => [['code_challenge_method' => 'plain'], 'invalid_request'];
    }

    public function testCommandLineClientMayListenOnAnyLocalPort(): void
    {
        foreach (['http://localhost:4711/callback', 'http://127.0.0.1:4712/callback'] as $redirectUri) {
            $this->client->request('GET', $this->authorizeUrl(['client_id' => self::CLI_CLIENT_ID, 'redirect_uri' => $redirectUri]));
            self::assertResponseIsSuccessful();
            self::assertCount(1, $this->client->getCrawler()->filterXPath('//p[@class="form-status is-warning"]'));
        }

        foreach (['http://localhost:4711/other', 'http://localhost.evil.example/callback', 'https://localhost/callback'] as $redirectUri) {
            $this->client->request('GET', $this->authorizeUrl(['client_id' => self::CLI_CLIENT_ID, 'redirect_uri' => $redirectUri]));
            self::assertSame(400, $this->client->getResponse()->getStatusCode(), $redirectUri);
        }
    }

    public function testCodeNeedsItsVerifier(): void
    {
        $answer = $this->allow();
        $records = $this->recordOAuthLog();
        $refused = $this->token(['grant_type' => 'authorization_code', 'code' => $answer['code'], 'redirect_uri' => self::REDIRECT_URI, 'code_verifier' => str_repeat('b', 43)]);

        self::assertSame('invalid_grant', $refused['error'] ?? null);
        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        // The two values are all the entry holds: neither the code nor the verifier.
        self::assertCount(1, $records->getRecords());
        self::assertSame(['error' => 'invalid_grant', 'hint' => 'Failed to verify `code_verifier`.'], $records->getRecords()[0]->context);
    }

    public function testATokenSentAsAScopeIsNotLogged(): void
    {
        $tokens = $this->redeem($this->allow()['code']);
        $records = $this->recordOAuthLog();

        self::assertSame('invalid_scope', $this->refresh($tokens['refresh_token'], ['scope' => 'tt_pat_secret'])['error'] ?? null);
        self::assertCount(1, $records->getRecords());
        self::assertSame(['error' => 'invalid_scope', 'hint' => 'A requested scope is not offered or not granted.'], $records->getRecords()[0]->context);
    }

    public function testTokenRequestForAnotherResourceIsRefused(): void
    {
        $answer = $this->allow();

        self::assertSame('invalid_target', $this->token([
            'grant_type' => 'authorization_code',
            'code' => $answer['code'],
            'redirect_uri' => self::REDIRECT_URI,
            'code_verifier' => $this->verifier(),
            'resource' => 'https://other.example/mcp',
        ])['error'] ?? null);
    }

    public function testAJsonTokenRequestForAnotherResourceIsRefused(): void
    {
        $this->client->request('POST', '/oauth/token', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'client_id' => self::CLIENT_ID,
            'grant_type' => 'authorization_code',
            'code' => $this->allow()['code'],
            'redirect_uri' => self::REDIRECT_URI,
            'code_verifier' => $this->verifier(),
            'resource' => 'https://other.example/mcp',
        ], JSON_THROW_ON_ERROR));

        self::assertStringContainsString('"invalid_target"', (string) $this->client->getResponse()->getContent());
    }

    public function testASecondUseOfTheCodeEndsTheConnection(): void
    {
        $answer = $this->allow();
        $tokens = $this->redeem($answer['code']);

        self::assertSame('invalid_grant', $this->token([
            'grant_type' => 'authorization_code',
            'code' => $answer['code'],
            'redirect_uri' => self::REDIRECT_URI,
            'code_verifier' => $this->verifier(),
        ])['error'] ?? null);
        self::assertSame(401, $this->callMcp($tokens['access_token']));
        self::assertStringContainsString('error="invalid_token"', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testAccessTokensAreValidForAnHour(): void
    {
        $answer = $this->allow();
        $first = $this->token(['grant_type' => 'authorization_code', 'code' => $answer['code'], 'redirect_uri' => self::REDIRECT_URI, 'code_verifier' => $this->verifier()]);
        self::assertEqualsWithDelta(3600, (int) ($first['expires_in'] ?? 0), 10);
        self::assertEqualsWithDelta(3600, (int) ($this->refresh($first['refresh_token'] ?? '')['expires_in'] ?? 0), 10);

        $latest = $this->entityManager()->getConnection()->fetchOne("SELECT MAX(expires_at) FROM oauth_tokens WHERE kind = 'access'");
        self::assertIsString($latest);
        self::assertEqualsWithDelta(time() + 3600, new DateTimeImmutable($latest)->getTimestamp(), 10);
    }

    public function testRefreshReplacesBothTokens(): void
    {
        $first = $this->redeem($this->allow()['code']);
        $second = $this->refresh($first['refresh_token']);

        self::assertNotSame($first['refresh_token'], $second['refresh_token'] ?? null);
        self::assertSame(401, $this->callMcp($first['access_token']));
        self::assertSame(200, $this->callMcp($second['access_token'] ?? ''));

        // Repeated at once, as after a lost answer: refused, and nothing else happens.
        self::assertSame('invalid_grant', $this->refresh($first['refresh_token'])['error'] ?? null);
        self::assertSame(200, $this->callMcp($second['access_token'] ?? ''));
    }

    public function testALaterReuseOfARefreshTokenEndsTheConnection(): void
    {
        $first = $this->redeem($this->allow()['code']);
        $second = $this->refresh($first['refresh_token']);
        $this->entityManager()->getConnection()->executeStatement("UPDATE oauth_tokens SET revoked_at = revoked_at - INTERVAL 10 MINUTE WHERE kind = 'refresh' AND revoked_at IS NOT NULL");
        $this->entityManager()->clear();

        self::assertSame('invalid_grant', $this->refresh($first['refresh_token'])['error'] ?? null);
        self::assertSame(401, $this->callMcp($second['access_token'] ?? ''));
        self::assertSame('invalid_grant', $this->refresh($second['refresh_token'] ?? '')['error'] ?? null);
    }

    public function testExpiredAccessTokenIsRefused(): void
    {
        $tokens = $this->redeem($this->allow()['code']);
        $this->entityManager()->getConnection()->executeStatement("UPDATE oauth_tokens SET expires_at = '2020-01-01 00:00:00' WHERE kind = 'access'");
        $this->entityManager()->clear();

        self::assertSame(401, $this->callMcp($tokens['access_token']));
    }

    public function testDeactivatedUserGetsNoNewToken(): void
    {
        $tokens = $this->redeem($this->allow()['code']);
        $this->entityManager()->getConnection()->executeStatement('UPDATE users SET active = 0 WHERE id = 1');
        $this->entityManager()->clear();

        self::assertSame('invalid_grant', $this->refresh($tokens['refresh_token'])['error'] ?? null);
        self::assertSame(401, $this->callMcp($tokens['access_token']));
    }

    public function testConnectionIsListedAndRevokedLikeAToken(): void
    {
        $tokens = $this->redeem($this->allow()['code']);
        $connections = $this->connections();
        self::assertCount(1, $connections);
        self::assertGreaterThan(new DateTimeImmutable('+29 days'), $connections[0]->getExpiresAt());

        $list = $this->getJson('/settings/api-tokens');
        self::assertIsArray($list['tokens']);
        self::assertContains('Claude', array_column($list['tokens'], 'name'));

        $this->client->request('POST', '/settings/api-tokens/revoke', ['id' => $connections[0]->getId()]);
        self::assertResponseIsSuccessful();
        self::assertSame(401, $this->callMcp($tokens['access_token']));
        self::assertSame('invalid_grant', $this->refresh($tokens['refresh_token'])['error'] ?? null);
    }

    public function testUnknownClientAtTheTokenEndpoint(): void
    {
        self::assertSame('invalid_client', $this->token(['grant_type' => 'refresh_token', 'refresh_token' => 'x', 'client_id' => 'https://claude.ai/unknown'])['error'] ?? null);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * @param array<string, string|null> $overrides null removes a parameter
     */
    private function authorizeUrl(array $overrides = []): string
    {
        $parameters = [
            'response_type' => 'code',
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => self::REDIRECT_URI,
            'state' => 'xyz',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier(), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'resource' => 'http://localhost/mcp',
            ...$overrides,
        ];

        return '/oauth/authorize?' . http_build_query(array_filter($parameters, static fn (?string $value): bool => null !== $value));
    }

    /**
     * The test keeps one kernel, and the stateless firewall does not clear what the
     * previous request (or loginUser) left in the token storage. PHP-FPM starts empty.
     */
    private function signOut(): void
    {
        $this->client->getCookieJar()->clear();
        $tokenStorage = self::getContainer()->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $tokenStorage->setToken(null);
    }

    private function verifier(): string
    {
        return str_repeat('a', 43);
    }

    /**
     * @param array<string, string|null> $overrides
     * @param list<string>               $scopes
     *
     * @return array{code: string, state: string, iss: string}
     */
    private function allow(array $overrides = [], array $scopes = ApiScope::MCP_DEFAULT): array
    {
        $answer = $this->decide('allow', $this->authorizeUrl($overrides), $scopes);
        self::assertTrue(array_key_exists('code', $answer) && array_key_exists('state', $answer) && array_key_exists('iss', $answer));

        return ['code' => $answer['code'], 'state' => $answer['state'], 'iss' => $answer['iss']];
    }

    /**
     * @param list<string> $scopes
     *
     * @return array<string, string>
     */
    private function decide(string $decision, string $url, array $scopes): array
    {
        $token = $this->csrfToken($this->client->request('GET', $url));
        $this->client->request('POST', $url, ['_csrf_token' => $token, 'decision' => $decision, 'scopes' => $scopes]);

        return $this->redirectParameters();
    }

    private function csrfToken(Crawler $page): string
    {
        self::assertResponseIsSuccessful();

        return (string) $page->filterXPath('//input[@name="_csrf_token"]')->attr('value');
    }

    /**
     * @return array<string, string>
     */
    private function redirectParameters(): array
    {
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT_URI . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $parameters);

        /** @var array<string, string> $parameters */
        return $parameters;
    }

    /**
     * @return array{token_type: string, scope: string, access_token: string, refresh_token: string}
     */
    private function redeem(string $code): array
    {
        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT_URI, 'code_verifier' => $this->verifier(), 'resource' => 'http://localhost/mcp']);
        self::assertTrue(isset($tokens['token_type'], $tokens['scope'], $tokens['access_token'], $tokens['refresh_token']), (string) $this->client->getResponse()->getContent());

        return [
            'token_type' => $tokens['token_type'],
            'scope' => $tokens['scope'],
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
        ];
    }

    /**
     * @param array<string, string> $more
     *
     * @return array<string, string>
     */
    private function refresh(string $refreshToken, array $more = []): array
    {
        return $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, ...$more]);
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<string, string>
     */
    private function token(array $parameters): array
    {
        $this->client->request('POST', '/oauth/token', ['client_id' => self::CLIENT_ID, ...$parameters]);

        /** @var array<string, string> $answer */
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $answer;
    }

    private function callGetDay(string $accessToken): string
    {
        self::assertSame(200, $this->callMcp($accessToken));
        $session = (string) $this->client->getResponse()->headers->get('Mcp-Session-Id');
        $this->client->request('POST', '/mcp', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $accessToken,
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_SESSION_ID' => $session,
            'CONTENT_TYPE' => 'application/json',
        ], content: '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"get_day","arguments":{}}}');

        return (string) $this->client->getResponse()->getContent();
    }

    private function callMcp(string $accessToken): int
    {
        $this->client->request('POST', '/mcp', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $accessToken,
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'CONTENT_TYPE' => 'application/json',
        ], content: self::INITIALIZE);

        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * @return array<string, mixed>
     */
    private function getJson(string $path): array
    {
        $this->client->request('GET', $path, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $json */
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $json;
    }

    /**
     * @return list<ApiToken>
     */
    private function connections(): array
    {
        return array_values(array_filter(
            $this->entityManager()->getRepository(ApiToken::class)->findAll(),
            static fn (ApiToken $token): bool => $token->getOAuthClient() instanceof OAuthClient,
        ));
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var Registry $doctrine */
        $doctrine = self::getContainer()->get('doctrine');
        $entityManager = $doctrine->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
