<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;
use Override;
use SensitiveParameter;

use function array_map;
use function implode;

/**
 * Names the granted scopes in the token response: the user can grant fewer than
 * the client asked for, and RFC 6749 §5.1 requires the answer to say so.
 */
final class ScopedBearerTokenResponse extends BearerTokenResponse
{
    /**
     * @return array{scope: string}
     */
    #[Override]
    protected function getExtraParams(#[SensitiveParameter] AccessTokenEntityInterface $accessToken): array
    {
        return ['scope' => implode(' ', array_map(
            static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(),
            $accessToken->getScopes(),
        ))];
    }
}
