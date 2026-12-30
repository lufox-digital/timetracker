<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Sync;

use App\Dto\Jira\JiraWorkLog;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\WorklogSyncState;
use App\Enum\EntrySource;
use App\Enum\TicketSystemType;
use App\Enum\WorklogSyncStatus;
use App\Enum\WriteOutcome;
use App\Exception\Integration\Jira\JiraApiInvalidResourceException;
use App\Exception\Integration\Jira\JiraTicketNotFoundException;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Sync\ConflictResolutionService;
use App\Service\Sync\EntryPullApplier;
use App\Service\Sync\EntryWorklogProjector;
use App\Service\Sync\InternalTicketRemapper;
use App\Service\Sync\RemoteWorklogNormalizer;
use App\Service\Sync\WorklogWriteService;
use App\Service\Tracking\DayClassService;
use App\ValueObject\Sync\PullResult;
use App\ValueObject\Sync\WorklogSnapshot;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Yaml\Yaml;

#[CoversClass(ConflictResolutionService::class)]
#[AllowMockObjectsWithoutExpectations]
final class ConflictResolutionServiceTest extends TestCase
{
    private EntityManagerInterface&MockObject $entityManager;

    private JiraOAuthApiService&MockObject $api;

    private WorklogWriteService&MockObject $worklogWriteService;

    private EntryPullApplier&MockObject $entryPullApplier;

    private DayClassService&MockObject $dayClassService;

    private ManagerRegistry&Stub $managerRegistry;

    private ConflictResolutionService $service;

    private TicketSystem&MockObject $ticketSystem;

    private User $actor;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->api = $this->createMock(JiraOAuthApiService::class);
        $this->worklogWriteService = $this->createMock(WorklogWriteService::class);
        $this->entryPullApplier = $this->createMock(EntryPullApplier::class);
        $this->dayClassService = $this->createMock(DayClassService::class);
        $this->managerRegistry = self::createStub(ManagerRegistry::class);

        $apiFactory = $this->createMock(JiraOAuthApiFactory::class);
        $apiFactory->method('create')->willReturn($this->api);

        $this->ticketSystem = $this->createMock(TicketSystem::class);

        $this->actor = new User()->setId(1)->setUsername('admin');

