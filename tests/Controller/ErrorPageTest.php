<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Translation\TranslatorBagInterface;

use function sprintf;

/**
 * An unknown URL outside /ui/ answers with the app's own error page, not with
 * the runtime's bare "Oops! An Error Occurred" page. Debug off, as in
 * production: with debug on, Symfony shows its exception page instead.
 *
 * The pages are written in the request's locale, which also sets their
 * lang attribute (WCAG 3.1.1). A request without a user carries the
 * configured default locale, de in the test environment.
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

    public function testAnUnknownUrlRendersTheBrandedNotFoundPage(): void
    {
        $client = self::createClient(['debug' => false]);
        $client->request('GET', '/does-not-exist', server: ['HTTP_ACCEPT' => 'text/html']);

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
     * The 403 page prints no exception message: it comes from the security
     * layer (here the CSRF check) and is not written for visitors.
     */
    public function testTheAccessDeniedPagePrintsNoExceptionMessage(): void
    {
        $client = self::createClient(['debug' => false]);
        $client->request('GET', '/logout', server: ['HTTP_ACCEPT' => 'text/html']);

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
