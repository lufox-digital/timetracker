<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth;

use App\Service\Oauth\Entity\ScopeEntity;
use App\ValueObject\ApiScope;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use Override;

/**
 * The API token scopes (ADR-021) as OAuth scopes, without the wildcard: a client
 * names what it wants, so that the consent page can show it.
 */
final readonly class ScopeRepository implements ScopeRepositoryInterface
{
    #[Override]
    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        if ('' === $identifier || ApiScope::WILDCARD === $identifier || !ApiScope::isValid($identifier)) {
            return null;
        }

        return new ScopeEntity($identifier);
    }

    /**
     * The user narrows the scopes on the consent page, before the code is issued.
     *
     * @param array<ScopeEntityInterface> $scopes
     *
     * @return array<ScopeEntityInterface>
     */
    #[Override]
    public function finalizeScopes(
        array $scopes,
        string $grantType,
        ClientEntityInterface $clientEntity,
        ?string $userIdentifier = null,
        ?string $authCodeId = null,
    ): array {
        return $scopes;
    }
}
