<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth;

use App\Entity\ApiToken;
use App\Entity\OAuthClient;
use App\Entity\OAuthToken;
use App\Entity\User;
use App\Enum\OAuthTokenKind;
use App\Repository\OAuthTokenRepository;
use App\Service\Oauth\Entity\AccessTokenEntity;
use App\Service\Oauth\Entity\AuthCodeEntity;
use App\Service\Oauth\Entity\RefreshTokenEntity;
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use LogicException;
use Override;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

use function array_map;
use function array_values;
use function hash;
use function str_starts_with;

/**
 * Storage for codes, access tokens and refresh tokens (ADR-030).
 *
 * One class behind the library's three repositories, because everything issued in
 * a token request belongs to the connection of the code or refresh token that was
 * presented, and the library does not pass that relation on. The connection is
 * remembered between the check of the old secret and the storage of the new ones.
 * The caller holds a transaction around a token request.
 */
final class TokenStore implements AccessTokenRepositoryInterface, AuthCodeRepositoryInterface, RefreshTokenRepositoryInterface
{
    /**
     * A client that sends two refresh requests at once, or repeats one whose answer
     * was lost, presents a used token right after its use. That one is refused, but
     * it does not count as stolen.
     */
    private const string REUSE_GRACE = '-60 seconds';

    private ?ApiToken $connection = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly OAuthTokenRepository $tokens,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The access token behind a Bearer value, or null when it is unknown, revoked
     * or expired.
     */
    public function findActiveAccessToken(#[SensitiveParameter] string $plaintext): ?OAuthToken
    {
        if (!str_starts_with($plaintext, AccessTokenEntity::PREFIX)) {
            return null;
        }

        $token = $this->tokens->findOneByHash(OAuthTokenKind::AccessToken, $this->hash($plaintext));

        return $token instanceof OAuthToken && $token->isActive($this->clock->now()) ? $token : null;
    }

    #[Override]
    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCodeEntity();
    }

    /**
     * The user approved the client: this creates the connection. Until the code is
     * redeemed it expires together with the code.
     */
    #[Override]
    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $client = $this->entityManager->find(OAuthClient::class, $authCodeEntity->getClient()->getIdentifier());
        $user = $this->entityManager->find(User::class, (int) $authCodeEntity->getUserIdentifier());
        if (!$client instanceof OAuthClient || !$user instanceof User) {
            throw new LogicException('An authorization code needs a stored client and user.');
        }

        $this->connection = new ApiToken(
            $user,
            $client->getName(),
            null,
            $this->scopeNames($authCodeEntity->getScopes()),
            $this->clock->now(),
            $authCodeEntity->getExpiryDateTime(),
            oauthClient: $client,
        );
        $this->entityManager->persist($this->connection);
        $this->store(OAuthTokenKind::AuthorizationCode, $authCodeEntity->getIdentifier(), $authCodeEntity->getScopes(), $authCodeEntity->getExpiryDateTime());
    }

    #[Override]
    public function revokeAuthCode(string $codeId): void
    {
        $this->revoke(OAuthTokenKind::AuthorizationCode, $codeId);
    }

    #[Override]
    public function isAuthCodeRevoked(string $codeId): bool
    {
        return !$this->present(OAuthTokenKind::AuthorizationCode, $codeId);
    }

    /**
     * @param array<ScopeEntityInterface> $scopes
     */
    #[Override]
    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = new AccessTokenEntity();
        $token->setClient($clientEntity);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }

        if (null !== $userIdentifier && '' !== $userIdentifier) {
            $token->setUserIdentifier($userIdentifier);
        }

        return $token;
    }

    #[Override]
    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->tokens->deleteExpired($this->currentConnection(), $this->clock->now());
        $this->store(OAuthTokenKind::AccessToken, $accessTokenEntity->toString(), $accessTokenEntity->getScopes(), $accessTokenEntity->getExpiryDateTime());
    }

    #[Override]
    public function revokeAccessToken(string $tokenId): void
    {
        $this->revoke(OAuthTokenKind::AccessToken, AccessTokenEntity::PREFIX . $tokenId);
    }

    #[Override]
    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return !$this->findActiveAccessToken(AccessTokenEntity::PREFIX . $tokenId) instanceof OAuthToken;
    }

    #[Override]
    public function getNewRefreshToken(): RefreshTokenEntityInterface
    {
        return new RefreshTokenEntity();
    }

    #[Override]
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $this->currentConnection()->setExpiresAt($refreshTokenEntity->getExpiryDateTime());
        $this->store(OAuthTokenKind::RefreshToken, $refreshTokenEntity->getIdentifier(), $refreshTokenEntity->getAccessToken()->getScopes(), $refreshTokenEntity->getExpiryDateTime());
    }

    #[Override]
    public function revokeRefreshToken(string $tokenId): void
    {
        $this->revoke(OAuthTokenKind::RefreshToken, $tokenId);
    }

    #[Override]
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return !$this->present(OAuthTokenKind::RefreshToken, $tokenId);
    }

    /**
     * Checks a code or refresh token a client presents. Using one a second time
     * ends the whole connection: either the client or a thief holds a copy, and the
     * server cannot tell which (OAuth 2.1 §4.1.3 and §4.3.1).
     */
    private function present(OAuthTokenKind $kind, #[SensitiveParameter] string $secret): bool
    {
        $token = $this->tokens->lockOneByHash($kind, $this->hash($secret));
        if (!$token instanceof OAuthToken) {
            return false;
        }

        $now = $this->clock->now();
        $connection = $token->getConnection();
        $usedAt = $token->getRevokedAt();
        if ($usedAt instanceof DateTimeImmutable) {
            if (OAuthTokenKind::AuthorizationCode === $kind || $usedAt < $now->modify(self::REUSE_GRACE)) {
                $connection->revoke($now);
                $this->entityManager->flush();
                $this->logger->warning('OAuth connection revoked: a used code or refresh token was presented again.', ['connection' => $connection->getId(), 'kind' => $kind->value]);
            }

            return false;
        }

        if (!$token->isActive($now) || !$connection->getUser()->getActive()) {
            return false;
        }

        // Taken now, because storing the new tokens would first share this lock (foreign
        // key) and then need it alone (expires_at): a deadlock with a parallel request
        // that writes last_used_at.
        $this->entityManager->lock($connection, LockMode::PESSIMISTIC_WRITE);
        $this->connection = $connection;

        return true;
    }

    private function revoke(OAuthTokenKind $kind, #[SensitiveParameter] string $secret): void
    {
        $this->tokens->findOneByHash($kind, $this->hash($secret))?->revoke($this->clock->now());
        $this->entityManager->flush();
    }

    /**
     * @param array<ScopeEntityInterface> $scopes
     */
    private function store(OAuthTokenKind $kind, #[SensitiveParameter] string $secret, array $scopes, DateTimeImmutable $expiresAt): void
    {
        $this->entityManager->persist(new OAuthToken($this->currentConnection(), $kind, $this->hash($secret), $this->scopeNames($scopes), $expiresAt));
        $this->entityManager->flush();
    }

    private function currentConnection(): ApiToken
    {
        return $this->connection ?? throw new LogicException('No code or refresh token was checked before issuing a token.');
    }

    /**
     * @param array<ScopeEntityInterface> $scopes
     *
     * @return list<string>
     */
    private function scopeNames(array $scopes): array
    {
        return array_values(array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $scopes));
    }

    private function hash(#[SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }
}
