<?php

/*
 * Copyright (c) 2027 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use App\Service\UpdateCheckService;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\AbstractWebTestCase;
use Tests\Traits\HttpRequestTestTrait;

/**
 * @internal
 */
final class GetUpdateStatusActionTest extends AbstractWebTestCase
{
    use HttpRequestTestTrait;

    public function testAnAdministratorGetsTheNumberOfCommits(): void
    {
        $client = new MockHttpClient(new MockResponse('{"ahead_by":3}'));
        self::getContainer()->set(UpdateCheckService::class, new UpdateCheckService($client, new ArrayAdapter(), new NullLogger(), 'https://api.example.com/repo', '0123456789abcdef0123456789abcdef01234567'));

        $this->getJson('/admin/status/update');

        $this->assertStatusCode(200);
        self::assertSame(['state' => 'behind', 'behind' => 3], $this->getJsonResponse($this->client->getResponse()));
    }

    /** The service as the container builds it, without a revision. */
    public function testALocalBuildIsUnknown(): void
    {
        $this->getJson('/admin/status/update');

        $this->assertStatusCode(200);
        self::assertSame(['state' => 'unknown', 'behind' => null], $this->getJsonResponse($this->client->getResponse()));
    }

    public function testSomebodyElseIsRefusedBeforeAnyRequest(): void
    {
        $client = new MockHttpClient([]);
        self::getContainer()->set(UpdateCheckService::class, new UpdateCheckService($client, new ArrayAdapter(), new NullLogger(), 'https://api.example.com/repo', '0123456789abcdef0123456789abcdef01234567'));
        $this->logInSession('developer');

        $this->getJson('/admin/status/update');

        $this->assertStatusCode(403);
        self::assertSame(0, $client->getRequestsCount());
    }
}
