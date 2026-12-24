<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth\Entity;

use App\Entity\OAuthClient;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/**
 * The stored client as the OAuth library sees it: always a public client, which
 * proves itself with PKCE.
 */
final class ClientEntity implements ClientEntityInterface
{
    use ClientTrait;
    use EntityTrait;

    public function __construct(OAuthClient $client)
    {
        $id = $client->getId();
        if ('' !== $id) {
            $this->setIdentifier($id);
        }

        $this->name = $client->getName();
        $this->redirectUri = $client->getRedirectUris();
    }
}
