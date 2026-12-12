<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Integration\Jira;

use App\Dto\Jira\JiraWorkLog;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiInvalidResourceException;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Security\TokenEncryptionService;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Routing\RouterInterface;
use Tests\Traits\TokenEncryptionTestTrait;

use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function assert;
use function is_array;
use function range;

/**
 * Unit tests for the ADR-023 read methods on the legacy Jira API service.
 *
 * @internal
 */
#[CoversClass(JiraOAuthApiService::class)]
final class JiraOAuthApiServiceReadTest extends TestCase
{
    use TokenEncryptionTestTrait;

    /**
     * @param array<string, mixed>        $getResponses   url => decoded response (the string '404' simulates a 404)
     * @param array<string, list<object>> $arrayResponses url => decoded array response
     */
    private function serviceWithCannedResponses(array $getResponses, mixed $searchResponse = null, array $arrayResponses = []): JiraOAuthApiService
    {
        $user = self::createStub(User::class);
        $ticketSystem = self::createStub(TicketSystem::class);
        $managerRegistry = self::createStub(ManagerRegistry::class);
        $router = self::createStub(RouterInterface::class);
        $tokenEncryptionService = $this->createTokenEncryptionService();

        return new class($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService, $getResponses, $searchResponse, $arrayResponses) extends JiraOAuthApiService {
            /**
             * @param array<string, mixed>        $getResponses
             * @param array<string, list<object>> $arrayResponses
             */
            public function __construct(
                User $user,
                TicketSystem $ticketSystem,
                ManagerRegistry $managerRegistry,
                RouterInterface $router,
                TokenEncryptionService $tokenEncryptionService,
                private readonly array $getResponses,
                private readonly mixed $searchResponse,
                private readonly array $arrayResponses,
            ) {
                parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService);
            }

            protected function get(string $url): mixed
            {
                $response = $this->getResponses[$url] ?? new stdClass();
                if ('404' === $response) {
                    throw new JiraApiInvalidResourceException('404 - Resource is not available: (' . $url . ')', 404);
                }

                return $response;
            }

            /**
             * @param array<string, mixed> $data
             *
             * @return list<object>
             */
            protected function getResponseArray(string $url, array $data = []): array
            {
                return $this->arrayResponses[$url] ?? [];
            }

            /**
             * @param array<int, string> $fields
             */
            public function searchTicket(string $jql, array $fields, int $limit = 1, int $startAt = 0): mixed
            {
                return $this->searchResponse;
            }
        };
    }

    /**
     * #1155: worklogs are listed by id, at most 1000 ids per call, and keyed by id; an id Jira
     * does not list is left out.
     */
    public function testGetWorklogsByIdsListsAtMostAThousandIdsPerCall(): void
    {
        $user = self::createStub(User::class);
        $ticketSystem = self::createStub(TicketSystem::class);
        $managerRegistry = self::createStub(ManagerRegistry::class);
        $router = self::createStub(RouterInterface::class);
        $service = new class($user, $ticketSystem, $managerRegistry, $router, $this->createTokenEncryptionService()) extends JiraOAuthApiService {
            /** @var list<array{string, list<int>}> the url and ids of each call */
            public array $calls = [];

            /**
             * @param array<string, mixed> $data
             *
             * @return list<object>
             */
            protected function getResponseArray(string $url, array $data = []): array
            {
                $ids = $data['ids'] ?? [];
                assert(is_array($ids));
                $ids = array_values(array_filter($ids, is_int(...)));
                $this->calls[] = [$url, $ids];

                // Jira leaves out the worklog 1500: gone, or not visible to the user.
                return array_values(array_map(
                    static fn (int $id): object => (object) ['id' => (string) $id, 'issueId' => '10', 'started' => '2026-07-08T09:00:00.000+0200', 'timeSpentSeconds' => 60],
                    array_filter($ids, static fn (int $id): bool => 1500 !== $id),
                ));
            }
        };

        $worklogs = $service->getWorklogsByIds(range(1, 2001));

        self::assertSame([['worklog/list', range(1, 1000)], ['worklog/list', range(1001, 2000)], ['worklog/list', [2001]]], $service->calls);
        self::assertCount(2000, $worklogs);
        self::assertArrayNotHasKey(1500, $worklogs);
        self::assertSame(2001, $worklogs[2001]->id);
    }

    public function testGetIssueWorklogsParsesWorklogArray(): void
    {
        $service = $this->serviceWithCannedResponses([
            'issue/ABC-1/worklog?maxResults=1000&startAt=0' => (object) [
                'worklogs' => [
                    (object) ['id' => '1', 'started' => '2026-07-08T09:00:00.000+0200', 'timeSpentSeconds' => 3600],
                    (object) ['id' => '2', 'started' => '2026-07-08T11:00:00.000+0200', 'timeSpentSeconds' => 1800],
                ],
            ],
        ]);

        $workLogs = $service->getIssueWorklogs('ABC-1');

        self::assertCount(2, $workLogs);
        self::assertContainsOnlyInstancesOf(JiraWorkLog::class, $workLogs);
        self::assertSame(1, $workLogs[0]->id);
    }

    /**
     * A 200 without a `worklogs` list is no answer. Read as "no worklogs", the
     * issue's worklogs would be missing from the remote read, and sync and
     * verify count a missing remote worklog as deleted unless the read reported
     * a gap (RemoteReadGaps). The exception makes RemoteWorklogReader report one.
     * Its code is 502, an invalid answer from upstream, so callers that sort Jira
     * failures by code never take it for a transport error (code 0).
     */
    public function testGetIssueWorklogsRejectsAResponseWithoutAWorklogList(): void
    {
        $service = $this->serviceWithCannedResponses(['issue/ABC-1/worklog?maxResults=1000&startAt=0' => (object) ['unexpected' => true]]);

        $this->expectException(JiraApiException::class);
        $this->expectExceptionMessageIsOrContains('without a worklog list');
        $this->expectExceptionCode(502);
        $service->getIssueWorklogs('ABC-1');
    }

    /**
     * #1110: a listed item that is no worklog with an id, read as missing, would make the
     * page look complete without it, and a lost create's worklog look absent.
     */
    #[DataProvider('unreadableWorklogItemProvider')]
    public function testGetIssueWorklogsRejectsAPageWithAnUnreadableWorklog(mixed $item): void
    {
        $service = $this->serviceWithCannedResponses(['issue/ABC-1/worklog?maxResults=1000&startAt=0' => (object) ['total' => 1, 'worklogs' => [$item]]]);

        $this->expectException(JiraApiException::class);
        $this->expectExceptionCode(502);
        $service->readIssueWorklogsCounted('ABC-1', null);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unreadableWorklogItemProvider(): iterable
    {
        yield 'null' => [null];
        yield 'without an id' => [(object) ['comment' => '#7: work', 'timeSpentSeconds' => 3600]];
    }

    public function testGetIssueWorklogsPaginatesUntilTotal(): void
    {
        $service = $this->serviceWithCannedResponses([
            'issue/ABC-1/worklog?maxResults=1000&startAt=0' => (object) [
                'total' => 3,
                'worklogs' => [
                    (object) ['id' => '1', 'started' => '2026-07-08T09:00:00.000+0200', 'timeSpentSeconds' => 3600],
                    (object) ['id' => '2', 'started' => '2026-07-08T11:00:00.000+0200', 'timeSpentSeconds' => 1800],
                ],
            ],
            'issue/ABC-1/worklog?maxResults=1000&startAt=2' => (object) [
                'total' => 3,
                'worklogs' => [
                    (object) ['id' => '3', 'started' => '2026-07-08T13:00:00.000+0200', 'timeSpentSeconds' => 900],
                ],
            ],
        ]);

        $workLogs = $service->getIssueWorklogs('ABC-1');

        self::assertCount(3, $workLogs);
        self::assertSame([1, 2, 3], array_map(static fn (JiraWorkLog $workLog): ?int => $workLog->id, $workLogs));
    }

    /**
     * An empty page before the reported total ends the list: Jira's total may count worklogs the
     * token cannot see (a visibility restriction), so sync and verify read on as before. The
     * counted read says the list is short of the total, for a lost create's decision (#1110).
     */
    public function testGetIssueWorklogsStopsAtAnEmptyPageBeforeTheTotal(): void
    {
        $service = $this->serviceWithCannedResponses([
            'issue/ABC-1/worklog?maxResults=1000&startAt=0' => (object) [
                'total' => 3,
                'worklogs' => [
                    (object) ['id' => '1', 'started' => '2026-07-08T09:00:00.000+0200', 'timeSpentSeconds' => 3600],
                    (object) ['id' => '2', 'started' => '2026-07-08T11:00:00.000+0200', 'timeSpentSeconds' => 1800],
                ],
            ],
            'issue/ABC-1/worklog?maxResults=1000&startAt=2' => (object) ['total' => 3, 'worklogs' => []],
        ]);

        self::assertSame([1, 2], array_map(static fn (JiraWorkLog $workLog): ?int => $workLog->id, $service->getIssueWorklogs('ABC-1')));
        self::assertSame([[1, 2], false], (static function (?array $read): array {
            self::assertNotNull($read);

            return [array_map(static fn (JiraWorkLog $workLog): ?int => $workLog->id, $read[0]), $read[1]];
        })($service->readIssueWorklogsCounted('ABC-1', null)));
    }

    /**
     * Code review on #1130: a page without a total ends the read after it, so the counted read
     * cannot tell the list complete; a lost create's decision would otherwise miss a worklog of
     * a later page.
     */
    public function testACountedReadOfAPageWithoutATotalIsNotComplete(): void
    {
        $service = $this->serviceWithCannedResponses([
            'issue/ABC-1/worklog?maxResults=1000&startAt=0' => (object) [
                'worklogs' => [(object) ['id' => '1', 'started' => '2026-07-08T09:00:00.000+0200', 'timeSpentSeconds' => 3600]],
            ],
        ]);

        self::assertSame([[1], false], (static function (?array $read): array {
            self::assertNotNull($read);

            return [array_map(static fn (JiraWorkLog $workLog): ?int => $workLog->id, $read[0]), $read[1]];
        })($service->readIssueWorklogsCounted('ABC-1', null)));
    }

    public function testSearchIssueKeysCollectsKeysAndDetectsTruncation(): void
    {
        // A server that keeps returning a full page (pageCount == limit) and
        // never signals the end (no total) drives the offset loop to its
        // defensive page cap, which is the only path that sets `truncated`.
        $searchResponse = (object) [
            'issues' => [(object) ['key' => 'ABC-1'], (object) ['key' => 'ABC-2']],
        ];

        $result = $this->serviceWithCannedResponses([], $searchResponse)->searchIssueKeysWithWorklogs('worklogAuthor = currentUser()', 2);

        self::assertTrue($result->truncated);
        self::assertSame(['ABC-1', 'ABC-2'], array_slice($result->keys, 0, 2));
    }

    public function testSearchIssueKeysNotTruncatedWhenComplete(): void
    {
        $searchResponse = (object) ['total' => 2, 'issues' => [(object) ['key' => 'ABC-1'], (object) ['key' => 'ABC-2']]];

        $result = $this->serviceWithCannedResponses([], $searchResponse)->searchIssueKeysWithWorklogs('any', 500);

        self::assertFalse($result->truncated);
    }

    public function testGetMyself(): void
    {
        $service = $this->serviceWithCannedResponses(['myself' => (object) ['accountId' => 'abc', 'name' => 'jdoe', 'emailAddress' => 'j@e.de']]);

        $identity = $service->getMyself();

        self::assertSame('abc', $identity->accountId);
        self::assertSame('jdoe', $identity->name);
    }

    public function testGetIssueWorklogReturnsSingleWorklog(): void
    {
        $service = $this->serviceWithCannedResponses([
            'issue/ABC-1/worklog/77' => (object) ['id' => '77', 'started' => '2026-07-08T09:00:00.000+0200', 'timeSpentSeconds' => 600, 'updated' => '2026-07-08T10:00:00.000+0200'],
        ]);

        $workLog = $service->getIssueWorklog('ABC-1', 77);

        self::assertSame(77, $workLog?->id);
        self::assertSame('2026-07-08T10:00:00.000+0200', $workLog->updated);
    }

    public function testGetIssueWorklogReturnsNullOn404(): void
    {
        $service = $this->serviceWithCannedResponses(['issue/ABC-1/worklog/77' => '404']);

        self::assertNull($service->getIssueWorklog('ABC-1', 77));
    }
}
