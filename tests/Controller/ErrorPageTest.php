<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Translation\TranslatorBagInterface;

use function sprintf;

/**
 * An unknown URL outside /ui/ answers with the app's own error page, not with
 * the runtime's bare "Oops! An Error Occurred" page. Debug off, as in
 * production: with debug on, Symfony shows its exception page instead.
 *
 * The pages are written in the request's locale, which also sets their
 * lang attribute (WCAG 3.1.1). A request without a user takes the browser's
 * Accept-Language; the requests below send German unless a test says
 * otherwise. Without the header the configured default applies, de in the
 * test environment.
 *
 * @internal
 */
final class ErrorPageTest extends WebTestCase
{
    /**
     * Texts on the error pages, all translated in every shipped catalogue.
     */
    private const array TEXTS = [
        'Page Not Found',
        'Error %code%',
        'The page you requested does not exist or has moved.',
        'Something went wrong on our side. Please try again later.',
        'Access Denied',
        "You don't have permission to access this page.",
        'Go to Homepage',
        'Logout',
    ];

    private const array GERMAN_BROWSER = ['HTTP_ACCEPT' => 'text/html', 'HTTP_ACCEPT_LANGUAGE' => 'de-DE,de;q=0.9,en;q=0.8'];

    public function testAnUnknownUrlRendersTheBrandedNotFoundPage(): void
    {
        $client = self::createClient(['debug' => false]);
        $client->request('GET', '/does-not-exist', server: self::GERMAN_BROWSER);

        self::assertResponseStatusCodeSame(404);
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('<html lang="de">', $html);
        self::assertStringContainsString('<title>Seite nicht gefunden - TimeTracker</title>', $html);
        self::assertMatchesRegularExpression('#<h1 class="error-header">\s*Seite nicht gefunden\s*</h1>#', $html);
        self::assertStringContainsString('Die angeforderte Seite existiert nicht oder wurde verschoben.', $html);
        self::assertStringContainsString('>Zur Startseite</a>', $html);
        self::assertStringNotContainsString('Page Not Found', $html);
        self::assertStringContainsString('<main class="error-container">', $html);
        self::assertStringNotContainsString('Oops! An Error Occurred', $html);
    }

    /**
     * An exception thrown while a request runs ends in the generic error page
     * with status 500, as production serves it: translated, without the
     * exception message, and with its inline style nonced by the policy the
     * response carries (style-src has no 'unsafe-inline').
     */
    public function testAnUncaughtExceptionRendersTheGenericErrorPage(): void
    {
        $client = self::createClient(['debug' => false]);
        $client->getContainer()->get('event_dispatcher')->addListener(
            KernelEvents::REQUEST,
            static function (RequestEvent $event): void {
                // Only the main request: the error page renders in a sub-request.
                if ($event->isMainRequest()) {
                    throw new RuntimeException('internal detail SQLSTATE[HY000]');
                }
            },
        );

        $client->request('GET', '/login', server: self::GERMAN_BROWSER);

        self::assertResponseStatusCodeSame(500);
        $response = $client->getResponse();
        $html = (string) $response->getContent();
        self::assertStringContainsString('<html lang="de">', $html);
        self::assertStringContainsString('<title>Fehler 500 - TimeTracker</title>', $html);
        self::assertMatchesRegularExpression('#<h1 class="error-header">\s*Fehler 500\s*</h1>#', $html);
        self::assertStringContainsString('Bei uns ist etwas schiefgegangen. Bitte später erneut versuchen.', $html);
        self::assertStringContainsString('>Zur Startseite</a>', $html);
        self::assertStringNotContainsString('internal detail', $html);
        self::assertStringNotContainsString('SQLSTATE', $html);
        self::assertStringNotContainsString('Oops! An Error Occurred', $html);

        $policy = (string) $response->headers->get('Content-Security-Policy');
        self::assertSame(1, preg_match("/style-src [^;]*'nonce-([A-Za-z0-9+\/=]+)'/", $policy, $match), $policy);
        self::assertStringNotContainsString("'unsafe-inline'", $policy);
        self::assertStringContainsString(sprintf('<style nonce="%s">', $match[1]), $html);
    }

    /**
     * The 403 page prints no exception message: it comes from the security
     * layer (here the CSRF check) and is not written for visitors.
     */
    public function testTheAccessDeniedPagePrintsNoExceptionMessage(): void
    {
        $client = self::createClient(['debug' => false]);
        $client->request('GET', '/logout', server: self::GERMAN_BROWSER);

        self::assertResponseStatusCodeSame(403);
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('<html lang="de">', $html);
        self::assertStringContainsString('<title>Zugriff verweigert - TimeTracker</title>', $html);
        self::assertStringContainsString('Keine Berechtigung, diese Seite aufzurufen.', $html);
        self::assertStringContainsString('>Zur Startseite</a>', $html);
        self::assertStringContainsString('>Abmelden</a>', $html);
        self::assertStringNotContainsString('Invalid CSRF token', $html);
    }

    /**
     * Without a login, the 404 page follows the browser: an English browser
     * gets the English page, and a browser without Accept-Language gets the
     * configured default (de here).
     */
    public function testTheNotFoundPageFollowsTheBrowserLanguage(): void
    {
        $client = self::createClient(['debug' => false]);
        $client->request('GET', '/does-not-exist', server: ['HTTP_ACCEPT' => 'text/html', 'HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9']);

        self::assertResponseStatusCodeSame(404);
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('<html lang="en">', $html);
        self::assertStringContainsString('<title>Page Not Found - TimeTracker</title>', $html);
        self::assertContains('Accept-Language', $client->getResponse()->getVary());

        $client->setServerParameter('HTTP_ACCEPT_LANGUAGE', '');
        $client->request('GET', '/does-not-exist', server: ['HTTP_ACCEPT' => 'text/html']);

        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('<html lang="de">', (string) $client->getResponse()->getContent());
    }

    /**
     * Another request locale switches the lang attribute and every text
     * together, including the status code of a page without a template of
     * its own.
     */
    public function testTheErrorPageFollowsAnEnglishRequestLocale(): void
    {
        self::bootKernel(['debug' => false]);
        $container = self::getContainer();

        $request = Request::create('/does-not-exist');
        $request->setLocale('en');
        $container->get('request_stack')->push($request);
        $container->get(LocaleSwitcher::class)->setLocale('en');

        $html = $container->get('twig')->render('bundles/TwigBundle/Exception/error.html.twig', ['status_code' => 500]);

        self::assertStringContainsString('<html lang="en">', $html);
        self::assertStringContainsString('<title>Error 500 - TimeTracker</title>', $html);
        self::assertStringContainsString('Something went wrong on our side. Please try again later.', $html);
        self::assertStringContainsString('>Go to Homepage</a>', $html);
    }

    /**
     * The test environment falls back to de, so a text missing from a
     * catalogue would still render; ask each catalogue directly.
     */
    #[DataProvider('provideLocales')]
    public function testEveryCatalogueTranslatesTheErrorPageTexts(string $locale): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get('translator');
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);
        $catalogue = $translator->getCatalogue($locale);

        foreach (self::TEXTS as $text) {
            self::assertTrue($catalogue->defines($text), sprintf('messages.%s.yml lacks "%s"', $locale, $text));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideLocales(): iterable
    {
        foreach (['de', 'en', 'es', 'fr', 'ru'] as $locale) {
            yield $locale => [$locale];
        }
    }
}
