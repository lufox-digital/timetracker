<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth;

use App\Entity\OAuthClient;
use App\Service\Oauth\Entity\ClientEntity;
use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use Override;

/**
 * Clients the OAuth library may work with: those already stored. It never fetches
 * a metadata document, because the token endpoint asks it for anonymous callers;
 * {@see ClientRegistry} does that for a signed-in user.
 */
final readonly class ClientRepository implements ClientRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[Override]
    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $client = $this->entityManager->find(OAuthClient::class, $clientIdentifier);

        // MariaDB ignores trailing spaces when it compares, a client id does not.
        return $client instanceof OAuthClient && $client->getId() === $clientIdentifier
            ? new ClientEntity($client)
            : null;
    }

    /**
     * Only confidential clients have a secret, and there are none.
     */
    #[Override]
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        return false;
    }
}
