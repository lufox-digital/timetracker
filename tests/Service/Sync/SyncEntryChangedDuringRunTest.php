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
use App\Entity\Activity;
use App\Entity\Entry;
use App\Entity\SyncRun;
use App\Entity\SyncRunItem;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\UserTicketsystem;
use App\Entity\WorklogSyncState;
use App\Enum\EntryClass;
use App\Enum\SyncItemKind;
use App\Enum\SyncRunStatus;
use App\Enum\TicketSystemType;
use App\Enum\WorklogSyncStatus;
use App\Enum\WriteOutcome;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Sync\ConflictResolutionService;
use App\Service\Sync\EntryWorklogProjector;
use App\Service\Sync\ImportWorklogsService;
use App\Service\Sync\SyncWorklogsService;
use App\Service\Sync\WorklogCreateAttempts;
use App\Service\Sync\WorklogWriteService;
use App\Service\Tracking\DayClassService;
use Closure;
use DateTime;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Tests\AbstractWebTestCase;
use Tests\Traits\CreatesWorklogSyncFixtures;
use Tests\Traits\KeepsFakeJiraWorklogs;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function date;
use function implode;
use function is_numeric;
use function is_string;
use function json_encode;
use function strtotime;

use const JSON_THROW_ON_ERROR;

/**
 * A sync run and a user change the same entry at the same time (#1096). Every entry
 * write is conditional on the version the writer loaded, so the run's write of an entry
 * the user changed fails. That must neither lose the worklog id Jira just returned for
 * another entry, nor fail the whole run: the entry becomes an error item and keeps the
 * user's change, and the next run neither books the other entry again nor imports its
 * worklog as a new entry. The real services run against the test database, with a
 * stateful in-memory Jira: what run 1 writes there, run 2 reads back.
 *
 * @internal
 */
final class SyncEntryChangedDuringRunTest extends AbstractWebTestCase
{
    use CreatesWorklogSyncFixtures;
    use KeepsFakeJiraWorklogs;

    private const string DAY = '2030-05-14';

    private int $nextWorklogId = 9001;

    /** Worklogs the app created in Jira (POST), across both runs. */
    private int $createdInJira = 0;

    /** Jira refuses to delete a worklog. */
    private bool $deleteRefused = false;

    /** How the next delete of a worklog fails. */
    private ?JiraApiException $deleteFailure = null;

    /** Runs while Jira handles the next write: the user saving an entry meanwhile. */
    private ?Closure $duringNextWrite = null;

    /** Jira's refusal of the next worklog write. */
    private ?JiraApiException $writeFailure = null;

    /** Runs while Jira answers the next read of one worklog. */
    private ?Closure $duringNextWorklogRead = null;

    /** Runs right after Jira answered the next read of one worklog. */
    private ?Closure $afterNextWorklogRead = null;

    /** Runs right after Jira listed the worklogs of an issue: the user acting while the run goes on. */
    private ?Closure $afterNextIssueRead = null;

    /** How Jira fails the next read of one worklog. */
    private ?JiraApiException $worklogReadFailure = null;

    /** How Jira fails every read of one worklog. */
    private ?JiraApiException $everyWorklogReadFailure = null;

    /** Reads of one worklog sent to Jira. */
    private int $worklogReads = 0;

