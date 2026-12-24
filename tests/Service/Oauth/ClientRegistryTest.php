<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Oauth;

use App\Entity\OAuthClient;
use App\Service\Oauth\ClientRegistry;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function array_slice;
use function array_values;
use function json_encode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * @internal
 */
#[CoversClass(ClientRegistry::class)]
final class ClientRegistryTest extends TestCase
{
    /** The document claude.ai served on 2026-12-24. */
    private const string CLAUDE = '{"client_id":"https://claude.ai/oauth/mcp-oauth-client-metadata","client_name":"Claude","client_uri":"https://claude.ai","redirect_uris":["https://claude.ai/api/mcp/auth_callback"],"grant_types":["authorization_code","refresh_token","urn:ietf:params:oauth:grant-type:jwt-bearer"],"response_types":["code"],"token_endpoint_auth_method":"none"}';

    private const string CLAUDE_ID = 'https://claude.ai/oauth/mcp-oauth-client-metadata';

    private const string NOW = '2026-12-24 12:00:00';

    /** @var list<mixed>|null */
    private ?array $inserted = null;

    public function testStoresTheClientFromItsDocument(): void
    {
        $http = new MockHttpClient(new MockResponse(self::CLAUDE));

        self::assertTrue($this->registry($http)->register(self::CLAUDE_ID));
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame([self::CLAUDE_ID, 'Claude', ['https://claude.ai/api/mcp/auth_callback']], array_slice($this->inserted ?? [], 0, 3));
    }

    public function testDoesNotFollowRedirects(): void
    {
        // The mock never follows a redirect, so the option is what can be checked.
        $response = new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://example.com/client']]);

        self::assertFalse($this->registry(new MockHttpClient($response))->register(self::CLAUDE_ID));
        self::assertSame(0, $response->getRequestOptions()['max_redirects']);
    }

    public function testUsesAStoredCopyForAnHour(): void
    {
        $http = new MockHttpClient(new MockResponse(self::CLAUDE));
        $fresh = new OAuthClient(self::CLAUDE_ID, 'Old', ['https://claude.ai/old'], new MockClock('2026-12-24 11:30:00')->now());
        self::assertTrue($this->registry($http, $fresh)->register(self::CLAUDE_ID));
        self::assertSame(0, $http->getRequestsCount());

        $stale = new OAuthClient(self::CLAUDE_ID, 'Old', ['https://claude.ai/old'], new MockClock('2026-12-24 10:30:00')->now());
        self::assertTrue($this->registry($http, $stale)->register(self::CLAUDE_ID));
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame('Claude', $stale->getName());
        self::assertSame(['https://claude.ai/api/mcp/auth_callback'], $stale->getRedirectUris());
    }

    public function testRefusesAStoredClientWhoseDocumentIsGone(): void
    {
        $stale = new OAuthClient(self::CLAUDE_ID, 'Old', ['https://claude.ai/old'], new MockClock('2026-12-24 10:30:00')->now());

        self::assertFalse($this->registry(new MockHttpClient(new MockResponse('', ['http_code' => 404])), $stale)->register(self::CLAUDE_ID));
    }

    public function testAsksForAnUncompressedDocument(): void
    {
        $response = new MockResponse(self::CLAUDE);

        self::assertTrue($this->registry(new MockHttpClient($response))->register(self::CLAUDE_ID));
        $headers = $response->getRequestOptions()['headers'];
        self::assertIsArray($headers);
        self::assertContains('Accept-Encoding: identity', $headers);
    }

    public function testARefusedIdIsLoggedWithoutItsSecrets(): void
    {
        $records = new TestHandler();
        $registry = $this->registry(new MockHttpClient(), logger: new Logger('oauth', [$records]));

        self::assertFalse($registry->register('https://user:secret@claude.ai/client?token=secret#secret'));
        self::assertSame(['client_id' => 'https://claude.ai/client (shortened)'], $records->getRecords()[0]->context);
    }

