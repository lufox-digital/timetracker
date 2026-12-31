<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use Override;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Fixtures\Ldap\TlsDirectory;
use Tests\Traits\LocalPasswordTestTrait;
use Tests\Traits\RemovesEnvironmentVariablesTrait;
use Tests\Traits\SpaLoginTestTrait;

use function is_int;
use function password_hash;
use function preg_replace;
use function str_repeat;
use function str_replace;

use const PASSWORD_DEFAULT;

/**
 * The JSON answer and the login page for refused credentials are the same for
 * every name.
 *
 * @internal
 *
 * @coversNothing
 */
final class LoginAnswerForMissingNameTest extends AbstractWebTestCase
{
    use LocalPasswordTestTrait;
    use RemovesEnvironmentVariablesTrait;
    use SpaLoginTestTrait;

    private const string GENERAL_ANSWER = '{"ok":false,"error":"Authentication failed. Please check your credentials."}';

    private const string UNAVAILABLE_TEXT = 'Signing in with a password is not possible at the moment. Your username and password are not the cause. Please contact your administrator. If you have set up a passkey, you can sign in with it.';

    private const string EXISTING = 'unittest';

    private const string MISSING = 'nosuchname';

    private const string LOCAL = 'i.myself';

    private const int LOCAL_ID = 3;

    /** Throwaway fixture value for the seeded test user's local login. */
    private const string LOCAL_LOGIN = 'Str0ng-Horse-Battery-42';

    private TlsDirectory $directory;

    #[Override]
    protected function setUp(): void
    {
        $this->directory = new TlsDirectory();
        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->restoreEnvironmentVariables();
        $this->directory->stop();
        parent::tearDown();
    }

    #[Override]
    protected function startsLoggedIn(): bool
    {
        return false;
    }

    /**
     * The password is right, so nothing but the failure can refuse the login.
     *
     * @param 'expired certificate'|'busy' $failure
     */
    #[TestWith(['expired certificate'])]
    #[TestWith(['busy'])]
    public function testAFailureOfTheDirectoryGetsTheGeneralAnswer(string $failure): void
    {
        $answers = [];
        $pages = [];
        foreach ([self::EXISTING, self::MISSING] as $name) {
            $this->useDirectory($this->directory->serveWithAFailingSecondConnection($failure));
            $answers[$name] = $this->jsonAnswer($name, 'test123');
            $this->useDirectory($this->directory->serveWithAFailingSecondConnection($failure));
            $pages[$name] = $this->page($name, 'test123');
        }

        self::assertSame(self::GENERAL_ANSWER, $answers[self::EXISTING]);
        self::assertSame($answers[self::EXISTING], $answers[self::MISSING]);
        self::assertStringContainsString('Authentication failed. Please check your credentials.', $pages[self::EXISTING]);
        self::assertSame($pages[self::EXISTING], $pages[self::MISSING]);
    }

    #[TestWith(["a\0b"], 'null byte')]
    #[TestWith([4097], 'one byte too long')]
    #[TestWith([300000], 'far too long')]
    public function testAnUnusablePasswordLooksTheSameForEveryName(string|int $password): void
    {
        $password = is_int($password) ? str_repeat('a', $password) : $password;
        $this->useDirectory($this->directory->serve($this->directory->certificate()));

        foreach ([self::EXISTING, self::MISSING, self::LOCAL] as $name) {
            self::assertSame(self::GENERAL_ANSWER, $this->jsonAnswer($name, $password), $name);
        }

        $page = $this->page(self::EXISTING, $password);
        self::assertStringContainsString('Authentication failed. Please check your credentials.', $page);
        self::assertSame($page, $this->page(self::MISSING, $password));
        self::assertSame($page, $this->page(self::LOCAL, $password));
    }

    #[TestWith(['de', 'Anmeldung fehlgeschlagen. Bitte prüfen Sie Ihre Zugangsdaten.'])]
    #[TestWith(['en', 'Authentication failed. Please check your credentials.'])]
    #[TestWith(['es', 'Error al iniciar sesión. Compruebe sus credenciales.'])]
    #[TestWith(['fr', 'Échec de la connexion. Veuillez vérifier vos identifiants.'])]
    #[TestWith(['ru', 'Не удалось войти. Проверьте имя пользователя и пароль.'])]
    public function testAWrongPasswordLooksTheSameForEveryName(string $language, string $text): void
    {
        $this->useDirectory($this->directory->serve($this->directory->certificate()));

        $this->assertOneAnswer($language, $text);
    }

    public function testAWrongPasswordLooksTheSameForEveryNameWithoutADirectory(): void
    {
        $this->useSettings(['LDAP_HOST' => '']);

        $this->assertOneAnswer('en', 'Authentication failed. Please check your credentials.');
    }

