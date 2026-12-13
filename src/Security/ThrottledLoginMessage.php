<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The login throttle message for the JSON failure body of an XHR login.
 *
 * The SolidJS login forms show their own text for a failed sign-in, which
 * tells the user to check the credentials. A throttled user needs the wait
 * instead, and only the server has it (the exception's message data) and the
 * translation of the security domain. The no-JS form renders the same text.
 */
final readonly class ThrottledLoginMessage
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    /**
     * @return array{message?: string} the translated message under 'message'
     *                                 for a throttled login, nothing otherwise
     */
    public function forJson(AuthenticationException $exception): array
    {
        if (!$exception instanceof TooManyLoginAttemptsAuthenticationException) {
            return [];
        }

        return ['message' => $this->translator->trans($exception->getMessageKey(), $exception->getMessageData(), 'security')];
    }
}
