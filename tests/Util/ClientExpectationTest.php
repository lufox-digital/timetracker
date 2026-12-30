<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Util;

use App\Util\ClientExpectation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[CoversClass(ClientExpectation::class)]
final class ClientExpectationTest extends TestCase
{
    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('requestProvider')]
    public function testIsPage(array $headers, string $route, bool $expected): void
    {
        $request = Request::create('/any');
        // Request::create() asks for text/html like a browser. Each case names its own headers.
        $request->headers->remove('Accept');
        $request->headers->add($headers);
        $request->attributes->set('_route', $route);

        self::assertSame($expected, ClientExpectation::isPage($request));
    }

    /**
     * @return iterable<string, array{array<string, string>, string, bool}>
     */
    public static function requestProvider(): iterable
    {
        $browser = 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8';

        yield 'fetch of the login form' => [['X-Requested-With' => 'XMLHttpRequest'], '_start', false];
        yield 'fetch of the login form that takes html' => [['X-Requested-With' => 'XMLHttpRequest', 'Accept' => $browser], '_start', false];
        yield 'json accepted' => [['Accept' => 'application/json'], '_start', false];
        yield 'json type with a suffix accepted' => [['Accept' => 'application/problem+json'], '_start', false];
        yield 'json accepted beside html' => [['Accept' => 'application/json, text/html'], '_start', false];
        yield 'header value in capitals' => [['Accept' => 'Application/JSON'], '_start', false];
        yield 'browser opens a data address' => [['Accept' => $browser], '_getUsers_attr', true];
        yield 'browser posts a form' => [['Accept' => $browser, 'Content-Type' => 'application/x-www-form-urlencoded'], '_getUsers_attr', true];
        yield 'html accepted and json sent' => [['Accept' => 'text/html', 'Content-Type' => 'application/json'], '_getUsers_attr', true];
        yield 'json sent without a preference' => [['Accept' => '*/*', 'Content-Type' => 'application/json'], '_start', false];
        yield 'any type, page' => [['Accept' => '*/*'], 'ui_spa', true];
        yield 'any type, data' => [['Accept' => '*/*'], '_getUsers_attr', false];
        yield 'any type, login form' => [['Accept' => '*/*', 'Content-Type' => 'application/x-www-form-urlencoded'], '_login', true];
        yield 'any type, older address of the login form' => [['Accept' => '*/*'], 'login_check', true];
        yield 'json accepted, login form' => [['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'], '_login', false];
        yield 'no header, page' => [[], '_start', true];
        yield 'no header, data' => [[], '_getUsers_attr', false];
        yield 'other type accepted, data' => [['Accept' => 'text/csv'], '_export_attr', false];
    }
}
