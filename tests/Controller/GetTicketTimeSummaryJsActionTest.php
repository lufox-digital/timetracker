<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use App\Controller\Default\GetTicketTimeSummaryJsAction;
use App\Exception\UserscriptUnavailableException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\AccessMapInterface;
use Tests\AbstractWebTestCase;

use function dirname;

/**
 * The userscript for Jira Cloud is served with the address of this installation.
 *
 * @internal
 *
 * @coversNothing
 */
final class GetTicketTimeSummaryJsActionTest extends AbstractWebTestCase
{
    private const string SCRIPT_FILE = '/public/scripts/timeSummaryForJira.js';

    /** @var array<mixed> */
    private array $envBackup = [];

    #[Override]
    protected function setUp(): void
    {
        $this->envBackup = $_ENV;
        $_ENV['WEBAUTHN_ALLOWED_ORIGINS'] = 'https://tt.example.com, https://tt.example.org:8443, https://tt.example.net, http://both.example.com, https://both.example.com, https://port.example.com:443';
        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function scriptPaths(): iterable
    {
        yield 'path of version 4' => ['/scripts/timeSummaryForJira'];
        yield 'path that a script manager recognises' => ['/scripts/timeSummaryForJira.user.js'];
    }

    #[DataProvider('scriptPaths')]
    public function testServesTheUserScriptAsJavaScript(string $path): void
    {
        $this->client->request(Request::METHOD_GET, 'https://tt.example.com' . $path);

        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/javascript; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertStringStartsWith('// ==UserScript==', (string) $response->getContent());
    }

    /** A script manager replaces an installed script by its name and namespace. */
    public function testKeepsTheIdentityOfTheInstalledScript(): void
    {
        $this->client->request(Request::METHOD_GET, '/scripts/timeSummaryForJira.user.js');

        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString("\n// @name     Timetracker times in JIRA Cloud\n", $body);
        self::assertStringNotContainsString('@namespace', $body);
    }

    /** Greasemonkey knows GM.xmlHttpRequest, the other managers know GM_xmlhttpRequest too. */
    public function testRunsOnJiraCloudAndMayAskTheScriptManager(): void
    {
        $this->client->request(Request::METHOD_GET, '/scripts/timeSummaryForJira.user.js');

        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString("\n// @match    https://*.atlassian.net/*\n", $body);
        self::assertStringContainsString("\n// @grant    GM.xmlHttpRequest\n", $body);
        self::assertStringContainsString("\n// @grant    GM_xmlhttpRequest\n", $body);
    }

    #[DataProvider('requestedAddresses')]
    public function testCarriesOnlyAConfiguredAddress(string $requested, string $address, string $host): void
    {
        $this->client->request(Request::METHOD_GET, $requested . '/scripts/timeSummaryForJira.user.js');

        // The answer is the file with the address and the host, and nothing else of the request.
        $expected = str_replace(
            ["'https://timetracker/'", '// @connect  timetracker'],
            ['"' . $address . '"', '// @connect  ' . $host],
            (string) file_get_contents(dirname(__DIR__, 2) . self::SCRIPT_FILE),
        );
        self::assertSame($expected, $this->client->getResponse()->getContent());
        self::assertStringContainsString('"' . $address . '"', $expected);
        self::assertStringContainsString("\n// @connect  " . $host . "\n", $expected);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function requestedAddresses(): iterable
    {
        yield 'first address' => ['https://tt.example.com', 'https://tt.example.com/', 'tt.example.com'];
        yield 'second address, with a port' => ['https://tt.example.org:8443', 'https://tt.example.org:8443/', 'tt.example.org'];
        yield 'foreign Host header' => ['https://attacker.example', 'https://tt.example.com/', 'tt.example.com'];
        yield 'http behind a proxy that is not trusted' => ['http://tt.example.net', 'https://tt.example.net/', 'tt.example.net'];
        yield 'http behind a proxy that is not trusted, with a port' => ['http://tt.example.org:8443', 'https://tt.example.org:8443/', 'tt.example.org'];
        yield 'listed host with another port' => ['https://tt.example.org', 'https://tt.example.com/', 'tt.example.com'];
        yield 'host listed with both schemes' => ['http://both.example.com', 'https://both.example.com/', 'both.example.com'];
        yield 'host listed with the default port' => ['https://port.example.com', 'https://port.example.com/', 'port.example.com'];
    }

    /** A script manager downloads the script without the session cookie. */
    #[DataProvider('scriptPaths')]
    public function testNeedsNoLogin(string $path): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request(Request::METHOD_GET, $path);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testLookAlikePathStaysClosed(): void
    {
        $accessMap = self::getContainer()->get('security.access_map');
        self::assertInstanceOf(AccessMapInterface::class, $accessMap);

        self::assertSame(['PUBLIC_ACCESS'], $accessMap->getPatterns(Request::create('/scripts/timeSummaryForJira.user.js'))[0]);
        self::assertSame(['IS_AUTHENTICATED_REMEMBERED'], $accessMap->getPatterns(Request::create('/scripts/timeSummaryForJira.bak'))[0]);
    }

    #[DataProvider('unusableOrigins')]
    public function testRefusesAnAddressThatIsNoOrigin(string $origin): void
    {
        $this->expectException(UserscriptUnavailableException::class);
        $this->expectExceptionMessageIsOrContains('WEBAUTHN_ALLOWED_ORIGINS');

        new GetTicketTimeSummaryJsAction(dirname(__DIR__, 2) . self::SCRIPT_FILE, [$origin])(Request::create('https://tt.example.com/'));
    }

    /** @return iterable<string, array{string}> */
    public static function unusableOrigins(): iterable
    {
        yield 'not configured' => [''];
        yield 'line break' => ["https://tt.example.com\n// @require https://attacker.example/x.js"];
        yield 'line break at the end' => ["https://tt.example.com\n"];
        yield 'quote' => ['https://tt.example.com";alert(1);"'];
        yield 'wildcard' => ['https://*.example.com'];
        yield 'other scheme' => ['javascript://tt.example.com'];
    }

    /** The passkeys read scheme, host and port of an entry and ignore the rest, so the script does too. */
    #[DataProvider('readableEntries')]
    public function testReadsAnEntryAsThePasskeysDo(string $entry): void
    {
        $action = new GetTicketTimeSummaryJsAction(dirname(__DIR__, 2) . self::SCRIPT_FILE, [$entry, 'https://old.example.org']);

        self::assertStringContainsString('"https://tt.example.com/"', (string) $action(Request::create('https://tt.example.com/'))->getContent());
    }

    /** @return iterable<string, array{string}> */
    public static function readableEntries(): iterable
    {
        yield 'trailing slash' => ['https://tt.example.com/'];
        yield 'path' => ['https://tt.example.com/ui/'];
        yield 'no scheme' => ['tt.example.com'];
        yield 'upper case' => ['HTTPS://TT.example.com'];
    }

    public function testSkipsAnEntryThatIsNoWebAddress(): void
    {
        $action = new GetTicketTimeSummaryJsAction(dirname(__DIR__, 2) . self::SCRIPT_FILE, ['android:apk-key-hash:c2hhMjU2', 'https://tt.example.com']);

        self::assertStringContainsString('"https://tt.example.com/"', (string) $action(Request::create('https://tt.example.com/'))->getContent());
    }

    #[DataProvider('unreadableEntries')]
    public function testRefusesAnUnreadableEntryInsteadOfUsingTheNextOne(string $entry): void
    {
        $this->expectException(UserscriptUnavailableException::class);
        $this->expectExceptionMessageIsOrContains('WEBAUTHN_ALLOWED_ORIGINS');

        new GetTicketTimeSummaryJsAction(dirname(__DIR__, 2) . self::SCRIPT_FILE, [$entry, 'https://old.example.org'])(Request::create('https://tt.example.com/'));
    }

    public function testRefusesAnUnreadableEntryBehindTheRequestedAddress(): void
    {
        $this->expectException(UserscriptUnavailableException::class);
        $this->expectExceptionMessageIsOrContains('WEBAUTHN_ALLOWED_ORIGINS');

        new GetTicketTimeSummaryJsAction(dirname(__DIR__, 2) . self::SCRIPT_FILE, ['https://tt.example.com', 'https://*.example.com'])(Request::create('https://tt.example.com/'));
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableEntries(): iterable
    {
        yield 'wildcard' => ['https://*.example.com'];
        yield 'no slashes' => ['https:tt.example.com'];
        yield 'empty label' => ['https://tt..example.com'];
        yield 'port out of range' => ['https://tt.example.com:99999'];
        yield 'short IPv4 address' => ['https://127.1'];
        yield 'incomplete IPv6 address' => ['https://[1:2]'];
        yield 'line break' => ["https://tt.example.com\n// @require https://attacker.example/x.js"];
    }

    /** The .env of the repository lists http://localhost, which is no address for other computers. */
    #[DataProvider('localOrigins')]
    public function testRefusesALocalAddressForAnotherRequest(string $origin, string $requested): void
    {
        $this->expectException(UserscriptUnavailableException::class);
        $this->expectExceptionMessageIsOrContains('WEBAUTHN_ALLOWED_ORIGINS');

        new GetTicketTimeSummaryJsAction(dirname(__DIR__, 2) . self::SCRIPT_FILE, [$origin])(Request::create($requested));
    }

    /** @return iterable<string, array{string, string}> */
    public static function localOrigins(): iterable
    {
        yield 'another host' => ['http://localhost', 'https://tt.example.com/'];
        yield 'another port' => ['http://localhost', 'http://localhost:8765/'];
        yield 'name below localhost' => ['http://tt.localhost', 'https://tt.example.com/'];
        yield 'IPv4' => ['http://127.0.0.1:8765', 'https://tt.example.com/'];
        yield 'IPv6' => ['http://[::1]:8765', 'https://tt.example.com/'];
        yield 'localhost with a dot at the end' => ['https://localhost.', 'https://tt.example.com/'];
        yield 'IPv6, written in full' => ['http://[0:0:0:0:0:0:0:1]:8765', 'https://tt.example.com/'];
    }

    public function testServesALocalAddressToARequestForIt(): void
    {
        $action = new GetTicketTimeSummaryJsAction(dirname(__DIR__, 2) . self::SCRIPT_FILE, ['http://localhost:8765']);

        self::assertStringContainsString('"http://localhost:8765/"', (string) $action(Request::create('http://localhost:8765/'))->getContent());
    }

    public function testSkipsALocalAddressForAnotherRequest(): void
    {
        $action = new GetTicketTimeSummaryJsAction(dirname(__DIR__, 2) . self::SCRIPT_FILE, ['http://localhost', 'https://tt.example.com']);

        self::assertStringContainsString('"https://tt.example.com/"', (string) $action(Request::create('https://attacker.example/'))->getContent());
    }

    /** An outdated volume with public/ keeps the script of an older version. */
    #[DataProvider('unusableScripts')]
    public function testRefusesAScriptWithoutTheLinesToReplace(string $script): void
    {
        $file = sys_get_temp_dir() . '/userscript-' . bin2hex(random_bytes(6)) . '.js';
        file_put_contents($file, $script);

        try {
            $this->expectException(UserscriptUnavailableException::class);
            $this->expectExceptionMessageIsOrContains('does not belong to this version');
            new GetTicketTimeSummaryJsAction($file, ['https://tt.example.com'])(Request::create('/'));
        } finally {
            unlink($file);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function unusableScripts(): iterable
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . self::SCRIPT_FILE);

        yield 'empty file' => [''];
        yield 'no address to replace' => [str_replace("'https://timetracker/'", "'https://tt.example.com/'", $script)];
        yield 'no @connect line to replace' => [str_replace("// @connect  timetracker\n", '', $script)];
    }

    public function testRefusesAMissingScript(): void
    {
        $this->expectException(UserscriptUnavailableException::class);
        $this->expectExceptionMessageIsOrContains('is missing');

        new GetTicketTimeSummaryJsAction(__DIR__ . '/no-such-file.js', ['https://tt.example.com'])(Request::create('/'));
    }

    /** The script manager sends the request of the script, so no page of another origin needs access. */
    public function testTicketTimeSummarySendsNoCorsHeader(): void
    {
        $this->client->request(Request::METHOD_GET, '/getTicketTimeSummary/TIM-1', server: ['HTTP_ORIGIN' => 'https://example.atlassian.net']);

        self::assertNull($this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));
    }
}
