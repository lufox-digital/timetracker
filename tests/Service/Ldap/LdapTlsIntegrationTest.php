<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Ldap;

use App\Exception\Ldap\LdapAuthenticationException;
use App\Exception\Ldap\LdapConnectionException;
use App\Service\Ldap\LdapClientService;
use App\Service\Ldap\LdapTlsOptions;
use App\Service\Ldap\ModernLdapService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Tests\Fixtures\Ldap\TlsDirectory;

use function dirname;
use function file_put_contents;
use function getenv;
use function ldap_escape;
use function print_r;
use function sprintf;
use function stream_get_contents;
use function var_export;

use const PHP_BINARY;

/**
 * Logins against the ldap-dev directory over TLS, with certificates made here.
 *
 * @internal
 */
#[CoversClass(LdapClientService::class)]
#[CoversClass(LdapTlsOptions::class)]
#[CoversClass(ModernLdapService::class)]
#[RequiresPhpExtension('ldap')]
#[RequiresPhpExtension('openssl')]
final class LdapTlsIntegrationTest extends TestCase
{
    private const string REFUSED = 'LDAP: The certificate of the LDAP server was refused.';

    private const string UNCHECKED = 'LDAP: The certificate of the LDAP server is not checked.';

    private const string BROKEN_PEM = "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n";

    private TlsDirectory $directory;

    private BufferingLogger $logger;

    protected function setUp(): void
    {
        $this->directory = new TlsDirectory();
        $this->logger = new BufferingLogger();
    }

    protected function tearDown(): void
    {
        $this->directory->stop();
        $this->logger->cleanLogs();
    }

    public function testACertificateOfTheConfiguredCaIsAccepted(): void
    {
        $port = $this->directory->serve($this->directory->certificate());

        $this->client($port, $this->directory->caFile())->login();

        self::assertSame([], $this->problems());
    }

    public function testAnUnknownCaIsRefusedWithoutAnySetting(): void
    {
        $port = $this->directory->serve($this->directory->certificate());

        $this->assertRefused($this->client($port), 'certificate verify failed');
    }

