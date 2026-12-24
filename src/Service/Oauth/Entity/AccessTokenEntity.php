<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth\Entity;

use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;
use Override;

/**
 * An opaque access token. The library's own trait would sign a JWT; ADR-021 keeps
 * tokens opaque, so that a revoked one stops working at once.
 */
final class AccessTokenEntity implements AccessTokenEntityInterface
{
    use EntityTrait;
    use TokenEntityTrait;

    /** Recognizable prefix for secret-scanning, next to tt_pat_. */
    public const string PREFIX = 'tt_oat_';

    #[Override]
    public function setPrivateKey(CryptKeyInterface $privateKey): void
    {
        // Nothing is signed.
    }

    #[Override]
    public function toString(): string
    {
        return self::PREFIX . $this->getIdentifier();
    }
}
