<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Security;

use App\Security\LoginFormAuthenticator;
use App\Security\ThrottledLoginMessage;
use App\Security\TwoFactor\TwoFactorJsonFailureHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Contracts\Translation\TranslatorInterface;

use function assert;
use function is_array;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * A throttled XHR login answers with the wait in its JSON body, so the SolidJS
 * forms can show it instead of "check your username and password". Covers the
 * password step and the second-factor code step, with the real translator.
 *
 * @internal
 */
#[CoversClass(ThrottledLoginMessage::class)]
#[CoversClass(LoginFormAuthenticator::class)]
#[CoversClass(TwoFactorJsonFailureHandler::class)]
final class ThrottledLoginMessageTest extends KernelTestCase
{
    private function expectedMessage(TooManyLoginAttemptsAuthenticationException $exception): string
    {
        $translator = self::getContainer()->get('translator');
        assert($translator instanceof TranslatorInterface);

        return $translator->trans($exception->getMessageKey(), $exception->getMessageData(), 'security');
    }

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
        self::bootKernel();
        $exception = new TooManyLoginAttemptsAuthenticationException(3);
        $message = self::getContainer()->get(ThrottledLoginMessage::class);
        assert($message instanceof ThrottledLoginMessage);

        $expected = $this->expectedMessage($exception);

        self::assertStringContainsString('3', $expected);
        self::assertStringNotContainsString('%minutes%', $expected);
        self::assertSame(['message' => $expected], $message->forJson($exception));
    }

    public function testAddsNothingToOtherFailures(): void
    {
        self::bootKernel();
        $message = self::getContainer()->get(ThrottledLoginMessage::class);
        assert($message instanceof ThrottledLoginMessage);

        self::assertSame([], $message->forJson(new BadCredentialsException()));
    }

    public function testPasswordStepAnswersAThrottledXhrLoginWithTheWait(): void
    {
        self::bootKernel();
        $exception = new TooManyLoginAttemptsAuthenticationException(3);
        $authenticator = self::getContainer()->get(LoginFormAuthenticator::class);
        assert($authenticator instanceof LoginFormAuthenticator);

        $body = self::body($authenticator->onAuthenticationFailure(self::xhr(), $exception));

        self::assertFalse($body['ok']);
        self::assertSame($exception->getMessageKey(), $body['error']);
        self::assertSame($this->expectedMessage($exception), $body['message']);
    }

    public function testCodeStepAnswersAThrottledXhrLoginWithTheWait(): void
    {
        self::bootKernel();
        $exception = new TooManyLoginAttemptsAuthenticationException(3);
        $handler = self::getContainer()->get(TwoFactorJsonFailureHandler::class);
        assert($handler instanceof TwoFactorJsonFailureHandler);

        $body = self::body($handler->onAuthenticationFailure(self::xhr(), $exception));

        self::assertFalse($body['ok']);
        self::assertSame($this->expectedMessage($exception), $body['message']);
    }

    public function testCodeStepKeepsAWrongCodeWithoutMessage(): void
    {
        self::bootKernel();
        $handler = self::getContainer()->get(TwoFactorJsonFailureHandler::class);
        assert($handler instanceof TwoFactorJsonFailureHandler);

        $body = self::body($handler->onAuthenticationFailure(self::xhr(), new BadCredentialsException()));

        self::assertArrayNotHasKey('message', $body);
    }
}
