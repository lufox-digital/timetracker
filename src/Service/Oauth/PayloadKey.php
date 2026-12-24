<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth;

use Defuse\Crypto\Encoding;
use Defuse\Crypto\Key;
use SensitiveParameter;

use function hash_hmac;

/**
 * The key for the payload of codes and refresh tokens, derived from the
 * application's encryption key, so that no other ciphertext of the application is a
 * valid code. A Key object, because the OAuth library stretches a plain string with
 * 100,000 hash rounds on every request, also for a made-up token.
 */
final class PayloadKey
{
    public static function fromSecret(#[SensitiveParameter] string $secret): Key
    {
        return Key::loadFromAsciiSafeString(Encoding::saveBytesToChecksummedAsciiSafeString(
            Key::KEY_CURRENT_VERSION,
            hash_hmac('sha256', 'oauth-server', $secret, true),
        ));
    }
}
