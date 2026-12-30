<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Sync;

use App\Dto\Jira\JiraIssueKeySearchResult;
use App\Dto\Jira\JiraUserIdentity;
use App\Dto\Jira\JiraWorkLog;
use App\Entity\Entry;
use App\Entity\SyncRun;
use App\Entity\SyncRunItem;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\SyncItemKind;
use App\Enum\SyncRunStatus;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiInvalidResourceException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Exception\Integration\Jira\JiraTicketNotFoundException;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Sync\EntryWorklogProjector;
use App\Service\Sync\ImportWorklogsService;
use App\Service\Sync\SyncWorklogsService;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AbstractWebTestCase;
use Tests\Traits\CreatesWorklogSyncFixtures;
use Tests\Traits\KeepsFakeJiraWorklogs;

use function array_filter;
use function array_values;
use function count;
use function date;
use function implode;
use function is_int;
use function json_encode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * A run in which single items fail ends completed_with_errors (#1095). The UI then
 * tells the user to fix the named cause and start the run again, which is only
 * safe when a second run does not duplicate what the first one already transferred
 * or created. These tests run the real services against the test database, with
 * a stateful in-memory Jira: what run 1 writes there, run 2 reads back.
 *
 * @internal
 */
final class SyncRunCompletedWithErrorsTest extends AbstractWebTestCase
{
    use CreatesWorklogSyncFixtures;
    use KeepsFakeJiraWorklogs;

    private const string DAY = '2030-05-14';

    private int $nextWorklogId = 9001;

    /** An issue the search names but whose worklogs Jira refuses to return. */
    private ?string $unreadableIssue = null;

    /** Worklogs the app created in Jira (POST), across both runs. */
    private int $createdInJira = 0;

    /** A ticket Jira refuses to book on (e.g. a closed issue). */
    private ?string $rejectedIssue = null;

    /** Thrown by every write, as when the token is gone or Jira is unreachable. */
    private ?JiraApiException $everyWriteFails = null;

    private ?JiraApiException $rejection = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpWorklogSyncFixtures();
        $this->project->setJiraId('TIM');
        $this->entityManager->flush();

        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('getMyself')->willReturn(new JiraUserIdentity(accountId: 'acc-developer', name: 'developer'));
        $api->method('searchIssueKeysWithWorklogs')->willReturnCallback(
            fn (): JiraIssueKeySearchResult => new JiraIssueKeySearchResult([...$this->issueKeys(), ...(null !== $this->unreadableIssue ? [$this->unreadableIssue] : [])], false),
        );
        $api->method('getIssueWorklogs')->willReturnCallback($this->issueWorklogs(...));
        $api->method('getIssueWorklog')->willReturnCallback(
            fn (string $issueKey, int $worklogId): ?JiraWorkLog => ($this->jiraWorklogs[$worklogId]['issueKey'] ?? null) === $issueKey
                ? $this->jiraWorklogs[$worklogId]['worklog'] : null,
        );
        $api->method('getWorklogsByIds')->willReturnCallback($this->listedWorklogs(...));
        $api->method('updateEntryJiraWorkLog')->willReturnCallback(function (Entry $entry): void {
            if ($this->everyWriteFails instanceof JiraApiException) {
                throw $this->everyWriteFails;
            }
            if ($entry->getTicket() === $this->rejectedIssue) {
                throw $this->rejection ?? self::wrapped(400, '{"errorMessages":["You cannot log work on a closed issue."],"errors":{}}');
            }

            $worklogId = $entry->getWorklogId();
            if (null === $worklogId) {
                $worklogId = $this->nextWorklogId++;
                ++$this->createdInJira;
            }

            $this->publish($entry->getTicket(), $worklogId, new EntryWorklogProjector()->project($entry)->startedTimestamp, $entry->getDuration(), $entry->getDescription());
            $entry->setWorklogId($worklogId);
            $entry->setSyncedToTicketsystem(true);
        });
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
    }

    /**
     * The worklogs Jira lists by id: those of $worklogIds it holds.
     *
     * @param array<mixed> $worklogIds
     *
     * @return array<int, JiraWorkLog>
     */
    private function listedWorklogs(array $worklogIds): array
    {
        $listed = [];
        foreach ($worklogIds as $worklogId) {
            if (is_int($worklogId) && isset($this->jiraWorklogs[$worklogId])) {
                $listed[$worklogId] = $this->jiraWorklogs[$worklogId]['worklog'];
            }
        }

        return $listed;
    }

    public function testASecondSyncRunDoesNotPushAgainWhatTheFirstRunTransferred(): void
    {
        $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        // One item fails: Jira refuses the worklogs of TIM-3.
        $this->unreadableIssue = 'TIM-3';

        $first = $this->sync();

        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $first->getStatus(), self::describe($first));
        self::assertSame(1, $first->getCounters()['errors'] ?? 0);
        self::assertSame(1, $this->createdInJira);
        $entriesAfterFirst = $this->developerEntryCount();

        $second = $this->sync();

        self::assertSame(1, $this->createdInJira, 'the second run must not book the transferred entry again');
        self::assertCount(1, $this->jiraWorklogs);
        self::assertSame($entriesAfterFirst, $this->developerEntryCount());
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $second->getStatus());
        self::assertSame(1, $second->getCounters()['errors'] ?? 0);
    }

    public function testJiraRefusingOneEntryDoesNotStopThePushOfTheNext(): void
    {
        // The first entry's ticket is closed in Jira; the second must still be pushed.
        $this->createSyncEntry($this->developer, self::DAY)->setTicket('TIM-2');
        $this->createSyncEntry($this->developer, self::DAY)->setStart('11:00:00')->setEnd('12:00:00');
        $this->entityManager->flush();
        $this->rejectedIssue = 'TIM-2';

        $run = $this->sync();

        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus(), self::describe($run));
        self::assertSame(1, $run->getCounters()['errors'] ?? 0);
        self::assertSame(1, $run->getCounters()['pushed'] ?? 0);
        self::assertSame(1, $this->createdInJira, 'the entry after the refused one must still reach Jira');
        $errors = array_values(array_filter($run->getItems()->toArray(), static fn (SyncRunItem $item): bool => SyncItemKind::ERROR === $item->getKind()));
        self::assertCount(1, $errors);
        self::assertSame('TIM-2', $errors[0]->getIssueKey());
        self::assertSame(self::DAY, $errors[0]->getDay());
        // Jira's own words, not Guzzle's shortened summary of the request and body.
        self::assertSame('Jira: You cannot log work on a closed issue.', $errors[0]->getReason());
    }

    /** #1251: a ticket Jira does not have is an error of the run in Jira's words, not a transferred entry. */
    public function testATicketJiraDoesNotHaveIsAnErrorAndNotTransferred(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setTicket('TIM-404');
        $this->entityManager->flush();
        $this->rejectedIssue = 'TIM-404';
        $this->rejection = new JiraTicketNotFoundException('TIM-404', new JiraApiInvalidResourceException(
            '404 - Resource is not available: (issue/TIM-404)',
            404,
            null,
            RequestException::create(new Request('GET', 'https://jira.example.invalid/rest/api/2/issue/TIM-404'), new Response(404, [], '{"errorMessages":["Issue Does Not Exist"],"errors":{}}')),
        ));

        $run = $this->sync();

        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus(), self::describe($run));
        self::assertSame(1, $run->getCounters()['errors'] ?? 0);
        self::assertArrayNotHasKey('pushed', $run->getCounters());
        $errors = array_values(array_filter($run->getItems()->toArray(), static fn (SyncRunItem $item): bool => SyncItemKind::ERROR === $item->getKind()));
        self::assertCount(1, $errors);
        self::assertSame('TIM-404', $errors[0]->getIssueKey());
        self::assertSame('Jira: Issue Does Not Exist', $errors[0]->getReason());
        self::assertSame($entry->getId(), $errors[0]->getEntry()?->getId());
        self::assertSame(0, $this->createdInJira);
    }

    /**
     * The reason column holds 255 characters: a longer refusal is cut there, never
     * inside a multibyte character, whether it is Jira's answer or the exception text.
     */
    #[DataProvider('longRefusalProvider')]
    public function testALongRefusalIsCutAtACharacterBoundary(JiraApiException $rejection): void
    {
        $this->createSyncEntry($this->developer, self::DAY)->setTicket('TIM-2');
        $this->entityManager->flush();
        $this->rejectedIssue = 'TIM-2';
        $this->rejection = $rejection;

        $run = $this->sync();

        $errors = array_values(array_filter($run->getItems()->toArray(), static fn (SyncRunItem $item): bool => SyncItemKind::ERROR === $item->getKind()));
        self::assertCount(1, $errors, self::describe($run));
        self::assertSame('Jira: ' . str_repeat('ä', 249), $errors[0]->getReason());
    }

    /**
     * @return iterable<string, array{JiraApiException}>
     */
    public static function longRefusalProvider(): iterable
    {
        yield "Jira's answer" => [self::wrapped(400, json_encode(['errorMessages' => [str_repeat('ä', 300)]], JSON_THROW_ON_ERROR))];
        yield 'the exception text' => [new JiraApiException(str_repeat('ä', 300), 403)];
    }

    /**
     * The run records only that Jira wants an authorization; the UI links the user to
     * TimeTracker's connect page of the run's ticket system. The authorize URL itself
     * is not stored: for Jira Cloud it is Atlassian's page with a signed OAuth state
     * bound to the user, and every admin can read a run's items and reasons.
     */
    #[DataProvider('authorizeUrlProvider')]
    public function testAMissingAuthorizationStillFailsTheRunAndStoresNoAuthorizeUrl(string $authorizeUrl): void
    {
        $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $this->everyWriteFails = new JiraApiUnauthorizedException('401 - Unauthorized. Please authorize: ' . $authorizeUrl, 401, $authorizeUrl);

        $run = $this->sync();

        self::assertSame(SyncRunStatus::FAILED, $run->getStatus(), self::describe($run));
        $item = $run->getItems()->last();
        self::assertInstanceOf(SyncRunItem::class, $item);
        self::assertNull($item->getIssueKey());
        self::assertSame(['jira_authorization_required' => true], $item->getPayload());
        self::assertSame('Jira: 401 - Unauthorized.', $item->getReason());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function authorizeUrlProvider(): iterable
    {
        yield 'Jira Server: TimeTracker\'s connect page' => ['https://tt.example/jira/connect/1'];
        yield 'Jira Cloud: Atlassian\'s authorize page with a signed state' => ['https://auth.atlassian.com/authorize?audience=api.atlassian.com&client_id=abc&scope=read%3Ajira-work&redirect_uri=https%3A%2F%2Ftt.example%2Fjiraoauthcallback&state=c2lnbmVkLXN0YXRl&response_type=code&prompt=consent'];
    }

    /**
     * The reason of a refused push is the text Jira's answer holds in errorMessages
     * and in the field errors; an answer without such text leaves the exception's
     * own message.
     */
    #[DataProvider('refusalAnswerProvider')]
    public function testTheReasonOfARefusalIsJirasTextOrTheExceptionMessage(string $body, string $reason): void
    {
        $this->createSyncEntry($this->developer, self::DAY)->setTicket('TIM-2');
        $this->entityManager->flush();
        $this->rejectedIssue = 'TIM-2';
        $guzzleException = RequestException::create(new Request('POST', 'https://jira.example.invalid/rest/api/2/issue/TIM-2/worklog'), new Response(400, [], $body));
        $this->rejection = new JiraApiException('the summary', 400, null, $guzzleException);

        $run = $this->sync();

        $errors = array_values(array_filter($run->getItems()->toArray(), static fn (SyncRunItem $item): bool => SyncItemKind::ERROR === $item->getKind()));
        self::assertCount(1, $errors, self::describe($run));
        self::assertSame($reason, $errors[0]->getReason());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusalAnswerProvider(): iterable
    {
        yield 'field errors' => ['{"errorMessages":[],"errors":{"timeSpent":"Worklog must not be null."}}', 'Jira: Worklog must not be null.'];
        yield 'messages, then field errors' => ['{"errorMessages":["Closed."],"errors":{"comment":"Too long."}}', 'Jira: Closed. Too long.'];
        yield 'empty and non-text entries left out' => ['{"errorMessages":["",7,null,["nested"]],"errors":{"a":"","b":"Kept."}}', 'Jira: Kept.'];
        yield 'an answer without text' => ['{"errorMessages":[],"errors":{}}', 'Jira: the summary'];
        yield 'lists that are no lists' => ['{"errorMessages":"Closed.","errors":"Too long."}', 'Jira: the summary'];
        yield 'an answer that is no JSON object' => ['"Closed."', 'Jira: the summary'];
        yield 'an answer that is no JSON' => ['<html>Bad request</html>', 'Jira: the summary'];
    }

    public function testJiraFailingOnItsSideStillFailsTheRun(): void
    {
        $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        // A 5xx or 429 is about Jira, not about this entry: every further write would get it too.
        foreach ([503, 429] as $status) {
            $this->everyWriteFails = self::wrapped($status, '{"errorMessages":["try later"]}');

            $run = $this->sync();

            self::assertSame(SyncRunStatus::FAILED, $run->getStatus(), $status . ': ' . self::describe($run));
        }
    }

    public function testALostConnectionStillFailsTheRun(): void
    {
        $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        // Guzzle reports a transport failure without an HTTP status.
        $this->everyWriteFails = new JiraApiException('Unknown Guzzle exception: cURL error 7: Failed to connect to jira.example port 443', 0);

        $run = $this->sync();

        self::assertSame(SyncRunStatus::FAILED, $run->getStatus(), self::describe($run));
    }

    public function testASecondImportRunDoesNotCreateAgainWhatTheFirstRunImported(): void
    {
        $start = new DateTimeImmutable(self::DAY . ' 09:00:00', new DateTimeZone('UTC'))->getTimestamp();
        $this->publish('TIM-1', 501, $start, 60, 'imported');
        // Crosses midnight: the import refuses it as an item error.
        $this->publish('TIM-1', 502, new DateTimeImmutable(self::DAY . ' 23:30:00', new DateTimeZone('UTC'))->getTimestamp(), 120, 'late');

        $first = $this->import();

        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $first->getStatus());
        self::assertSame(1, $first->getCounters()['created'] ?? 0);
        self::assertSame(1, $first->getCounters()['errors'] ?? 0);
        self::assertSame(1, $this->entriesWithWorklog(501));

        $second = $this->import();

        self::assertSame(0, $second->getCounters()['created'] ?? 0, 'the second run must not import the worklog again');
        self::assertSame(1, $second->getCounters()['already_linked'] ?? 0);
        self::assertSame(1, $this->entriesWithWorklog(501));
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $second->getStatus());
    }

    public function testTheStatusIsStoredAndReadBack(): void
    {
        $this->publish('TIM-1', 502, new DateTimeImmutable(self::DAY . ' 23:30:00', new DateTimeZone('UTC'))->getTimestamp(), 120, 'late');

        $runId = $this->import()->getId();
        $this->entityManager->clear();

        $reloaded = $this->entityManager->find(SyncRun::class, $runId);
        self::assertInstanceOf(SyncRun::class, $reloaded);
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $reloaded->getStatus());
    }

    /**
     * A Jira HTTP error as JiraOAuthApiService::getResponse() hands it on: Guzzle's
     * exception, with the response, wrapped in a JiraApiException with the status code.
     */
    private static function wrapped(int $status, string $body): JiraApiException
    {
        $guzzleException = RequestException::create(new Request('POST', 'https://jira.example.invalid/rest/api/2/issue/TIM-2/worklog'), new Response($status, [], $body));

        return new JiraApiException('Unknown Guzzle exception: ' . $guzzleException->getMessage(), $guzzleException->getCode(), null, $guzzleException);
    }

    private static function describe(SyncRun $syncRun): string
    {
        $lines = [json_encode($syncRun->getCounters(), JSON_THROW_ON_ERROR)];
        foreach ($syncRun->getItems() as $item) {
            $lines[] = $item->getKind()->value . ' ' . $item->getIssueKey() . ': ' . $item->getReason();
        }

        return implode("\n", $lines);
    }

    private function sync(): SyncRun
    {
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);
        [$developer, $ticketSystem] = $this->freshRunArguments();

        return $service->syncUser($developer, $developer, $ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));
    }

    private function import(): SyncRun
    {
        $service = self::getContainer()->get(ImportWorklogsService::class);
        self::assertInstanceOf(ImportWorklogsService::class, $service);
        // No clear() here: the import's link check is a database query, so an unsaved
        // link cannot hide from it, and the project resolver keeps the managed project
        // of the previous run for the length of the container, as within one request.
        $developer = $this->developer;
        $ticketSystem = $this->ticketSystem;

        return $service->import($developer, $ticketSystem, new DateTimeImmutable(self::DAY, new DateTimeZone('UTC')), new DateTimeImmutable(self::DAY, new DateTimeZone('UTC')), 1, ['developer']);
    }

    /**
     * Each run starts from what the database holds, as a new request would: nothing
     * the previous run left in memory counts.
     *
     * @return array{User, TicketSystem}
     */
    private function freshRunArguments(): array
    {
        $this->entityManager->clear();
        $developer = $this->entityManager->find(User::class, $this->developer->getId());
        $ticketSystem = $this->entityManager->find(TicketSystem::class, $this->ticketSystem->getId());
        self::assertInstanceOf(User::class, $developer);
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);

        return [$developer, $ticketSystem];
    }

    private function publish(string $issueKey, int $worklogId, int $startedTimestamp, int $minutes, string $comment): void
    {
        $this->jiraWorklogs[$worklogId] = [
            'issueKey' => $issueKey,
            'worklog' => new JiraWorkLog(
                id: $worklogId,
                comment: $comment,
                started: date('Y-m-d\TH:i:s.000O', $startedTimestamp),
                timeSpentSeconds: $minutes * 60,
                updated: '2030-05-14T18:00:00.000+0000',
                authorAccountId: 'acc-developer',
                authorName: 'developer',
            ),
        ];
    }

    /**
     * @return list<JiraWorkLog>
     */
    private function issueWorklogs(string $issueKey): array
    {
        if ($issueKey === $this->unreadableIssue) {
            throw new JiraApiException('Issue does not exist or you do not have permission to see it.', 404);
        }

        return $this->worklogsOnIssue($issueKey);
    }

    private function developerEntryCount(): int
    {
        return count($this->entityManager->getRepository(Entry::class)->findBy(['user' => $this->developer->getId(), 'day' => new DateTime(self::DAY)]));
    }

    private function entriesWithWorklog(int $worklogId): int
    {
        return count($this->entityManager->getRepository(Entry::class)->findBy(['worklogId' => $worklogId]));
    }
}
