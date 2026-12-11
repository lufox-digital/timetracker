<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Sync;

use App\Dto\Jira\JiraIssueKeySearchResult;
use App\Dto\Jira\JiraUserIdentity;
use App\Entity\Entry;
use App\Entity\SyncRun;
use App\Entity\SyncRunItem;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\SyncItemKind;
use App\Enum\SyncRunStatus;
use App\Enum\TicketSystemType;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Sync\SyncWorklogsService;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use stdClass;
use Tests\AbstractWebTestCase;
use Tests\Traits\CreatesWorklogSyncFixtures;

use function array_values;
use function is_numeric;
use function is_scalar;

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
     * Only the save knows the ticket a carried worklog id was booked on; the run
     * neither books such an entry on the own Jira nor remaps it.
     */
    public function testAPendingEntryWithAWorklogIdIsLeftToItsNextSave(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setWorklogId(77)->setSyncedToTicketsystem(false);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();

        $this->sync();

        self::assertSame([], $this->booked);
        self::assertSame('TIM-1', $this->stored($entryId, 'ticket'));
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
        $api->method('searchIssueKeysWithWorklogs')->willReturn(new JiraIssueKeySearchResult([], false));
        $api->method('getIssueWorklogs')->willReturn([]);
        $api->method('searchTicket')->willReturnCallback(function () use ($system): stdClass {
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
        });
        $api->method('updateEntryJiraWorkLog')->willReturnCallback(function (Entry $entry) use ($system): void {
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
            $entry->setWorklogId(9001);
            $entry->setSyncedToTicketsystem(true);
            if ($this->linkedDuringBooking) {
                $this->dbal->executeStatement('UPDATE entries SET worklog_id = 777, synced_to_ticketsystem = 1 WHERE id = ?', [$entry->getId()]);
            }
        });

        return $api;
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