    #[DataProvider('otherCaProvider')]
    public function testACertificateOfAnotherCaIsRefused(string $caName, string $reason): void
    {
        $other = new TlsDirectory($caName);

        try {
            $port = $other->serve($other->certificate());
            $this->assertRefused($this->client($port, $this->directory->caFile()), $reason);
        } finally {
            $other->stop();
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function otherCaProvider(): iterable
    {
        yield 'another name' => ['Other CA', 'certificate verify failed'];
        yield 'the same name with another key' => ['Test CA', 'signature failure'];
    }

    public function testAFailedHandshakeIsNoCertificateProblem(): void
    {
        $port = $this->directory->serve('');

        try {
            $this->client($port, $this->directory->caFile())->login();
            self::fail('A server without TLS must be refused.');
        } catch (LdapConnectionException $exception) {
            self::assertStringContainsString('SSL routines', $exception->getMessage());
            self::assertSame([[LogLevel::ERROR, 'LDAP: Read-only bind failed']], $this->problems());
        }
    }

    public function testACertificateForAnotherHostIsRefused(): void
    {
        $port = $this->directory->serve($this->directory->certificateOfAnotherHost());

        $this->assertRefused($this->client($port, $this->directory->caFile()), 'hostname does not match');
    }

    public function testAnExpiredCertificateIsRefused(): void
    {
        $port = $this->directory->serve($this->directory->expiredCertificate());

        $this->assertRefused($this->client($port, $this->directory->caFile()), 'certificate has expired');
    }

    /**
     * The user's own bind opens a second connection, which can meet another
     * server. Its failure is a refusal of the credentials; the log names the cause.
     *
     * @param 'expired certificate'|'no TLS'|'busy'|'unavailable'|'unwilling' $failure
     */
    #[DataProvider('secondConnectionProvider')]
    public function testAFailedSecondConnectionRefusesTheCredentials(string $failure, string $reason, bool $isCertificate): void
    {
        $client = $this->client($this->directory->serveWithAFailingSecondConnection($failure), $this->directory->caFile());

        try {
            $client->login();
            self::fail('The second connection must fail.');
        } catch (LdapAuthenticationException $exception) {
            self::assertStringContainsString($reason, $exception->getMessage());
        }

        $expected = [[LogLevel::ERROR, 'LDAP: User bind failed.']];
        if ($isCertificate) {
            $expected[] = [LogLevel::ERROR, self::REFUSED];
        }

        self::assertSame($expected, $this->problems());
    }

    public function testARefusedPasswordIsNoCertificateProblem(): void
    {
        $port = $this->directory->serve($this->directory->certificate());
        $client = $this->client($port, $this->directory->caFile());

        try {
            new ReflectionMethod($client, 'verifyPassword')->invoke($client, ['dn' => ['uid=certificate,ou=users,dc=dev,dc=local']]);
            self::fail('The password must be refused.');
        } catch (LdapAuthenticationException $exception) {
            self::assertSame(49, $exception->getCode());
        }

        self::assertSame([[LogLevel::WARNING, 'LDAP: User bind failed.']], $this->problems());
    }

    /**
     * @return iterable<string, array{'expired certificate'|'no TLS'|'busy'|'unavailable'|'unwilling', string, bool}>
     */
    public static function secondConnectionProvider(): iterable
    {
        yield 'refused certificate' => ['expired certificate', 'certificate has expired', true];
        yield 'failed handshake' => ['no TLS', 'SSL routines', false];
        yield 'busy' => ['busy', '0x33', false];
        yield 'unavailable' => ['unavailable', '0x34', false];
        yield 'unwilling to perform' => ['unwilling', '0x35', false];
    }

    /** The search runs between the two binds, so the password was not checked yet. */
    public function testAConnectionLostDuringTheSearchIsNoWrongPassword(): void
    {
        $port = $this->directory->serveOneRequestPerConnection($this->directory->certificate());

        try {
            $this->client($port, $this->directory->caFile())->login();
            self::fail('The search must fail.');
        } catch (LdapConnectionException $exception) {
            self::assertSame(81, $exception->getCode());
        }

        self::assertSame([[LogLevel::ERROR, 'LDAP: User search failed.']], $this->problems());
    }

    public function testASearchTheDirectoryRefusesIsNoWrongPassword(): void
    {
        $client = $this->client(389)->setHost('ldap-dev')->setUseSSL(false)->setBaseDn('dc=missing,dc=local');

        try {
            $client->login();
            self::fail('The search must fail.');
        } catch (LdapConnectionException $exception) {
            self::assertStringContainsString('No such object', $exception->getMessage());
            // The filter carries what was typed as the username. Symfony logs the
            // whole chain of exceptions.
            for ($link = $exception; null !== $link; $link = $link->getPrevious()) {
                self::assertStringNotContainsString('uid=', $link->getMessage());
            }
        }

        // The production log writes the debug lines of a request with an error too.
        $logs = print_r($this->logger->cleanLogs(), true);
        self::assertStringContainsString('LDAP: Searching for user', $logs);
        self::assertStringContainsString('LDAP: User search failed.', $logs);
        self::assertStringNotContainsString('uid=', $logs);
        self::assertStringNotContainsString('unittest', $logs);
        self::assertStringNotContainsString(ldap_escape('unittest'), $logs);
    }

    public function testTheCheckCanBeSwitchedOffWithAWarning(): void
    {
        $port = $this->directory->serve($this->directory->expiredCertificate());

        $this->client($port, skipVerify: true)->login();

        self::assertSame([[LogLevel::WARNING, self::UNCHECKED]], $this->problems());
    }

    /** libldap keeps its options for the life of the process, such as a PHP-FPM worker. */
    public function testTheOptionsOfAnEarlierConnectionDoNotStay(): void
    {
        $port = $this->directory->serve($this->directory->certificate());

        $this->client($port, skipVerify: true)->login();
        $this->logger->cleanLogs();
        $this->assertRefused($this->client($port), 'certificate verify failed');
        $this->client($port, $this->directory->caFile())->login();
        $this->assertRefused($this->client($port), 'certificate verify failed');
    }

    /**
     * libldap reads its variables once per process, so each case is a process.
     *
     * @param array<string, string> $environment
     */
    #[DataProvider('environmentProvider')]
    public function testTheSettingsWinOverTheVariablesOfLibldap(array $environment, bool $withCaFile, string $expected): void
    {
        $port = $this->directory->serve($this->directory->certificate());
        $caFile = $this->directory->caFile();
        file_put_contents($caFile . '.conf', sprintf("TLS_REQCERT never\nTLS_CACERT %s\n", $caFile));

        self::assertSame($expected, $this->loginInAProcess($port, $withCaFile ? $caFile : '', str_replace(['CA_FILE', 'CA_DIRECTORY'], [$caFile, dirname($caFile)], $environment)));
    }

    /**
     * @return iterable<string, array{array<string, string>, bool, string}>
     */
    public static function environmentProvider(): iterable
    {
        yield 'the check cannot be switched off' => [['LDAPTLS_REQCERT' => 'never'], false, 'refused'];
        yield 'no CA is added' => [['LDAPTLS_CACERT' => 'CA_FILE'], false, 'refused'];
        yield 'no CA directory is added' => [['LDAPTLS_CACERTDIR' => 'CA_DIRECTORY'], false, 'refused'];
        yield 'no ldap.conf decides' => [['LDAPCONF' => 'CA_FILE.conf'], false, 'refused'];
        yield 'the configured CA is used' => [['LDAPTLS_CACERT' => '/nonexistent.pem'], true, 'accepted'];
    }

    #[DataProvider('unusableCaFileProvider')]
    public function testAnUnusableCaFileStopsTheLogin(?string $content, string $reason): void
    {
        $port = $this->directory->serve($this->directory->certificate());
        $file = $this->directory->caFile() . '.unusable';
        if (null !== $content) {
            file_put_contents($file, $content);
        }

        $this->expectException(LdapConnectionException::class);
        $this->expectExceptionMessageIsOrContains($reason);

        $this->client($port, $file)->login();
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function unusableCaFileProvider(): iterable
    {
        yield 'missing' => [null, 'LDAP_TLS_CA_FILE cannot be read'];
        yield 'not PEM' => ['DER data', 'LDAP_TLS_CA_FILE holds no certificate in PEM format'];
        yield 'broken PEM' => [self::BROKEN_PEM, 'check LDAP_HOST and LDAP_TLS_CA_FILE'];
    }

    /** ldap_connect() fails for both reasons in the same way. */
    public function testAnUnusableHostNameIsNamedAsACause(): void
    {
        $this->expectException(LdapConnectionException::class);
        $this->expectExceptionMessageIsOrContains('check LDAP_HOST and LDAP_TLS_CA_FILE');

        $this->client(636, $this->directory->caFile())->setHost('two names')->login();
    }

    #[TestWith([self::BROKEN_PEM])]
    #[TestWith([null])]
    public function testAnUnusableCaFileAtTheUserBindRefusesTheCredentials(?string $content): void
    {
        $file = $this->directory->caFile() . '.unusable';
        if (null !== $content) {
            file_put_contents($file, $content);
        }

        $client = $this->client(636, $file);

        $this->expectException(LdapAuthenticationException::class);
        $this->expectExceptionMessageIsOrContains('LDAP_TLS_CA_FILE');

        new ReflectionMethod($client, 'verifyPassword')->invoke($client, ['dn' => ['uid=unittest,ou=users,dc=dev,dc=local']]);
    }

    #[TestWith(['/nonexistent.pem', false])]
    #[TestWith(['', true])]
    public function testPlainLdapIgnoresTheTlsSettings(string $caFile, bool $skipVerify): void
    {
        $this->client(389, $caFile, $skipVerify)->setHost('ldap-dev')->setUseSSL(false)->login();

        self::assertSame([], $this->problems());
    }

    public function testModernLdapServiceChecksTheCertificateToo(): void
    {
        $port = $this->directory->serve($this->directory->certificate());

        self::assertTrue($this->modernService($port, $this->directory->caFile())->testConnection());
        self::assertFalse($this->modernService($port, '')->testConnection());
    }

    /**
     * @param array<string, string> $environment
     */
    private function loginInAProcess(int $port, string $caFile, array $environment): string
    {
        $script = sprintf(
            'require "vendor/autoload.php"; $s = new App\Service\Ldap\LdapClientService(); $s->setHost(%s)->setPort(%d)->setUseSSL(true)->setTlsCaFile(%s)->setBaseDn("dc=dev,dc=local")->setReadUser("cn=readuser,dc=dev,dc=local")->setReadPass("readuser")->setUserNameField("uid")->setUserName("unittest")->setUserPass("test123"); try { $s->login(); echo "accepted"; } catch (App\Exception\Ldap\LdapConnectionException) { echo "refused"; }',
            var_export(TlsDirectory::host(), true),
            $port,
            var_export($caFile, true),
        );
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $script], [1 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3), $environment + getenv());
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        return $output;
    }

    private function modernService(int $port, string $caFile): ModernLdapService
    {
        return new ModernLdapService(new ParameterBag([
            'ldap_host' => TlsDirectory::host(),
            'ldap_port' => $port,
            'ldap_readuser' => 'cn=readuser,dc=dev,dc=local',
            'ldap_readpass' => 'readuser',
            'ldap_basedn' => 'dc=dev,dc=local',
            'ldap_usernamefield' => 'uid',
            'ldap_usessl' => true,
            'ldap_tls_ca_file' => $caFile,
            'ldap_tls_skip_verify' => false,
        ]));
    }

    private function client(int $port, string $caFile = '', bool $skipVerify = false): LdapClientService
    {
        return new LdapClientService($this->logger, '/nonexistent')
            ->setHost(TlsDirectory::host())
            ->setPort($port)
            ->setUseSSL(true)
            ->setTlsCaFile($caFile)
            ->setTlsSkipVerify($skipVerify)
            ->setBaseDn('dc=dev,dc=local')
            ->setReadUser('cn=readuser,dc=dev,dc=local')
            ->setReadPass('readuser')
            ->setUserNameField('uid')
            ->setUserName('unittest')
            ->setUserPass('test123');
    }

    private function assertRefused(LdapClientService $client, string $reason): void
    {
        try {
            $client->login();
            self::fail('The certificate must be refused.');
        } catch (LdapConnectionException $exception) {
            self::assertStringContainsString($reason, $exception->getMessage());
            self::assertStringNotContainsString('LDAP_TLS_CA_FILE', $exception->getMessage());
        }

        self::assertContains([LogLevel::ERROR, self::REFUSED], $this->problems());
    }

    /**
     * Level and message of the warnings and errors since the last call.
     *
     * @return list<array{mixed, mixed}>
     */
    private function problems(): array
    {
        $problems = [];
        foreach ($this->logger->cleanLogs() as $log) {
            self::assertIsArray($log);
            if (LogLevel::WARNING === $log[0] || LogLevel::ERROR === $log[0]) {
                $problems[] = [$log[0], $log[1]];
            }
        }

        return $problems;
    }
}