    #[DataProvider('foreignIds')]
    public function testDoesNotFetchAnIdItMayNotTrust(string $clientId): void
    {
        $http = new MockHttpClient(new MockResponse(self::CLAUDE));

        self::assertFalse($this->registry($http)->register($clientId));
        self::assertSame(0, $http->getRequestsCount());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignIds(): iterable
    {
        yield 'another host' => ['https://evil.example/client'];
        yield 'allowed host as user name' => ['https://claude.ai@evil.example/client'];
        yield 'allowed host as prefix' => ['https://claude.ai.evil.example/client'];
        yield 'not https' => ['http://claude.ai/client'];
        yield 'a port' => ['https://claude.ai:8443/client'];
        yield 'no path' => ['https://claude.ai'];
        yield 'root path' => ['https://claude.ai/'];
        yield 'a query' => ['https://claude.ai/client?next=evil'];
        yield 'a fragment' => ['https://claude.ai/client#x'];
        yield 'dot segments' => ['https://claude.ai/a/../client'];
        yield 'a line break' => ["https://claude.ai/client\n"];
        yield 'too long' => ['https://claude.ai/' . str_repeat('a', 250)];
        yield 'plain text' => ['claude'];
    }

    public function testEmptyHostListRefusesEveryClient(): void
    {
        $http = new MockHttpClient(new MockResponse(self::CLAUDE));

        self::assertFalse($this->registry($http, hosts: [])->register(self::CLAUDE_ID));
        self::assertSame(0, $http->getRequestsCount());
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('unusableDocuments')]
    public function testRefusesAnUnusableDocument(array $changes): void
    {
        $document = [
            'client_id' => self::CLAUDE_ID,
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/callback'],
            ...$changes,
        ];

        $http = new MockHttpClient(new MockResponse(json_encode($document, JSON_THROW_ON_ERROR)));

        self::assertFalse($this->registry($http)->register(self::CLAUDE_ID));
        self::assertSame(1, $http->getRequestsCount(), 'the document was not requested');
        self::assertNull($this->inserted);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unusableDocuments(): iterable
    {
        yield 'another client_id' => [['client_id' => 'https://claude.ai/other']];
        yield 'a confidential client' => [['token_endpoint_auth_method' => 'private_key_jwt']];
        yield 'no name' => [['client_name' => ' ']];
        yield 'no redirect URI' => [['redirect_uris' => []]];
        yield 'an unencrypted redirect URI' => [['redirect_uris' => ['http://claude.ai/callback']]];
        yield 'a script as redirect URI' => [['redirect_uris' => ['https://claude.ai/callback', 'javascript:alert(1)']]];
        yield 'a host that only starts like localhost' => [['redirect_uris' => ['http://localhost.evil.example/callback']]];
        yield 'a separator of policy directives in the host' => [['redirect_uris' => ['https://claude.ai;x/callback']]];
        yield 'credentials in the redirect URI' => [['redirect_uris' => ['https://claude.ai@evil.example/callback']]];
        yield 'a port that does not exist' => [['redirect_uris' => ['https://claude.ai:99999/callback']]];
        yield 'too large' => [['padding' => str_repeat('x', 20_000)]];
    }

    #[DataProvider('failedAnswers')]
    public function testRefusesAFailedAnswer(MockResponse $response): void
    {
        $http = new MockHttpClient($response);

        self::assertFalse($this->registry($http)->register(self::CLAUDE_ID));
        self::assertSame(1, $http->getRequestsCount(), 'the document was not requested');
        self::assertNull($this->inserted);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function failedAnswers(): iterable
    {
        yield 'a bot challenge' => [new MockResponse('<html></html>', ['http_code' => 403])];
        yield 'a redirect' => [new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://evil.example/']])];
        yield 'no JSON' => [new MockResponse('<html></html>')];
        yield 'no connection' => [new MockResponse('', ['error' => 'timed out'])];
    }

    /**
     * @param list<string> $hosts
     */
    private function registry(MockHttpClient $http, ?OAuthClient $stored = null, array $hosts = ['claude.ai'], LoggerInterface $logger = new NullLogger()): ClientRegistry
    {
        $connection = self::createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $values): int {
            self::assertStringStartsWith('INSERT IGNORE INTO oauth_clients', $sql);
            $this->inserted = array_values($values);

            return 1;
        });
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('find')->willReturn($stored);
        $entityManager->method('getConnection')->willReturn($connection);

        return new ClientRegistry($http, $entityManager, new MockClock(self::NOW), $logger, $hosts);
    }
}