    private Connection $dbal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpWorklogSyncFixtures();
        $this->project->setJiraId('TIM');
        // An unlinked worklog of the developer would be imported as a new entry.
        $activity = $this->entityManager->find(Activity::class, 1);
        self::assertInstanceOf(Activity::class, $activity);
        $this->ticketSystem->setSyncDefaultActivity($activity);
        $this->entityManager->flush();
        $this->dbal = $this->entityManager->getConnection();

        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('getMyself')->willReturn(new JiraUserIdentity(accountId: 'acc-developer', name: 'developer'));
        $api->method('searchIssueKeysWithWorklogs')->willReturnCallback(
            fn (): JiraIssueKeySearchResult => new JiraIssueKeySearchResult($this->issueKeys(), false),
        );
        $api->method('getIssueWorklogs')->willReturnCallback(fn (string $issueKey): array => $this->listWorklogs($issueKey));
        $api->method('getIssueWorklog')->willReturnCallback(fn (string $issueKey, int $worklogId): ?JiraWorkLog => $this->readWorklog($issueKey, $worklogId));
        $api->method('getWorklogsByIds')->willReturnCallback(
            fn (array $worklogIds): array => $this->readWorklogs(array_values(array_filter($worklogIds, is_int(...)))),
        );
        $api->method('updateEntryJiraWorkLog')->willReturnCallback(function (Entry $entry): void {
            $failure = $this->writeFailure;
            $this->writeFailure = null;
            if ($failure instanceof JiraApiException) {
                throw $failure;
            }

            $worklogId = $entry->getWorklogId();
            if (null === $worklogId) {
                $worklogId = $this->nextWorklogId++;
                ++$this->createdInJira;
            }

            $this->publish($worklogId, new EntryWorklogProjector()->project($entry)->startedTimestamp, $entry->getDuration(), $entry->getDescription());
            $entry->setWorklogId($worklogId);
            $entry->setSyncedToTicketsystem(true);

            $during = $this->duringNextWrite;
            $this->duringNextWrite = null;
            if ($during instanceof Closure) {
                $during();
            }
        });
        $api->method('deleteIssueWorklog')->willReturnCallback(function (string $issueKey, int $worklogId): void {
            if ($this->deleteRefused) {
                throw new JiraApiException('Jira refused the delete', 400);
            }

            if ($this->deleteFailure instanceof JiraApiException) {
                throw $this->deleteFailure;
            }

            unset($this->jiraWorklogs[$worklogId]);
        });
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
    }

    /**
     * Jira's list of an issue's worklogs, then what the user does right after the read.
     *
     * @return list<JiraWorkLog>
     */
    private function listWorklogs(string $issueKey): array
    {
        $worklogs = $this->worklogsOnIssue($issueKey);
        $after = $this->afterNextIssueRead;
        $this->afterNextIssueRead = null;
        if ($after instanceof Closure) {
            $after();
        }

        return $worklogs;
    }

    /** Jira's answer to the read of one worklog, with what the user does during and after it. */
    private function readWorklog(string $issueKey, int $worklogId): ?JiraWorkLog
    {
        return $this->answerRead(fn (): ?JiraWorkLog => ($this->jiraWorklogs[$worklogId]['issueKey'] ?? null) === $issueKey ? $this->jiraWorklogs[$worklogId]['worklog'] : null);
    }

    /**
     * Jira's answer to one read of worklogs by id, with what the user does during and after it.
     *
     * @param list<int> $worklogIds
     *
     * @return array<int, JiraWorkLog>
     */
    private function readWorklogs(array $worklogIds): array
    {
        return $this->answerRead(function () use ($worklogIds): array {
            $listed = [];
            foreach ($worklogIds as $worklogId) {
                if (isset($this->jiraWorklogs[$worklogId])) {
                    $listed[$worklogId] = $this->jiraWorklogs[$worklogId]['worklog'];
                }
            }

            return $listed;
        });
    }

    /**
     * A read of worklogs: what the user does during it, how Jira fails it, and what the user
     * does right after Jira answered.
     *
     * @template T
     *
     * @param Closure(): T $answer
     *
     * @return T
     */
    private function answerRead(Closure $answer): mixed
    {
        $during = $this->duringNextWorklogRead;
        $this->duringNextWorklogRead = null;
        if ($during instanceof Closure) {
            $during();
        }

        ++$this->worklogReads;
        $failure = $this->worklogReadFailure ?? $this->everyWorklogReadFailure;
        $this->worklogReadFailure = null;
        if ($failure instanceof JiraApiException) {
            throw $failure;
        }

        $answered = $answer();
        $after = $this->afterNextWorklogRead;
        $this->afterNextWorklogRead = null;
        if ($after instanceof Closure) {
            $after();
        }

        return $answered;
    }

    /**
     * The user saves the entry the run is about to pull while the run books another
     * entry in Jira. The pull of the changed entry is an error item; the user's change
     * stays, and so does the worklog id of the booked entry.
     */
    public function testAnEntryTheUserChangedDuringTheRunIsAnErrorItemAndTheBookedIdIsKept(): void
    {
        $booked = $this->createSyncEntry($this->developer, self::DAY)->setStart('08:00:00')->setEnd('09:00:00')->setDescription('booked');
        $pulled = $this->linkedEntryChangedInJira(501, '10:00:00', '11:00:00');
        $bookedId = (int) $booked->getId();
        $pulledId = (int) $pulled->getId();
        $this->duringNextWrite = fn () => $this->saveAsUser($pulledId, 'changed by the user');

        $first = $this->sync();

        self::assertNotSame(SyncRunStatus::FAILED, $first->getStatus(), self::describe($first));
        self::assertSame(1, $first->getCounters()['errors'] ?? 0, self::describe($first));
        $errors = $this->errorItems($first);
        self::assertCount(1, $errors, self::describe($first));
        self::assertSame($pulledId, $errors[0]->getEntry()?->getId());
        self::assertSame(9001, $this->storedWorklogId($bookedId));
        self::assertSame('changed by the user', $this->storedDescription($pulledId));
        self::assertSame(60, $this->storedDuration($pulledId), "Jira's change must not overwrite the user's");

        $second = $this->sync();

        self::assertSame(1, $this->createdInJira, 'the second run must not book the entry again');
        self::assertSame(2, $this->developerEntryCount(), 'the booked worklog must not come back as an imported entry');
        self::assertNotSame(SyncRunStatus::FAILED, $second->getStatus(), self::describe($second));
        // The second run compares the entry again: Jira changed the duration, the user the
        // description; the entry takes Jira's duration and keeps the user's description.
        self::assertSame(0, $second->getCounters()['errors'] ?? 0, self::describe($second));
        self::assertSame(90, $this->storedDuration($pulledId), self::describe($second));
        self::assertSame('changed by the user', $this->storedDescription($pulledId));
    }

    /**
     * The run pulls one entry, then books another in Jira, and the user saves the pulled
     * entry while Jira books. The pull is already stored by then, so nothing of the run
     * conflicts with the user's save, and the id Jira returned for the booked entry is
     * stored: the next run neither books it again nor imports its worklog.
     */
    public function testAPullIsStoredBeforeTheNextJiraWriteSoTheBookedIdIsNotLostWithIt(): void
    {
        $pulled = $this->linkedEntryChangedInJira(501, '08:00:00', '09:00:00');
        $booked = $this->createSyncEntry($this->developer, self::DAY)->setStart('10:00:00')->setEnd('11:00:00')->setDescription('booked');
        $this->entityManager->flush();
        $bookedId = (int) $booked->getId();
        $pulledId = (int) $pulled->getId();
        $this->duringNextWrite = fn () => $this->saveAsUser($pulledId, 'changed by the user');

        $first = $this->sync();

        self::assertNotSame(SyncRunStatus::FAILED, $first->getStatus(), self::describe($first));
        self::assertSame(1, $first->getCounters()['pulled'] ?? 0, self::describe($first));
        self::assertSame(90, $this->storedDuration($pulledId), "Jira's duration is stored");
        self::assertSame(9001, $this->storedWorklogId($bookedId));
        self::assertSame('changed by the user', $this->storedDescription($pulledId));

        $second = $this->sync();

        self::assertSame(1, $this->createdInJira, 'the second run must not book the entry again');
        self::assertSame(2, $this->developerEntryCount(), 'the booked worklog must not come back as an imported entry');
        self::assertNotSame(SyncRunStatus::FAILED, $second->getStatus(), self::describe($second));
    }

    /**
     * The flush after a Jira write carries every pending change of the run. When one of
     * them is refused, because another writer moved that entry's version, the id Jira
     * returned for the written entry is stored all the same.
     */
    public function testTheIdJiraReturnedIsStoredWhenTheFlushAfterTheWriteFails(): void
    {
        $stale = $this->createSyncEntry($this->developer, self::DAY)->setStart('08:00:00')->setEnd('09:00:00');
        $booked = $this->createSyncEntry($this->developer, self::DAY)->setStart('10:00:00')->setEnd('11:00:00');
        $this->entityManager->flush();
        $bookedId = (int) $booked->getId();
        $this->saveAsUser((int) $stale->getId(), 'changed by the user');
        $stale->setDescription('pending change of the run');

        $service = self::getContainer()->get(WorklogWriteService::class);
        self::assertInstanceOf(WorklogWriteService::class, $service);
        $api = self::getContainer()->get(JiraOAuthApiFactory::class)->create($this->developer, $this->ticketSystem);

        $refused = null;
        try {
            $service->push($api, $booked, $this->ticketSystem);
        } catch (Throwable $throwable) {
            $refused = $throwable;
        }

        self::assertInstanceOf(OptimisticLockException::class, $refused, 'the flush after the write must be refused');
        self::assertSame(1, $this->createdInJira);
        self::assertSame(9001, $this->storedWorklogId($bookedId));
    }

    /**
     * The run updates the entry's worklog in Jira, which keeps its id, while another
     * request links the entry to a new worklog (a save that moved it). The run's link
     * is the one it loaded: it must not be stored over the newer one, neither right
     * after the write nor by the flush that follows.
     */
    public function testAWriteThatKeepsTheLinkDoesNotStoreTheLoadedLinkOverANewerOne(): void
    {
        $entry = $this->linkedEntryInSyncWithJira(501);
        $entryId = (int) $entry->getId();
        $entry->setDescription('changed locally');
        $this->duringNextWrite = fn () => $this->linkAsUser($entryId, 777);

        $outcome = $this->pushAndFlush($entry);

        self::assertSame(777, $this->storedWorklogId($entryId));
        // Nor is the push counted as the entry's write, or worklog 501 taken as its base.
        self::assertSame(WriteOutcome::LINKED_ELSEWHERE, $outcome);
        self::assertSame(777, $entry->getWorklogId());
        $state = $this->entityManager->getRepository(WorklogSyncState::class)->findOneBy(['entry' => $entryId]);
        self::assertInstanceOf(WorklogSyncState::class, $state);
        self::assertStringNotContainsString('changed locally', (string) json_encode($state->getBasePayload()));
    }

    /**
     * The run books a new worklog for the entry while another request links the entry
     * to a worklog of its own: the newer link stays, the run's is not stored over it.
     * The worklog the run booked is deleted again, or Jira holds the time twice, and
     * the entry carries the stored link, with no base for the run's worklog.
     */
    public function testANewLinkIsNotStoredOverOneStoredMeanwhile(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setStart('08:00:00')->setEnd('09:00:00');
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->duringNextWrite = fn () => $this->linkAsUser($entryId, 777);

        $outcome = $this->pushAndFlush($entry);

        self::assertSame(1, $this->createdInJira);
        self::assertSame(777, $this->storedWorklogId($entryId));
        self::assertSame(WriteOutcome::LINKED_ELSEWHERE, $outcome);
        self::assertArrayNotHasKey(9001, $this->jiraWorklogs, 'the worklog the run booked is deleted again');
        self::assertSame(777, $entry->getWorklogId());
        self::assertNull($this->entityManager->getRepository(WorklogSyncState::class)->findOneBy(['entry' => $entryId]), 'no base for a worklog the entry does not name');
    }

    /**
     * Another request stored the very link the write produced meanwhile: MariaDB counts
     * no changed row, and the write is still the entry's own.
     */
    public function testALinkStoredMeanwhileWithTheSameValuesCountsAsStored(): void
    {
        $entry = $this->linkedEntryInSyncWithJira(501);
        $entry->setSyncedToTicketsystem(false);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $entry->setDescription('changed locally');
        $this->duringNextWrite = fn () => $this->linkAsUser($entryId, 501);

        self::assertSame(WriteOutcome::WRITTEN, $this->pushAndFlush($entry));
        self::assertSame(501, $this->storedWorklogId($entryId));
    }

    public function testABookedWorklogThatCannotBeDeletedAgainIsReported(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setStart('08:00:00')->setEnd('09:00:00');
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->duringNextWrite = fn () => $this->linkAsUser($entryId, 777);
        $this->deleteRefused = true;

        $refused = null;
        try {
            $this->pushAndFlush($entry);
        } catch (JiraApiException $jiraApiException) {
            $refused = $jiraApiException;
        }

        self::assertInstanceOf(JiraApiException::class, $refused, 'a worklog left twice in Jira is reported');
        self::assertStringContainsString('9001', $refused->getMessage());
        self::assertArrayHasKey(9001, $this->jiraWorklogs);
        self::assertSame(777, $this->storedWorklogId($entryId));
    }

    /**
     * In a run, an entry linked elsewhere while the run booked it is an error item
     * that names the worklog left in Jira.
     */
    public function testAWorklogLeftByAnEntryLinkedElsewhereDuringTheRunIsAnErrorItem(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setStart('08:00:00')->setEnd('09:00:00');
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->duringNextWrite = fn () => $this->linkAsUser($entryId, 777);
        $this->deleteRefused = true;

        $run = $this->sync();

        self::assertNotSame(SyncRunStatus::FAILED, $run->getStatus(), self::describe($run));
        $errors = $this->errorItems($run);
        self::assertCount(1, $errors, self::describe($run));
        self::assertSame($entryId, $errors[0]->getEntry()?->getId());
        self::assertStringContainsString('9001', $errors[0]->getReason());
        self::assertSame(777, $this->storedWorklogId($entryId));
    }

    /**
     * Jira rate-limits the delete of the worklog the run booked for an entry linked
     * elsewhere: every further call would be limited too, so the run stops, and its
     * failure names the worklog left in Jira.
     */
    public function testARateLimitedDeleteOfAWorklogLeftByAnEntryLinkedElsewhereStopsTheRun(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setStart('08:00:00')->setEnd('09:00:00');
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->duringNextWrite = fn () => $this->linkAsUser($entryId, 777);
        $this->deleteFailure = new JiraApiException('Too Many Requests', 429);

        $run = $this->sync();

        self::assertSame(SyncRunStatus::FAILED, $run->getStatus(), self::describe($run));
        $errors = $this->errorItems($run);
        self::assertNotSame([], $errors, self::describe($run));
        self::assertStringContainsString('9001', $errors[count($errors) - 1]->getReason());
        self::assertSame(777, $this->storedWorklogId($entryId));
    }

    /**
     * Jira refuses the token for the delete of the worklog the run booked for an entry
     * linked elsewhere: the run stops for the reconnect, and its report names the
     * worklog left in Jira with an item of the entry, its issue and the worklog id,
     * since the user cannot read the log. The item holds no authorize URL.
     */
    public function testARefusedTokenForTheCleanupDeleteNamesTheWorklogLeftInTheRunReport(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setStart('08:00:00')->setEnd('09:00:00');
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->duringNextWrite = fn () => $this->linkAsUser($entryId, 777);
        $this->deleteFailure = new JiraApiUnauthorizedException('Unauthorized, authorize at https://jira.example.com/plugins/servlet/oauth/authorize?oauth_token=secret', 401);

        $run = $this->sync();

        self::assertSame(SyncRunStatus::FAILED, $run->getStatus(), self::describe($run));
        $left = array_values(array_filter($this->errorItems($run), static fn (SyncRunItem $item): bool => 9001 === $item->getRemoteWorklogId()));
        self::assertCount(1, $left, self::describe($run));
        self::assertSame($entryId, $left[0]->getEntry()?->getId());
        self::assertSame('TIM-1', $left[0]->getIssueKey());
        self::assertSame('worklog left in Jira, remove it there: TIM-1, worklog 9001', $left[0]->getReason());
        foreach ($this->errorItems($run) as $item) {
            self::assertStringNotContainsString('oauth_token', $item->getReason() . json_encode($item->getPayload(), JSON_THROW_ON_ERROR));
        }

        self::assertSame(777, $this->storedWorklogId($entryId));
    }

    /**
     * Without another request, the run stores the link Jira returned.
     */
    public function testANewLinkIsStored(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setStart('08:00:00')->setEnd('09:00:00');
        $this->entityManager->flush();

        $this->pushAndFlush($entry);

        self::assertSame(9001, $this->storedWorklogId((int) $entry->getId()));
    }

    /**
     * The entry's worklog moved to another issue in Jira (a new id there), and the run
     * relinks the entry to it and moves the entry to that issue. When the user saves the
     * entry meanwhile, the move is refused, and so is the link: the entry keeps its
     * worklog id and its sync base, and the run counts no relink but an error item. The
     * moved worklog stays unmatched, so the next run relinks it as the test below does.
     */
    public function testARelinkWhoseIssueMoveIsRefusedKeepsTheOldLink(): void
    {
        $entryId = $this->entryWhoseWorklogMoved('TIM-2');
        $this->duringNextWorklogRead = fn () => $this->saveAsUser($entryId, 'changed by the user');

        $first = $this->sync();

        self::assertSame(501, $this->storedWorklogId($entryId), self::describe($first));
        self::assertSame('TIM-1', $this->storedTicket($entryId));
        self::assertSame('U1', $this->storedBaseUpdatedAt($entryId), 'the base stays the one of the linked worklog');
        self::assertArrayNotHasKey('relinked', $first->getCounters(), self::describe($first));
        $errors = $this->errorItems($first);
        self::assertCount(1, $errors, self::describe($first));
        self::assertStringStartsWith('relink issue move failed: the entry was changed', $errors[0]->getReason());
        self::assertSame('changed by the user', $this->storedDescription($entryId));
    }

    /**
     * Without another write, the run links the entry to the moved worklog and moves it to
     * that issue, in one guarded write.
     */
    public function testARelinkMovesTheEntryToTheIssueOfItsMovedWorklog(): void
    {
        $entryId = $this->entryWhoseWorklogMoved('TIM-2');

        $run = $this->sync();

        self::assertSame(600, $this->storedWorklogId($entryId), self::describe($run));
        self::assertSame('TIM-2', $this->storedTicket($entryId));
        self::assertSame('U2', $this->storedBaseUpdatedAt($entryId));
        self::assertSame(1, $run->getCounters()['relinked'] ?? 0, self::describe($run));
        self::assertSame(0, $run->getCounters()['errors'] ?? 0, self::describe($run));
    }

    /**
     * The entry's worklog was replaced by another one on the same issue, and the run
     * relinks the entry to it. When the user saves the entry meanwhile, the relink is
     * refused like a move: a pull of another run that read the entry before cannot
     * tell a relinked entry from the one it read, so the link goes through the same
     * version check.
     */
    public function testARelinkOnTheSameIssueIsRefusedWhenTheEntryChangedMeanwhile(): void
    {
        $entryId = $this->entryWhoseWorklogMoved('TIM-1');
        $this->duringNextWorklogRead = fn () => $this->saveAsUser($entryId, 'changed by the user');

        $run = $this->sync();

        $this->assertRelinkRefusedAsChanged($entryId, $run, 'relink failed: the entry was changed');
    }

    public function testARelinkOnTheSameIssueLinksTheEntryToTheNewWorklog(): void
    {
        $entryId = $this->entryWhoseWorklogMoved('TIM-1');

        $run = $this->sync();

        self::assertSame(600, $this->storedWorklogId($entryId), self::describe($run));
        self::assertSame('TIM-1', $this->storedTicket($entryId));
        self::assertSame('U2', $this->storedBaseUpdatedAt($entryId));
        self::assertSame(1, $run->getCounters()['relinked'] ?? 0, self::describe($run));
    }

    /**
     * A move to an issue that belongs to no project cannot take the entry along. The
     * entry is still linked to the moved worklog, which the deleted one's id no longer
     * names and no later run would report, and the move is an error item naming it. The
     * next run finds that worklog missing on the entry's issue and parks the entry as
     * orphaned, without a write to Jira.
     */
    public function testARelinkToAnIssueOfNoProjectLinksTheMovedWorklogAndReportsTheMove(): void
    {
        $entryId = $this->entryWhoseWorklogMoved('NOPE-9');

        $run = $this->sync();

        self::assertSame(600, $this->storedWorklogId($entryId), self::describe($run));
        self::assertSame('TIM-1', $this->storedTicket($entryId));
        self::assertSame('U2', $this->storedBaseUpdatedAt($entryId));
        self::assertSame(1, $run->getCounters()['relinked'] ?? 0, self::describe($run));
        $errors = $this->errorItems($run);
        self::assertCount(1, $errors, self::describe($run));
        self::assertStringStartsWith('relink issue move failed: target project unresolved', $errors[0]->getReason());
        self::assertSame(600, $errors[0]->getRemoteWorklogId());
        self::assertSame('NOPE-9', $errors[0]->getIssueKey());

        $next = $this->sync();

        self::assertSame(['orphaned' => 1], $next->getCounters(), self::describe($next));
        self::assertSame([600], array_keys($this->jiraWorklogs), 'the moved worklog is neither deleted nor booked again');
        self::assertSame(600, $this->storedWorklogId($entryId));
    }

    /**
     * The link to a worklog moved to an issue of no project is written under the version
     * check too: a user save during the run refuses it, and the entry keeps its link.
     */
    public function testARelinkToAnIssueOfNoProjectIsRefusedWhenTheEntryChangedMeanwhile(): void
    {
        $entryId = $this->entryWhoseWorklogMoved('NOPE-9');
        $this->duringNextWorklogRead = fn () => $this->saveAsUser($entryId, 'changed by the user');

        $run = $this->sync();

        $this->assertRelinkRefusedAsChanged($entryId, $run, 'relink issue move failed: the entry was changed');
    }

    /**
     * A linked entry, in sync with Jira, whose worklog Jira moved to another issue,
     * where it has a new id (600).
     */
    /**
     * The worklog of a linked entry in sync with Jira is gone from Jira: the run deletes the
     * entry and completes, and its report names the deletion.
     */
    public function testAnEntryWhoseWorklogIsGoneIsDeletedAndTheRunCompletes(): void
    {
        $entryId = $this->entryWhoseWorklogIsGone();

        $run = $this->sync();

        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus(), self::describe($run));
        self::assertSame(1, $run->getCounters()['deleted_local'] ?? 0, self::describe($run));
        self::assertFalse($this->dbal->fetchOne('SELECT id FROM entries WHERE id = ?', [$entryId]));
        self::assertStringContainsString('local_only TIM-1: remote worklog absent; local entry removed', self::describe($run));
    }

    /**
     * Own review of #1151: a pull refreshes the entry's sync state from the worklog the run read,
     * and the state then names the Jira of that run, also when it named another one before (an
     * entry first synced elsewhere). The linked-entry lookups trust that Jira (#1135).
     */
    public function testAPullMovesTheSyncStateToTheTicketSystemOfTheRun(): void
    {
        $entryId = (int) $this->linkedEntryChangedInJira(501, '08:00:00', '09:00:00')->getId();
        $elsewhere = new TicketSystem()
            ->setName('elsewhere')->setUrl('https://elsewhere.example.com')
            ->setType(TicketSystemType::JIRA)->setBookTime(true);
        $elsewhere->setTicketUrl('https://elsewhere.example.com/browse/{ticket}');
        $elsewhere->setLogin('elsewhere');
        $elsewhere->setPassword('elsewhere');
        $this->entityManager->persist($elsewhere);
        $this->entityManager->flush();
        $this->dbal->executeStatement('UPDATE worklog_sync_state SET ticket_system_id = ? WHERE entry_id = ?', [$elsewhere->getId(), $entryId]);

        $run = $this->sync();

        self::assertSame(1, $run->getCounters()['pulled'] ?? 0, self::describe($run));
        $stateTicketSystemId = $this->dbal->fetchOne('SELECT ticket_system_id FROM worklog_sync_state WHERE entry_id = ?', [$entryId]);
        self::assertIsNumeric($stateTicketSystemId);
        self::assertSame((int) $this->ticketSystem->getId(), (int) $stateTicketSystemId);
    }

    /**
     * Own review of #1151: the user deletes the entry, or links it to another worklog, while the
     * run reads its worklog (deleting the entry deletes that worklog in Jira, so the read finds
     * none). The run leaves the entry: no deletion, no park, no error item.
     */
    #[DataProvider('changedBeforeTheAbsenceProvider')]
    public function testAnEntryDeletedOrRelinkedWhileTheRunReadsItsWorklogIsLeftWithoutAnError(string $change): void
    {
        $entryId = $this->entryWhoseWorklogIsGone();
        $this->duringNextWorklogRead = fn () => 'delete' === $change
            ? $this->dbal->executeStatement('DELETE FROM entries WHERE id = ?', [$entryId])
            : $this->linkAsUser($entryId, 9005);

        $run = $this->sync();

        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus(), self::describe($run));
        self::assertSame(0, $run->getCounters()['errors'] ?? 0, self::describe($run));
        self::assertSame(0, $run->getCounters()['deleted_local'] ?? 0, self::describe($run));
        self::assertSame(0, $run->getCounters()['orphaned'] ?? 0, self::describe($run));
        if ('link' === $change) {
            self::assertSame(9005, $this->storedWorklogId($entryId));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function changedBeforeTheAbsenceProvider(): iterable
    {
        yield 'entry deleted' => ['delete'];
        yield 'entry linked to another worklog' => ['link'];
    }

    /**
     * Own review of #1151: another entry of this Jira, created first and outside the run, holds the
     * same worklog id. The run handles the absence for the entry it reconciled, not for whichever
     * entry the id finds.
     */
    public function testAGoneWorklogIsHandledForTheEntryTheRunReconciledWhenAnotherEntryHoldsItsId(): void
    {
        $other = $this->createSyncEntry($this->admin, self::DAY)->setStart('14:00:00')->setEnd('15:00:00')->setDescription('another entry');
        $other->setWorklogId(501)->setSyncedToTicketsystem(true);
        $this->entityManager->flush();
        $otherId = (int) $other->getId();
        $entryId = $this->entryWhoseWorklogIsGone();

        $run = $this->sync();

        self::assertSame(1, $run->getCounters()['deleted_local'] ?? 0, self::describe($run));
        self::assertFalse($this->dbal->fetchOne('SELECT id FROM entries WHERE id = ?', [$entryId]));
        self::assertSame(0, $run->getCounters()['orphaned'] ?? 0, self::describe($run));
        self::assertNotFalse($this->dbal->fetchOne('SELECT id FROM entries WHERE id = ?', [$otherId]));
    }

    /**
     * CodeRabbit on #1130: the user saves the entry after the run read it, before the run deletes
     * it for its worklog's absence. The entry is not deleted: the save is newer than the absence.
     */
    public function testAnEntryTheUserChangedDuringTheRunIsNotDeletedForItsGoneWorklog(): void
    {
        $entryId = $this->entryWhoseWorklogIsGone();
        $this->afterTheRunFoundTheEntry(fn () => $this->saveAsUser($entryId, 'changed by the user'));

        $run = $this->sync();

        self::assertNotSame(SyncRunStatus::FAILED, $run->getStatus(), self::describe($run));
        self::assertSame(0, $run->getCounters()['deleted_local'] ?? 0, self::describe($run));
        self::assertSame('changed by the user', $this->storedDescription($entryId));
        self::assertSame(1, $run->getCounters()['errors'] ?? 0, self::describe($run));
        self::assertStringContainsString('delete failed: the entry was changed', self::describe($run));
    }

    /**
     * CodeRabbit on #1130: a decision on a lost create links the entry to the worklog the create
     * booked after the run read the entry, before the run deletes it for its old worklog's
     * absence. The entry keeps the new link.
     */
    public function testAnEntryLinkedElsewhereDuringTheRunIsNotDeletedForItsOldWorklog(): void
    {
        $entryId = $this->entryWhoseWorklogIsGone();
        $this->afterTheRunFoundTheEntry(fn () => $this->linkAsUser($entryId, 9005));

        $run = $this->sync();

        self::assertNotSame(SyncRunStatus::FAILED, $run->getStatus(), self::describe($run));
        self::assertSame(0, $run->getCounters()['deleted_local'] ?? 0, self::describe($run));
        self::assertSame(9005, $this->storedWorklogId($entryId));
        self::assertStringContainsString('delete failed: the entry was changed', self::describe($run));
    }

    /**
     * CodeRabbit on #1130: a save opens a create of the entry after the run found none open, and
     * the create's answer may get lost. The run does not delete the entry for its old worklog's
     * absence: the create may have booked the worklog that replaces it.
     */
    public function testAnEntryWhoseCreateOpenedDuringTheRunIsNotDeletedForItsOldWorklog(): void
    {
        $entryId = $this->entryWhoseWorklogIsGone();
        $ticketSystemId = (int) $this->ticketSystem->getId();
        $userId = (int) $this->developer->getId();
        $this->afterTheRunFoundTheEntry(fn () => $this->dbal->insert('worklog_create_attempts', ['entry_ref' => $entryId, 'ticket_system_id' => $ticketSystemId, 'issue_key' => 'TIM-1', 'sent_by_user_id' => $userId, 'author_user_id' => $userId, 'state' => 'pending', 'link_before' => 501]));

        $run = $this->sync();

        self::assertNotSame(SyncRunStatus::FAILED, $run->getStatus(), self::describe($run));
        self::assertSame(0, $run->getCounters()['deleted_local'] ?? 0, self::describe($run));
        self::assertSame(1, $run->getCounters()['absence_lost_push'] ?? 0, self::describe($run));
        self::assertSame(501, $this->storedWorklogId($entryId));
    }

    /**
     * CodeRabbit on #1130: as above, but the entry was changed locally since its last sync, so
     * the absence would park it as orphaned. A create opened, or a link stored, after the run
     * looked keeps the park from being written: the entry is checked under its row lock first.
     */
    #[DataProvider('changeAfterTheLookProvider')]
    public function testAChangedEntryIsNotParkedWhenItChangesAfterTheRunLooked(string $change): void
    {
        $entryId = $this->entryWhoseWorklogIsGone();
        $this->saveAsUser($entryId, 'changed since the sync');
        $ticketSystemId = (int) $this->ticketSystem->getId();
        $userId = (int) $this->developer->getId();
        $this->afterTheRunFoundTheEntry(fn () => 'create' === $change
            ? $this->dbal->insert('worklog_create_attempts', ['entry_ref' => $entryId, 'ticket_system_id' => $ticketSystemId, 'issue_key' => 'TIM-1', 'sent_by_user_id' => $userId, 'author_user_id' => $userId, 'state' => 'pending', 'link_before' => 501])
            : $this->dbal->executeStatement('UPDATE entries SET worklog_id = 777 WHERE id = ?', [$entryId]));

        $run = $this->sync();

        self::assertNotSame(SyncRunStatus::FAILED, $run->getStatus(), self::describe($run));
        self::assertSame(0, $run->getCounters()['orphaned'] ?? 0, self::describe($run));
        self::assertNotSame(WorklogSyncStatus::ORPHANED->value, $this->dbal->fetchOne('SELECT status FROM worklog_sync_state WHERE entry_id = ?', [$entryId]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function changeAfterTheLookProvider(): iterable
    {
        yield 'a create opened' => ['create'];
        yield 'another worklog linked' => ['link'];
    }

    /**
     * Runs $then once, after the run found the entry whose worklog is gone and looked at its
     * open creates: between that look and the deletion.
     */
    private function afterTheRunFoundTheEntry(Closure $then): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $allowed = self::getContainer()->getParameter('app.worklog_create_attempts.allowed_outer_transactions');
        self::assertIsNumeric($allowed);
        self::getContainer()->set(WorklogCreateAttempts::class, new class($entityManager, $clock, (int) $allowed, $then) extends WorklogCreateAttempts {
            public function __construct(EntityManagerInterface $entityManager, ClockInterface $clock, int $allowed, private ?Closure $then)
            {
                parent::__construct($entityManager, $clock, $allowed);
            }

            public function openFor(int $entryRef): array
            {
                $open = parent::openFor($entryRef);
                $then = $this->then;
                $this->then = null;
                if ($then instanceof Closure) {
                    $then();
                }

                return $open;
            }
        });
    }

    /**
     * #1139: the user deletes a linked entry after the run read Jira. The delete removes the
     * worklog in Jira and then the entry, so the run finds no entry for the worklog it read;
     * the worklog is gone, and the run must not import it as a new entry.
     */
    public function testARunDoesNotImportTheWorklogOfAnEntryDeletedAfterItsRead(): void
    {
        $this->connectDeveloper();
        $entryId = (int) $this->linkedEntryInSyncWithJira(501)->getId();
        $this->afterNextIssueRead = function () use ($entryId): void {
            $this->deleteAsUser($entryId, 501);
        };

        $run = $this->sync();

        self::assertSame(0, $this->developerEntryCount(), self::describe($run));
        self::assertArrayNotHasKey('created', $run->getCounters(), self::describe($run));
        self::assertSame(1, $run->getCounters()['gone_before_import'] ?? 0, self::describe($run));
        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus(), self::describe($run));
    }

    /**
     * #1139: a save moves the entry to another ticket after the run read Jira. The save
     * deletes the old worklog and unlinks the entry, which the run then books anew; the
     * old worklog is gone and must not come back as a second entry.
     */
    public function testARunDoesNotImportTheWorklogASaveWithdrewAfterItsRead(): void
    {
        $this->connectDeveloper();
        $entryId = (int) $this->linkedEntryInSyncWithJira(501)->getId();
        $this->afterNextIssueRead = function () use ($entryId): void {
            unset($this->jiraWorklogs[501]);
            $this->dbal->executeStatement('UPDATE entries SET worklog_id = NULL, synced_to_ticketsystem = 0, version = version + 1 WHERE id = ?', [$entryId]);
        };

        $run = $this->sync();

        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
        self::assertArrayNotHasKey('created', $run->getCounters(), self::describe($run));
        self::assertNotSame(501, $this->storedWorklogId($entryId));
    }

    /**
     * #1139: the import reads an issue's worklogs and then imports them one by one. A worklog
     * whose entry the user deletes in between is gone and is not imported.
     */
    public function testAnImportDoesNotImportTheWorklogOfAnEntryDeletedAfterItsRead(): void
    {
        $entryId = (int) $this->linkedEntryInSyncWithJira(501)->getId();
        $this->afterNextIssueRead = function () use ($entryId): void {
            $this->deleteAsUser($entryId, 501);
        };

        $run = $this->import();

        self::assertSame(0, $this->developerEntryCount(), self::describe($run));
        self::assertArrayNotHasKey('created', $run->getCounters(), self::describe($run));
    }

    /**
     * #1139: the delete removes the worklog in Jira before the entry. The import therefore
     * checks the link first and reads Jira after: a delete that lands between the two would
     * otherwise pass both checks.
     */
    public function testAnImportReadsJiraAfterItFoundNoEntryForTheWorklog(): void
    {
        $entryId = (int) $this->linkedEntryInSyncWithJira(501)->getId();
        $this->afterNextWorklogRead = function () use ($entryId): void {
            $this->deleteAsUser($entryId, 501);
        };

        $run = $this->import();

        self::assertSame(1, $run->getCounters()['already_linked'] ?? 0, self::describe($run));
        self::assertArrayNotHasKey('created', $run->getCounters(), self::describe($run));
        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
    }

    /**
     * #1139: Jira refusing to read the worklog again (a 4xx answer such as 403) leaves it out of
     * this run, or of a standalone import, as an error item with Jira's own words, and the run
     * goes on; the next run imports it.
     */
    #[DataProvider('provideStandaloneImport')]
    public function testAWorklogJiraRefusesToReadAgainIsNotImportedAndReported(bool $standalone): void
    {
        $this->connectDeveloper();
        $this->publish(777, (int) strtotime('2030-05-14 13:00:00 UTC'), 30, 'booked in Jira only');
        $url = 'https://jira.example.com/rest/api/2/issue/TIM-1/worklog/777';
        $this->worklogReadFailure = new JiraApiException('Client error: GET ' . $url . ' resulted in a 403 Forbidden response', 403, null, new ClientException('Forbidden', new Request('GET', $url), new Response(403, [], '{"errorMessages":["You do not have the permission to see the specified issue."]}')));

        $run = $standalone ? $this->import() : $this->sync();

        self::assertSame(0, $this->developerEntryCount(), self::describe($run));
        $errors = $this->errorItems($run);
        self::assertCount(1, $errors, self::describe($run));
        self::assertSame(777, $errors[0]->getRemoteWorklogId());
        self::assertSame('worklog not imported, Jira failed its read: Jira: You do not have the permission to see the specified issue.', $errors[0]->getReason());
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus());
    }

    /**
     * #1139: a reason longer than its column is cut between characters, never inside one, so
     * the item is stored and the run ends as it should.
     */
    #[DataProvider('provideStandaloneImport')]
    public function testALongRefusalOfTheReadAgainIsCutBetweenCharacters(bool $standalone): void
    {
        $this->connectDeveloper();
        $this->publish(777, (int) strtotime('2030-05-14 13:00:00 UTC'), 30, 'booked in Jira only');
        // The item reason's prefix and "Jira: " leave the multibyte characters across byte 255.
        $this->worklogReadFailure = new JiraApiException(str_repeat('a', 204) . str_repeat('ä', 20), 403);

        $run = $standalone ? $this->import() : $this->sync();

        $errors = $this->errorItems($run);
        self::assertCount(1, $errors, self::describe($run));
        self::assertTrue(mb_check_encoding($errors[0]->getReason(), 'UTF-8'));
        self::assertSame(255, mb_strlen($errors[0]->getReason()));
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus(), self::describe($run));
    }

    /**
     * #1139: a refused token on the read again ends the run, as on a write; the run does not
     * send one failing read per worklog left to import.
     */
    #[DataProvider('provideStandaloneImport')]
    public function testARunEndsWhenJiraRefusesTheTokenOnTheReadAgain(bool $standalone): void
    {
        $this->connectDeveloper();
        $this->publish(777, (int) strtotime('2030-05-14 13:00:00 UTC'), 30, 'first');
        $this->publish(778, (int) strtotime('2030-05-14 15:00:00 UTC'), 30, 'second', issueKey: 'TIM-2');
        $this->everyWorklogReadFailure = new JiraApiUnauthorizedException('Jira: 401 - Unauthorized.', 401);

        $run = $standalone ? $this->import() : $this->sync();

        self::assertSame(0, $this->developerEntryCount(), self::describe($run));
        self::assertSame(SyncRunStatus::FAILED, $run->getStatus(), self::describe($run));
        self::assertSame(1, $this->worklogReads, self::describe($run));
    }

    /**
     * #1155: a 429, a 5xx or no answer on the read again leaves the worklogs of that issue out
     * of this run as error items, and the run goes on with the next issue: the next run imports
     * them. Jira is asked once per issue, never once per worklog.
     */
    #[DataProvider('provideTransientReadFailures')]
    public function testATransientFailureOfTheReadAgainLeavesOutOneIssueAndTheRunGoesOn(JiraApiException $failure, bool $standalone): void
    {
        $this->connectDeveloper();
        $this->publish(777, (int) strtotime('2030-05-14 13:00:00 UTC'), 30, 'first');
        $this->publish(778, (int) strtotime('2030-05-14 15:00:00 UTC'), 30, 'second');
        $this->publish(779, (int) strtotime('2030-05-14 17:00:00 UTC'), 30, 'on the next issue', issueKey: 'TIM-2');
        $this->worklogReadFailure = $failure;

        $run = $standalone ? $this->import() : $this->sync();

        self::assertSame([779], array_map(static fn (mixed $worklogId): int => is_numeric($worklogId) ? (int) $worklogId : -1, $this->dbal->fetchFirstColumn('SELECT worklog_id FROM entries WHERE user_id = ? AND day = ?', [$this->developer->getId(), self::DAY])), self::describe($run));
        $errors = $this->errorItems($run);
        self::assertSame([777, 778], array_map(static fn (SyncRunItem $item): ?int => $item->getRemoteWorklogId(), $errors), self::describe($run));
        self::assertSame('worklog not imported, Jira failed its read: ' . $failure->getMessage(), $errors[0]->getReason());
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus(), self::describe($run));
        self::assertSame(2, $this->worklogReads, self::describe($run));
    }

    /**
     * @return iterable<string, array{JiraApiException, bool}>
     */
    public static function provideTransientReadFailures(): iterable
    {
        foreach (['sync' => false, 'import' => true] as $name => $standalone) {
            yield $name . ', 429' => [new JiraApiException('Too Many Requests', 429), $standalone];
            yield $name . ', 503' => [new JiraApiException('Service Unavailable', 503), $standalone];
            yield $name . ', no answer' => [new JiraApiException('cURL error 28: timed out', 0), $standalone];
        }
    }

    /**
     * #1155: the worklogs of one issue are read again in one request, not one request each.
     */
    #[DataProvider('provideStandaloneImport')]
    public function testTheReadAgainAsksJiraOncePerIssue(bool $standalone): void
    {
        $this->connectDeveloper();
        $this->publish(777, (int) strtotime('2030-05-14 13:00:00 UTC'), 30, 'first');
        $this->publish(778, (int) strtotime('2030-05-14 15:00:00 UTC'), 30, 'second');

        $run = $standalone ? $this->import() : $this->sync();

        self::assertSame(2, $this->developerEntryCount(), self::describe($run));
        self::assertSame(1, $this->worklogReads, self::describe($run));
    }

    /**
     * #1155: a run that a refused token ended records that refusal, so the UI offers to connect
     * Jira again, also when classifying the days it imported fails afterwards: PHP keeps the
     * refusal as the previous exception of the failure thrown in the finally block, and the run
     * finds it there.
     */
    #[DataProvider('provideStandaloneImport')]
    public function testARefusedTokenStaysTheFailureWhenClassifyingTheDaysFails(bool $standalone): void
    {
        $this->connectDeveloper();
        $this->publish(777, (int) strtotime('2030-05-14 13:00:00 UTC'), 30, 'imported first');
        $this->publish(778, (int) strtotime('2030-05-14 15:00:00 UTC'), 30, 'read refused', issueKey: 'TIM-2');
        $this->duringNextWorklogRead = function (): void {
            $this->duringNextWorklogRead = function (): void {
                $this->worklogReadFailure = new JiraApiUnauthorizedException('Jira: 401 - Unauthorized.', 401);
            };
        };
        $this->failDayClassification();

        $run = $standalone ? $this->import() : $this->sync();

        self::assertSame(SyncRunStatus::FAILED, $run->getStatus(), self::describe($run));
        self::assertSame(['Jira: 401 - Unauthorized.'], array_map(static fn (SyncRunItem $item): string => $item->getReason(), $this->errorItems($run)), self::describe($run));
    }

    /** Classifying a day fails, as a failing database would make it. */
    private function failDayClassification(): void
    {
        $managerRegistry = self::getContainer()->get(ManagerRegistry::class);
        self::assertInstanceOf(ManagerRegistry::class, $managerRegistry);
        self::getContainer()->set(DayClassService::class, new class($managerRegistry) extends DayClassService {
            public function recalculate(int $userId, string $day): void
            {
                throw new RuntimeException('day classification failed');
            }
        });
    }

    /**
     * #1139: a refused token on the read again ends the run after it imported an earlier
     * worklog. The day of that entry is still classified, as at the end of a run that went
     * through.
     */
    #[DataProvider('provideStandaloneImport')]
    public function testARunEndedByTheReadAgainClassifiesTheDaysItImported(bool $standalone): void
    {
        $this->connectDeveloper();
        $this->publish(777, (int) strtotime('2030-05-14 13:00:00 UTC'), 30, 'imported first');
        $this->publish(778, (int) strtotime('2030-05-14 15:00:00 UTC'), 30, 'read refused', issueKey: 'TIM-2');
        $this->duringNextWorklogRead = function (): void {
            $this->duringNextWorklogRead = function (): void {
                $this->worklogReadFailure = new JiraApiUnauthorizedException('Jira: 401 - Unauthorized.', 401);
            };
        };

        $run = $standalone ? $this->import() : $this->sync();

        self::assertSame(SyncRunStatus::FAILED, $run->getStatus(), self::describe($run));
        self::assertSame([['worklog_id' => 777, 'class' => EntryClass::DAYBREAK->value]], $this->dbal->fetchAllAssociative('SELECT worklog_id, class FROM entries WHERE user_id = ? AND day = ?', [$this->developer->getId(), self::DAY]), self::describe($run));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideStandaloneImport(): iterable
    {
        yield 'sync run' => [false];
        yield 'standalone import' => [true];
    }

    /**
     * #1140: a person resolves a conflict whose worklog Jira deleted with "remote wins": the entry
     * and its sync state are deleted, and a later flush of the same request does not fail on the
     * removed entry.
     */
    /**
     * #1133: the user changed the description and Jira the duration since the last sync.
     * The run merges both and pushes the merge against the worklog it merged from, so
     * the push's lease holds: the worklog ends with both changes and nothing is parked.
     */
    public function testAMergePushesAgainstTheWorklogItMergedFrom(): void
    {
        $entryId = (int) $this->linkedEntryInSyncWithJira(501)->getId();
        $this->saveAsUser($entryId, 'changed by the user');
        $this->publish(501, (int) strtotime($this->jiraWorklogs[501]['worklog']->started ?? ''), 90, 'planning', 'U2');

        $run = $this->sync();

        self::assertSame(1, $run->getCounters()['merged'] ?? 0, self::describe($run));
        self::assertArrayNotHasKey('conflicts', $run->getCounters(), self::describe($run));
        self::assertCount(0, $run->getItems(), self::describe($run));
        self::assertSame(90 * 60, $this->jiraWorklogs[501]['worklog']->timeSpentSeconds);
        self::assertSame('changed by the user', $this->jiraWorklogs[501]['worklog']->comment);
        self::assertSame(90, $this->storedDuration($entryId));
        self::assertSame('changed by the user', $this->storedDescription($entryId));
        self::assertSame('2030-05-14T18:00:00.000+0000', $this->storedBaseUpdatedAt($entryId));
    }

    /**
     * #1133: Jira refuses the merge's push. The entry holds the pulled change, so the worklog
     * the run read becomes its base, but the state records no sync: it keeps its status and
     * its last sync time, as before the merge.
     */
    public function testARefusedMergePushRecordsNoSync(): void
    {
        $entryId = (int) $this->linkedEntryInSyncWithJira(501)->getId();
        $this->dbal->executeStatement("UPDATE worklog_sync_state SET last_synced_at = '2030-05-01 10:00:00' WHERE entry_id = ?", [$entryId]);
        $this->saveAsUser($entryId, 'changed by the user');
        $this->publish(501, (int) strtotime($this->jiraWorklogs[501]['worklog']->started ?? ''), 90, 'planning', 'U2');
        $this->writeFailure = new JiraApiException('Forbidden', 403);

        $run = $this->sync();

        self::assertSame(1, $run->getCounters()['errors'] ?? 0, self::describe($run));
        self::assertArrayNotHasKey('merged', $run->getCounters(), self::describe($run));
        self::assertSame('planning', $this->jiraWorklogs[501]['worklog']->comment);
        $state = $this->dbal->fetchAssociative('SELECT status, last_synced_at, base_updated_at FROM worklog_sync_state WHERE entry_id = ?', [$entryId]);
        self::assertSame(['status' => WorklogSyncStatus::IN_SYNC->value, 'last_synced_at' => '2030-05-01 10:00:00', 'base_updated_at' => 'U2'], $state, self::describe($run));
    }

    /**
     * #1133: Jira changes the worklog again after the run read the version it merged
     * from. The push's lease no longer holds, so the merge is parked as a conflict and
     * Jira keeps its newest change.
     */
    public function testAMergeIsParkedWhenJiraChangesTheWorklogAgainAfterTheRunReadIt(): void
    {
        $entryId = (int) $this->linkedEntryInSyncWithJira(501)->getId();
        $this->saveAsUser($entryId, 'changed by the user');
        $started = (int) strtotime($this->jiraWorklogs[501]['worklog']->started ?? '');
        $this->publish(501, $started, 90, 'planning', 'U2');
        $this->duringNextWorklogRead = function () use ($started): void {
            $this->publish(501, $started, 90, 'changed in Jira again', 'U3');
        };

        $run = $this->sync();

        self::assertSame(1, $run->getCounters()['conflicts'] ?? 0, self::describe($run));
        self::assertArrayNotHasKey('merged', $run->getCounters(), self::describe($run));
        self::assertSame('changed in Jira again', $this->jiraWorklogs[501]['worklog']->comment);
        $items = $run->getItems()->toArray();
        self::assertCount(1, $items, self::describe($run));
        self::assertSame('push lease lost: remote changed since base; parked as conflict', $items[0]->getReason());
    }

    #[DataProvider('provideParkedStatuses')]
    public function testRemoteWinsOnAWorklogDeletedInJiraDeletesTheEntryAndItsState(WorklogSyncStatus $status): void
    {
        $entryId = $this->entryWhoseWorklogIsGone();
        $this->dbal->executeStatement('UPDATE worklog_sync_state SET status = ? WHERE entry_id = ?', [$status->value, $entryId]);
        $this->entityManager->clear();
        $state = $this->entityManager->getRepository(WorklogSyncState::class)->findOneBy(['entry' => $entryId]);
        self::assertInstanceOf(WorklogSyncState::class, $state);
        $developer = $this->entityManager->find(User::class, $this->developer->getId());
        self::assertInstanceOf(User::class, $developer);
        $service = self::getContainer()->get(ConflictResolutionService::class);
        self::assertInstanceOf(ConflictResolutionService::class, $service);

        $result = $service->resolve($state, 'remote', $developer);
        $this->entityManager->flush();

        self::assertTrue($result->resolved, $result->reason);
        self::assertSame('deleted_local', $result->action);
        self::assertFalse($this->dbal->fetchOne('SELECT id FROM entries WHERE id = ?', [$entryId]));
        self::assertFalse($this->dbal->fetchOne('SELECT id FROM worklog_sync_state WHERE entry_id = ?', [$entryId]));
    }

    /**
     * CodeRabbit on #1130: an entry parked as orphaned whose worklog Jira has after all (a park
     * that raced a link, or a worklog restored in Jira). "Remote wins" reads the worklog first
     * and takes Jira's values instead of deleting the entry.
     */
    public function testRemoteWinsOnAnOrphanedEntryWhoseWorklogJiraHasKeepsTheEntry(): void
    {
        $entryId = (int) $this->linkedEntryInSyncWithJira(501)->getId();
        $this->dbal->executeStatement('UPDATE worklog_sync_state SET status = ? WHERE entry_id = ?', [WorklogSyncStatus::ORPHANED->value, $entryId]);
        $this->entityManager->clear();
        $state = $this->entityManager->getRepository(WorklogSyncState::class)->findOneBy(['entry' => $entryId]);
        self::assertInstanceOf(WorklogSyncState::class, $state);
        $developer = $this->entityManager->find(User::class, $this->developer->getId());
        self::assertInstanceOf(User::class, $developer);
        $service = self::getContainer()->get(ConflictResolutionService::class);
        self::assertInstanceOf(ConflictResolutionService::class, $service);

        $result = $service->resolve($state, 'remote', $developer);
        $this->entityManager->flush();

        self::assertNotSame('deleted_local', $result->action, $result->reason);
        self::assertSame(501, $this->storedWorklogId($entryId));
    }

    /**
     * Code review on #1130: "local wins" recreated an orphaned entry's worklog and lost the
     * answer, so a create of the entry stays open. "Remote wins" then found no worklog and
     * deleted the entry, and the next decision of the create deleted the worklog Jira holds.
     * The resolution is refused while the create is open.
     */
    public function testRemoteWinsIsRefusedWhileACreateOfTheEntryIsOpen(): void
    {
        $entryId = $this->entryWhoseWorklogIsGone();
        $this->dbal->executeStatement('UPDATE worklog_sync_state SET status = ? WHERE entry_id = ?', [WorklogSyncStatus::ORPHANED->value, $entryId]);
        $userId = (int) $this->developer->getId();
        $this->dbal->insert('worklog_create_attempts', ['entry_ref' => $entryId, 'ticket_system_id' => (int) $this->ticketSystem->getId(), 'issue_key' => 'TIM-1', 'sent_by_user_id' => $userId, 'author_user_id' => $userId, 'state' => 'pending', 'link_before' => 501]);
        $this->entityManager->clear();
        $state = $this->entityManager->getRepository(WorklogSyncState::class)->findOneBy(['entry' => $entryId]);
        self::assertInstanceOf(WorklogSyncState::class, $state);
        $developer = $this->entityManager->find(User::class, $this->developer->getId());
        self::assertInstanceOf(User::class, $developer);
        $service = self::getContainer()->get(ConflictResolutionService::class);
        self::assertInstanceOf(ConflictResolutionService::class, $service);

        $result = $service->resolve($state, 'remote', $developer);
        $this->entityManager->flush();

        self::assertFalse($result->resolved, $result->action);
        self::assertSame(ConflictResolutionService::WAITS_FOR_LOST_CREATE, $result->reason);
        self::assertSame(501, $this->storedWorklogId($entryId));
    }

    /**
     * @return iterable<string, array{WorklogSyncStatus}>
     */
    public static function provideParkedStatuses(): iterable
    {
        yield 'conflict' => [WorklogSyncStatus::CONFLICT];
        yield 'orphaned' => [WorklogSyncStatus::ORPHANED];
    }

    /**
     * A linked entry in sync with Jira whose worklog (501) Jira no longer has; another worklog
     * keeps its issue in the run's search.
     */
    private function entryWhoseWorklogIsGone(): int
    {
        $entryId = (int) $this->linkedEntryInSyncWithJira(501)->getId();
        $this->publish(777, (int) strtotime('2030-05-14 13:00:00 UTC'), 30, 'keeps TIM-1 in the search');
        unset($this->jiraWorklogs[501]);

        return $entryId;
    }

    private function entryWhoseWorklogMoved(string $issueKey): int
    {
        $entry = $this->linkedEntryInSyncWithJira(501);
        unset($this->jiraWorklogs[501]);
        $projection = new EntryWorklogProjector()->project($entry);
        $this->publish(600, $projection->startedTimestamp, 60, $projection->comment, 'U2', $issueKey);

        return (int) $entry->getId();
    }

    private function storedTicket(int $entryId): string
    {
        $value = $this->dbal->fetchOne('SELECT ticket FROM entries WHERE id = ?', [$entryId]);
        self::assertIsString($value);

        return $value;
    }

    private function storedBaseUpdatedAt(int $entryId): ?string
    {
        $value = $this->dbal->fetchOne('SELECT base_updated_at FROM worklog_sync_state WHERE entry_id = ?', [$entryId]);

        return is_string($value) ? $value : null;
    }

    private function pushAndFlush(Entry $entry): WriteOutcome
    {
        $service = self::getContainer()->get(WorklogWriteService::class);
        self::assertInstanceOf(WorklogWriteService::class, $service);
        $api = self::getContainer()->get(JiraOAuthApiFactory::class)->create($this->developer, $this->ticketSystem);

        $outcome = $service->push($api, $entry, $this->ticketSystem);
        $this->entityManager->flush();

        return $outcome;
    }

    /**
     * A linked entry as the last sync left it: its worklog in Jira holds what the entry
     * holds, so the run writes it when the entry changes.
     */
    private function linkedEntryInSyncWithJira(int $worklogId): Entry
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setStart('08:00:00')->setEnd('09:00:00')->setDescription('planning');
        $entry->setWorklogId($worklogId)->setSyncedToTicketsystem(true);
        $base = new EntryWorklogProjector()->project($entry);
        $this->createSyncState($entry, WorklogSyncStatus::IN_SYNC)->setBasePayload($base->toArray())->setBaseUpdatedAt('U1');
        $this->entityManager->flush();
        $this->publish($worklogId, $base->startedTimestamp, 60, $base->comment, 'U1');

        return $entry;
    }

    /**
     * Another request links the entry to a worklog, as a save that moved it does.
     */
    private function linkAsUser(int $entryId, int $worklogId): void
    {
        $this->dbal->executeStatement('UPDATE entries SET worklog_id = ?, synced_to_ticketsystem = 1 WHERE id = ?', [$worklogId, $entryId]);
    }

    /**
     * A linked entry whose worklog was changed in Jira (90 instead of 60 minutes) since
     * the last sync: the run pulls the duration.
     */
    private function linkedEntryChangedInJira(int $worklogId, string $start, string $end): Entry
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setStart($start)->setEnd($end)->setDescription('planning');
        $entry->setWorklogId($worklogId)->setSyncedToTicketsystem(true);
        $base = new EntryWorklogProjector()->project($entry);
        $this->createSyncState($entry, WorklogSyncStatus::IN_SYNC)->setBasePayload($base->toArray())->setBaseUpdatedAt('U1');
        $this->entityManager->flush();
        $this->publish($worklogId, $base->startedTimestamp, 90, $base->comment, 'U2');

        return $entry;
    }

    /**
     * A save of the entry through the version-checked write path, as another request
     * makes it: a new description and the next version.
     */
    private function saveAsUser(int $entryId, string $description): void
    {
        $this->dbal->executeStatement('UPDATE entries SET description = ?, version = version + 1 WHERE id = ?', [$description, $entryId]);
    }

    private function storedWorklogId(int $entryId): ?int
    {
        $value = $this->dbal->fetchOne('SELECT worklog_id FROM entries WHERE id = ?', [$entryId]);

        return is_numeric($value) ? (int) $value : null;
    }

    private function storedDescription(int $entryId): string
    {
        $value = $this->dbal->fetchOne('SELECT description FROM entries WHERE id = ?', [$entryId]);
        self::assertIsString($value);

        return $value;
    }

    private function storedDuration(int $entryId): int
    {
        $value = $this->dbal->fetchOne('SELECT duration FROM entries WHERE id = ?', [$entryId]);

        return is_numeric($value) ? (int) $value : -1;
    }

    /**
     * @return list<SyncRunItem>
     */
    private function errorItems(SyncRun $syncRun): array
    {
        return array_values(array_filter($syncRun->getItems()->toArray(), static fn (SyncRunItem $item): bool => SyncItemKind::ERROR === $item->getKind()));
    }

    private static function describe(SyncRun $syncRun): string
    {
        $lines = [$syncRun->getStatus()->value . ' ' . json_encode($syncRun->getCounters(), JSON_THROW_ON_ERROR)];
        foreach ($syncRun->getItems() as $item) {
            $lines[] = $item->getKind()->value . ' ' . $item->getIssueKey() . ': ' . $item->getReason();
        }

        return implode("\n", $lines);
    }

    private function sync(): SyncRun
    {
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);
        // Each run starts from what the database holds, as a new request would.
        $this->entityManager->clear();
        $developer = $this->entityManager->find(User::class, $this->developer->getId());
        $ticketSystem = $this->entityManager->find(TicketSystem::class, $this->ticketSystem->getId());
        self::assertInstanceOf(User::class, $developer);
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);

        return $service->syncUser($developer, $developer, $ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));
    }

    private function publish(int $worklogId, int $startedTimestamp, int $minutes, string $comment, string $updated = '2030-05-14T18:00:00.000+0000', string $issueKey = 'TIM-1'): void
    {
        $this->jiraWorklogs[$worklogId] = [
            'issueKey' => $issueKey,
            'worklog' => new JiraWorkLog(
                id: $worklogId,
                comment: $comment,
                started: date('Y-m-d\TH:i:s.000O', $startedTimestamp),
                timeSpentSeconds: $minutes * 60,
                updated: $updated,
                authorAccountId: 'acc-developer',
                authorName: 'developer',
            ),
        ];
    }

    /**
     * The run refused the link of an entry the user saved meanwhile: the entry keeps
     * its worklog, its base and the user's description, and one error item says why.
     *
     * @param non-empty-string $reason the start of the error item's reason
     */
    private function assertRelinkRefusedAsChanged(int $entryId, SyncRun $run, string $reason): void
    {
        self::assertSame(501, $this->storedWorklogId($entryId), self::describe($run));
        self::assertSame('U1', $this->storedBaseUpdatedAt($entryId));
        self::assertArrayNotHasKey('relinked', $run->getCounters(), self::describe($run));
        $errors = $this->errorItems($run);
        self::assertCount(1, $errors, self::describe($run));
        self::assertStringStartsWith($reason, $errors[0]->getReason());
        self::assertSame('changed by the user', $this->storedDescription($entryId));
    }

    /**
     * The user deletes the entry as DeleteEntryAction does: its worklog in Jira first, then the
     * entry and its sync state.
     */
    private function deleteAsUser(int $entryId, int $worklogId): void
    {
        unset($this->jiraWorklogs[$worklogId]);
        $this->dbal->executeStatement('DELETE FROM worklog_sync_state WHERE entry_id = ?', [$entryId]);
        $this->dbal->executeStatement('DELETE FROM entries WHERE id = ?', [$entryId]);
    }

    /**
     * The developer's Jira connection with the account id Jira names them by: the run maps the
     * worklogs it imports to the developer through it.
     */
    private function connectDeveloper(): void
    {
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->developer)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setRemoteAccountId('acc-developer'));
        $this->entityManager->flush();
    }

    private function import(): SyncRun
    {
        $service = self::getContainer()->get(ImportWorklogsService::class);
        self::assertInstanceOf(ImportWorklogsService::class, $service);
        $this->entityManager->clear();
        $developer = $this->entityManager->find(User::class, $this->developer->getId());
        $ticketSystem = $this->entityManager->find(TicketSystem::class, $this->ticketSystem->getId());
        self::assertInstanceOf(User::class, $developer);
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);

        return $service->import($developer, $ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY), 1, ['developer']);
    }

    private function developerEntryCount(): int
    {
        return count($this->entityManager->getRepository(Entry::class)->findBy(['user' => $this->developer->getId(), 'day' => new DateTime(self::DAY)]));
    }
}
