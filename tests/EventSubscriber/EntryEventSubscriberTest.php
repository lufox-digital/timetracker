<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\EventSubscriber;

use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\WorklogSyncState;
use App\Enum\EntrySource;
use App\Enum\TicketSystemType;
use App\Enum\WorklogCreateAttemptReason;
use App\Enum\WorklogCreateAttemptState;
use App\Enum\WriteOutcome;
use App\Event\EntryEvent;
use App\Event\WorklogNotBooked;
use App\EventSubscriber\EntryEventSubscriber;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiInvalidResourceException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Exception\Integration\Jira\JiraTicketNotFoundException;
use App\Repository\TicketSystemRepository;
use App\Service\AgentBooking\SerialWorklogSender;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Sync\InternalTicketRemapper;
use App\Service\Sync\OpenWorklogCreate;
use App\Service\Sync\WorklogCreateReconciler;
use App\Service\Sync\WorklogWriteService;
use ArrayObject;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use Exception;
use JsonException;
use LogicException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

use function array_filter;
use function array_map;
use function in_array;

/**
 * @internal
 */
#[CoversClass(EntryEventSubscriber::class)]
#[AllowMockObjectsWithoutExpectations]
final class EntryEventSubscriberTest extends TestCase
{
    private JiraOAuthApiFactory&MockObject $jiraOAuthApiFactory;
    private JiraOAuthApiService&MockObject $jiraOAuthApiService;
    private ManagerRegistry&MockObject $managerRegistry;
    private ObjectManager&MockObject $objectManager;
    private WorklogWriteService&MockObject $worklogWriteService;
    private LoggerInterface&MockObject $logger;
    private EntryEventSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->jiraOAuthApiFactory = $this->createMock(JiraOAuthApiFactory::class);
        $this->jiraOAuthApiService = $this->createMock(JiraOAuthApiService::class);
        $this->managerRegistry = $this->createMock(ManagerRegistry::class);
        $this->objectManager = $this->createMock(ObjectManager::class);
        $this->managerRegistry->method('getManager')->willReturn($this->objectManager);
        $this->worklogWriteService = $this->createMock(WorklogWriteService::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->subscriber = new EntryEventSubscriber(
            $this->jiraOAuthApiFactory,
            $this->managerRegistry,
            $this->worklogWriteService,
            new InternalTicketRemapper($this->jiraOAuthApiFactory, $this->managerRegistry, $this->worklogWriteService, $this->logger),
            $this->logger,
        );
    }

    /**
     * #1110: a save decides the entry's creates whose answer may have been lost, also when the
     * entry no longer books on a Jira: the reconciler withdraws such a worklog, and nothing
     * else would.
     */
    public function testAnUpdateDecidesTheEntrysLostCreatesAlsoWhenTheEntryDoesNotBook(): void
    {
        [$entry] = $this->createSyncableEntry(bookTime: false);
        $entry->method('getId')->willReturn(5);
        $reconciler = $this->createMock(WorklogCreateReconciler::class);
        $reconciler->expects(self::once())->method('settle')->with(5, $entry, false)->willReturn([]);
        $this->jiraOAuthApiFactory->expects(self::never())->method('create');

        $this->subscriberWith($reconciler)->onEntryUpdated(new EntryEvent($entry));
    }

    /**
     * A delete decides them too, also for an entry that never stored a worklog id: that is the
     * entry whose create lost its answer.
     */
    public function testADeleteDecidesTheEntrysLostCreatesAlsoWhenItStoredNoWorklog(): void
    {
        [$entry] = $this->createSyncableEntry();
        $entry->method('getId')->willReturn(5);
        $reconciler = $this->createMock(WorklogCreateReconciler::class);
        $reconciler->expects(self::once())->method('settle')->with(5, $entry, true)->willReturn([]);
        $this->jiraOAuthApiFactory->expects(self::never())->method('create');

        $entryEvent = new EntryEvent($entry);
        $this->subscriberWith($reconciler)->onEntryDeleted($entryEvent);

        self::assertNull($entryEvent->getWorklogFailure());
    }

    /**
     * A create the reconciler leaves open, and a check that fails, are logged as errors (prod
     * flushes its log at error level only); the delete itself goes through either way, and
     * the next sync run decides the create again.
     *
     * @return iterable<string, array{bool, string}>
     */
    public static function lostCreateLeftOpenProvider(): iterable
    {
        yield 'left open' => [false, 'Worklog create whose answer may have been lost is not resolved'];
        yield 'check failed' => [true, 'Worklog create whose answer may have been lost could not be checked'];
    }

    #[DataProvider('lostCreateLeftOpenProvider')]
    public function testALostCreateLeftOpenOnDeleteIsLoggedAsAnError(bool $checkFails, string $message): void
    {
        [$entry] = $this->createSyncableEntry();
        $entry->method('getId')->willReturn(5);
        $reconciler = $this->createMock(WorklogCreateReconciler::class);
        $settle = $reconciler->expects(self::once())->method('settle');
        if ($checkFails) {
            $settle->willThrowException(new JiraApiException('Jira is down', 503));
        } else {
            $settle->willReturn([[new OpenWorklogCreate(9, 5, 1, 'ABC-123', null, 1, 1, WorklogCreateAttemptState::UNRESOLVED, null, null, WorklogCreateAttemptReason::SEVERAL, null), WorklogCreateAttemptReason::SEVERAL]]);
        }

        $errors = [];
        $this->logger->method('error')->willReturnCallback(static function (string $logged) use (&$errors): void {
            $errors[] = $logged;
        });

        $entryEvent = new EntryEvent($entry);
        $this->subscriberWith($reconciler)->onEntryDeleted($entryEvent);

        self::assertSame([$message], $errors);
        self::assertSame('The ticket system may hold a worklog of an earlier create without an answer.', $entryEvent->getWorklogFailure());
    }

    private function subscriberWith(WorklogCreateReconciler $reconciler): EntryEventSubscriber
    {
        return new EntryEventSubscriber(
            $this->jiraOAuthApiFactory,
            $this->managerRegistry,
            $this->worklogWriteService,
            new InternalTicketRemapper($this->jiraOAuthApiFactory, $this->managerRegistry, $this->worklogWriteService, $this->logger),
            $this->logger,
            $reconciler,
        );
    }

    /**
     * Creates an entry stub whose user/project/ticket-system graph satisfies
     * the subscriber's auto-sync conditions (unless overridden).
     *
     * @return array{Entry&Stub, User&Stub, TicketSystem&Stub}
     */
    private function createSyncableEntry(
        bool $bookTime = true,
        TicketSystemType $type = TicketSystemType::JIRA,
        string $ticket = 'ABC-123',
        bool $synced = false,
        ?int $worklogId = null,
        EntrySource $source = EntrySource::HUMAN,
    ): array {
        $ticketSystem = self::createStub(TicketSystem::class);
        $ticketSystem->method('getBookTime')->willReturn($bookTime);
        $ticketSystem->method('getType')->willReturn($type);

        $project = self::createStub(Project::class);
        $project->method('getTicketSystem')->willReturn($ticketSystem);

        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(1);

        $entry = self::createStub(Entry::class);
        $entry->method('getUser')->willReturn($user);
        $entry->method('getProject')->willReturn($project);
        $entry->method('getTicket')->willReturn($ticket);
        $entry->method('getSyncedToTicketsystem')->willReturn($synced);
        $entry->method('getWorklogId')->willReturn($worklogId);
        // Stubs cannot generate an enum return value, so the source is always explicit.
        $entry->method('getSource')->willReturn($source);

        return [$entry, $user, $ticketSystem];
    }

    private function expectJiraApiCreatedFor(User&Stub $user, TicketSystem&Stub $ticketSystem): void
    {
        $this->jiraOAuthApiFactory->expects(self::once())
            ->method('create')
            ->with($user, $ticketSystem)
            ->willReturn($this->jiraOAuthApiService);
    }

    private function expectNoJiraApi(): void
    {
        $this->jiraOAuthApiFactory->expects(self::never())
            ->method('create');
        $this->worklogWriteService->expects(self::never())
            ->method('push');
    }

    public function testGetSubscribedEventsReturnsCorrectEvents(): void
    {
        $events = EntryEventSubscriber::getSubscribedEvents();

        self::assertArrayHasKey(EntryEvent::CREATED, $events);
        self::assertArrayHasKey(EntryEvent::UPDATED, $events);
        self::assertArrayHasKey(EntryEvent::DELETED, $events);
        self::assertArrayHasKey(EntryEvent::SYNCED, $events);
        self::assertArrayHasKey(EntryEvent::SYNC_FAILED, $events);

        self::assertSame('onEntryCreated', $events[EntryEvent::CREATED]);
        self::assertSame('onEntryUpdated', $events[EntryEvent::UPDATED]);
        self::assertSame('onEntryDeleted', $events[EntryEvent::DELETED]);
        self::assertSame('onEntrySynced', $events[EntryEvent::SYNCED]);
        self::assertSame('onEntrySyncFailed', $events[EntryEvent::SYNC_FAILED]);
    }