    /** The password was not checked, so the answer says that it is not the cause. */
    public function testADirectoryThatCannotBeAskedLooksTheSameForEveryName(): void
    {
        $this->useDirectory($this->directory->serve($this->directory->expiredCertificate()));
        $expected = '{"ok":false,"error":"' . self::UNAVAILABLE_TEXT . '","passwordLoginUnavailable":true}';

        $pages = [];
        foreach ([self::EXISTING, self::MISSING] as $name) {
            self::assertSame($expected, $this->jsonAnswer($name, 'test123'), $name);
            self::assertSame($expected, $this->programAnswer($name, 'test123'), $name);
            $pages[$name] = $this->page($name, 'test123');
        }

        self::assertStringContainsString(self::UNAVAILABLE_TEXT, $pages[self::EXISTING]);
        self::assertSame($pages[self::EXISTING], $pages[self::MISSING]);
    }

    /** Each refusal has the fields of its own case only. */
    public function testTheLoginLimitLooksTheSameForEveryNameWhileTheDirectoryIsDown(): void
    {
        $this->useDirectory($this->directory->serve($this->directory->expiredCertificate()));

        foreach ([self::EXISTING, self::MISSING] as $name) {
            for ($attempt = 1; $attempt <= 5; ++$attempt) {
                self::assertStringEndsWith(',"passwordLoginUnavailable":true}', $this->programAnswer($name, 'test123'));
            }

            $expected = '{"ok":false,"error":"Too many failed login attempts, please try again in 1 minute.","retryAfterMinutes":1}';
            self::assertSame($expected, $this->programAnswer($name, 'test123'), $name);
            self::assertSame($expected, $this->jsonAnswer($name, 'test123'), $name);
        }
    }

    private function assertOneAnswer(string $language, string $text): void
    {
        $this->client->setServerParameter('HTTP_ACCEPT_LANGUAGE', $language);
        $pages = [];
        foreach ([self::EXISTING, self::MISSING, self::LOCAL] as $name) {
            self::assertSame(self::GENERAL_ANSWER, $this->jsonAnswer($name, 'wrong password'), $name);
            self::assertSame(self::GENERAL_ANSWER, $this->programAnswer($name, 'wrong password'), $name);
            $pages[$name] = $this->page($name, 'wrong password');
        }

        self::assertStringContainsString('<p class="form-status is-error" role="alert">' . $text . '</p>', $pages[self::EXISTING]);
        self::assertSame($pages[self::EXISTING], $pages[self::MISSING]);
        self::assertSame($pages[self::EXISTING], $pages[self::LOCAL]);
    }

    /** Starts a kernel whose LDAP server is the TLS end at the port. */
    private function useDirectory(int $port): void
    {
        $this->useSettings([
            'LDAP_HOST' => TlsDirectory::host(),
            'LDAP_PORT' => (string) $port,
            'LDAP_USESSL' => 'true',
            'LDAP_TLS_CA_FILE' => $this->directory->caFile(),
            'LDAP_TLS_SKIP_VERIFY' => 'false',
        ]);
    }

    /**
     * Starts a kernel with these variables and gives one account a local password.
     *
     * @param array<string, string> $settings
     */
    private function useSettings(array $settings): void
    {
        $this->removeEnvironmentVariables(array_keys($settings));
        foreach ($settings as $name => $value) {
            $_ENV[$name] = $value;
        }

        self::ensureKernelShutdown();
        parent::setUp();
        // A new kernel for the next request would roll the password back.
        $this->client->disableReboot();
        $this->setStoredPassword(self::LOCAL_ID, password_hash(self::LOCAL_LOGIN, PASSWORD_DEFAULT));

        $this->postLogin(self::LOCAL_LOGIN, self::LOCAL);
        $this->assertStatusCode(200);
    }

    /** The answer to the web interface. */
    private function jsonAnswer(string $username, string $password): string
    {
        $this->client->getCookieJar()->clear();
        $this->postLogin($password, $username);

        return $this->refusal();
    }

    /** The answer to a program that names JSON, without X-Requested-With. */
    private function programAnswer(string $username, string $password): string
    {
        $this->client->getCookieJar()->clear();
        $this->postLoginAccepting('application/json', $password, username: $username);

        return $this->refusal();
    }

    private function refusal(): string
    {
        $this->assertStatusCode(401);
        self::assertSame('Bearer realm="TimeTracker"', $this->client->getResponse()->headers->get('WWW-Authenticate'));

        return (string) $this->client->getResponse()->getContent();
    }

    /** The page after a login without JavaScript, without what differs in every request. */
    private function page(string $username, string $password): string
    {
        $this->client->getCookieJar()->clear();
        $this->client->request(Request::METHOD_GET, '/login');
        $this->client->submitForm('form-submit', ['_username' => $username, '_password' => $password]);
        $this->assertStatusCode(302);
        $this->client->followRedirect();

        $content = (string) $this->client->getResponse()->getContent();

        return (string) preg_replace('/nonce="[^"]*"/', 'nonce=""', str_replace($username, 'NAME', $content));
    }
}
