<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Oauth;

use App\Entity\ApiToken;
use App\Entity\OAuthClient;
use App\Entity\OAuthToken;
use App\Entity\User;
use App\Enum\OAuthTokenKind;
use App\Service\Oauth\OAuthServer;
use App\Service\Oauth\PayloadKey;
use App\Service\Oauth\ScopedBearerTokenResponse;
use DateTimeImmutable;
use Defuse\Crypto\Crypto;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\AbstractWebTestCase;

use function hash;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Two refresh requests with the same token at the same moment (ADR-030). The data
 * has to be committed for a second connection to see it, so this test runs outside
 * the usual rolled-back transaction and cleans up itself.
 *
 * @internal
 */
#[CoversClass(OAuthServer::class)]
#[CoversClass(ScopedBearerTokenResponse::class)]
final class OAuthConcurrentRefreshTest extends AbstractWebTestCase
{
    private const string CLIENT_ID = 'https://claude.ai/oauth/concurrent-refresh-test';

    protected bool $useTransactions = false;

    protected function tearDown(): void
    {
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM oauth_clients WHERE id = ?', [self::CLIENT_ID]);

        parent::tearDown();
    }

    public function testTheSlowerRequestIsRefusedAndNotAnError(): void
    {
        $refreshToken = $this->storeRefreshToken();

        // The other request uses the token after this one has read its client, and so
        // after its transaction has taken a snapshot, but before it locks the token.
        $other = $this->otherConnection();
        $listener = new class(static fn (): int|string => $other->executeStatement('UPDATE oauth_tokens SET revoked_at = UTC_TIMESTAMP() WHERE token_hash = ?', [hash('sha256', 'refresh-id')])) {
            /**
             * @param callable(): (int|string) $useToken
             */
            public function __construct(private $useToken)
            {
            }

            public function postLoad(PostLoadEventArgs $event): void
            {
                if ($event->getObject() instanceof OAuthClient) {
                    ($this->useToken)();
                }
            }
        };
        $this->entityManager()->getEventManager()->addEventListener(Events::postLoad, $listener);

        $response = $this->refresh($refreshToken);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"invalid_grant"', (string) $response->getContent());
    }

    /**
     * Where the request has to wait matters: at the check of the token. Waiting only
     * when it marks the token as used would be too late, both would have passed the
     * check. The connection row comes next, before any new token is stored.
     */
    #[TestWith(['SELECT id FROM oauth_tokens WHERE token_hash = ? FOR UPDATE', 'oauth_tokens'])]
    #[TestWith(['SELECT id FROM api_tokens WHERE id = (SELECT api_token_id FROM oauth_tokens WHERE token_hash = ?) FOR UPDATE', 'api_tokens'])]
    public function testARequestWaitsForTheOneBeforeIt(string $lock, string $table): void
    {
        $refreshToken = $this->storeRefreshToken();
        $other = $this->otherConnection();
        $other->beginTransaction();
        $other->executeQuery($lock, [hash('sha256', 'refresh-id')])->fetchAllAssociative();
        $this->entityManager()->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $this->refresh($refreshToken);
            self::fail('The request did not wait.');
        } catch (LockWaitTimeoutException $exception) {
            $sql = $exception->getQuery()?->getSQL() ?? '';
            self::assertStringContainsString('FOR UPDATE', $sql);
            self::assertStringContainsString('FROM ' . $table, $sql);
        } finally {
            $other->rollBack();
            $this->entityManager()->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
    }

    private function storeRefreshToken(): string
    {
        $entityManager = $this->entityManager();
        $user = $entityManager->find(User::class, 1);
        self::assertInstanceOf(User::class, $user);
        $expiresAt = new DateTimeImmutable('+1 day');
        $client = new OAuthClient(self::CLIENT_ID, 'Test', ['https://claude.ai/callback'], new DateTimeImmutable());
        $connection = new ApiToken($user, 'Test', null, ['entries:read'], new DateTimeImmutable(), $expiresAt, oauthClient: $client);
        $entityManager->persist($client);
        $entityManager->persist($connection);
        $entityManager->persist(new OAuthToken($connection, OAuthTokenKind::RefreshToken, hash('sha256', 'refresh-id'), ['entries:read'], $expiresAt));
        $entityManager->flush();
        $entityManager->clear();

        return $this->refreshToken($expiresAt);
    }

    private function refresh(string $refreshToken): Response
    {
        $server = self::getContainer()->get(OAuthServer::class);
        self::assertInstanceOf(OAuthServer::class, $server);

        return $server->token(Request::create('/oauth/token', 'POST', [
            'grant_type' => 'refresh_token',
            'client_id' => self::CLIENT_ID,
            'refresh_token' => $refreshToken,
        ]));
    }

    /** A connection of another request: its own session, its own transactions. */
    private function otherConnection(): Connection
    {
        $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
        self::assertIsString($url);

        return DriverManager::getConnection(new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql'])->parse($url));
    }

    private function refreshToken(DateTimeImmutable $expiresAt): string
    {
        $key = self::getContainer()->getParameter('app.encryption_key');
        self::assertIsString($key);

        return Crypto::encrypt(json_encode([
            'client_id' => self::CLIENT_ID,
            'refresh_token_id' => 'refresh-id',
            'access_token_id' => 'access-id',
            'scopes' => ['entries:read'],
            'user_id' => '1',
            'expire_time' => $expiresAt->getTimestamp(),
        ], JSON_THROW_ON_ERROR), PayloadKey::fromSecret($key));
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
