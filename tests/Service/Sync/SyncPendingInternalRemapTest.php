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
use App\Entity\UserTicketsystem;
use App\Enum\SyncItemKind;
use App\Enum\SyncRunStatus;
use App\Enum\TicketSystemType;
use App\Enum\WorklogSyncStatus;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Service\ClockInterface;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Security\TokenEncryptionService;
use App\Service\Sync\EntryWorklogProjector;
use App\Service\Sync\SyncWorklogsService;
use App\Service\Sync\WorklogCreateAttempts;
use App\Service\Sync\WorklogCreateReconciler;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use ReflectionMethod;
use stdClass;
use Symfony\Component\Routing\RouterInterface;
use Tests\AbstractWebTestCase;
use Tests\Traits\CreatesWorklogSyncFixtures;

use function array_keys;
use function array_map;
use function array_values;
use function date;
use function in_array;
use function is_numeric;
use function is_scalar;
use function json_encode;
use function str_contains;

use const JSON_THROW_ON_ERROR;

/**
 * #1118: a project that mirrors into an internal Jira books an entry there once its
 * save remapped it to the mirror issue. An entry whose remap is still pending (the
 * save's remap was left because another write changed the entry, or Jira failed)
 * carries the external ticket without an original key. A sync run of the project's
 * own ticket system must not book it there; it runs the remap instead and books the
 * worklog in the internal Jira. The real services run against the test database; the
 * two Jiras are stubs that record what was booked where.
 *
 * @internal
 */
final class SyncPendingInternalRemapTest extends AbstractWebTestCase
{
    use CreatesWorklogSyncFixtures;

    private const string DAY = '2030-05-14';

    private const string MIRROR_ISSUE = 'INT-5';

    /** @var list<string> worklogs booked, as "<system>:<ticket>" */
    private array $booked = [];

    /** The internal Jira refuses the user's token. */
    private bool $internalUnauthorized = false;

    /** The internal Jira refuses the worklog: a closed issue, say. */
    private bool $internalPushRefused = false;

    private bool $internalPushUnauthorized = false;

    private bool $internalPushUnauthorizedWrapped = false;

    /** The worklog the own Jira holds; the own Jira reads it by its id. */
    private ?JiraWorkLog $ownWorklog = null;

    /** @var array<string, list<JiraWorkLog>> the worklogs the internal Jira holds, by issue */
    private array $internalWorklogs = [];

    /** @var list<string> requests sent to a Jira, as "<method> <url>" */
    private array $jiraRequests = [];

    /** Another request links the entry to a worklog while the internal Jira books it. */
    private bool $linkedDuringBooking = false;

    /** Another request saves the entry while the internal Jira looks up the mirror issue. */
    private bool $savedDuringRemap = false;

    private TicketSystem $internalTicketSystem;

    private Connection $dbal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpWorklogSyncFixtures();
        $this->ticketSystem->setType(TicketSystemType::JIRA)->setBookTime(true);
        $this->internalTicketSystem = new TicketSystem()
            ->setName('internal mirror')->setUrl('https://internal.example.com')
            ->setType(TicketSystemType::JIRA)->setBookTime(true)
            ->setTicketUrl('https://internal.example.com/browse/{ticket}')
            ->setLogin('internal')->setPassword('internal');
        $this->entityManager->persist($this->internalTicketSystem);
        $this->entityManager->flush();
        $this->project->setInternalJiraProjectKey('INT')->setInternalJiraTicketSystem((string) $this->internalTicketSystem->getId());
        $this->entityManager->flush();
        $this->dbal = $this->entityManager->getConnection();

