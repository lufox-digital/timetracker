<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Docker;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function file_get_contents;
use function is_array;
use function json_decode;
use function preg_match;
use function preg_match_all;
use function sort;
use function sprintf;
use function str_replace;
use function substr;
use function trim;

use const JSON_THROW_ON_ERROR;
use const PREG_SET_ORDER;

/**
 * Renovate has no manager for docker-bake.hcl, for the build arguments in
 * compose.yml or for a version inside a run: line. The customManagers in
 * renovate.json find them, and a pin that no pattern matches is never raised.
 *
 * @internal
 */
#[CoversNothing]
final class RenovateCoverageTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    /**
     * The pins of a file, found independently of the patterns in renovate.json.
     *
     * @return iterable<string, array{string, string, int}>
     */
    public static function pinnedFiles(): iterable
    {
        yield 'bake variables' => ['docker-bake.hcl', '/^variable "[A-Z0-9_]+_(?:IMAGE|VERSION)" \{\s*default\s*=\s*"([^"]+)"/m', 6];
        yield 'compose build arguments' => ['compose.yml', '/^\s+[A-Z0-9_]+_(?:IMAGE|VERSION):\s*"([^"]+)"/m', 12];
        yield 'bun in CI' => ['.github/workflows/ci.yml', '/^\s+bun-version:\s*(\S+)/m', 1];
        yield 'semgrep' => ['.github/workflows/semgrep.yml', '/\ssemgrep==(\S+)/', 1];
    }

    #[DataProvider('pinnedFiles')]
    public function testRenovateFindsEveryPin(string $file, string $pinPattern, int $minimum): void
    {
        preg_match_all($pinPattern, $this->read($file), $pins);
        self::assertGreaterThanOrEqual($minimum, count($pins[1]), 'the pattern of this test no longer finds the pins of ' . $file);

        $expected = $pins[1];
        sort($expected);
        $found = array_map($this->pinText(...), $this->renovateMatches($file));
        sort($found);

        self::assertSame($expected, $found);
    }

    /**
     * Bun is one dependency in all three files, so that one pull request raises
     * them together (BunVersionTest and LocalImageTest demand equality).
     */
    public function testBunIsTheSameDependencyInEveryFile(): void
    {
        foreach (['.github/workflows/ci.yml' => 1, 'docker-bake.hcl' => 1, 'compose.yml' => 2] as $file => $count) {
            $bun = array_values(array_filter(
                $this->renovateMatches($file),
                static fn (array $match): bool => 'oven/bun' === $match['depName'],
            ));

            self::assertCount($count, $bun, $file);
            foreach ($bun as $match) {
                self::assertSame('docker', $match['datasource'], $file);
            }
        }
    }

    /**
     * The github-actions manager reads bun-version as the npm package bun. With
     * that view on, a second pull request raises bun in ci.yml only.
     */
    public function testTheNpmViewOfBunInCiIsOff(): void
    {
        $rules = array_values(array_filter(
            $this->renovateConfig('packageRules'),
            static fn (array $rule): bool => ['github-actions'] === ($rule['matchManagers'] ?? null) && ['bun'] === ($rule['matchDepNames'] ?? null),
        ));

        self::assertCount(1, $rules);
        self::assertFalse($rules[0]['enabled'] ?? null);
    }

    /**
     * Composer versioning, the default of the packagist datasource, rejects a
     * pre-release without a hyphen, and Renovate then skips the pin.
     */
    public function testTheXdebugVersioningAcceptsThePinnedVersion(): void
    {
        self::assertSame(1, preg_match('/^variable "XDEBUG_VERSION" \{\s*default\s*=\s*"([^"]+)"/m', $this->read('docker-bake.hcl'), $pin));
        $managers = array_values(array_filter(
            $this->renovateConfig('customManagers'),
            static fn (array $manager): bool => 'xdebug/xdebug' === ($manager['depNameTemplate'] ?? null),
        ));

        self::assertCount(1, $managers);
        $versioning = $this->template($managers[0], 'versioningTemplate');
        self::assertStringStartsWith('regex:', $versioning);
        self::assertMatchesRegularExpression($this->delimit(substr($versioning, 6)), $pin[1]);
    }

    public function testNodeImageHasTheMajorVersionNvmrcNames(): void
    {
        self::assertSame(1, preg_match('/^variable "NODE_BASE_IMAGE" \{\s*default\s*=\s*"node:(\d+)[^"]*"/m', $this->read('docker-bake.hcl'), $image));
        self::assertSame(1, preg_match('/^v?(\d+)/', $this->read('.nvmrc'), $nvmrc));

        self::assertSame($nvmrc[1], $image[1]);
    }

    /**
     * @return list<array<mixed>>
     */
    private function renovateConfig(string $key): array
    {
        $config = json_decode($this->read('renovate.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        $entries = $config[$key] ?? null;
        self::assertIsArray($entries, $key . ' is missing');

        $list = [];
        foreach ($entries as $entry) {
            self::assertIsArray($entry);
            $list[] = $entry;
        }

        return $list;
    }

    /**
     * What the customManagers of renovate.json extract from a file.
     *
     * @return list<array{depName: string, datasource: string, currentValue: string, currentDigest: string}>
     */
    private function renovateMatches(string $file): array
    {
        $content = $this->read($file);
        $found = [];
        foreach ($this->renovateConfig('customManagers') as $manager) {
            foreach ($this->strings($manager, 'managerFilePatterns') as $filePattern) {
                if (1 !== preg_match($this->delimit(trim($filePattern, '/')), $file)) {
                    continue;
                }

                foreach ($this->strings($manager, 'matchStrings') as $matchString) {
                    preg_match_all($this->delimit($matchString), $content, $matches, PREG_SET_ORDER);
                    foreach ($matches as $match) {
                        $found[] = [
                            'depName' => $match['depName'] ?? $this->template($manager, 'depNameTemplate'),
                            'datasource' => $match['datasource'] ?? $this->template($manager, 'datasourceTemplate'),
                            'currentValue' => $match['currentValue'] ?? '',
                            'currentDigest' => $match['currentDigest'] ?? '',
                        ];
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Renovate writes a file pattern between slashes without escaping the ones
     * inside, and a match string without any delimiter.
     */
    private function delimit(string $pattern): string
    {
        return '~' . str_replace('~', '\~', $pattern) . '~';
    }

    /**
     * An image pin as it stands in the file; for every other pin, its version.
     *
     * @param array{depName: string, datasource: string, currentValue: string, currentDigest: string} $match
     */
    private function pinText(array $match): string
    {
        if ('' === $match['currentDigest']) {
            return $match['currentValue'];
        }

        return sprintf('%s:%s@%s', $match['depName'], $match['currentValue'], $match['currentDigest']);
    }

    /**
     * @param array<mixed> $manager
     *
     * @return list<string>
     */
    private function strings(array $manager, string $key): array
    {
        $values = $manager[$key] ?? null;
        self::assertTrue(is_array($values), $key . ' is missing');

        $strings = [];
        foreach ($values as $value) {
            self::assertIsString($value, $key);
            $strings[] = $value;
        }

        return $strings;
    }

    /**
     * @param array<mixed> $manager
     */
    private function template(array $manager, string $key): string
    {
        $value = $manager[$key] ?? null;
        self::assertIsString($value, $key . ' is missing');

        return $value;
    }

    private function read(string $path): string
    {
        $content = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($content, $path);

        return $content;
    }
}
