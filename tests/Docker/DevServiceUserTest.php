<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Docker;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

use function explode;
use function file_get_contents;
use function preg_match;
use function str_starts_with;

/**
 * app-dev bind-mounts the checkout, so whatever it writes there must belong to
 * the host user who started it, or the checkout cannot be removed without root
 * (#1166).
 *
 * @internal
 */
#[CoversNothing]
final class DevServiceUserTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    public function testAppDevRunsAsTheHostUser(): void
    {
        self::assertSame('${UID:-1000}:${GID:-1000}', $this->appDev()['user'] ?? null);
    }

    /**
     * Bash sets UID without exporting it and does not set GID at all, so
     * compose would see neither without the Makefile exporting them.
     */
    public function testMakefileExportsTheHostIds(): void
    {
        $makefile = $this->read(self::ROOT . '/Makefile');

        self::assertSame(1, preg_match('/^export UID\b/m', $makefile), 'Makefile does not export UID');
        self::assertSame(1, preg_match('/^export GID\b/m', $makefile), 'Makefile does not export GID');
    }

    /**
     * A host uid has no passwd entry in the image, so HOME would be /, where
     * composer, bun and npm cannot write their caches.
     */
    public function testAppDevHasAWritableHome(): void
    {
        $environment = $this->appDev()['environment'] ?? null;
        self::assertIsArray($environment);

        self::assertContains('HOME=/tmp', $environment);
    }

    /**
     * The daemon creates a missing bind source as root before the container
     * starts, whatever user the service runs as. A second mount of a path
     * below the checkout adds nothing to the checkout mount and turns a
     * missing var/cache into a root-owned directory.
     */
    public function testAppDevMountsNothingBelowTheCheckoutSeparately(): void
    {
        $volumes = $this->appDev()['volumes'] ?? null;
        self::assertIsArray($volumes);

        $nested = [];
        foreach ($volumes as $volume) {
            self::assertIsString($volume);
            $source = explode(':', $volume, 2)[0];
            if (str_starts_with($source, './')) {
                $nested[] = $volume;
            }
        }

        self::assertContains('.:/var/www/html', $volumes);
        self::assertSame(['./docker/php/test.ini:/usr/local/etc/php/conf.d/99-test.ini:ro'], $nested);
    }

    /**
     * @return array<mixed>
     */
    private function appDev(): array
    {
        $compose = Yaml::parse($this->read(self::ROOT . '/compose.yml'));
        self::assertIsArray($compose);
        self::assertIsArray($compose['services'] ?? null);
        $service = $compose['services']['app-dev'] ?? null;
        self::assertIsArray($service);

        return $service;
    }

    private function read(string $path): string
    {
        $content = file_get_contents($path);
        self::assertIsString($content, $path);

        return $content;
    }
}
