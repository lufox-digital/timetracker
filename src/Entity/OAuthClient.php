<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * An OAuth client known by its Client ID Metadata Document (ADR-030). The id is
 * the https URL of that document; name and redirect URIs are a copy of it, taken
 * when a user is asked for consent.
 */
#[ORM\Entity]
#[ORM\Table(name: 'oauth_clients')]
class OAuthClient
{
    /**
     * @param list<string> $redirectUris
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'string', length: 255, options: ['collation' => 'utf8mb4_bin'])]
        private readonly string $id,
        #[ORM\Column(type: 'string', length: 100)]
        private string $name,
        #[ORM\Column(name: 'redirect_uris', type: 'json')]
        private array $redirectUris,
        #[ORM\Column(name: 'fetched_at', type: 'datetime_immutable')]
        private DateTimeImmutable $fetchedAt,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return list<string>
     */
    public function getRedirectUris(): array
    {
        return $this->redirectUris;
    }

    public function getFetchedAt(): DateTimeImmutable
    {
        return $this->fetchedAt;
    }

    /**
     * @param list<string> $redirectUris
     */
    public function update(string $name, array $redirectUris, DateTimeImmutable $fetchedAt): void
    {
        $this->name = $name;
        $this->redirectUris = $redirectUris;
        $this->fetchedAt = $fetchedAt;
    }
}
