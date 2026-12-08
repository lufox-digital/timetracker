<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Integration\Jira;

use App\Entity\TicketSystem;
use App\Entity\User;
use App\Service\Integration\Jira\JiraOAuthApiService;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Routing\RouterInterface;
use Tests\Traits\TokenEncryptionTestTrait;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * The search body of Jira Server/DC carries `fields` as a JSON array (#1048).
 *
 * @internal
 */
#[CoversClass(JiraOAuthApiService::class)]
final class JiraOAuthApiServiceSearchTicketTest extends TestCase
{
    use TokenEncryptionTestTrait;

    public function testSendsTheFieldsAsAJsonArrayWhateverTheirKeys(): void
    {
        $service = $this->recordingService();

        $service->searchTicket('key in (ABC-1)', [1 => 'labels', 3 => 'summary'], 1);

        self::assertSame('search/', $service->lastPostUrl);
        self::assertSame(
            '{"jql":"key in (ABC-1)","fields":["labels","summary"],"maxResults":1,"startAt":0}',
            json_encode($service->lastPostData, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return JiraOAuthApiService&object{lastPostUrl: string, lastPostData: array<string, mixed>}
     */
    private function recordingService(): JiraOAuthApiService
    {
        return new class(self::createStub(User::class), self::createStub(TicketSystem::class), self::createStub(ManagerRegistry::class), self::createStub(RouterInterface::class), $this->createTokenEncryptionService()) extends JiraOAuthApiService {
            public string $lastPostUrl = '';

            /** @var array<string, mixed> */
            public array $lastPostData = [];

            /**
             * @param array<string, mixed> $data
             */
            protected function post(string $url, array $data = []): object
            {
                $this->lastPostUrl = $url;
                $this->lastPostData = $data;

                return new stdClass();
            }
        };
    }
}
