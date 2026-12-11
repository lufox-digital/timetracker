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
use App\Entity\WorklogSyncState;
use App\Enum\SyncItemKind;
use App\Enum\SyncRunStatus;
use App\Enum\WorklogSyncStatus;
use App\Enum\WriteOutcome;
use App\Exception\Integration\Jira\JiraApiException;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Sync\EntryWorklogProjector;
use App\Service\Sync\SyncWorklogsService;
use App\Service\Sync\WorklogWriteService;
use Closure;
use DateTime;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\OptimisticLockException;
use Tests\AbstractWebTestCase;
use Tests\Traits\CreatesWorklogSyncFixtures;
use Throwable;

use function array_filter;
use function array_keys;
use function array_values;
use function count;
use function date;
use function implode;
use function is_numeric;
use function json_encode;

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

    private const string DAY = '2030-05-14';

    /** @var array<int, array{issueKey: string, worklog: JiraWorkLog}> the fake Jira's worklogs by id */
    private array $jiraWorklogs = [];

    private int $nextWorklogId = 9001;

    /** Worklogs the app created in Jira (POST), across both runs. */
    private int $createdInJira = 0;

    /** Jira refuses to delete a worklog. */
    private bool $deleteRefused = false;

    /** Runs while Jira handles the next write: the user saving an entry meanwhile. */
    private ?Closure $duringNextWrite = null;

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
        $api->method('getIssueWorklogs')->willReturnCallback($this->issueWorklogs(...));
        $api->method('getIssueWorklog')->willReturnCallback(
            fn (string $issueKey, int $worklogId): ?JiraWorkLog => ($this->jiraWorklogs[$worklogId]['issueKey'] ?? null) === $issueKey
                ? $this->jiraWorklogs[$worklogId]['worklog'] : null,
        );
        $api->method('updateEntryJiraWorkLog')->willReturnCallback(function (Entry $entry): void {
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

            unset($this->jiraWorklogs[$worklogId]);
        });
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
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

        $this->pushAndFlush($entry);

        self::assertSame(777, $this->storedWorklogId($entryId));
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
     * Without another request, the run stores the link Jira returned.
     */
    public function testANewLinkIsStored(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setStart('08:00:00')->setEnd('09:00:00');
        $this->entityManager->flush();

        $this->pushAndFlush($entry);

        self::assertSame(9001, $this->storedWorklogId((int) $entry->getId()));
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

    private function publish(int $worklogId, int $startedTimestamp, int $minutes, string $comment, string $updated = '2030-05-14T18:00:00.000+0000'): void
    {
        $this->jiraWorklogs[$worklogId] = [
            'issueKey' => 'TIM-1',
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
     * @return list<JiraWorkLog>
     */
    private function issueWorklogs(string $issueKey): array
    {
        $worklogs = [];
        foreach ($this->jiraWorklogs as $stored) {
            if ($stored['issueKey'] === $issueKey) {
                $worklogs[] = $stored['worklog'];
            }
        }

        return $worklogs;
    }

    /**
     * @return list<string>
     */
    private function issueKeys(): array
    {
        $keys = [];
        foreach ($this->jiraWorklogs as $stored) {
            $keys[$stored['issueKey']] = true;
        }

        return array_keys($keys);
    }

    private function developerEntryCount(): int
    {
        return count($this->entityManager->getRepository(Entry::class)->findBy(['user' => $this->developer->getId(), 'day' => new DateTime(self::DAY)]));
    }
}
