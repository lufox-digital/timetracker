<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Integration\Jira;

use App\Entity\TicketSystem;
use App\Entity\User;
use App\Exception\Integration\Jira\JiraApiException;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Security\TokenEncryptionService;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Routing\RouterInterface;
use Tests\Traits\TokenEncryptionTestTrait;

use function array_map;
use function array_merge;
use function is_int;
use function json_encode;
use function min;
use function range;

use const JSON_THROW_ON_ERROR;

/**
 * The search body of Jira Server/DC carries `fields` as a JSON array (#1048),
 * and a search reads every page of a server that caps the page size (#1083).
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
     * Only a caller that asks for it (the export) sends `"validateQuery": false`,
     * so Jira Server ignores unknown keys instead of answering 400; every other
     * search keeps Jira's strict validation.
     */
    public function testSearchAllIssuesSendsValidateQueryFalseOnlyWhenAsked(): void
    {
        $service = $this->recordingService((object) ['startAt' => 0, 'total' => 0, 'issues' => []]);

        $service->searchAllIssues('key in (ABC-1)', ['summary'], 500, false);
        self::assertSame(
            '{"jql":"key in (ABC-1)","fields":["summary"],"maxResults":500,"startAt":0,"validateQuery":false}',
            json_encode($service->lastPostData, JSON_THROW_ON_ERROR),
        );

        $service->searchAllIssues('key in (ABC-1)', ['summary'], 500);
        self::assertSame(
            '{"jql":"key in (ABC-1)","fields":["summary"],"maxResults":500,"startAt":0}',
            json_encode($service->lastPostData, JSON_THROW_ON_ERROR),
        );
    }

    public function testSearchAllIssuesRejectsAPageWithoutIssues(): void
    {
        $service = $this->recordingService((object) ['startAt' => 0, 'total' => 0]);

        $this->expectException(JiraApiException::class);
        $this->expectExceptionMessageIsOrContains('search page without issues');
        $service->searchAllIssues('key in (ABC-1)', ['summary']);
    }

    public function testWorklogIssueKeySearchRejectsAPageWithoutIssues(): void
    {
        $service = $this->recordingService((object) ['startAt' => 0, 'total' => 0]);

        $this->expectException(JiraApiException::class);
        $this->expectExceptionMessageIsOrContains('search page without issues');
        $service->searchIssueKeysWithWorklogs('worklogAuthor = currentUser()');
    }

    public function testWorklogIssueKeySearchReadsPastAPageTheServerCapped(): void
    {
        // Asks for 500 per page; the server answers 100 at a time with total 250.
        $result = $this->cappedServer(250, 100)->searchIssueKeysWithWorklogs('worklogAuthor = currentUser()', 500);

        self::assertSame($this->keys(250), $result->keys);
        self::assertFalse($result->truncated);
    }

    public function testEpicSubticketsReadEveryPageOfTheEpicSearch(): void
    {
        $service = $this->cappedServer(250, 50, (object) [
            'key' => 'EPIC-1',
            'fields' => (object) ['issuetype' => (object) ['name' => 'Epic'], 'subtasks' => [(object) ['key' => 'EPIC-1-S1']]],
        ]);

        self::assertSame(array_merge(['EPIC-1-S1'], $this->keys(250)), $service->getSubtickets('EPIC-1'));
    }

    public function testEpicSubticketsStopAtThePageLimitOfAServerThatNeverEnds(): void
    {
        $service = $this->cappedServer(1_000_000, 100, (object) [
            'key' => 'EPIC-1',
            'fields' => (object) ['issuetype' => (object) ['name' => 'Epic'], 'subtasks' => []],
        ]);

        $this->expectException(JiraApiException::class);
        $this->expectExceptionMessageIsOrContains('page limit');
        $service->getSubtickets('EPIC-1');
    }

    /**
     * @return list<string>
     */
    private function keys(int $count): array
    {
        return array_map(static fn (int $i): string => 'ABC-' . $i, range(1, $count));
    }

    /**
     * Jira Server/DC `POST search/` over $issueCount issues, answering at most $cap
     * per page whatever `maxResults` asks for (its configured page maximum),
     * with `total` and `startAt` as Jira Server sends them.
     */
    private function cappedServer(int $issueCount, int $cap, ?object $issue = null): JiraOAuthApiService
    {
        return new class(self::createStub(User::class), self::createStub(TicketSystem::class), self::createStub(ManagerRegistry::class), self::createStub(RouterInterface::class), $this->createTokenEncryptionService(), $issueCount, $cap, $issue) extends JiraOAuthApiService {
            public function __construct(User $user, TicketSystem $ticketSystem, ManagerRegistry $managerRegistry, RouterInterface $router, TokenEncryptionService $tokenEncryptionService, private readonly int $issueCount, private readonly int $cap, private readonly ?object $issue)
            {
                parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService);
            }

            public function doesTicketExist(string $sTicket): bool
            {
                return true;
            }

            protected function get(string $url): mixed
            {
                return $this->issue ?? new stdClass();
            }

            /**
             * @param array<string, mixed> $data
             */
            protected function post(string $url, array $data = []): object
            {
                $startAt = $data['startAt'] ?? null;
                $maxResults = $data['maxResults'] ?? null;
                if ('search/' !== $url || !is_int($startAt) || !is_int($maxResults)) {
                    throw new JiraApiException('Unexpected request', 400);
                }

                $end = min($startAt + min($maxResults, $this->cap), $this->issueCount);
                $issues = [];
                for ($i = $startAt + 1; $i <= $end; ++$i) {
                    $issues[] = (object) ['key' => 'ABC-' . $i, 'fields' => (object) ['subtasks' => []]];
                }

                return (object) ['startAt' => $startAt, 'maxResults' => min($maxResults, $this->cap), 'total' => $this->issueCount, 'issues' => $issues];
            }
        };
    }

    /**
     * @return JiraOAuthApiService&object{lastPostUrl: string, lastPostData: array<string, mixed>}
     */
    private function recordingService(object $response = new stdClass()): JiraOAuthApiService
    {
        return new class(self::createStub(User::class), self::createStub(TicketSystem::class), self::createStub(ManagerRegistry::class), self::createStub(RouterInterface::class), $this->createTokenEncryptionService(), $response) extends JiraOAuthApiService {
            public function __construct(User $user, TicketSystem $ticketSystem, ManagerRegistry $managerRegistry, RouterInterface $router, TokenEncryptionService $tokenEncryptionService, private readonly object $response)
            {
                parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService);
            }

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

                return $this->response;
            }
        };
    }
}
