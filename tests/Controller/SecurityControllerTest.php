<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use App\Security\LoginFormAuthenticator;
use ReflectionClassConstant;
use RuntimeException;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tests\AbstractWebTestCase;

use function assert;

/**
 * @internal
 *
 * @coversNothing
 */
final class SecurityControllerTest extends AbstractWebTestCase
{
    /**
     * Each test of this class sets up its own authentication; most run without a login.
     */
    protected function startsLoggedIn(): bool
    {
        return false;
    }

    public function testAccessToProtectedRouteReturnsForbidden(): void
    {
        // Session is already cleared in setUp, just verify we're not logged in
        $session = $this->client->getContainer()->get('session');
        assert($session instanceof \Symfony\Component\HttpFoundation\Session\SessionInterface);
        $session->clear();
        $session->save();

        // Also clear the security token to ensure full logout in test env
        if ($this->client->getContainer()->has('security.token_storage')) {
            $tokenStorage = $this->client->getContainer()->get('security.token_storage');
            assert($tokenStorage instanceof \Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface);
            $tokenStorage->setToken(null);
        }

        // Try to access a protected route with only text/html accept header
        // Use an admin route that requires authentication
        $this->client->request(
            \Symfony\Component\HttpFoundation\Request::METHOD_GET,
            '/getAllUsers',
            [],
            [],
            [
                'HTTP_ACCEPT' => 'text/html',
                'HTTP_USER_AGENT' => 'Mozilla/5.0',
            ],
        );

        // Admin routes redirect to login for unauthenticated users with HTML accept header
        $this->assertStatusCode(302);
    }

    public function testLoggedInUserCanAccessProtectedRoute(): void
    {
        // Use the Base class login functionality to authenticate
        $this->logInSession('i.myself');

        // Try to access a simple protected route
        $this->client->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/getUsers');

        // Should succeed with 200 status
        $this->assertStatusCode(200);
    }

    public function testLoginPageRendersCorrectly(): void
    {
        // Ensure kernel booted in setUp (if any) is shut down before creating a new client
        self::ensureKernelShutdown();

        $kernelBrowser = self::createClient();
        // Use the crawler provided by the client request
        $kernelBrowser->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/login');

        self::assertResponseIsSuccessful(); // Asserts 2xx status code

        $content = (string) $kernelBrowser->getResponse()->getContent();

        // The login is now a SolidJS app (login.tsx) mounted on #login, with the
        // config injected for the client and a server-rendered no-JS fallback form.
        self::assertStringContainsString('id="login"', $content);
        self::assertStringContainsString('window.LOGIN_CONFIG', $content);
        // The fallback form (and the SolidJS form) use the firewall field names.
        self::assertStringContainsString('name="_username"', $content);
        self::assertStringContainsString('name="_password"', $content);
        self::assertStringContainsString('name="_csrf_token"', $content);
        self::assertStringContainsString('action="/login"', $content);
        // ExtJS is no longer loaded on the login page.
        self::assertStringNotContainsString('Ext.form.Panel', $content);
        self::assertStringNotContainsString('ext-all.js', $content);
    }

    public function testLoginPageShowsConfiguredAppTitle(): void
    {
        self::ensureKernelShutdown();

        $previousServer = $_SERVER['APP_TITLE'] ?? null;
        $previousEnv = $_ENV['APP_TITLE'] ?? null;
        $_SERVER['APP_TITLE'] = 'Acme Hours';
        $_ENV['APP_TITLE'] = 'Acme Hours';

        try {
            $kernelBrowser = self::createClient();
            $kernelBrowser->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/login');

            self::assertResponseIsSuccessful();
            $content = (string) $kernelBrowser->getResponse()->getContent();

            // APP_TITLE names the page, the fallback form and the SolidJS login.
            self::assertStringContainsString('<title>Acme Hours</title>', $content);
            self::assertStringContainsString('<h1 class="login-title">Acme Hours</h1>', $content);
            self::assertStringContainsString('"appTitle":"Acme Hours"', $content);
            self::assertStringNotContainsString('Lufox TimeTracker', $content);
        } finally {
            if (null === $previousServer) {
                unset($_SERVER['APP_TITLE']);
            } else {
                $_SERVER['APP_TITLE'] = $previousServer;
            }
            if (null === $previousEnv) {
                unset($_ENV['APP_TITLE']);
            } else {
                $_ENV['APP_TITLE'] = $previousEnv;
            }
        }
    }

