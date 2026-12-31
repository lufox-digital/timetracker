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

use function array_keys;
use function file_get_contents;
use function implode;
use function is_array;
use function is_string;
use function preg_match_all;
use function str_contains;

/**
 * One job of ci.yml builds the E2E image, and every job that runs a command in
 * it loads that build. For a pull request and in the merge queue, no registry
 * holds an image of the commit: Docker Publish pushes none for the first and
 * does not run for the second.
 *
 * @internal
 */
#[CoversNothing]
final class CiE2eImageTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    private const string IMAGE_JOB = 'e2e-image';

    public function testOnlyTheImageJobBuildsTheImage(): void
    {
        $building = [];
        foreach ($this->jobs() as $name => $job) {
            if (str_contains($this->commands($job), 'buildx bake')) {
                $building[] = $name;
            }
        }

        self::assertSame([self::IMAGE_JOB], $building);
    }

    public function testEveryJobThatUsesTheImageLoadsTheOneBuild(): void
    {
        $using = [];
        foreach ($this->jobs() as $name => $job) {
            $commands = $this->commands($job);
            if (!str_contains($commands, 'app-e2e') || self::IMAGE_JOB === $name) {
                continue;
            }

            $using[] = $name;
            self::assertContains(self::IMAGE_JOB, (array) ($job['needs'] ?? []), $name);
            self::assertStringContainsString('docker load', $commands, $name);
            self::assertStringNotContainsString('docker pull', $commands, $name);
        }

        self::assertSame(['lint', 'test-unit', 'schema-drift', 'test-integration', 'e2e'], $using);
    }

    /**
     * Jobs that need a failed job are skipped, and the gate does not count a
     * skipped job as a failure.
     */
    public function testTheGateWaitsForEveryOtherJob(): void
    {
        $jobs = $this->jobs();
        $gate = $jobs['ci-success'];
        unset($jobs['ci-success']);

        self::assertEqualsCanonicalizing(array_keys($jobs), $gate['needs'] ?? null);
    }

    /**
     * Composer downloads its packages from api.github.com, in the image build
     * and in the jobs.
     */
    public function testEveryComposerInstallInCiHasALogin(): void
    {
        $installs = 0;
        foreach ($this->jobs() as $name => $job) {
            foreach ($this->steps($job) as $step) {
                $run = $step['run'] ?? '';
                self::assertIsString($run);
                if (!str_contains($run, 'composer install') && !str_contains($run, 'buildx bake')) {
                    continue;
                }

                ++$installs;
                $environment = $step['env'] ?? null;
                self::assertIsArray($environment, $name);
                self::assertSame('{"github-oauth":{"github.com":"${{ github.token }}"}}', $environment['COMPOSER_AUTH'] ?? null, $name);
                self::assertStringContainsString(
                    str_contains($run, 'buildx bake') ? 'app-e2e.secrets=type=env,id=COMPOSER_AUTH' : '-e COMPOSER_AUTH app-e2e composer install',
                    $run,
                    $name,
                );
            }

            self::assertSame(['contents' => 'read'], $job['permissions'] ?? null, $name . ' hands its token to composer');
        }

        self::assertSame(6, $installs);
    }

    /**
     * An ARG or ENV would leave the login in the image.
     */
    public function testTheDockerfileTakesTheLoginAsASecretOnly(): void
    {
        $dockerfile = $this->read('Dockerfile');

        self::assertSame(2, preg_match_all('/^RUN --mount=type=secret,id=COMPOSER_AUTH,env=COMPOSER_AUTH \\\\\n {4}composer install /m', $dockerfile));
        self::assertSame(0, preg_match_all('/^\s*(?:ARG|ENV)\s+COMPOSER_AUTH/m', $dockerfile));
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function jobs(): array
    {
        $workflow = Yaml::parse($this->read('.github/workflows/ci.yml'));
        self::assertIsArray($workflow);
        self::assertIsArray($workflow['jobs'] ?? null);

        $jobs = [];
        foreach ($workflow['jobs'] as $name => $job) {
            self::assertIsString($name);
            self::assertIsArray($job);
            $jobs[$name] = $job;
        }

        return $jobs;
    }

    /**
     * @param array<mixed> $job
     *
     * @return list<array<mixed>>
     */
    private function steps(array $job): array
    {
        $steps = [];
        self::assertIsArray($job['steps'] ?? null);
        foreach ($job['steps'] as $step) {
            self::assertTrue(is_array($step));
            $steps[] = $step;
        }

        return $steps;
    }

    /**
     * @param array<mixed> $job
     */
    private function commands(array $job): string
    {
        $commands = [];
        foreach ($this->steps($job) as $step) {
            if (is_string($step['run'] ?? null)) {
                $commands[] = $step['run'];
            }
        }

        return implode("\n", $commands);
    }

    private function read(string $path): string
    {
        $content = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($content, $path);

        return $content;
    }
}