        $this->service = new ConflictResolutionService(
            $this->entityManager,
            $apiFactory,
            $this->worklogWriteService,
            new InternalTicketRemapper($apiFactory, $this->managerRegistry, $this->worklogWriteService),
            $this->entryPullApplier,
            new EntryWorklogProjector(),
            new RemoteWorklogNormalizer(),
            $this->dayClassService,
            new MockClock('2026-07-09 12:00:00'),
        );
    }

    private function parkedState(WorklogSyncStatus $status): WorklogSyncState
    {
        $owner = new User()->setId(7)->setUsername('owner');
        $entry = new Entry()
            ->setId(42)
            ->setUser($owner)
            ->setTicket('TIM-1')
            ->setWorklogId(77)
            ->setDay('2026-06-10')
            ->setStart('09:00:00')
            ->setEnd('10:00:00')
            ->setDuration(60)
            ->setDescription('fixed it');

        return new WorklogSyncState()
            ->setEntry($entry)
            ->setTicketSystem($this->ticketSystem)
            ->setStatus($status)
            ->setBaseUpdatedAt('U0')
            ->setConflictRemotePayload([
                'comment' => 'stale stored comment',
                'started' => '2026-06-10T08:00:00.000+0200',
                'timeSpentSeconds' => 1800,
                'updated' => 'U-STALE',
            ]);
    }

    private function liveRemote(): JiraWorkLog
    {
        return new JiraWorkLog(
            id: 77,
            comment: '#42: live comment',
            started: '2026-06-10T09:00:00.000+0200',
            timeSpentSeconds: 7200,
            updated: 'U-LIVE',
        );
    }

    /**
     * #1118: an entry that waits for its internal ticket remap books its worklog in
     * the internal Jira once its save remaps it; local winning would push it to the
     * project's own Jira. It is refused while the entry holds no worklog id, and while
     * its worklog is missing on the own Jira: the id may then name an internal worklog
     * (#941), and the push would post the time there a second time. A waiting entry
     * whose worklog the own Jira holds (booked there while the internal Jira booked
     * none) and an entry that waits for nothing are pushed.
     */
    #[DataProvider('remapProvider')]
    public function testLocalWinsOnlyForAnEntryNotWaitingForItsInternalRemap(string $ticket, ?string $originalKey, bool $internalBooks, ?int $worklogId, WorklogSyncStatus $status, bool $refused): void
    {
        $state = $this->parkedMirroredState($status, $ticket, $internalBooks);
        $state->getEntry()?->setInternalJiraTicketOriginalKey($originalKey)->setWorklogId($worklogId);
        $this->worklogWriteService->expects($refused ? self::never() : self::once())->method('forcePush')->willReturn(WriteOutcome::WRITTEN);

        $result = $this->service->resolve($state, 'local', $this->actor);

        self::assertFalse($result->resolved);
        self::assertSame($refused ? ConflictResolutionService::WAITS_FOR_REMAP : 'push succeeded but the sync base could not be refreshed; conflict remains parked — re-run resolution', $result->reason);
    }

    /**
     * @return iterable<string, array{string, ?string, bool, ?int, WorklogSyncStatus, bool}>
     */
    public static function remapProvider(): iterable
    {
        yield 'external ticket waiting, no worklog id' => ['TIM-1', null, true, null, WorklogSyncStatus::CONFLICT, true];
        yield 'external ticket waiting, its worklog on the own Jira' => ['TIM-1', null, true, 77, WorklogSyncStatus::CONFLICT, false];
        yield 'external ticket waiting, its worklog missing on the own Jira' => ['TIM-1', null, true, 77, WorklogSyncStatus::ORPHANED, true];
        yield 'ticket of the internal project' => ['INT-7', null, true, 77, WorklogSyncStatus::CONFLICT, false];
        yield 'mirrored entry' => ['INT-7', 'TIM-1', true, 77, WorklogSyncStatus::CONFLICT, false];
        yield 'internal system books no worklogs, worklog missing' => ['TIM-1', null, false, 77, WorklogSyncStatus::ORPHANED, false];
    }

    /**
     * #1118: remote winning over a worklog the own Jira no longer holds deletes the
     * entry. For an entry that waits for its internal ticket remap that worklog may be
     * one of the internal Jira, which still holds the time (#941): the entry is kept,
     * and the user is asked to save it so the remap runs. Also when the state is a
     * conflict whose worklog Jira no longer has.
     */
    #[DataProvider('remoteRemapProvider')]
    public function testRemoteWinsKeepsAnEntryWaitingForItsRemapWhoseWorklogIsMissing(string $ticket, bool $internalBooks, WorklogSyncStatus $status, bool $refused): void
    {
        $state = $this->parkedMirroredState($status, $ticket, $internalBooks);
        $this->api->method('getIssueWorklog')->willReturn(null);
        $this->entityManager->expects($refused ? self::never() : self::once())->method('remove');

        $result = $this->service->resolve($state, 'remote', $this->actor);

        self::assertSame(!$refused, $result->resolved);
        self::assertSame($refused ? ConflictResolutionService::WAITS_FOR_REMAP : '', $result->reason);
    }

    /**
     * @return iterable<string, array{string, bool, WorklogSyncStatus, bool}>
     */
    public static function remoteRemapProvider(): iterable
    {
        yield 'external ticket waiting, orphaned' => ['TIM-1', true, WorklogSyncStatus::ORPHANED, true];
        yield 'external ticket waiting, conflict whose worklog is gone' => ['TIM-1', true, WorklogSyncStatus::CONFLICT, true];
        yield 'internal system books no worklogs' => ['TIM-1', false, WorklogSyncStatus::ORPHANED, false];
        yield 'ticket of the internal project' => ['INT-7', true, WorklogSyncStatus::ORPHANED, false];
    }

    /**
     * A parked state of an entry on a project that mirrors into internal ticket system 9.
     */
    private function parkedMirroredState(WorklogSyncStatus $status, string $ticket, bool $internalBooks): WorklogSyncState
    {
        $internal = new TicketSystem()->setType(TicketSystemType::JIRA)->setBookTime($internalBooks);
        $repository = self::createStub(ObjectRepository::class);
        $repository->method('find')->willReturn($internal);
        $this->managerRegistry->method('getRepository')->willReturn($repository);
        $state = $this->parkedState($status);
        $state->getEntry()?->setTicket($ticket)
            ->setProject(new Project()->setInternalJiraProjectKey('INT')->setInternalJiraTicketSystem('9'));

        return $state;
    }

    public function testRejectsUnparkedState(): void
    {
        $state = $this->parkedState(WorklogSyncStatus::IN_SYNC);

        $result = $this->service->resolve($state, 'local', $this->actor);

        self::assertFalse($result->resolved);
        self::assertSame('', $result->action);
        self::assertSame('state is not parked', $result->reason);
    }

    public function testRejectsInvalidWinner(): void
    {
        $state = $this->parkedState(WorklogSyncStatus::CONFLICT);

        $result = $this->service->resolve($state, 'both', $this->actor);

        self::assertFalse($result->resolved);
        self::assertSame('', $result->action);
        self::assertNotSame('', $result->reason);
    }

    public function testLocalWinsForcePushes(): void
    {
        $state = $this->parkedState(WorklogSyncStatus::CONFLICT);
        $entry = $state->getEntry();

        $this->worklogWriteService->expects(self::once())
            ->method('forcePush')
            ->with($this->api, $entry, $this->ticketSystem)
            ->willReturnCallback(static function () use ($state): WriteOutcome {
                $state->setStatus(WorklogSyncStatus::IN_SYNC); // refreshBase side effect

                return WriteOutcome::WRITTEN;
            });
        $this->entityManager->expects(self::once())->method('flush');

        $result = $this->service->resolve($state, 'local', $this->actor);

        self::assertTrue($result->resolved);
        self::assertSame('pushed_local', $result->action);
    }

    public function testLocalWinsOnOrphanedReportsRecreated(): void
    {
        $state = $this->parkedState(WorklogSyncStatus::ORPHANED);

        $this->worklogWriteService->expects(self::once())
            ->method('forcePush')
            ->willReturnCallback(static function () use ($state): WriteOutcome {
                $state->setStatus(WorklogSyncStatus::IN_SYNC); // refreshBase side effect

                return WriteOutcome::WRITTEN;
            });

        $result = $this->service->resolve($state, 'local', $this->actor);

        self::assertTrue($result->resolved);
        self::assertSame('recreated_local', $result->action);
    }

    /** #1251: the refusal names the ticket as the cause, in the language of the user, and the conflict stays. */
    public function testLocalWinsOnATicketJiraDoesNotHaveNamesTheTicket(): void
    {
        $state = $this->parkedState(WorklogSyncStatus::ORPHANED);
        $this->worklogWriteService->method('forcePush')
            ->willThrowException(new JiraTicketNotFoundException('TIM-1', new JiraApiInvalidResourceException('404', 404)));

        $result = $this->service->resolve($state, 'local', $this->actor);

        self::assertFalse($result->resolved);
        self::assertSame(ConflictResolutionService::TICKET_NOT_FOUND, $result->reason);
        self::assertSame(WorklogSyncStatus::ORPHANED, $state->getStatus());
        foreach (['de', 'en', 'es', 'fr', 'ru'] as $locale) {
            $messages = Yaml::parseFile(__DIR__ . '/../../../translations/messages.' . $locale . '.yml');
            self::assertIsArray($messages);
            self::assertArrayHasKey(ConflictResolutionService::TICKET_NOT_FOUND, $messages, $locale);
        }
    }

    public function testLocalWinsWithFailedBaseRefreshStaysParked(): void
    {
        $state = $this->parkedState(WorklogSyncStatus::CONFLICT);

        // forcePush reports WRITTEN but does NOT touch the state — the
        // refreshBase no-op case (post-write 404 race / missing worklog id).
        $this->worklogWriteService->expects(self::once())
            ->method('forcePush')
            ->willReturn(WriteOutcome::WRITTEN);

        $result = $this->service->resolve($state, 'local', $this->actor);

        self::assertFalse($result->resolved);
        self::assertStringContainsString('remains parked', $result->reason);
        self::assertSame(WorklogSyncStatus::CONFLICT, $state->getStatus());
    }

    public function testRemoteWinsPullsLiveRemote(): void
    {
        $state = $this->parkedState(WorklogSyncStatus::CONFLICT);
        $live = $this->liveRemote();
        $liveSnapshot = new RemoteWorklogNormalizer()->normalize($live, 'TIM-1');

        $this->api->expects(self::once())
            ->method('getIssueWorklog')
            ->with('TIM-1', 77)
            ->willReturn($live);

        $appliedSnapshot = null;
        $this->entryPullApplier->expects(self::once())
            ->method('apply')
            ->willReturnCallback(static function (Entry $entry, WorklogSnapshot $remote, array $fields, TicketSystem $ticketSystem) use (&$appliedSnapshot): PullResult {
                $appliedSnapshot = $remote;

                return new PullResult(true, '', ['2026-06-10']);
            });
        $this->entityManager->expects(self::once())->method('flush');
        $this->dayClassService->expects(self::once())
            ->method('recalculate')
            ->with(7, '2026-06-10');

        $result = $this->service->resolve($state, 'remote', $this->actor);

        self::assertTrue($result->resolved);
        self::assertSame('pulled_remote', $result->action);
        // The applier got the LIVE snapshot, not the stale stored payload.
        self::assertInstanceOf(WorklogSnapshot::class, $appliedSnapshot);
        self::assertTrue($liveSnapshot->equals($appliedSnapshot));
        self::assertSame(WorklogSyncStatus::IN_SYNC, $state->getStatus());
        self::assertSame($liveSnapshot->toArray(), $state->getBasePayload());
        self::assertSame('U-LIVE', $state->getBaseUpdatedAt());
        self::assertNull($state->getConflictRemotePayload());
    }

    public function testRemoteWinsWithLiveGoneDeletesEntry(): void
    {
        $state = $this->parkedState(WorklogSyncStatus::CONFLICT);
        $entry = $state->getEntry();

        $this->api->expects(self::once())
            ->method('getIssueWorklog')
            ->with('TIM-1', 77)
            ->willReturn(null);
        $this->entryPullApplier->expects(self::never())->method('apply');
        $this->entityManager->expects(self::once())->method('remove')->with($entry);
        $this->entityManager->expects(self::once())->method('flush');
        $this->dayClassService->expects(self::once())
            ->method('recalculate')
            ->with(7, '2026-06-10');

        $result = $this->service->resolve($state, 'remote', $this->actor);

        self::assertTrue($result->resolved);
        self::assertSame('deleted_local', $result->action);
    }

    public function testRemoteWinsOnOrphanedDeletesEntry(): void
    {
        $state = $this->parkedState(WorklogSyncStatus::ORPHANED);
        $entry = $state->getEntry();

        $this->api->expects(self::once())
            ->method('getIssueWorklog')
            ->with('TIM-1', 77)
            ->willReturn(null);
        $this->entityManager->expects(self::once())->method('remove')->with($entry);
        $this->entityManager->expects(self::once())->method('flush');
        $this->dayClassService->expects(self::once())
            ->method('recalculate')
            ->with(7, '2026-06-10');

        $result = $this->service->resolve($state, 'remote', $this->actor);

        self::assertTrue($result->resolved);
        self::assertSame('deleted_local', $result->action);
    }

    public function testResolvingAnAgentWalltimeStateOnlyDropsIt(): void
    {
        // ADR-025 §7: a state parked before agent time stopped syncing would otherwise stay
        // listed for good. Either winner drops it, without pushing the entry ("local") or
        // deleting it because its worklog is gone ("remote").
        $this->worklogWriteService->expects(self::never())->method('forcePush');
        $this->api->expects(self::never())->method('getIssueWorklog');
        $removed = [];
        $this->entityManager->method('remove')->willReturnCallback(
            static function (object $object) use (&$removed): void { $removed[] = $object; },
        );

        $states = [];
        foreach (['local', 'remote'] as $winner) {
            $state = $this->parkedState(WorklogSyncStatus::ORPHANED);
            $entry = $state->getEntry();
            self::assertInstanceOf(Entry::class, $entry);
            $entry->setSource(EntrySource::AGENT);
            $states[] = $state;

            $result = $this->service->resolve($state, $winner, $this->actor);

            self::assertTrue($result->resolved, $winner);
            self::assertSame('dropped_agent_state', $result->action);
        }

        // Only the two states were removed; no entry went with them.
        self::assertSame($states, $removed);
    }

    public function testPullFailureSurfacesReason(): void
    {
        $state = $this->parkedState(WorklogSyncStatus::CONFLICT);

        $this->api->method('getIssueWorklog')->willReturn($this->liveRemote());
        $this->entryPullApplier->method('apply')
            ->willReturn(new PullResult(false, 'worklog crosses midnight'));
        $this->entityManager->expects(self::never())->method('flush');
        $this->dayClassService->expects(self::never())->method('recalculate');

        $result = $this->service->resolve($state, 'remote', $this->actor);

        self::assertFalse($result->resolved);
        self::assertSame('', $result->action);
        self::assertSame('worklog crosses midnight', $result->reason);
    }
}
