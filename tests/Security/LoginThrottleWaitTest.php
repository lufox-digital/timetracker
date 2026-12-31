<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Security;

use App\Security\LoginThrottleWait;
use App\Security\TwoFactor\TwoFactorJsonFailureHandler;
use App\Security\Webauthn\PasskeyLoginFailureHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;

use function assert;
use function is_array;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * A throttled XHR login answers with its wait as a number, which the SolidJS
 * forms word in their own language: the code step (scheb 2FA) and the passkey
 * sign-in are throttled like the password step.
 *
 * @internal
 */
#[CoversClass(LoginThrottleWait::class)]
#[CoversClass(TwoFactorJsonFailureHandler::class)]
#[CoversClass(PasskeyLoginFailureHandler::class)]
final class LoginThrottleWaitTest extends TestCase
{
    private static function xhr(): Request
    {
        $request = new Request();
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        return $request;
    }

    /**
     * @return array<mixed>
     */
    private static function body(Response $response): array
    {
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        assert(is_array($body));

        return $body;
    }

    public function testNamesTheWaitOfAThrottledLogin(): void
    {
        self::assertSame(['retryAfterMinutes' => 3], LoginThrottleWait::forJson(new TooManyLoginAttemptsAuthenticationException(3)));
    }

    public function testAThrottleWithoutWaitSaysSo(): void
    {
        self::assertSame(['retryAfterMinutes' => null], LoginThrottleWait::forJson(new TooManyLoginAttemptsAuthenticationException()));
    }

    public function testAddsNothingToOtherFailures(): void
    {
        self::assertSame([], LoginThrottleWait::forJson(new BadCredentialsException()));
    }

    public function testCodeStepAnswersAThrottledXhrLoginWithTheWait(): void
    {
        $handler = new TwoFactorJsonFailureHandler(self::createStub(RouterInterface::class));

        $body = self::body($handler->onAuthenticationFailure(self::xhr(), new TooManyLoginAttemptsAuthenticationException(2)));

        self::assertFalse($body['ok']);
        self::assertSame(2, $body['retryAfterMinutes']);
        self::assertSame('Too many failed login attempts, please try again in 2 minutes.', $body['error']);
    }

    public function testCodeStepKeepsAWrongCodeWithoutWait(): void
    {
        $handler = new TwoFactorJsonFailureHandler(self::createStub(RouterInterface::class));

        $body = self::body($handler->onAuthenticationFailure(self::xhr(), new BadCredentialsException()));

        self::assertArrayNotHasKey('retryAfterMinutes', $body);
    }

    public function testPasskeySignInAnswersAThrottledLoginWithTheWait(): void
    {
        $response = new PasskeyLoginFailureHandler()->onAuthenticationFailure(self::xhr(), new TooManyLoginAttemptsAuthenticationException(4));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(['ok' => false, 'error' => 'passkey_authentication_failed', 'retryAfterMinutes' => 4], self::body($response));
    }

    public function testPasskeySignInKeepsOtherFailuresToTheMarker(): void
    {
        $response = new PasskeyLoginFailureHandler()->onAuthenticationFailure(self::xhr(), new BadCredentialsException());

        self::assertSame(['ok' => false, 'error' => 'passkey_authentication_failed'], self::body($response));
    }
}