    public function testOnEntryCreatedAutoSyncsToJiraWhenConditionsMet(): void
    {
        [$entry, $user, $ticketSystem] = $this->createSyncableEntry();

        $this->expectJiraApiCreatedFor($user, $ticketSystem);

        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->with($this->jiraOAuthApiService, $entry, self::anything())
            ->willReturn(WriteOutcome::WRITTEN);

        $this->objectManager->expects(self::once())
            ->method('flush');

        $this->logger->expects(self::exactly(2))
            ->method('info');

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);
    }

    public function testOnEntryCreatedDoesNotBookAgentTimeAsJiraWorklog(): void
    {
        // ADR-025 §7: agent walltime is machine time, never the human labour line. A
        // Jira worklog is that line, so an agent entry must not be pushed even when
        // every other auto-sync condition holds.
        [$entry] = $this->createSyncableEntry(source: EntrySource::AGENT);

        $this->expectNoJiraApi();

        $this->subscriber->onEntryCreated(new EntryEvent($entry));
    }

    public function testOnEntryUpdatedDoesNotBookAgentTimeAsJiraWorklog(): void
    {
        [$entry] = $this->createSyncableEntry(source: EntrySource::AGENT);

        $this->expectNoJiraApi();

        $this->subscriber->onEntryUpdated(new EntryEvent($entry));
    }

    public function testOnEntryUpdatedWithdrawsTheWorklogWhenAnEntryBecomesAgentWalltime(): void
    {
        // Re-attributing a synced human entry to the agent must take its worklog off the
        // human labour line: the sync ignores agent entries from then on, so no later run
        // would remove it.
        [$entry, $previousEntry] = $this->syncedEntryReattributedToAgent();

        $this->worklogWriteService->expects(self::once())
            ->method('delete')
            ->with($this->jiraOAuthApiService, $previousEntry)
            ->willReturnCallback(static function (JiraOAuthApiService $api, Entry $deleted): bool {
                $deleted->setWorklogId(null); // what the Jira client does on success

                return true;
            });
        $this->worklogWriteService->expects(self::never())
            ->method('push');

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        self::assertNull($entry->getWorklogId());
        self::assertFalse($entry->getSyncedToTicketsystem());
    }

    /** A worklog that the entry got after the snapshot is not the one of the removed ticket. */
    public function testAWorklogLinkedAfterTheSnapshotIsNotTakenForTheOneOfTheRemovedTicket(): void
    {
        [$before, $user] = $this->createSyncableEntry();
        $project = $before->getProject() ?? throw new LogicException('The stub has a project.');
        $previousEntry = new Entry()->setTicket('ABC-1')->setWorklogId(555)->setUser($user)->setProject($project);
        $entry = new Entry()->setTicket('')->setWorklogId(9001)->setUser($user)->setProject($project);
        $this->worklogWriteService->expects(self::never())->method('delete');

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        self::assertSame(9001, $entry->getWorklogId());
    }

    /** The caller of a send reads the failure, and the answer names the worklog (#1251). */
    public function testAWorklogOfARemovedTicketThatNobodyDeletesIsAFailure(): void
    {
        [$before, $user] = $this->createSyncableEntry();
        $project = $before->getProject() ?? throw new LogicException('The stub has a project.');
        $previousEntry = new Entry()->setTicket('ABC-1')->setWorklogId(555)->setUser($user)->setProject($project);
        $entry = new Entry()->setTicket('')->setWorklogId(555)->setUser($user)->setProject($project);
        $this->jiraOAuthApiFactory->method('create')->willReturn($this->jiraOAuthApiService);
        $this->worklogWriteService->method('delete')->willReturn(false);

        $event = new EntryEvent($entry, ['previous' => $previousEntry]);
        $this->subscriber->onEntryUpdated($event);

        self::assertNotNull($event->getWorklogFailure());
        self::assertSame([['worklog_left', 'ABC-1']], $this->notBookedOn($event));
        self::assertSame(555, $entry->getWorklogId());
    }

    /** The withdrawal of agent time has asked Jira already. */
    public function testAnEntryThatBecomesAgentWalltimeWithoutItsTicketAsksJiraOnce(): void
    {
        [$entry, $previousEntry] = $this->syncedEntryReattributedToAgent();
        $entry->setTicket('');
        $this->worklogWriteService->expects(self::once())->method('delete')->willThrowException(new JiraApiException('Jira unavailable', 503));

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        self::assertSame(['', 555], [$entry->getTicket(), $entry->getWorklogId()]);
    }

    public function testOnEntryUpdatedKeepsTheWorklogLinkWhenTheWithdrawalFails(): void
    {
        [$entry, $previousEntry] = $this->syncedEntryReattributedToAgent();

        $this->worklogWriteService->method('delete')
            ->willThrowException(new JiraApiException('Jira unavailable', 503));
        $this->logger->expects(self::once())
            ->method('error')
            ->with('JIRA worklog withdrawal failed', self::anything());

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        self::assertSame(555, $entry->getWorklogId());
        self::assertTrue($entry->getSyncedToTicketsystem());
    }

    /**
     * #1137: a Jira that refuses the user's token during the withdrawal is reported on the
     * event like every other Jira call of the subscriber, so the save answer offers the
     * reconnect link; the worklog stays linked.
     */
    public function testAJiraThatRefusesTheTokenDuringTheWithdrawalIsReportedOnTheEvent(): void
    {
        [$entry, $previousEntry] = $this->syncedEntryReattributedToAgent();
        $ticketSystem = $previousEntry->getProject()?->getTicketSystem();
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);

        $this->worklogWriteService->method('delete')
            ->willThrowException(new JiraApiUnauthorizedException('401 - Unauthorized', 401, 'https://jira.example.com/authorize'));
        $this->logger->expects(self::once())
            ->method('error')
            ->with('JIRA worklog withdrawal failed', self::anything());

        $event = new EntryEvent($entry, ['previous' => $previousEntry]);
        $this->subscriber->onEntryUpdated($event);

        self::assertSame([$ticketSystem], $event->getTicketSystemsNeedingAuthorization());
        self::assertSame(555, $entry->getWorklogId());
    }

    public function testAnotherJiraFailureDuringTheWithdrawalAsksForNoAuthorization(): void
    {
        [$entry, $previousEntry] = $this->syncedEntryReattributedToAgent();

        $this->worklogWriteService->method('delete')
            ->willThrowException(new JiraApiException('Jira unavailable', 503));

        $event = new EntryEvent($entry, ['previous' => $previousEntry]);
        $this->subscriber->onEntryUpdated($event);

        self::assertSame([], $event->getTicketSystemsNeedingAuthorization());
    }

    public function testWithdrawalDropsTheEntrysSyncStateEvenWhenTheDeleteFails(): void
    {
        // An agent entry is never pushed, so a parked conflict could not be resolved, and
        // "remote wins" on the unlinked worklog would delete the entry. The state goes
        // regardless of whether Jira accepted the delete.
        [$entry, $previousEntry] = $this->syncedEntryReattributedToAgent();
        $syncState = new WorklogSyncState();
        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects(self::once())
            ->method('findOneBy')
            ->with(['entry' => $entry])
            ->willReturn($syncState);
        $this->managerRegistry->expects(self::once())
            ->method('getRepository')
            ->with(WorklogSyncState::class)
            ->willReturn($repository);

        $this->objectManager->expects(self::once())
            ->method('remove')
            ->with($syncState);
        $this->worklogWriteService->method('delete')
            ->willThrowException(new JiraApiException('Jira unavailable', 503));

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));
    }

    public function testOnEntryUpdatedReportsAWorklogThatWasNotWithdrawn(): void
    {
        // A worklog Jira no longer knows, or a ticket system that stopped accepting
        // bookings, leaves the worklog id in place without an exception. That must not be
        // logged as a success.
        [$entry, $previousEntry] = $this->syncedEntryReattributedToAgent();
        $messages = [];
        $this->logger->method('info')->willReturnCallback(
            static function (string $message) use (&$messages): void { $messages[] = $message; },
        );

        $this->logger->expects(self::once())
            ->method('error')
            ->with('JIRA worklog of agent walltime entry was not withdrawn', self::anything());

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        self::assertNotContains('JIRA worklog withdrawn from agent walltime entry', $messages);
        self::assertSame(555, $entry->getWorklogId());
    }

    public function testWithdrawalUnlinksAWorklogJiraNoLongerHas(): void
    {
        // Jira answers 404: the worklog is already gone, so the entry must not keep a
        // dangling link, and nothing is reported as left behind.
        [$entry, $previousEntry] = $this->syncedEntryReattributedToAgent();

        $this->worklogWriteService->expects(self::once())
            ->method('delete')
            ->willReturn(true); // not found: confirmed gone, worklog id left as it was
        $this->logger->expects(self::never())
            ->method('error');

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        self::assertSame(555, $previousEntry->getWorklogId());
        self::assertNull($entry->getWorklogId());
        self::assertFalse($entry->getSyncedToTicketsystem());
    }

    /**
     * A synced entry (worklog 555) whose save changed its source from human to agent.
     *
     * @return array{Entry, Entry} the saved entry and its pre-save snapshot
     */
    private function syncedEntryReattributedToAgent(): array
    {
        $ticketSystem = self::createStub(TicketSystem::class);
        $ticketSystem->method('getBookTime')->willReturn(true);
        $ticketSystem->method('getType')->willReturn(TicketSystemType::JIRA);

        $project = self::createStub(Project::class);
        $project->method('getTicketSystem')->willReturn($ticketSystem);

        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(1);

        $previousEntry = new Entry();
        $previousEntry->setUser($user);
        $previousEntry->setProject($project);
        $previousEntry->setTicket('ABC-1');
        $previousEntry->setWorklogId(555);
        $previousEntry->setSyncedToTicketsystem(true);

        $entry = clone $previousEntry;
        $entry->setSource(EntrySource::AGENT);

        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);

        return [$entry, $previousEntry];
    }

    public function testOnEntryCreatedDoesNotSyncWhenNoProject(): void
    {
        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(1);

        $entry = self::createStub(Entry::class);
        $entry->method('getUser')->willReturn($user);
        $entry->method('getProject')->willReturn(null);

        $this->expectNoJiraApi();

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);
    }

    public function testOnEntryCreatedDoesNotSyncWhenNoTicketSystem(): void
    {
        $project = self::createStub(Project::class);
        $project->method('getTicketSystem')->willReturn(null);

        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(1);

        $entry = self::createStub(Entry::class);
        $entry->method('getUser')->willReturn($user);
        $entry->method('getProject')->willReturn($project);
        $entry->method('getSource')->willReturn(EntrySource::HUMAN);

        $this->expectNoJiraApi();

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);
    }

    public function testOnEntryCreatedDoesNotSyncWhenBookTimeDisabled(): void
    {
        [$entry] = $this->createSyncableEntry(bookTime: false);

        $this->expectNoJiraApi();

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);
    }

    public function testOnEntryCreatedDoesNotSyncWhenNotJiraTicketSystem(): void
    {
        [$entry] = $this->createSyncableEntry(type: TicketSystemType::OTRS);

        $this->expectNoJiraApi();

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);
    }

    public function testOnEntryCreatedDoesNotSyncWhenEmptyTicket(): void
    {
        [$entry] = $this->createSyncableEntry(ticket: '');

        $this->expectNoJiraApi();

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);
    }

    public function testOnEntryCreatedDoesNotSyncWhenZeroTicket(): void
    {
        [$entry] = $this->createSyncableEntry(ticket: '0');

        $this->expectNoJiraApi();

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);
    }

    public function testOnEntryCreatedLogsErrorOnJiraSyncFailure(): void
    {
        [$entry] = $this->createSyncableEntry();

        $exception = new Exception('Jira API error');
        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);
        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->willThrowException($exception);

        $this->logger->expects(self::once())
            ->method('error')
            ->with('Auto-sync to JIRA failed', ['exception' => $exception]);

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);

        self::assertSame('Jira API error', $event->getWorklogFailure());
    }

    public function testAJiraThatRefusesTheTokenOnCreateIsReportedOnTheEvent(): void
    {
        [$entry, , $ticketSystem] = $this->createSyncableEntry();

        $this->jiraOAuthApiFactory->method('create')->willReturn($this->jiraOAuthApiService);
        $this->worklogWriteService->method('push')
            ->willThrowException(new JiraApiUnauthorizedException('401 - Unauthorized', 401, 'https://jira.example.com/authorize'));
        $this->logger->expects(self::once())->method('error')->with('Auto-sync to JIRA failed');

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);

        self::assertSame([$ticketSystem], $event->getTicketSystemsNeedingAuthorization());
    }

    public function testAJiraThatRefusesTheTokenOnUpdateIsReportedOnTheEvent(): void
    {
        [$entry, , $ticketSystem] = $this->createSyncableEntry(synced: true, worklogId: 12345);

        $this->jiraOAuthApiFactory->method('create')->willReturn($this->jiraOAuthApiService);
        $this->worklogWriteService->method('push')
            ->willThrowException(new JiraApiUnauthorizedException('401 - Unauthorized', 401, 'https://jira.example.com/authorize'));
        $this->logger->expects(self::once())->method('error')->with('JIRA worklog update failed');

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryUpdated($event);

        self::assertSame([$ticketSystem], $event->getTicketSystemsNeedingAuthorization());
    }

    public function testAnotherJiraFailureAsksForNoAuthorization(): void
    {
        [$entry] = $this->createSyncableEntry();

        $this->jiraOAuthApiFactory->method('create')->willReturn($this->jiraOAuthApiService);
        $this->worklogWriteService->method('push')->willThrowException(new JiraApiException('Jira API error', 500));

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);

        self::assertSame([], $event->getTicketSystemsNeedingAuthorization());
    }

    /**
     * @return iterable<string, array{Exception, string, string, bool, int, bool}> what the push throws, the reason told,
     *                                                                             the failure, whether it is an error in
     *                                                                             the log, how often the entry is flushed,
     *                                                                             and whether the entry is new
     */
    public static function failedPushProvider(): iterable
    {
        foreach (self::failedPushes() as $name => $failedPush) {
            yield $name . ', new entry' => [...$failedPush, true];
            yield $name . ', changed entry' => [...$failedPush, false];
        }
    }

    /**
     * @return iterable<string, array{Exception, string, string, bool, int}>
     */
    private static function failedPushes(): iterable
    {
        yield 'the ticket system has no such ticket' => [self::ticketNotFound(), 'ticket_not_found', 'Jira: 404 - The ticket ABC-123 does not exist, or the user may not see it.', false, 1];
        yield 'a 404 that is no answer of Jira' => [new JiraApiInvalidResourceException('404 - Resource is not available', 404), 'failed', 'Jira: 404 - Resource is not available', true, 0];
        yield 'the ticket system refuses the worklog' => [new JiraApiException('closed issue', 400), 'failed', 'Jira: closed issue', true, 0];
        yield 'the ticket system does not answer' => [new JiraApiException('timeout', 0), 'failed', 'Jira: timeout', true, 0];
        yield 'an answer that cannot be read' => [new JsonException('Syntax error'), 'failed', 'Syntax error', true, 0];
    }

    /** #1251: whatever keeps the worklog from its ticket is on the event for the answer of the save. */
    #[DataProvider('failedPushProvider')]
    public function testAFailedPushIsReportedOnTheEvent(Exception $failure, string $reason, string $message, bool $isError, int $flushes, bool $isNew): void
    {
        [$entry] = $this->createSyncableEntry();
        $this->jiraOAuthApiFactory->method('create')->willReturn($this->jiraOAuthApiService);
        $this->worklogWriteService->method('push')->willThrowException($failure);
        $this->logger->expects($isError ? self::once() : self::never())->method('error');
        $infos = $this->recordedInfos();
        $this->objectManager->expects(self::exactly($flushes))->method('flush');

        $event = new EntryEvent($entry);
        $this->saved($this->subscriber, $event, $isNew);

        self::assertSame([[$reason, 'ABC-123']], $this->notBookedOn($event));
        self::assertSame($message, $event->getWorklogFailure());
        self::assertNotContains('Entry auto-synced to JIRA', $infos->getArrayCopy());
        self::assertNotContains('JIRA worklog updated', $infos->getArrayCopy());
    }

    private function saved(EntryEventSubscriber $subscriber, EntryEvent $entryEvent, bool $isNew): void
    {
        $isNew ? $subscriber->onEntryCreated($entryEvent) : $subscriber->onEntryUpdated($entryEvent);
    }

    /** What fails after the ticket system's answer is a consequence: the user is told the cause. */
    public function testAFailureAfterAMissingTicketKeepsTheTicketAsTheReason(): void
    {
        [$entry] = $this->createSyncableEntry();
        $this->jiraOAuthApiFactory->method('create')->willReturn($this->jiraOAuthApiService);
        $this->worklogWriteService->method('push')->willThrowException(self::ticketNotFound());
        $this->objectManager->method('flush')->willThrowException(new Exception('database gone'));

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);

        self::assertSame([['ticket_not_found', 'ABC-123']], $this->notBookedOn($event));
        self::assertSame('database gone', $event->getWorklogFailure());
    }

    /** A refused token has its own notice, with the link that helps. */
    public function testARefusedTokenIsNoWorklogNotBooked(): void
    {
        [$entry] = $this->createSyncableEntry();
        $this->jiraOAuthApiFactory->method('create')->willReturn($this->jiraOAuthApiService);
        $this->worklogWriteService->method('push')
            ->willThrowException(new JiraApiUnauthorizedException('401 - Unauthorized', 401, 'https://jira.example.com/authorize'));

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);

        self::assertCount(1, $event->getTicketSystemsNeedingAuthorization());
        self::assertSame([], $event->getWorklogsNotBooked());
    }

    /**
     * ADR-031: one event can send its entry several times. The first send meets a ticket Jira does not
     * have, a person corrects it meanwhile, and the second send books: nothing is left to tell.
     */
    public function testASendThatBooksSettlesWhatTheSendBeforeItReported(): void
    {
        $entry = new Entry();
        [$stub, $user] = $this->createSyncableEntry();
        $project = $stub->getProject();
        self::assertInstanceOf(Project::class, $project);
        $entry->setUser($user)->setProject($project)->setTicket('ABC-404')->setRuleVersion(1);
        $this->jiraOAuthApiFactory->method('create')->willReturn($this->jiraOAuthApiService);
        $pushed = [];
        $this->worklogWriteService->method('push')->willReturnCallback(static function (JiraOAuthApiService $api, Entry $sent) use (&$pushed): WriteOutcome {
            $pushed[] = $sent->getTicket();

            return 'ABC-404' === $sent->getTicket() ? throw self::ticketNotFound() : WriteOutcome::WRITTEN;
        });
        $sender = self::createStub(SerialWorklogSender::class);
        $sender->method('send')->willReturnCallback(static function (Entry $sent, ?Entry $previous, callable $send): void {
            $send($previous);
            $before = clone $sent;
            $sent->setTicket('ABC-1');
            $send($before);
        });
        $subscriber = new EntryEventSubscriber(
            $this->jiraOAuthApiFactory,
            $this->managerRegistry,
            $this->worklogWriteService,
            new InternalTicketRemapper($this->jiraOAuthApiFactory, $this->managerRegistry, $this->worklogWriteService),
            serialWorklogSender: $sender,
        );

        foreach ([true, false] as $isNew) {
            $entry->setTicket('ABC-404');
            $event = new EntryEvent($entry);
            $this->saved($subscriber, $event, $isNew);

            self::assertSame([], $event->getWorklogsNotBooked());
            self::assertNull($event->getWorklogFailure());
        }

        self::assertSame(['ABC-404', 'ABC-1', 'ABC-404', 'ABC-1'], $pushed);
    }

    /** The answer of a save waits for Jira, so no client of it goes without the time limits; nor one of a deletion. */
    public function testEveryJiraClientOfASaveHasTheTimeLimits(): void
    {
        $created = 0;
        $bounded = 0;
        $this->jiraOAuthApiFactory->method('create')->willReturnCallback(function () use (&$created): JiraOAuthApiService {
            ++$created;

            return $this->jiraOAuthApiService;
        });
        $this->jiraOAuthApiService->method('boundRequests')->willReturnCallback(function () use (&$bounded): JiraOAuthApiService {
            ++$bounded;

            return $this->jiraOAuthApiService;
        });
        $this->jiraOAuthApiService->method('searchTicket')->willReturn((object) ['issues' => [(object) ['key' => 'OPSACME-1']]]);
        $this->worklogWriteService->method('push')->willReturn(WriteOutcome::WRITTEN);
        $this->worklogWriteService->method('delete')->willReturn(true);

        // The remap and the booking, on the internal Jira.
        [$entry] = $this->createInternalProjectEntry('ACMESUP-1');
        $this->subscriber->onEntryCreated(new EntryEvent($entry));
        self::assertSame([2, 2], [$created, $bounded]);

        [$booked] = $this->createSyncableEntry(synced: true, worklogId: 12345);
        $this->subscriber->onEntryDeleted(new EntryEvent($booked));
        self::assertSame([3, 3], [$created, $bounded]);
    }

    /** The own Jira is asked too when the ticket changed from an external to an internal one. */
    public function testTheCleanupOnTheOwnTicketSystemHasTheTimeLimitsToo(): void
    {
        [$entry] = $this->createInternalProjectEntry('OPSACME-5');
        $entry->setWorklogId(77);
        [, $calls] = $this->withBookingOwnTicketSystem($entry, '9');
        $bounded = 0;
        $this->jiraOAuthApiService->method('boundRequests')->willReturnCallback(function () use (&$bounded): JiraOAuthApiService {
            ++$bounded;

            return $this->jiraOAuthApiService;
        });
        $previousEntry = new Entry();
        $previousEntry->setTicket('ABC-5');
        $previousEntry->setWorklogId(77);

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        $clients = array_filter($calls->getArrayCopy(), static fn (mixed $call): bool => $call instanceof TicketSystem);
        self::assertCount(2, $clients);
        self::assertSame(2, $bounded);
    }

    /**
     * Neither Jira has the worklog of the ticket before, but only one of the two was asked: the row keeps
     * its id until the new worklog is booked.
     */
    public function testAWorklogMissingOnOneOfTwoTicketSystemsIsNotStoredAsGone(): void
    {
        [$entry] = $this->createInternalProjectEntry('OPSACME-5');
        $entry->setWorklogId(77);
        $this->withBookingOwnTicketSystem($entry, '9');
        $previousEntry = new Entry();
        $previousEntry->setTicket('ABC-5');
        $previousEntry->setWorklogId(77);

        $this->worklogWriteService->expects(self::never())->method('storeWithdrawal');

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));
    }

    private static function ticketNotFound(): JiraTicketNotFoundException
    {
        return new JiraTicketNotFoundException('ABC-123', new JiraApiInvalidResourceException('404', 404));
    }

    /**
     * @return list<array{string, string}> reason and ticket of each worklog not booked
     */
    private function notBookedOn(EntryEvent $entryEvent): array
    {
        return array_map(static fn (WorklogNotBooked $notBooked): array => [$notBooked->reason->value, $notBooked->ticket], $entryEvent->getWorklogsNotBooked());
    }

    /**
     * @return ArrayObject<int, string> the info messages logged from now on
     */
    private function recordedInfos(): ArrayObject
    {
        /** @var ArrayObject<int, string> $infos */
        $infos = new ArrayObject();
        $this->logger->method('info')->willReturnCallback(static function (string $message) use ($infos): void {
            $infos[] = $message;
        });

        return $infos;
    }

    public function testOnEntryUpdatedSyncsWhenAutoSyncConditionsMet(): void
    {
        [$entry, $user, $ticketSystem] = $this->createSyncableEntry(synced: true, worklogId: 12345);

        $this->expectJiraApiCreatedFor($user, $ticketSystem);

        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->with($this->jiraOAuthApiService, $entry, self::anything())
            ->willReturn(WriteOutcome::WRITTEN);

        $this->objectManager->expects(self::once())
            ->method('flush');

        $this->logger->expects(self::exactly(2))
            ->method('info');

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryUpdated($event);
    }

    public function testOnEntryUpdatedSyncsWhenNotPreviouslySynced(): void
    {
        // Catch-up behavior: entries that were never synced (e.g. saved while
        // sync was unavailable) are synced on their next update.
        [$entry, $user, $ticketSystem] = $this->createSyncableEntry();

        $this->expectJiraApiCreatedFor($user, $ticketSystem);

        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->with($this->jiraOAuthApiService, $entry, self::anything())
            ->willReturn(WriteOutcome::WRITTEN);

        $this->objectManager->expects(self::once())
            ->method('flush');

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryUpdated($event);
    }

    public function testOnEntryUpdatedDoesNotSyncWhenNoProject(): void
    {
        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(1);

        $entry = self::createStub(Entry::class);
        $entry->method('getUser')->willReturn($user);
        $entry->method('getProject')->willReturn(null);

        $this->expectNoJiraApi();

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryUpdated($event);
    }

    public function testOnEntryUpdatedLogsErrorOnJiraFailure(): void
    {
        [$entry] = $this->createSyncableEntry();

        $exception = new Exception('Jira API error');
        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);
        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->willThrowException($exception);

        // Error, not warning: prod's fingers_crossed(action_level: error) handler
        // would swallow a warning, hiding the failed sync entirely.
        $this->logger->expects(self::once())
            ->method('error')
            ->with('JIRA worklog update failed', ['exception' => $exception]);

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryUpdated($event);
    }

    public function testOnEntryDeletedDeletesWorklogFromJira(): void
    {
        [$entry, $user, $ticketSystem] = $this->createSyncableEntry(synced: true, worklogId: 12345);

        $this->expectJiraApiCreatedFor($user, $ticketSystem);

        $this->worklogWriteService->expects(self::once())
            ->method('delete')
            ->with($this->jiraOAuthApiService, $entry);

        $this->objectManager->expects(self::once())
            ->method('flush');

        $this->logger->expects(self::exactly(2))
            ->method('info');

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryDeleted($event);
    }

    public function testOnEntryDeletedDoesNotDeleteWhenNotSynced(): void
    {
        [$entry] = $this->createSyncableEntry();

        $this->expectNoJiraApi();

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryDeleted($event);
    }

    public function testOnEntryDeletedDoesNotDeleteWhenNoWorklogId(): void
    {
        [$entry] = $this->createSyncableEntry(synced: true);

        $this->expectNoJiraApi();

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryDeleted($event);
    }

    public function testOnEntryDeletedLogsErrorOnFailure(): void
    {
        [$entry] = $this->createSyncableEntry(synced: true, worklogId: 12345);

        $exception = new Exception('Jira API error');
        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);
        $this->worklogWriteService->expects(self::once())
            ->method('delete')
            ->willThrowException($exception);

        // Error, not warning: a warning is swallowed by prod's fingers_crossed
        // handler, leaving an orphaned Jira worklog with no trace.
        $this->logger->expects(self::once())
            ->method('error')
            ->with('JIRA worklog deletion failed', ['exception' => $exception]);

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryDeleted($event);
    }

    /**
     * A synced entry (worklog 12345) of a project whose worklogs may live on two bookable
     * Jira systems: the internal mirror (id 99, found through the repository) and the
     * project's own system.
     *
     * @param ObjectRepository<WorklogSyncState>|null $syncStateRepository answers the
     *                                                                     WorklogSyncState lookup of a withdrawal
     */
    private function syncedEntryOnTwoBookableSystems(?ObjectRepository $syncStateRepository = null): Entry
    {
        $internalSystem = self::createStub(TicketSystem::class);
        $internalSystem->method('getBookTime')->willReturn(true);
        $internalSystem->method('getType')->willReturn(TicketSystemType::JIRA);

        $ownSystem = self::createStub(TicketSystem::class);
        $ownSystem->method('getBookTime')->willReturn(true);
        $ownSystem->method('getType')->willReturn(TicketSystemType::JIRA);

        $project = self::createStub(Project::class);
        $project->method('hasInternalJiraProjectKey')->willReturn(true);
        $project->method('getInternalJiraTicketSystem')->willReturn('99');
        $project->method('getTicketSystem')->willReturn($ownSystem);

        $ticketSystemRepository = $this->createMock(TicketSystemRepository::class);
        $ticketSystemRepository->method('find')->willReturn($internalSystem);
        $this->managerRegistry->method('getRepository')->willReturnCallback(
            static fn (string $className): ObjectRepository => WorklogSyncState::class === $className && $syncStateRepository instanceof ObjectRepository
                ? $syncStateRepository
                : $ticketSystemRepository,
        );

        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(1);

        $entry = new Entry();
        $entry->setUser($user);
        $entry->setProject($project);
        $entry->setTicket('ABC-123');
        $entry->setWorklogId(12345);
        $entry->setSyncedToTicketsystem(true);

        return $entry;
    }

    private function expectBothSystemsTried(): void
    {
        $this->jiraOAuthApiFactory->expects(self::exactly(2))
            ->method('create')
            ->willReturn($this->jiraOAuthApiService);
    }

    /**
     * A WorklogWriteService::delete stand-in: the first system answers with a body that is not
     * JSON, the second one behaves as $second.
     *
     * @param callable(Entry): bool $second
     *
     * @return callable(JiraOAuthApiService, Entry): bool
     */
    private function unreadableResponseThen(callable $second): callable
    {
        $calls = 0;

        return static function (JiraOAuthApiService $api, Entry $entry) use (&$calls, $second): bool {
            if (1 === ++$calls) {
                throw new JsonException('Syntax error');
            }

            return $second($entry);
        };
    }

    public function testOnEntryDeletedFallsBackToOwnSystemWhenInternalSystemMissing(): void
    {
        // Regression for the orphaned-worklog bug: a project IS configured for an
        // internal Jira mirror, but its internal ticket-system row no longer exists
        // (findInternalTicketSystem() -> null). The worklog was booked on the OWN
        // system, so delete must still clean it up there — the old either/or logic
        // targeted only the (missing) internal system and gave up.
        $ownSystem = self::createStub(TicketSystem::class);
        $ownSystem->method('getBookTime')->willReturn(true);
        $ownSystem->method('getType')->willReturn(TicketSystemType::JIRA);

        $project = self::createStub(Project::class);
        $project->method('hasInternalJiraProjectKey')->willReturn(true);
        $project->method('getInternalJiraTicketSystem')->willReturn('99');
        $project->method('getTicketSystem')->willReturn($ownSystem);

        // The configured internal ticket system id points at a deleted row.
        $repository = $this->createMock(TicketSystemRepository::class);
        $repository->method('find')->willReturn(null);
        $this->managerRegistry->method('getRepository')->willReturn($repository);

        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(1);

        $entry = self::createStub(Entry::class);
        $entry->method('getUser')->willReturn($user);
        $entry->method('getProject')->willReturn($project);
        $entry->method('getTicket')->willReturn('ABC-123');
        $entry->method('getSyncedToTicketsystem')->willReturn(true);
        $entry->method('getWorklogId')->willReturn(12345);

        $this->jiraOAuthApiFactory->expects(self::once())
            ->method('create')
            ->with($user, $ownSystem)
            ->willReturn($this->jiraOAuthApiService);
        $this->worklogWriteService->expects(self::once())
            ->method('delete')
            ->with($this->jiraOAuthApiService, $entry);

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryDeleted($event);
    }

    public function testOnEntryDeletedKeepsTryingOtherSystemsAfterAFailure(): void
    {
        // A failure deleting on the first candidate system must not abort cleanup on
        // the others, and an unresolved deletion must surface as an error (not a
        // silent success). Two bookable systems; the delete throws on each.
        $entry = $this->syncedEntryOnTwoBookableSystems();

        // Both candidate systems are attempted (create once per system) even though
        // the first delete throws.
        $this->expectBothSystemsTried();
        $this->worklogWriteService->method('delete')
            ->willThrowException(new JiraApiException('boom', 500));

        // The unresolved failure surfaces at error level.
        $this->logger->expects(self::once())
            ->method('error')
            ->with('JIRA worklog deletion failed', self::anything());

        $this->subscriber->onEntryDeleted(new EntryEvent($entry));
    }

    public function testOnEntryDeletedStillTriesTheOtherSystemAfterAnUnreadableResponse(): void
    {
        // The first system answers with a body that is not JSON. That is a failure on this
        // system like any Jira error: the worklog may live on the second one, which must
        // still be tried — and once it deletes the worklog, nothing is left to report.
        $entry = $this->syncedEntryOnTwoBookableSystems();

        $this->expectBothSystemsTried();
        $this->worklogWriteService->expects(self::exactly(2))
            ->method('delete')
            ->willReturnCallback($this->unreadableResponseThen(static function (Entry $deleted): bool {
                $deleted->setWorklogId(null);

                return true;
            }));
        $this->logger->expects(self::never())
            ->method('error');

        $this->subscriber->onEntryDeleted(new EntryEvent($entry));

        self::assertNull($entry->getWorklogId());
    }

    public function testOnEntryDeletedReportsAnUnreadableResponseWhenNoSystemRemovedTheWorklog(): void
    {
        // First system: body that is not JSON. Second system: 404 — gone there, id kept. The
        // worklog may still be booked on the first one, so the unreadable response is the
        // error to surface rather than a silent "deleted".
        $entry = $this->syncedEntryOnTwoBookableSystems();

        $this->expectBothSystemsTried();
        $this->worklogWriteService->expects(self::exactly(2))
            ->method('delete')
            ->willReturnCallback($this->unreadableResponseThen(static fn (Entry $deleted): bool => true));
        $this->logger->expects(self::once())
            ->method('error')
            ->with('JIRA worklog deletion failed', self::callback(
                static fn (array $context): bool => ($context['exception'] ?? null) instanceof JsonException,
            ));

        $this->subscriber->onEntryDeleted(new EntryEvent($entry));

        self::assertSame(12345, $entry->getWorklogId());
    }

    public function testWithdrawalKeepsTheLinkWhenOnlyOneOfTwoSystemsConfirmedTheWorklogGone(): void
    {
        // Internal system: no delete attempted. Own system: 404 — gone there, id kept. The
        // worklog may still live on the internal system, so the entry must stay linked
        // and the leftover must be reported. (The last answer alone would say "gone".)
        $previousEntry = $this->syncedEntryOnTwoBookableSystems($this->createMock(ObjectRepository::class));
        $previousEntry->setWorklogId(555);
        $entry = clone $previousEntry;
        $entry->setSource(EntrySource::AGENT);

        $this->expectBothSystemsTried();
        $this->worklogWriteService->expects(self::exactly(2))
            ->method('delete')
            ->willReturnOnConsecutiveCalls(false, true);
        $this->logger->expects(self::once())
            ->method('error')
            ->with('JIRA worklog of agent walltime entry was not withdrawn', self::anything());

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        self::assertSame(555, $entry->getWorklogId());
        self::assertTrue($entry->getSyncedToTicketsystem());
    }

    public function testOnEntrySyncedLogsTheSync(): void
    {
        $entry = self::createStub(Entry::class);

        $this->logger->expects(self::once())
            ->method('info')
            ->with('Entry synced to JIRA');

        $event = new EntryEvent($entry);
        $this->subscriber->onEntrySynced($event);
    }

    public function testOnEntrySyncFailedLogsErrorWithException(): void
    {
        $entry = self::createStub(Entry::class);
        $exception = new Exception('Sync failed');

        $this->logger->expects(self::once())
            ->method('error')
            ->with('Entry sync to JIRA failed', ['exception' => $exception]);

        $event = new EntryEvent($entry, ['exception' => $exception]);
        $this->subscriber->onEntrySyncFailed($event);
    }

    public function testOnEntrySyncFailedLogsErrorWithoutException(): void
    {
        $entry = self::createStub(Entry::class);

        $this->logger->expects(self::once())
            ->method('error')
            ->with('Entry sync to JIRA failed');

        $event = new EntryEvent($entry);
        $this->subscriber->onEntrySyncFailed($event);
    }

    public function testOnEntrySyncFailedLogsErrorWhenContextExceptionIsNotThrowable(): void
    {
        $entry = self::createStub(Entry::class);

        $this->logger->expects(self::once())
            ->method('error')
            ->with('Entry sync to JIRA failed');

        $event = new EntryEvent($entry, ['exception' => 'not a throwable']);
        $this->subscriber->onEntrySyncFailed($event);
    }

    #[DoesNotPerformAssertions]
    public function testConstructorWithoutLogger(): void
    {
        $subscriber = new EntryEventSubscriber(
            $this->jiraOAuthApiFactory,
            $this->managerRegistry,
            $this->worklogWriteService,
            new InternalTicketRemapper($this->jiraOAuthApiFactory, $this->managerRegistry, $this->worklogWriteService),
        );

        // Just verify it doesn't throw - logger is optional
        $entry = self::createStub(Entry::class);
        $entry->method('getUser')->willReturn(null);
        $entry->method('getProject')->willReturn(null);

        $event = new EntryEvent($entry);
        $subscriber->onEntryCreated($event);

        // No exception thrown = success
    }

    /**
     * Builds a REAL entry on a project with an internal Jira ticket system
     * (the "internal ticket system" feature, see the feature discussion).
     *
     * @return array{Entry, User&Stub, TicketSystem&Stub}
     */
    private function createInternalProjectEntry(string $ticket, ?string $originalKey = null, string $internalKey = 'OPSACME'): array
    {
        $internalTicketSystem = self::createStub(TicketSystem::class);
        $internalTicketSystem->method('getBookTime')->willReturn(true);
        $internalTicketSystem->method('getType')->willReturn(TicketSystemType::JIRA);

        // A real Project, so the key parsing (getInternalJiraProjectKeys) runs.
        $project = new Project();
        $project->setInternalJiraProjectKey($internalKey);
        $project->setInternalJiraTicketSystem('9');

        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(1);

        $ticketSystemRepository = $this->createMock(TicketSystemRepository::class);
        $ticketSystemRepository->method('find')->willReturn($internalTicketSystem);
        $this->managerRegistry->method('getRepository')
            ->willReturn($ticketSystemRepository);

        $entry = new Entry();
        $entry->setUser($user);
        $entry->setProject($project);
        $entry->setTicket($ticket);
        if (null !== $originalKey) {
            $entry->setInternalJiraTicketOriginalKey($originalKey);
        }

        return [$entry, $user, $internalTicketSystem];
    }

    /**
     * Gives the entry's project an own Jira ticket system (id 3) that books,
     * next to the internal one, and records every ticket system an API client
     * is created for, plus each worklog delete, in call order.
     *
     * @return array{TicketSystem, ArrayObject<int, TicketSystem|string>} the own ticket system and the call log
     */
    private function withBookingOwnTicketSystem(Entry $entry, string $internalSystemId, bool $deleteClearsId = false, ?JiraApiException $pushFailure = null): array
    {
        $ownTicketSystem = self::createStub(TicketSystem::class);
        $ownTicketSystem->method('getId')->willReturn(3);
        $ownTicketSystem->method('getBookTime')->willReturn(true);
        $ownTicketSystem->method('getType')->willReturn(TicketSystemType::JIRA);
        $project = $entry->getProject();
        self::assertInstanceOf(Project::class, $project);
        $project->setTicketSystem($ownTicketSystem);
        $project->setInternalJiraTicketSystem($internalSystemId);

        /** @var ArrayObject<int, TicketSystem|string> $calls */
        $calls = new ArrayObject();
        $this->jiraOAuthApiFactory->method('create')
            ->willReturnCallback(function (User $u, TicketSystem $ticketSystem) use ($calls): JiraOAuthApiService {
                $calls[] = $ticketSystem;

                return $this->jiraOAuthApiService;
            });
        // Confirmed gone on that Jira: a real delete clears the snapshot's id,
        // a not-found one leaves it set.
        $this->worklogWriteService->method('delete')
            ->willReturnCallback(static function (JiraOAuthApiService $api, Entry $deleted) use ($calls, $deleteClearsId): bool {
                $calls[] = 'delete';
                if ($deleteClearsId) {
                    $deleted->setWorklogId(null);
                }

                return true;
            });
        $push = $this->worklogWriteService->method('push');
        $pushFailure instanceof JiraApiException ? $push->willThrowException($pushFailure) : $push->willReturn(WriteOutcome::WRITTEN);

        return [$ownTicketSystem, $calls];
    }

    /**
     * #937: on a project whose own ticket system books too, a ticket of the
     * internal project is booked on the internal system only; pushing it to the
     * own Jira would book an internal key with an internal worklog id there.
     * When the internal system IS the own system, the own path still books.
     */
    #[DataProvider('ownSystemBookingProvider')]
    public function testOwnTicketSystemBooksOnlyTicketsThatAreNotInternal(string $internalSystemId, bool $ownBooks): void
    {
        [$entry] = $this->createInternalProjectEntry('OPSACME-5');
        [$ownTicketSystem, $calls] = $this->withBookingOwnTicketSystem($entry, $internalSystemId);

        $this->subscriber->onEntryCreated(new EntryEvent($entry));

        self::assertSame($ownBooks, in_array($ownTicketSystem, $calls->getArrayCopy(), true));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function ownSystemBookingProvider(): iterable
    {
        yield 'separate internal system' => ['9', false];
        yield 'internal system is the own system' => ['3', true];
    }

    /**
     * #937 review: when the ticket changes from an external one to an internal
     * one, the worklog the external ticket left on the own Jira is deleted
     * there, so the time is not booked in both Jiras. A change between two
     * internal tickets never reaches the own Jira.
     */
    #[DataProvider('ownSystemCleanupProvider')]
    public function testOwnTicketSystemRemovesThePreviousExternalWorklog(string $previousTicket, bool $internalDeleteClearsId, bool $ownDeletes): void
    {
        [$entry] = $this->createInternalProjectEntry('OPSACME-5');
        $entry->setWorklogId(77);
        [$ownTicketSystem, $calls] = $this->withBookingOwnTicketSystem($entry, '9', $internalDeleteClearsId);

        $previousEntry = new Entry();
        $previousEntry->setTicket($previousTicket);
        $previousEntry->setWorklogId(77);

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        $log = $calls->getArrayCopy();
        $ownIndex = array_search($ownTicketSystem, $log, true);
        self::assertSame($ownDeletes, false !== $ownIndex && 'delete' === ($log[$ownIndex + 1] ?? null));
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function ownSystemCleanupProvider(): iterable
    {
        yield 'external to internal ticket' => ['ABC-5', false, true];
        yield 'internal delete already removed it' => ['ABC-5', true, false];
        yield 'internal to internal ticket' => ['OPSACME-4', false, false];
    }

    /**
     * #1251: the internal Jira does not have the new internal ticket. The worklog the external ticket
     * left on the own Jira is still deleted there: the entry names that ticket no more.
     */
    public function testAMissingInternalTicketStillTakesTheWorklogOffTheOwnTicketSystem(): void
    {
        [$entry] = $this->createInternalProjectEntry('OPSACME-404');
        $entry->setWorklogId(77);
        [$ownTicketSystem, $calls] = $this->withBookingOwnTicketSystem($entry, '9', pushFailure: self::ticketNotFound());
        $previousEntry = new Entry();
        $previousEntry->setTicket('ABC-5');
        $previousEntry->setWorklogId(77);

        $event = new EntryEvent($entry, ['previous' => $previousEntry]);
        $this->subscriber->onEntryUpdated($event);

        $log = $calls->getArrayCopy();
        $ownIndex = array_search($ownTicketSystem, $log, true);
        self::assertIsInt($ownIndex);
        self::assertSame('delete', $log[$ownIndex + 1] ?? null);
        self::assertSame([['ticket_not_found', 'OPSACME-404']], $this->notBookedOn($event));
    }

    public function testInternalTicketSystemRemapsToExistingInternalIssue(): void
    {
        [$entry, $user, $internalTicketSystem] = $this->createInternalProjectEntry('ACMESUP-123456');

        $this->jiraOAuthApiFactory->expects(self::atLeastOnce())
            ->method('create')
            ->with($user, $internalTicketSystem)
            ->willReturn($this->jiraOAuthApiService);

        $this->jiraOAuthApiService->expects(self::once())
            ->method('searchTicket')
            ->with('project in ("OPSACME") AND summary ~ "\\"ACMESUP-123456\\"" ORDER BY created ASC', ['key', 'summary'], 1)
            ->willReturn((object) ['issues' => [(object) ['key' => 'OPSACME-75']]]);

        $this->jiraOAuthApiService->expects(self::never())
            ->method('createTicket');

        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->with($this->jiraOAuthApiService, $entry, self::anything())
            ->willReturn(WriteOutcome::WRITTEN);

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);

        self::assertSame('OPSACME-75', $entry->getTicket());
        self::assertSame('ACMESUP-123456', $entry->getInternalJiraTicketOriginalKey());
    }

    /**
     * #935: the internal key setting may list several projects ("OPSACME, opsx");
     * the lookup must search all of them as valid JQL. The ticket is user input
     * inside a quoted JQL string, so a double quote or backslash in it must not
     * end the string.
     */
    #[DataProvider('internalLookupProvider')]
    public function testInternalTicketSystemBuildsTheLookupJql(string $ticket, ?string $originalKey, string $internalKey, string $expectedJql, string $foundKey): void
    {
        [$entry] = $this->createInternalProjectEntry($ticket, $originalKey, $internalKey);

        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);

        $this->jiraOAuthApiService->expects(self::once())
            ->method('searchTicket')
            ->with($expectedJql, ['key', 'summary'], 1)
            ->willReturn((object) ['issues' => [(object) ['key' => $foundKey]]]);

        $this->worklogWriteService->method('push')
            ->willReturn(WriteOutcome::WRITTEN);

        $this->subscriber->onEntryUpdated(new EntryEvent($entry));

        self::assertSame($foundKey, $entry->getTicket());
    }

    /**
     * @return iterable<string, array{string, ?string, string, string, string}>
     */
    public static function internalLookupProvider(): iterable
    {
        yield 'every listed project' => ['ACMESUP-1', null, 'OPSACME, opsx', 'project in ("OPSACME", "OPSX") AND summary ~ "\\"ACMESUP-1\\"" ORDER BY created ASC', 'OPSX-3'];
        yield 'escaped ticket' => ['ACMESUP-1', 'EXT "1" \\ x', 'OPSACME', 'project in ("OPSACME") AND summary ~ "\\"EXT \\"1\\" \\\\ x\\"" ORDER BY created ASC', 'OPSACME-8'];
    }

    public function testInternalTicketSystemCreatesMissingInternalIssue(): void
    {
        [$entry] = $this->createInternalProjectEntry('ACMESUP-7');

        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);

        $this->jiraOAuthApiService->method('searchTicket')
            ->willReturn((object) ['issues' => []]);

        $this->jiraOAuthApiService->expects(self::once())
            ->method('createTicket')
            ->with($entry)
            ->willReturn((object) ['key' => 'OPSACME-99']);

        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->with($this->jiraOAuthApiService, $entry, self::anything())
            ->willReturn(WriteOutcome::WRITTEN);

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);

        self::assertSame('OPSACME-99', $entry->getTicket());
        self::assertSame('ACMESUP-7', $entry->getInternalJiraTicketOriginalKey());
    }

    public function testInternalTicketSystemUsesOriginalKeyForMirroredEntries(): void
    {
        // an already-mirrored entry carries the internal key as its ticket
        // and the external key in internalJiraTicketOriginalKey
        [$entry] = $this->createInternalProjectEntry('OPSACME-75', 'ACMESUP-123456');

        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);

        $this->jiraOAuthApiService->expects(self::once())
            ->method('searchTicket')
            ->with('project in ("OPSACME") AND summary ~ "\\"ACMESUP-123456\\"" ORDER BY created ASC', ['key', 'summary'], 1)
            ->willReturn((object) ['issues' => [(object) ['key' => 'OPSACME-75']]]);

        $this->worklogWriteService->method('push')
            ->willReturn(WriteOutcome::WRITTEN);

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryUpdated($event);

        self::assertSame('OPSACME-75', $entry->getTicket());
        self::assertSame('ACMESUP-123456', $entry->getInternalJiraTicketOriginalKey());
    }

    /**
     * An entry on a REAL project, so the internal-key match runs through
     * Project::matchesInternalJiraProject() rather than a stubbed answer.
     *
     * @return array{Entry, User&Stub, TicketSystem&Stub}
     */
    private function createEntryOnRealInternalProject(string $ticket, string $internalKey): array
    {
        $internalTicketSystem = self::createStub(TicketSystem::class);
        $internalTicketSystem->method('getBookTime')->willReturn(true);
        $internalTicketSystem->method('getType')->willReturn(TicketSystemType::JIRA);

        $project = new Project();
        $project->setInternalJiraProjectKey($internalKey);
        $project->setInternalJiraTicketSystem('9');

        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(1);

        $ticketSystemRepository = $this->createMock(TicketSystemRepository::class);
        $ticketSystemRepository->method('find')->willReturn($internalTicketSystem);
        $this->managerRegistry->method('getRepository')
            ->willReturn($ticketSystemRepository);

        $entry = new Entry();
        $entry->setUser($user);
        $entry->setProject($project);
        $entry->setTicket($ticket);

        return [$entry, $user, $internalTicketSystem];
    }

    /**
     * #898: a ticket that already lives in the internal Jira project (a
     * continued mirrored entry that lost its ext. ticket, or an internal key
     * typed by hand) is booked as is. Mirroring it would search for an issue
     * whose summary is the internal key, find none, and create a second one.
     */
    public function testInternalTicketSystemBooksTicketOfInternalProjectWithoutRemap(): void
    {
        // comma-separated keys: the ticket's project is the second one
        [$entry, $user, $internalTicketSystem] = $this->createEntryOnRealInternalProject('INT-10', 'OPSACME,INT');

        $this->jiraOAuthApiFactory->expects(self::atLeastOnce())
            ->method('create')
            ->with($user, $internalTicketSystem)
            ->willReturn($this->jiraOAuthApiService);

        $this->jiraOAuthApiService->expects(self::never())->method('searchTicket');
        $this->jiraOAuthApiService->expects(self::never())->method('createTicket');

        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->with($this->jiraOAuthApiService, $entry, $internalTicketSystem)
            ->willReturn(WriteOutcome::WRITTEN);

        $this->subscriber->onEntryCreated(new EntryEvent($entry));

        self::assertSame('INT-10', $entry->getTicket());
        self::assertNull($entry->getInternalJiraTicketOriginalKey());
    }

    /**
     * #936: once the grid lets a mirrored entry's ticket change, the worklog on
     * the old internal issue has to go and a new one is booked on the new issue;
     * pushing the old worklog id to the new issue only finds it missing.
     */
    public function testInternalTicketSystemMovesTheWorklogWhenTheTicketChanges(): void
    {
        [$entry, $user, $internalTicketSystem] = $this->createEntryOnRealInternalProject('INT-11', 'INT');
        $entry->setWorklogId(42);
        $previousEntry = clone $entry;
        $previousEntry->setTicket('INT-10');
        $previousEntry->setInternalJiraTicketOriginalKey('EXT-1');

        $this->jiraOAuthApiFactory->expects(self::atLeastOnce())
            ->method('create')
            ->with($user, $internalTicketSystem)
            ->willReturn($this->jiraOAuthApiService);

        $this->worklogWriteService->expects(self::once())
            ->method('delete')
            ->with($this->jiraOAuthApiService, $previousEntry)
            ->willReturnCallback(static function (JiraOAuthApiService $api, Entry $deleted): bool {
                $deleted->setWorklogId(null); // what the Jira client does on success

                return true;
            });
        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->willReturnCallback(static function (JiraOAuthApiService $api, Entry $pushed): WriteOutcome {
                self::assertNull($pushed->getWorklogId(), 'the old worklog id must not be pushed to the new issue');

                return WriteOutcome::WRITTEN;
            });

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        self::assertSame('INT-11', $entry->getTicket());
    }

    /**
     * The grid case of #936: a mirrored entry (INT-5 / EXT-1, worklog 42) gets a
     * new external ticket EXT-2 without ext. ticket; the lookup maps it to INT-6
     * and the worklog moves from INT-5 to INT-6.
     */
    public function testInternalTicketSystemMovesTheWorklogWhenANewExternalTicketIsMirrored(): void
    {
        [$entry] = $this->createEntryOnRealInternalProject('EXT-2', 'INT');
        $entry->setWorklogId(42);
        $previousEntry = clone $entry;
        $previousEntry->setTicket('INT-5');
        $previousEntry->setInternalJiraTicketOriginalKey('EXT-1');

        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);
        $this->jiraOAuthApiService->expects(self::once())
            ->method('searchTicket')
            ->willReturn((object) ['issues' => [(object) ['key' => 'INT-6']]]);

        $this->worklogWriteService->expects(self::once())
            ->method('delete')
            ->with($this->jiraOAuthApiService, self::callback(
                static fn (Entry $deleted): bool => 'INT-5' === $deleted->getTicket() && 42 === $deleted->getWorklogId(),
            ))
            ->willReturnCallback(static function (JiraOAuthApiService $api, Entry $deleted): bool {
                $deleted->setWorklogId(null);

                return true;
            });
        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->willReturnCallback(static function (JiraOAuthApiService $api, Entry $pushed): WriteOutcome {
                self::assertSame('INT-6', $pushed->getTicket());
                self::assertNull($pushed->getWorklogId());

                return WriteOutcome::WRITTEN;
            });

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        self::assertSame('INT-6', $entry->getTicket());
        self::assertSame('EXT-2', $entry->getInternalJiraTicketOriginalKey());
    }

    public function testInternalTicketSystemKeepsTheWorklogWhenTheTicketIsUnchanged(): void
    {
        [$entry] = $this->createEntryOnRealInternalProject('INT-10', 'INT');
        $entry->setWorklogId(42);
        $previousEntry = clone $entry;

        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);

        $this->worklogWriteService->expects(self::never())->method('delete');
        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->willReturn(WriteOutcome::WRITTEN);

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        self::assertSame(42, $entry->getWorklogId());
    }

    /**
     * The safeguard only covers entries without an original key: a mirrored
     * entry that keeps its ext. ticket is still resolved through it, as before.
     */
    public function testInternalTicketSystemStillResolvesMirroredEntryByOriginalKey(): void
    {
        [$entry] = $this->createEntryOnRealInternalProject('INT-10', 'INT');
        $entry->setInternalJiraTicketOriginalKey('EXT-1');

        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);

        $this->jiraOAuthApiService->expects(self::once())
            ->method('searchTicket')
            ->with('project in ("INT") AND summary ~ "\\"EXT-1\\"" ORDER BY created ASC', ['key', 'summary'], 1)
            ->willReturn((object) ['issues' => [(object) ['key' => 'INT-10']]]);

        $this->worklogWriteService->method('push')
            ->willReturn(WriteOutcome::WRITTEN);

        $this->subscriber->onEntryUpdated(new EntryEvent($entry));

        self::assertSame('INT-10', $entry->getTicket());
        self::assertSame('EXT-1', $entry->getInternalJiraTicketOriginalKey());
    }

    /**
     * The safeguard compares the whole project key, not a prefix of it: a
     * ticket of another project whose key merely starts with "INT" is still
     * an external ticket and is mirrored.
     */
    public function testInternalTicketSystemStillRemapsTicketWhoseKeyOnlyStartsWithInternalKey(): void
    {
        [$entry] = $this->createEntryOnRealInternalProject('INTX-5', 'INT');

        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);

        $this->jiraOAuthApiService->expects(self::once())
            ->method('searchTicket')
            ->with('project in ("INT") AND summary ~ "\\"INTX-5\\"" ORDER BY created ASC', ['key', 'summary'], 1)
            ->willReturn((object) ['issues' => [(object) ['key' => 'INT-11']]]);

        $this->worklogWriteService->method('push')
            ->willReturn(WriteOutcome::WRITTEN);

        $this->subscriber->onEntryCreated(new EntryEvent($entry));

        self::assertSame('INT-11', $entry->getTicket());
        self::assertSame('INTX-5', $entry->getInternalJiraTicketOriginalKey());
    }

    public function testInternalTicketSystemMalformedJiraResponseIsCaughtAndLogged(): void
    {
        [$entry] = $this->createInternalProjectEntry('ACMESUP-8');

        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);

        // malformed response: issue without a usable key
        $this->jiraOAuthApiService->method('searchTicket')
            ->willReturn((object) ['issues' => [(object) ['key' => '']]]);

        $this->worklogWriteService->expects(self::never())
            ->method('push');

        $this->logger->expects(self::once())
            ->method('error')
            ->with('Auto-sync to JIRA failed', self::anything());

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);

        // entry stays unmapped
        self::assertSame('ACMESUP-8', $entry->getTicket());
        self::assertNull($entry->getInternalJiraTicketOriginalKey());
    }

    /**
     * A search answer without an `issues` list says nothing about whether the
     * mirror issue exists; creating one would duplicate it.
     */
    public function testInternalTicketSystemCreatesNoIssueWhenTheSearchAnswerHasNoIssueList(): void
    {
        [$entry] = $this->createInternalProjectEntry('ACMESUP-9');

        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);

        $this->jiraOAuthApiService->method('searchTicket')
            ->willReturn((object) ['startAt' => 0, 'total' => 0]);

        $this->jiraOAuthApiService->expects(self::never())
            ->method('createTicket');

        $this->worklogWriteService->expects(self::never())
            ->method('push');

        $this->logger->expects(self::once())
            ->method('error')
            ->with('Auto-sync to JIRA failed', self::anything());

        $this->subscriber->onEntryCreated(new EntryEvent($entry));

        self::assertSame('ACMESUP-9', $entry->getTicket());
        self::assertNull($entry->getInternalJiraTicketOriginalKey());
    }

    public function testInternalTicketSystemSkippedWhenInternalSystemNotBookable(): void
    {
        $internalTicketSystem = self::createStub(TicketSystem::class);
        $internalTicketSystem->method('getBookTime')->willReturn(false);

        $project = self::createStub(Project::class);
        $project->method('hasInternalJiraProjectKey')->willReturn(true);
        $project->method('getInternalJiraTicketSystem')->willReturn('9');
        $project->method('getTicketSystem')->willReturn(null);

        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(1);

        $ticketSystemRepository = $this->createMock(TicketSystemRepository::class);
        $ticketSystemRepository->method('find')->willReturn($internalTicketSystem);
        $this->managerRegistry->method('getRepository')->willReturn($ticketSystemRepository);

        $entry = new Entry();
        $entry->setUser($user);
        $entry->setProject($project);
        $entry->setTicket('ACMESUP-1');

        $this->jiraOAuthApiFactory->expects(self::never())
            ->method('create');

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryCreated($event);

        self::assertSame('ACMESUP-1', $entry->getTicket());
    }

    /**
     * An entry on a project that books on its own Jira, whose ticket changed
     * from ABC-1 to ABC-2 with worklog 555 on the old ticket.
     *
     * @return array{Entry, Entry} the entry and its previous snapshot
     */
    private function entryWhoseTicketChangedFromAbc1ToAbc2(): array
    {
        $ticketSystem = self::createStub(TicketSystem::class);
        $ticketSystem->method('getBookTime')->willReturn(true);
        $ticketSystem->method('getType')->willReturn(TicketSystemType::JIRA);

        $project = self::createStub(Project::class);
        $project->method('getTicketSystem')->willReturn($ticketSystem);

        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(1);

        $entry = new Entry();
        $entry->setUser($user);
        $entry->setProject($project);
        $entry->setTicket('ABC-2');
        $entry->setWorklogId(555);

        $previousEntry = new Entry();
        $previousEntry->setTicket('ABC-1');
        $previousEntry->setWorklogId(555);

        $this->jiraOAuthApiFactory->method('create')
            ->willReturn($this->jiraOAuthApiService);

        return [$entry, $previousEntry];
    }

    /**
     * delete() returns false when it did not even try (Jira connection switched
     * off by the user, booking disabled): the old worklog still exists, so the
     * entry must stay linked to it instead of losing the id.
     */
    public function testOnEntryUpdatedKeepsTheWorklogIdWhenTheDeleteWasNotAttempted(): void
    {
        [$entry, $previousEntry] = $this->entryWhoseTicketChangedFromAbc1ToAbc2();

        $this->worklogWriteService->expects(self::once())
            ->method('delete')
            ->willReturn(false);
        $this->worklogWriteService->method('push')
            ->willReturn(WriteOutcome::WRITTEN);

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        self::assertSame(555, $entry->getWorklogId());
    }

    public function testOnEntryUpdatedDeletesPreviousWorklogWhenTicketChanged(): void
    {
        [$entry, $previousEntry] = $this->entryWhoseTicketChangedFromAbc1ToAbc2();

        $this->worklogWriteService->expects(self::once())
            ->method('delete')
            ->with($this->jiraOAuthApiService, $previousEntry)
            ->willReturnCallback(static function (JiraOAuthApiService $api, Entry $deleted): bool {
                $deleted->setWorklogId(null); // what the Jira client does on success

                return true;
            });

        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->with($this->jiraOAuthApiService, $entry, self::anything())
            ->willReturn(WriteOutcome::WRITTEN);

        $event = new EntryEvent($entry, ['previous' => $previousEntry]);
        $this->subscriber->onEntryUpdated($event);

        self::assertNull($entry->getWorklogId());
    }

    /**
     * CodeRabbit on #1130: deciding a lost create can link the entry to the worklog it booked
     * (WorklogCreateReconciler::takeOver()) after the snapshot was taken and before the ticket
     * change withdraws the snapshot's worklog. The withdrawal unlinks only that worklog: the
     * link the takeover stored stays, or the push would book the entry a second time.
     */
    public function testATicketChangeKeepsALinkTheEntryGotAfterItsSnapshot(): void
    {
        [$entry, $previousEntry] = $this->entryWhoseTicketChangedFromAbc1ToAbc2();
        $entry->setWorklogId(9001);

        $this->worklogWriteService->expects(self::once())
            ->method('delete')
            ->with($this->jiraOAuthApiService, $previousEntry)
            ->willReturnCallback(static function (JiraOAuthApiService $api, Entry $deleted): bool {
                $deleted->setWorklogId(null); // what the Jira client does on success

                return true;
            });
        $pushedLinks = [];
        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->willReturnCallback(static function (JiraOAuthApiService $api, Entry $pushed) use (&$pushedLinks): WriteOutcome {
                $pushedLinks[] = $pushed->getWorklogId();

                return WriteOutcome::WRITTEN;
            });

        $this->subscriber->onEntryUpdated(new EntryEvent($entry, ['previous' => $previousEntry]));

        self::assertSame([9001], $pushedLinks);
        self::assertSame(9001, $entry->getWorklogId());
    }

    public function testLeaseLostLogsParkedConflictAndDoesNotThrow(): void
    {
        [$entry, $user, $ticketSystem] = $this->createSyncableEntry(synced: true, worklogId: 12345);

        $this->expectJiraApiCreatedFor($user, $ticketSystem);

        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->with($this->jiraOAuthApiService, $entry, self::anything())
            ->willReturn(WriteOutcome::LEASE_LOST);

        $this->objectManager->expects(self::once())
            ->method('flush');

        $messages = [];
        $this->logger->method('info')
            ->willReturnCallback(static function (string $message) use (&$messages): void {
                $messages[] = $message;
            });
        $this->logger->expects(self::never())
            ->method('error');

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryUpdated($event);

        $parked = array_values(array_filter(
            $messages,
            static fn (string $message): bool => str_contains($message, 'parked as conflict'),
        ));
        self::assertCount(1, $parked);
        self::assertSame([['parked', 'ABC-123']], $this->notBookedOn($event));
    }

    public function testRemoteMissingLogsOrphaned(): void
    {
        [$entry, $user, $ticketSystem] = $this->createSyncableEntry(synced: true, worklogId: 12345);

        $this->expectJiraApiCreatedFor($user, $ticketSystem);

        $this->worklogWriteService->expects(self::once())
            ->method('push')
            ->with($this->jiraOAuthApiService, $entry, self::anything())
            ->willReturn(WriteOutcome::REMOTE_MISSING);

        $messages = [];
        $this->logger->method('info')
            ->willReturnCallback(static function (string $message) use (&$messages): void {
                $messages[] = $message;
            });

        $event = new EntryEvent($entry);
        $this->subscriber->onEntryUpdated($event);

        $orphaned = array_values(array_filter(
            $messages,
            static fn (string $message): bool => str_contains($message, 'orphaned'),
        ));
        self::assertCount(1, $orphaned);
        self::assertSame([['parked', 'ABC-123']], $this->notBookedOn($event));
    }
}
