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
use function is_scalar;
use function strtr;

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
     * The JSON body of a refused login: the message key of the exception with its
     * values filled in, and the wait of a throttled one. The key is an English
     * sentence, except for a wrong second factor, where it is a fixed key of the
     * 2FA bundle (code_invalid, code_reused).
     *
     * @return array{ok: false, error: string, retryAfterMinutes?: int|null}
     */
    public static function failureBody(AuthenticationException $exception): array
    {
        $values = [];
        foreach ($exception->getMessageData() as $placeholder => $value) {
            if (is_scalar($value)) {
                $values[(string) $placeholder] = (string) $value;
            }
        }

        return ['ok' => false, 'error' => strtr($exception->getMessageKey(), $values)] + self::forJson($exception);
    }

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