    /**
     * A throttled login names the wait: the message's placeholders are filled
     * from the exception's message data, in the no-JS form and in the config
     * the SolidJS form reads.
     */
    public function testLoginPageFillsInTheThrottlingWait(): void
    {
        self::ensureKernelShutdown();
        $kernelBrowser = self::createClient();
        $exception = new TooManyLoginAttemptsAuthenticationException(3);
        // AuthenticationUtils reads a request attribute before the session.
        $kernelBrowser->getContainer()->get('event_dispatcher')->addListener(
            KernelEvents::REQUEST,
            static function (RequestEvent $event) use ($exception): void {
                $event->getRequest()->attributes->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, $exception);
            },
        );

        // The login page follows the browser language (no user yet).
        $kernelBrowser->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/login', server: ['HTTP_ACCEPT_LANGUAGE' => 'de-DE,de;q=0.9']);

        self::assertResponseIsSuccessful();
        $content = (string) $kernelBrowser->getResponse()->getContent();
        $translator = $kernelBrowser->getContainer()->get('translator');
        assert($translator instanceof TranslatorInterface);
        $expected = $translator->trans($exception->getMessageKey(), $exception->getMessageData(), 'security', 'de');

        self::assertStringContainsString('3', $expected);
        self::assertStringNotContainsString('%minutes%', $content);
        self::assertStringContainsString('<p class="form-status is-error" role="alert">' . htmlspecialchars($expected) . '</p>', $content);
    }

    /**
     * The refusal for a directory that could not be asked, in the no-JS form.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideDirectoryUnavailable')]
    public function testLoginPageDoesNotBlameThePasswordForTheDirectory(string $language, string $expected): void
    {
        self::ensureKernelShutdown();
        $kernelBrowser = self::createClient();
        $container = $kernelBrowser->getContainer();
        $message = new ReflectionClassConstant(LoginFormAuthenticator::class, 'DIRECTORY_UNAVAILABLE')->getValue();
        self::assertIsString($message);
        $exception = new CustomUserMessageAuthenticationException($message);
        $container->get('event_dispatcher')->addListener(
            KernelEvents::REQUEST,
            static function (RequestEvent $event) use ($exception): void {
                $event->getRequest()->attributes->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, $exception);
            },
        );

        $kernelBrowser->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/login', server: ['HTTP_ACCEPT_LANGUAGE' => $language]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<p class="form-status is-error" role="alert">' . $expected, (string) $kernelBrowser->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideDirectoryUnavailable(): iterable
    {
        yield 'German' => ['de', 'Die Anmeldung mit Passwort ist zurzeit nicht möglich.'];
        yield 'English' => ['en', 'Signing in with a password is not possible at the moment.'];
        yield 'Spanish' => ['es', 'En este momento no es posible iniciar sesión con contraseña.'];
        yield 'French' => ['fr', 'La connexion par mot de passe n&#039;est pas possible pour le moment.'];
        yield 'Russian' => ['ru', 'Вход по паролю сейчас невозможен.'];
    }

    /**
     * Without a user the login page follows the browser's Accept-Language:
     * the lang attribute and the locale the SolidJS form reads agree, and an
     * unsupported language gets the configured default (de in tests).
     *
     * @return iterable<string, array{string, string}>
     */
    public static function provideBrowserLanguages(): iterable
    {
        yield 'German browser' => ['de-DE,de;q=0.9,en;q=0.8', 'de'];
        yield 'English browser' => ['en-US,en;q=0.9', 'en'];
        yield 'French browser' => ['fr-FR,fr;q=0.9', 'fr'];
        yield 'unsupported language' => ['ja-JP,ja;q=0.9', 'de'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideBrowserLanguages')]
    public function testLoginPageFollowsTheBrowserLanguage(string $acceptLanguage, string $expected): void
    {
        self::ensureKernelShutdown();
        $kernelBrowser = self::createClient();
        $kernelBrowser->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/login', server: ['HTTP_ACCEPT_LANGUAGE' => $acceptLanguage]);

        self::assertResponseIsSuccessful();
        $content = (string) $kernelBrowser->getResponse()->getContent();
        self::assertStringContainsString('<html lang="' . $expected . '">', $content);
        self::assertStringContainsString('"locale":"' . $expected . '"', $content);
        self::assertContains('Accept-Language', $kernelBrowser->getResponse()->getVary());
    }

    public function testLoginPageShowsConfiguredLoginNoticeAsText(): void
    {
        self::ensureKernelShutdown();

        $previousServer = $_SERVER['APP_LOGIN_NOTICE'] ?? null;
        $previousEnv = $_ENV['APP_LOGIN_NOTICE'] ?? null;
        $notice = "Use your <b>Acme</b> account.\nHelp: help@example.com";
        $_SERVER['APP_LOGIN_NOTICE'] = $notice;
        $_ENV['APP_LOGIN_NOTICE'] = $notice;

        try {
            $kernelBrowser = self::createClient();
            $kernelBrowser->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/login');

            self::assertResponseIsSuccessful();
            $content = (string) $kernelBrowser->getResponse()->getContent();

            // Real, escaped text in the no-JS form and in the SolidJS config.
            self::assertStringContainsString('<p class="login-notice">Use your &lt;b&gt;Acme&lt;/b&gt; account.', $content);
            self::assertStringContainsString('"loginNotice":"Use your \u003Cb\u003EAcme\u003C\/b\u003E account.\nHelp: help@example.com"', $content);
        } finally {
            if (null === $previousServer) {
                unset($_SERVER['APP_LOGIN_NOTICE']);
            } else {
                $_SERVER['APP_LOGIN_NOTICE'] = $previousServer;
            }
            if (null === $previousEnv) {
                unset($_ENV['APP_LOGIN_NOTICE']);
            } else {
                $_ENV['APP_LOGIN_NOTICE'] = $previousEnv;
            }
        }
    }

    public function testLoginPageHasNoLoginNoticeByDefault(): void
    {
        self::ensureKernelShutdown();

        // Pinned to the default, so a notice set in the environment of the
        // machine that runs the suite cannot decide the outcome.
        $previousServer = $_SERVER['APP_LOGIN_NOTICE'] ?? null;
        $previousEnv = $_ENV['APP_LOGIN_NOTICE'] ?? null;
        $_SERVER['APP_LOGIN_NOTICE'] = '';
        $_ENV['APP_LOGIN_NOTICE'] = '';

        try {
            $kernelBrowser = self::createClient();
            $kernelBrowser->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/login');

            self::assertResponseIsSuccessful();
            $content = (string) $kernelBrowser->getResponse()->getContent();
            self::assertStringNotContainsString('class="login-notice"', $content);
            self::assertStringContainsString('"loginNotice":""', $content);
        } finally {
            if (null === $previousServer) {
                unset($_SERVER['APP_LOGIN_NOTICE']);
            } else {
                $_SERVER['APP_LOGIN_NOTICE'] = $previousServer;
            }
            if (null === $previousEnv) {
                unset($_ENV['APP_LOGIN_NOTICE']);
            } else {
                $_ENV['APP_LOGIN_NOTICE'] = $previousEnv;
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\Group('network')]
    public function testLogoutClearsAuthenticationAndReturnsForbidden(): void
    {
        // When a user is logged in
        $this->logInSession('unittest');

        // They should be able to access a protected route
        $this->client->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/getUsers');
        $this->assertStatusCode(200);

        // Get CSRF token for logout (required with CSRF protection enabled)
        if (null === $this->serviceContainer) {
            throw new RuntimeException('Service container not initialized');
        }
        $csrfTokenManager = $this->serviceContainer->get('security.csrf.token_manager');
        assert($csrfTokenManager instanceof \Symfony\Component\Security\Csrf\CsrfTokenManagerInterface);
        $csrfToken = $csrfTokenManager->getToken('logout')->getValue();

        // After logging out with CSRF token. The stateless CSRF validator
        // accepts the token only alongside a same-origin fetch-metadata
        // header, which BrowserKit does not send on its own.
        $this->client->request(
            \Symfony\Component\HttpFoundation\Request::METHOD_GET,
            '/logout',
            ['_csrf_token' => $csrfToken],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );

        // The user should be redirected
        self::assertTrue($this->client->getResponse()->isRedirect());

        // Ensure token cleared to avoid sticky authentication across requests
        $tokenStorage = $this->client->getContainer()->get('security.token_storage');
        assert($tokenStorage instanceof \Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface);
        self::assertNull($tokenStorage->getToken());

        // Try to access a protected route again with browser-like headers
        $this->client->request(
            \Symfony\Component\HttpFoundation\Request::METHOD_GET,
            '/getUsers',
            [],
            [],
            ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'],
        );

        // Should redirect to login when not authenticated
        $this->assertStatusCode(302);
    }
}