        $own = $this->jira('own');
        $internal = $this->jira('internal');
        $internalId = $this->internalTicketSystem->getId();
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturnCallback(
            static fn (User $user, TicketSystem $ticketSystem): JiraOAuthApiService => $ticketSystem->getId() === $internalId ? $internal : $own,
        );
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
    }

    public function testARunRemapsAPendingEntryAndBooksItInTheInternalJiraOnly(): void
    {
        $entryId = $this->pendingEntry();

        $run = $this->sync();

        self::assertSame(['internal:' . self::MIRROR_ISSUE], $this->booked);
        self::assertSame(self::MIRROR_ISSUE, $this->stored($entryId, 'ticket'));
        self::assertSame('TIM-1', $this->stored($entryId, 'internal_jira_ticket_original_key'));
        self::assertNotNull($this->stored($entryId, 'worklog_id'));
        self::assertSame(1, $run->getCounters()['remapped'] ?? null);
        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus());
    }

    /**
     * #1144: another request books the remapped entry in the internal Jira right now. The run
     * remaps it and leaves its booking to that request, without an error.
     */
    public function testARemappedEntryWhoseCreateIsInFlightIsLeftToTheRequestThatSendsIt(): void
    {
        $entryId = $this->pendingEntry();
        $userId = (int) $this->developer->getId();
        $this->dbal->insert('worklog_create_attempts', ['entry_ref' => $entryId, 'ticket_system_id' => (int) $this->internalTicketSystem->getId(), 'issue_key' => self::MIRROR_ISSUE, 'sent_by_user_id' => $userId, 'author_user_id' => $userId, 'state' => 'pending', 'lease_token' => 'another request', 'lease_until' => '2999-01-01 00:00:00']);

        $run = $this->sync();

        self::assertSame([], $this->booked);
        self::assertSame(self::MIRROR_ISSUE, $this->stored($entryId, 'ticket'));
        self::assertArrayNotHasKey('errors', $run->getCounters());
        self::assertSame(1, $run->getCounters()['push_in_flight'] ?? null);
        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus());
    }

    /**
     * #1154: an earlier decision left the remapped entry's create open as busy, and nothing it was
     * decided for has changed since. A save would not ask Jira again, but nobody works on the
     * create: the run decides it, as for any other entry, instead of counting it in flight.
     */
    public function testARunDecidesTheCreateOfARemappedEntryLeftOpenAsBusy(): void
    {
        $entryId = $this->pendingEntry();
        $userId = (int) $this->developer->getId();
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->developer)->setTicketSystem($this->internalTicketSystem)->setAccessToken('token')->setTokenSecret(''));
        $this->entityManager->flush();
        $this->dbal->insert('worklog_create_attempts', ['entry_ref' => $entryId, 'ticket_system_id' => (int) $this->internalTicketSystem->getId(), 'issue_key' => self::MIRROR_ISSUE, 'sent_by_user_id' => $userId, 'author_user_id' => $userId, 'state' => 'unresolved', 'reason' => 'busy']);
        $this->dbal->executeStatement('UPDATE worklog_create_attempts SET decided_for = ? WHERE entry_ref = ?', [$this->decidedForTheRemappedEntry($entryId), $entryId]);

        $run = $this->sync();

        $outcome = json_encode([$run->getCounters(), array_map(static fn (SyncRunItem $item): string => $item->getReason(), $run->getItems()->toArray())], JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('push_in_flight', $run->getCounters(), $outcome);
        self::assertSame(['internal:' . self::MIRROR_ISSUE], $this->booked, $outcome);
        self::assertEquals(0, $this->dbal->fetchOne('SELECT COUNT(*) FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]));
    }

    /**
     * What the reconciler records a decision of the entry's open create was made for, once the run
     * has remapped the entry to the mirror issue.
     */
    private function decidedForTheRemappedEntry(int $entryId): string
    {
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        $attempts = self::getContainer()->get(WorklogCreateAttempts::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);
        self::assertInstanceOf(WorklogCreateAttempts::class, $attempts);
        $entry = $this->entityManager->find(Entry::class, $entryId);
        self::assertInstanceOf(Entry::class, $entry);
        $remapped = clone $entry;
        $remapped->setTicket(self::MIRROR_ISSUE);
        $tokenUser = new ReflectionMethod($reconciler, 'tokenUser')->invoke($reconciler, $attempts->openFor($entryId)[0], $this->internalTicketSystem);
        self::assertIsArray($tokenUser);
        [$user] = $tokenUser;
        $decidedFor = new ReflectionMethod($reconciler, 'decidedFor')->invoke($reconciler, $remapped, false, $user);
        self::assertIsString($decidedFor);

        return $decidedFor;
    }

    public function testADryRunCountsTheRemapAndChangesNothing(): void
    {
        $entryId = $this->pendingEntry();

        $run = $this->sync(dryRun: true);

        self::assertSame([], $this->booked);
        self::assertSame('TIM-1', $this->stored($entryId, 'ticket'));
        self::assertNull($this->stored($entryId, 'internal_jira_ticket_original_key'));
        self::assertSame(1, $run->getCounters()['would_remap'] ?? null);
    }

    /**
     * The run's token is the one of the own Jira; the internal Jira refusing the
     * entry user's token concerns that entry only.
     */
    public function testARemapTheInternalJiraRefusesIsAnErrorItemAndTheRunGoesOn(): void
    {
        $entryId = $this->pendingEntry();
        $this->internalUnauthorized = true;

        $run = $this->sync();

        self::assertSame([], $this->booked);
        self::assertSame('TIM-1', $this->stored($entryId, 'ticket'));
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus());
        $errors = array_values($this->entityManager->getRepository(SyncRunItem::class)->findBy(['syncRun' => $run->getId(), 'kind' => SyncItemKind::ERROR]));
        self::assertCount(1, $errors);
        self::assertSame($entryId, $errors[0]->getEntry()?->getId());
        // The authorize URL of the refusal stays out of the item, which every admin reads.
        self::assertSame('internal ticket remap failed: Jira: 401 - Unauthorized.', $errors[0]->getReason());
    }

    /** Nor does a refusal another exception wraps, whose message embeds the inner one. */
    public function testAWrappedTokenRefusalForTheBookingStoresNoAuthorizeUrl(): void
    {
        $this->pendingEntry();
        $this->internalPushUnauthorizedWrapped = true;

        $run = $this->sync();

        $errors = array_values($this->entityManager->getRepository(SyncRunItem::class)->findBy(['syncRun' => $run->getId(), 'kind' => SyncItemKind::ERROR]));
        self::assertCount(1, $errors);
        self::assertSame('Jira: 401 - Unauthorized.', $errors[0]->getReason());
    }

    /** A refused token for the booking after the remap stores no authorize URL either. */
    public function testABookingTheInternalJiraRefusesTheTokenForStoresNoAuthorizeUrl(): void
    {
        $this->pendingEntry();
        $this->internalPushUnauthorized = true;

        $run = $this->sync();

        $errors = array_values($this->entityManager->getRepository(SyncRunItem::class)->findBy(['syncRun' => $run->getId(), 'kind' => SyncItemKind::ERROR]));
        self::assertCount(1, $errors);
        self::assertSame('Jira: 401 - Unauthorized.', $errors[0]->getReason());
    }

    /**
     * Another request saves the entry while the run looks up its mirror issue: the
     * version check leaves the remap, as a save's would. The entry stays pending and
     * keeps the other change, and the run reports it as an error item instead of
     * dropping it silently; the next run tries again.
     */
    public function testARemapLeftByTheVersionCheckIsAnErrorItem(): void
    {
        $entryId = $this->pendingEntry();
        $this->savedDuringRemap = true;

        $run = $this->sync();

        self::assertSame([], $this->booked);
        self::assertSame('TIM-1', $this->stored($entryId, 'ticket'));
        self::assertSame('changed by the user', $this->stored($entryId, 'description'));
        self::assertArrayNotHasKey('remapped', $run->getCounters());
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus());
        $errors = array_values($this->entityManager->getRepository(SyncRunItem::class)->findBy(['syncRun' => $run->getId(), 'kind' => SyncItemKind::ERROR]));
        self::assertCount(1, $errors);
        self::assertSame($entryId, $errors[0]->getEntry()?->getId());
        self::assertStringStartsWith('internal ticket remap failed: the entry was changed or held by another write', $errors[0]->getReason());
    }

    /**
     * The remap is stored before the worklog is booked. When the internal Jira then
     * refuses the worklog, that is a push error item, not a failed remap, and the run of
     * the internal ticket system books the mirrored entry.
     */
    public function testABookingTheInternalJiraRefusesAfterTheRemapIsAPushErrorAndTheInternalRunBooksIt(): void
    {
        $entryId = $this->pendingEntry();
        $this->internalPushRefused = true;

        $run = $this->sync();

        self::assertSame([], $this->booked);
        self::assertSame(self::MIRROR_ISSUE, $this->stored($entryId, 'ticket'));
        self::assertNull($this->stored($entryId, 'worklog_id'));
        self::assertArrayNotHasKey('remapped', $run->getCounters());
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus());
        $errors = array_values($this->entityManager->getRepository(SyncRunItem::class)->findBy(['syncRun' => $run->getId(), 'kind' => SyncItemKind::ERROR]));
        self::assertCount(1, $errors);
        self::assertSame($entryId, $errors[0]->getEntry()?->getId());
        self::assertSame('Jira: Jira refused the worklog', $errors[0]->getReason());

        $this->internalPushRefused = false;
        $internalRun = $this->sync(onInternalTicketSystem: true);

        self::assertSame(['internal:' . self::MIRROR_ISSUE], $this->booked);
        self::assertSame(9001, $this->stored($entryId, 'worklog_id'));
        self::assertSame(1, $internalRun->getCounters()['pushed'] ?? null);
        self::assertSame(SyncRunStatus::COMPLETED, $internalRun->getStatus());
    }

    /**
     * Another request links the entry to a worklog of its own while the internal Jira
     * books it: the entry keeps that link, and the run counts no remap but an error item.
     */
    public function testABookingLinkedElsewhereMeanwhileIsNotCountedAsRemapped(): void
    {
        $entryId = $this->pendingEntry();
        $this->linkedDuringBooking = true;

        $run = $this->sync();

        self::assertSame(777, $this->stored($entryId, 'worklog_id'));
        self::assertArrayNotHasKey('remapped', $run->getCounters());
        $errors = array_values($this->entityManager->getRepository(SyncRunItem::class)->findBy(['syncRun' => $run->getId(), 'kind' => SyncItemKind::ERROR]));
        self::assertCount(1, $errors);
        self::assertStringStartsWith('entry linked to another worklog during the push', $errors[0]->getReason());
    }

    /**
     * An entry that holds a worklog id the own Jira does not have may carry the id of
     * an internal worklog (#941: a change from an internal ticket whose remap was
     * left). The run parks it as orphaned and writes nothing: neither the own Jira
     * nor the remap, which only the save can run for it.
     */
    public function testAPendingEntryWhoseWorklogIsNotOnTheOwnJiraIsParkedWithoutAWrite(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setWorklogId(77)->setSyncedToTicketsystem(false);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();

        $run = $this->sync();

        self::assertSame([], $this->booked);
        self::assertSame(1, $run->getCounters()['orphaned'] ?? null);
        self::assertSame('TIM-1', $this->stored($entryId, 'ticket'));
        self::assertSame(77, $this->stored($entryId, 'worklog_id'));
    }

    /**
     * #1118: an entry booked on the own Jira while the internal Jira booked no
     * worklogs keeps that worklog once the internal Jira books. The run compares it
     * on the own Jira and pushes an edit made since (the edit reset its sync flag),
     * and leaves the remap alone.
     */
    public function testAnEntryBookedOnTheOwnJiraIsComparedThereAndAnEditSincePushed(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setDescription('planning')->setWorklogId(77)->setSyncedToTicketsystem(true);
        $this->entityManager->flush();
        $base = new EntryWorklogProjector()->project($entry);
        $this->createSyncState($entry, WorklogSyncStatus::IN_SYNC)->setBasePayload($base->toArray())->setBaseUpdatedAt('U1');
        $entry->setDescription('planning and review')->setSyncedToTicketsystem(false);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->ownWorklog = new JiraWorkLog(
            id: 77,
            comment: $base->comment,
            started: date('Y-m-d\TH:i:s.000O', $base->startedTimestamp),
            timeSpentSeconds: 3600,
            updated: 'U1',
            authorAccountId: 'acc-developer',
            authorName: 'developer',
        );

        $run = $this->sync();

        self::assertSame(['own:TIM-1'], $this->booked);
        self::assertSame(1, $run->getCounters()['pushed'] ?? null);
        self::assertSame('TIM-1', $this->stored($entryId, 'ticket'));
        self::assertNull($this->stored($entryId, 'internal_jira_ticket_original_key'));
        self::assertSame(77, $this->stored($entryId, 'worklog_id'));
    }

    /**
     * #941/#1118: the pending push of the own Jira does not take an entry that waits
     * for its remap and holds a worklog id. The id may name an internal worklog; the
     * own Jira has no such worklog on the external issue, so the push would post a
     * new one there while the internal Jira still holds the time. The Jira client
     * records every request the real push service sends.
     */
    public function testThePendingPushSendsNothingForAnEntryCarryingAnInternalWorklogId(): void
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $entry = $this->createSyncEntry($this->developer, $clock->today()->modify('-1 day')->format('Y-m-d'))->setWorklogId(77)->setSyncedToTicketsystem(false);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();

        $this->recordingOwnJira()->updateEntriesJiraWorkLogsLimited();

        self::assertSame([], $this->jiraRequests);
        self::assertSame(77, $this->stored($entryId, 'worklog_id'));
    }

    /**
     * #1135: the internal Jira's run reads the worklog of a mirrored entry, which is no
     * candidate of that run. The run counts the worklog as linked to the entry instead of
     * reporting or importing it as a worklog without an entry.
     */
    public function testTheInternalRunCountsTheWorklogOfAMirroredEntryAsLinked(): void
    {
        $this->createSyncEntry($this->developer, self::DAY)
            ->setTicket(self::MIRROR_ISSUE)->setInternalJiraTicketOriginalKey('TIM-1')
            ->setWorklogId(9100)->setSyncedToTicketsystem(true);
        $this->entityManager->flush();
        $this->internalWorklogs[self::MIRROR_ISSUE] = [new JiraWorkLog(
            id: 9100,
            comment: 'mirrored',
            started: self::DAY . 'T09:00:00.000+0000',
            timeSpentSeconds: 3600,
            updated: 'U1',
            authorAccountId: 'acc-developer',
            authorName: 'developer',
        )];
        $entries = $this->dbal->fetchOne('SELECT COUNT(*) FROM entries');

        $run = $this->sync(onInternalTicketSystem: true);

        self::assertSame(1, $run->getCounters()['already_linked'] ?? null);
        self::assertArrayNotHasKey('remote_only', $run->getCounters());
        self::assertArrayNotHasKey('created', $run->getCounters());
        self::assertSame($entries, $this->dbal->fetchOne('SELECT COUNT(*) FROM entries'));
        self::assertSame([], $this->booked);
    }

    private function pendingEntry(): int
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();

        return (int) $entry->getId();
    }

    private function jira(string $system): JiraOAuthApiService
    {
        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('getMyself')->willReturn(new JiraUserIdentity(accountId: 'acc-developer', name: 'developer'));
        $api->method('searchIssueKeysWithWorklogs')->willReturnCallback(
            fn (): JiraIssueKeySearchResult => new JiraIssueKeySearchResult('internal' === $system ? array_keys($this->internalWorklogs) : [], false),
        );
        $api->method('getIssueWorklogs')->willReturnCallback(
            fn (string $issueKey): array => 'internal' === $system ? $this->internalWorklogs[$issueKey] ?? [] : [],
        );
        $api->method('getIssueWorklog')->willReturnCallback(
            fn (string $issueKey, int $worklogId): ?JiraWorkLog => 'own' === $system && $this->ownWorklog?->id === $worklogId ? $this->ownWorklog : null,
        );
        $api->method('getWorklogsByIds')->willReturnCallback(
            fn (array $worklogIds): array => 'own' === $system && $this->ownWorklog instanceof JiraWorkLog && in_array($this->ownWorklog->id, $worklogIds, true) ? [(int) $this->ownWorklog->id => $this->ownWorklog] : [],
        );
        // The read of a decision about an open create (#1154).
        $api->method('boundRequests')->willReturnSelf();
        $api->method('readIssueWorklogsCounted')->willReturnCallback(
            fn (string $issueKey): array => ['internal' === $system ? $this->internalWorklogs[$issueKey] ?? [] : [], true],
        );
        $api->method('searchTicket')->willReturnCallback(fn (): stdClass => $this->searchTicketOn($system));
        $api->method('updateEntryJiraWorkLog')->willReturnCallback(function (Entry $entry) use ($system): void {
            $this->bookOn($system, $entry);
        });

        return $api;
    }

    /** The issue search of the stub Jira `$system`, which finds the mirror issue. */
    private function searchTicketOn(string $system): stdClass
    {
        if ('internal' === $system && $this->internalUnauthorized) {
            throw new JiraApiUnauthorizedException('401 - Unauthorized. Please authorize: https://jira.example.com/authorize?oauth_token=secret', 401, 'https://jira.example.com/authorize?oauth_token=secret');
        }

        if ('internal' === $system && $this->savedDuringRemap) {
            $this->dbal->executeStatement("UPDATE entries SET description = 'changed by the user', version = version + 1");
        }

        $issue = new stdClass();
        $issue->key = self::MIRROR_ISSUE;
        $result = new stdClass();
        $result->issues = [$issue];

        return $result;
    }

    /** A worklog booking on the stub Jira `$system`. */
    private function bookOn(string $system, Entry $entry): void
    {
        if ('internal' === $system && $this->internalPushUnauthorizedWrapped) {
            $refusal = new JiraApiUnauthorizedException('401 - Unauthorized. Please authorize: https://jira.example.com/authorize?oauth_token=secret', 401, 'https://jira.example.com/authorize?oauth_token=secret');

            throw new JiraApiException('Booking failed: ' . $refusal->getMessage(), 401, null, $refusal);
        }

        if ('internal' === $system && $this->internalPushUnauthorized) {
            throw new JiraApiUnauthorizedException('401 - Unauthorized. Please authorize: https://jira.example.com/authorize?oauth_token=secret', 401, 'https://jira.example.com/authorize?oauth_token=secret');
        }

        if ('internal' === $system && $this->internalPushRefused) {
            throw new JiraApiException('Jira refused the worklog', 400);
        }

        $this->booked[] = $system . ':' . $entry->getTicket();
        $entry->setWorklogId($entry->getWorklogId() ?? 9001);
        $entry->setSyncedToTicketsystem(true);
        if ($this->linkedDuringBooking) {
            $this->dbal->executeStatement('UPDATE entries SET worklog_id = 777, synced_to_ticketsystem = 1 WHERE id = ?', [$entry->getId()]);
        }
    }

    /**
     * The own Jira's real push service over a client that records each request: the
     * issue exists, a worklog read finds nothing, a new worklog gets id 555.
     */
    private function recordingOwnJira(): JiraOAuthApiService
    {
        $client = self::createStub(Client::class);
        $client->method('request')->willReturnCallback(function (string $method, string $url): ResponseInterface {
            $this->jiraRequests[] = $method . ' ' . $url;
            if ('GET' === $method && str_contains($url, '/worklog/')) {
                throw new ClientException('Not found', new Request($method, $url), new Response(404));
            }

            return 'POST' === $method ? new Response(201, [], '{"id":"555"}') : new Response(200, [], '{"key":"TIM-1"}');
        });
        $container = self::getContainer();
        $managerRegistry = $container->get('doctrine');
        $router = $container->get('router');
        $tokenEncryptionService = $container->get(TokenEncryptionService::class);
        self::assertInstanceOf(ManagerRegistry::class, $managerRegistry);
        self::assertInstanceOf(RouterInterface::class, $router);
        self::assertInstanceOf(TokenEncryptionService::class, $tokenEncryptionService);

        return new class($this->developer, $this->ticketSystem, $managerRegistry, $router, $tokenEncryptionService, $client) extends JiraOAuthApiService {
            public function __construct(
                User $user,
                TicketSystem $ticketSystem,
                ManagerRegistry $managerRegistry,
                RouterInterface $router,
                TokenEncryptionService $tokenEncryptionService,
                private readonly Client $recordingClient,
            ) {
                parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService);
            }

            protected function getClient(string $tokenMode = 'user', ?string $oAuthToken = null): Client
            {
                return $this->recordingClient;
            }
        };
    }

    private function sync(bool $dryRun = false, bool $onInternalTicketSystem = false): SyncRun
    {
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);
        $this->entityManager->clear();
        $developer = $this->entityManager->find(User::class, $this->developer->getId());
        $ticketSystem = $this->entityManager->find(TicketSystem::class, ($onInternalTicketSystem ? $this->internalTicketSystem : $this->ticketSystem)->getId());
        self::assertInstanceOf(User::class, $developer);
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);

        return $service->syncUser($developer, $developer, $ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY), $dryRun);
    }

    private function stored(int $entryId, string $column): string|int|null
    {
        $value = $this->dbal->fetchOne('SELECT ' . $column . ' FROM entries WHERE id = ?', [$entryId]);
        if (!is_scalar($value) || false === $value) {
            return null;
        }

        return 'worklog_id' === $column && is_numeric($value) ? (int) $value : (string) $value;
    }
}
