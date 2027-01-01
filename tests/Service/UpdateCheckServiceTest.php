<?php

/*
 * Copyright (c) 2027 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service;

use App\Service\UpdateCheckService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Yaml\Yaml;

use function defined;

use const CURLOPT_QUICK_EXIT;

/**
 * @internal
 */
#[CoversClass(UpdateCheckService::class)]
final class UpdateCheckServiceTest extends TestCase
{
    private const string REVISION = '0123456789abcdef0123456789abcdef01234567';

    /**
     * @return iterable<string, array{string, int, array{state: string, behind: int|null}}>
     */
    public static function answers(): iterable
    {
        yield 'main has newer commits' => ['{"status":"ahead","ahead_by":161,"behind_by":0}', 200, ['state' => 'behind', 'behind' => 161]];
        yield 'the build left main and main went on' => ['{"status":"diverged","ahead_by":2,"behind_by":1}', 200, ['state' => 'behind', 'behind' => 2]];
        yield 'the build is the newest commit' => ['{"status":"identical","ahead_by":0,"behind_by":0}', 200, ['state' => 'current', 'behind' => null]];
        yield 'GitHub does not know the commit' => ['{"message":"Not Found"}', 404, ['state' => 'unknown', 'behind' => null]];
        yield 'the rate limit is used up' => ['{"message":"API rate limit exceeded"}', 403, ['state' => 'unavailable', 'behind' => null]];
        yield 'GitHub has a fault' => ['', 502, ['state' => 'unavailable', 'behind' => null]];
        yield 'a page of a proxy instead of JSON' => ['<html>Sign in</html>', 200, ['state' => 'unavailable', 'behind' => null]];
        yield 'JSON without the number' => ['{"ahead_by":"many"}', 200, ['state' => 'unavailable', 'behind' => null]];
    }

    /**
     * @param array{state: string, behind: int|null} $expected
     */
    #[DataProvider('answers')]
    public function testReadsTheAnswerOfGitHub(string $body, int $status, array $expected): void
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $status]));

        self::assertSame($expected, $this->service($client)->check());
    }

    /**
     * @return iterable<string, array{MockHttpClient}>
     */
    public static function clientsWithoutInternet(): iterable
    {
        yield 'the real client reports it when the answer is read' => [new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host']))];
        yield 'when the request is sent' => [new MockHttpClient(static fn (): never => throw new TransportException('Could not resolve host'))];
    }

    #[DataProvider('clientsWithoutInternet')]
    public function testAServerWithoutInternetGetsANormalAnswer(MockHttpClient $client): void
    {
        self::assertSame(['state' => 'unavailable', 'behind' => null], $this->service($client)->check());
    }

    /** The test environment replaces the address, so no other test sees the one of production. */
    public function testProductionAsksTheRepositoryOfThisApplication(): void
    {
        $config = Yaml::parseFile(__DIR__ . '/../../config/services.yaml', Yaml::PARSE_CUSTOM_TAGS);
        self::assertIsArray($config);
        self::assertIsArray($config['parameters'] ?? null);

        self::assertSame('https://api.github.com/repos/lufox-digital/timetracker', $config['parameters']['app.update_check.api_url'] ?? null);
    }

    public function testAsksOnlyTheGivenAddressAndOnlyForAShortTime(): void
    {
        $response = new MockResponse('{"ahead_by":0}');

        $this->service(new MockHttpClient($response))->check();

        self::assertSame('GET', $response->getRequestMethod());
        self::assertSame('https://api.example.com/repo/compare/' . self::REVISION . '...main?per_page=1&page=2', $response->getRequestUrl());
        $options = $response->getRequestOptions();
        self::assertEqualsWithDelta(5.0, $options['timeout'] ?? null, 0.001);
        self::assertEqualsWithDelta(5.0, $options['max_duration'] ?? null, 0.001);
        // Or the look-up of the name can outlast the limit.
        self::assertSame(['curl' => defined('CURLOPT_QUICK_EXIT') ? [CURLOPT_QUICK_EXIT => true] : []], $options['extra'] ?? null);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function revisionsThatAreNoCommit(): iterable
    {
        yield 'local build' => [null];
        yield 'empty' => [''];
        yield 'branch name' => ['main'];
        yield 'other path' => ['0123456/../../../other'];
        yield 'line break at the end' => [self::REVISION . "\n"];
    }

    #[DataProvider('revisionsThatAreNoCommit')]
    public function testDoesNotAskWithoutACommit(?string $revision): void
    {
        $client = new MockHttpClient([]);

        self::assertSame(['state' => 'unknown', 'behind' => null], $this->service($client, $revision)->check());
        self::assertSame(0, $client->getRequestsCount());
    }

    /**
     * @return iterable<string, array{MockResponse, int}>
     */
    public static function keptAnswers(): iterable
    {
        yield 'an answer for one hour' => [new MockResponse('{"ahead_by":3}'), 3600];
        yield 'a failure for five minutes' => [new MockResponse('', ['http_code' => 502]), 300];
    }

    #[DataProvider('keptAnswers')]
    public function testKeepsTheAnswer(MockResponse $first, int $seconds): void
    {
        $clock = new MockClock('2027-01-01 12:00:00');
        $client = new MockHttpClient([$first, new MockResponse('{"ahead_by":4}')]);
        $service = $this->service($client, cache: new ArrayAdapter(clock: $clock));

        $status = $service->check();
        $clock->sleep($seconds - 1);
        self::assertSame($status, $service->check());
        self::assertSame(1, $client->getRequestsCount());

        $clock->sleep(2);
        self::assertSame(['state' => 'behind', 'behind' => 4], $service->check());
        self::assertSame(2, $client->getRequestsCount());
    }

    public function testAnotherBuildGetsItsOwnAnswer(): void
    {
        $cache = new ArrayAdapter();
        $client = new MockHttpClient([new MockResponse('{"ahead_by":3}'), new MockResponse('{"ahead_by":0}')]);

        self::assertSame(['state' => 'behind', 'behind' => 3], $this->service($client, cache: $cache)->check());
        self::assertSame(['state' => 'current', 'behind' => null], $this->service($client, 'fedcba9876543210fedcba9876543210fedcba98', $cache)->check());
    }

    private function service(MockHttpClient $client, ?string $revision = self::REVISION, ArrayAdapter $cache = new ArrayAdapter()): UpdateCheckService
    {
        return new UpdateCheckService($client, $cache, new NullLogger(), 'https://api.example.com/repo', $revision);
    }
}
