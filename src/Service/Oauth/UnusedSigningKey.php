<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth;

use League\OAuth2\Server\CryptKeyInterface;
use Override;

/**
 * The OAuth library asks for a key to sign access tokens with. Ours are opaque
 * ({@see Entity\AccessTokenEntity}), so there is none.
 */
final class UnusedSigningKey implements CryptKeyInterface
{
    #[Override]
    public function getKeyPath(): string
    {
        return '';
    }

    #[Override]
    public function getPassPhrase(): ?string
    {
        return null;
    }

    #[Override]
    public function getKeyContents(): string
    {
        return '';
    }
}
