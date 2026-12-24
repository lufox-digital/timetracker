<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Config;

use App\Service\Oauth\ClientRegistry;
use App\Service\Oauth\OAuthServer;
use App\Service\Oauth\TokenStore;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

use function dirname;

/**
 * Refused OAuth clients and reused tokens are notices and warnings (ADR-030). The
 * main handler drops those, so they need a channel and a handler of their own.
 *
 * @internal
 *
 * @coversNothing
 */
final class OAuthLogHandlerTest extends TestCase
{
    #[TestWith(['prod'])]
    #[TestWith(['profiling'])]
    public function testRefusalsReachTheLog(string $environment): void
    {
        $config = dirname(__DIR__, 2) . '/config';
        /** @var array{monolog: array{handlers: array<string, array{level?: string, channels?: list<string>}>}} $monolog */
        $monolog = Yaml::parseFile($config . '/packages/' . $environment . '/monolog.yaml');
        self::assertSame('notice', $monolog['monolog']['handlers']['oauth']['level'] ?? null);
        self::assertSame(['oauth'], $monolog['monolog']['handlers']['oauth']['channels'] ?? null);

        /** @var array{services: array<string, array{tags?: list<array{name: string, channel?: string}>}|string|null>} $services */
        $services = Yaml::parseFile($config . '/services.yaml', Yaml::PARSE_CUSTOM_TAGS);
        foreach ([ClientRegistry::class, OAuthServer::class, TokenStore::class] as $service) {
            $definition = $services['services'][$service] ?? null;
            self::assertIsArray($definition);
            self::assertSame([['name' => 'monolog.logger', 'channel' => 'oauth']], $definition['tags'] ?? null);
        }
    }
}
