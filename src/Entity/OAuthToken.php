<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Entity;

use App\Enum\OAuthTokenKind;
use App\Repository\OAuthTokenRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A code, access token or refresh token issued to an OAuth client (ADR-030). It
 * belongs to the connection the user approved, an {@see ApiToken} with a client:
 * revoking the connection ends all of its tokens. Only the SHA-256 hash is stored.
 */
#[ORM\Entity(repositoryClass: OAuthTokenRepository::class)]
#[ORM\Table(name: 'oauth_tokens')]
class OAuthToken
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    private ?int $id = null;

    #[ORM\Column(name: 'revoked_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $revokedAt = null;

    /**
     * @param list<string> $scopes
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: ApiToken::class)]
        #[ORM\JoinColumn(name: 'api_token_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        private readonly ApiToken $connection,
        #[ORM\Column(type: 'string', length: 16, enumType: OAuthTokenKind::class)]
        private readonly OAuthTokenKind $kind,
        #[ORM\Column(name: 'token_hash', type: 'string', length: 64, unique: true)]
        private readonly string $tokenHash,
        #[ORM\Column(type: 'json')]
        private readonly array $scopes,
        #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
        private readonly DateTimeImmutable $expiresAt,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getConnection(): ApiToken
    {
        return $this->connection;
    }

    public function getKind(): OAuthTokenKind
    {
        return $this->kind;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    /**
     * @return list<string>
     */
    public function getScopes(): array
    {
        return $this->scopes;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getRevokedAt(): ?DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function revoke(DateTimeImmutable $when): void
    {
        $this->revokedAt ??= $when;
    }

    /**
     * Usable = neither revoked nor expired, and the same holds for its connection.
     */
    public function isActive(DateTimeImmutable $now): bool
    {
        return !$this->revokedAt instanceof DateTimeImmutable
            && $this->expiresAt > $now
            && $this->connection->isActive($now);
    }
}
