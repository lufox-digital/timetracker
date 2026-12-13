<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;

use function is_int;

/**
 * The wait of a throttled login, for the JSON failure body of an XHR login.
 *
 * The SolidJS login forms word it in their own language. A translated text
 * would follow the request's locale instead: an XHR login is anonymous, so the
 * user's saved locale does not apply, and the session-expired overlay of an
 * English user would show a German sentence.
 */
final class LoginThrottleWait
{
    /**
     * @return array{retryAfterMinutes?: int|null} the wait in minutes for a
     *                                             throttled login (null when
     *                                             the exception names none),
     *                                             nothing for other failures
     */
    public static function forJson(AuthenticationException $exception): array
    {
        if (!$exception instanceof TooManyLoginAttemptsAuthenticationException) {
            return [];
        }

        $minutes = $exception->getMessageData()['%minutes%'] ?? null;

        return ['retryAfterMinutes' => is_int($minutes) && $minutes > 0 ? $minutes : null];
    }
}
