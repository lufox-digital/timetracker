<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Repository;

use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\WorklogSyncState;
use App\Enum\EntrySource;
use App\Enum\TicketSystemType;
use App\Enum\WorklogSyncStatus;
use App\Repository\EntryRepository;
use App\Service\ClockInterface;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AbstractWebTestCase;

use function array_keys;
use function in_array;
use function sprintf;

/**
 * @internal
 *
 * @coversNothing
 */
final class EntryRepositorySyncCandidatesTest extends AbstractWebTestCase
{
    private const string IN_RANGE_DAY = '2026-06-15';

    /** The days back from today that findByUserAndTicketSystemToSync() considers (#1097). */
    private const int SYNC_WINDOW_DAYS = 30;

    private const string NINE = '09:00';

    private const string TEN = '10:00';

    private EntityManagerInterface $entityManager;

    private EntryRepository $entryRepository;

    private User $user;

    private TicketSystem $ticketSystem;

    private Project $project;

    /** Today of the clock EntryRepository reads (frozen in the test env). */
    private DateTimeImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();

        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;

        $entryRepository = self::getContainer()->get(EntryRepository::class);
        self::assertInstanceOf(EntryRepository::class, $entryRepository);
        $this->entryRepository = $entryRepository;

        $user = $entityManager->getRepository(User::class)->findOneBy([]);
        self::assertInstanceOf(User::class, $user, 'fixture user missing');
        $this->user = $user;
        $ticketSystem = $entityManager->getRepository(TicketSystem::class)->findOneBy([]);
        self::assertInstanceOf(TicketSystem::class, $ticketSystem, 'fixture ticket system missing');
        $this->ticketSystem = $ticketSystem;
        $project = $entityManager->getRepository(Project::class)->findOneBy([]);
        self::assertInstanceOf(Project::class, $project, 'fixture project missing');
        $project->setTicketSystem($ticketSystem);
        $this->project = $project;

        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $this->today = $clock->today();
    }

    private function daysAgo(int $days): string
    {
        return $this->today->modify(sprintf('%+d days', -$days))->format('Y-m-d');
    }

    private function persistEntry(string $ticket, string $day, string $start, string $end, EntrySource $source = EntrySource::HUMAN): Entry
    {
        $entry = new Entry()
            ->setUser($this->user)->setProject($this->project)->setTicket($ticket)->setSource($source)
            ->setDay(new DateTime($day))->setStart(new DateTime($start))->setEnd(new DateTime($end))->calcDuration();
        $this->entityManager->persist($entry);

        return $entry;
    }

    /**
     * @param list<Entry> $result
     *
     * @return list<int|null>
     */
    private static function idsOf(array $result): array
    {
        return array_map(static fn (Entry $entry): ?int => $entry->getId(), $result);
    }

    public function testFindJiraSyncCandidatesFiltersByUserSystemRangeAndTicket(): void
    {
        $inRange = $this->persistEntry('ABC-1', self::IN_RANGE_DAY, self::NINE, self::TEN);
        $noTicket = $this->persistEntry('', self::IN_RANGE_DAY, self::TEN, '11:00');
        $outOfRange = $this->persistEntry('ABC-2', '2026-07-15', self::NINE, self::TEN);
        // ADR-025 §7: agent walltime is never pushed as a worklog, so the sync must not pick it up.
        $agentWalltime = $this->persistEntry('ABC-3', self::IN_RANGE_DAY, self::NINE, '11:00', EntrySource::AGENT);
        $this->entityManager->flush();

        $ids = self::idsOf($this->entryRepository->findJiraSyncCandidates($this->user, $this->ticketSystem, new DateTime('2026-06-01'), new DateTime('2026-06-30')));

        self::assertContains($inRange->getId(), $ids);
        self::assertNotContains($noTicket->getId(), $ids);
        self::assertNotContains($outOfRange->getId(), $ids);
        self::assertNotContains($agentWalltime->getId(), $ids);
    }

    public function testFindByUserAndTicketSystemToSyncSkipsAgentWalltime(): void
    {
        // The legacy bulk push (JiraOAuthApiService, after the OAuth callback) books every
        // entry this returns; agent walltime must not be among them (ADR-025 §7).
        $human = $this->persistEntry('ABC-10', $this->daysAgo(1), self::NINE, self::TEN);
        $agentWalltime = $this->persistEntry('ABC-10', $this->daysAgo(1), self::NINE, '12:00', EntrySource::AGENT);
        $this->entityManager->flush();

        $userId = $this->user->getId();
        $ticketSystemId = $this->ticketSystem->getId();
        self::assertIsInt($userId);
        self::assertIsInt($ticketSystemId);
        $ids = self::idsOf($this->entryRepository->findByUserAndTicketSystemToSync($userId, $ticketSystemId, 50));

        self::assertContains($human->getId(), $ids);
        self::assertNotContains($agentWalltime->getId(), $ids);
    }

    /**
     * #1097: the Jira OAuth callback pushes the first entry this returns (limit 1).
     * An entry already synced to the ticket system must not be pushed again,
     * however recent it is.
     */
    public function testFindByUserAndTicketSystemToSyncSkipsSyncedEntries(): void
    {
        $newestSynced = $this->persistEntry('ABC-40', $this->daysAgo(0), self::NINE, self::TEN)
            ->setWorklogId(900040)->setSyncedToTicketsystem(true);
        $this->entityManager->flush();

        $ids = self::idsOf($this->entryRepository->findByUserAndTicketSystemToSync($this->userId(), $this->ticketSystemId(), 50));

        self::assertNotContains($newestSynced->getId(), $ids);
    }

    /**
     * #1097: the callback catches up the user's OLDEST pending entry. Pending is
     * the sync flag being false (an edited entry keeps its worklog id while the
     * flag is reset) or NULL (the column is nullable). An older entry that is
     * already synced is passed over. The entries sit on the first day of the
     * sync window, before every fixture entry inside it.
     */
    #[DataProvider('pendingEntryProvider')]
    public function testFindByUserAndTicketSystemToSyncReturnsTheOldestPendingEntryFirst(?int $worklogId, bool $flagIsNull): void
    {
        $windowStart = $this->daysAgo(self::SYNC_WINDOW_DAYS);
        $this->persistEntry('ABC-44', $windowStart, '08:00', self::NINE)
            ->setWorklogId(900044)->setSyncedToTicketsystem(true);
        $oldestPending = $this->persistEntry('ABC-41', $windowStart, self::NINE, self::TEN)->setWorklogId($worklogId);
        $this->persistEntry('ABC-42', $windowStart, self::TEN, '11:00');
        $this->persistEntry('ABC-43', $this->daysAgo(0), self::NINE, self::TEN);
        $this->entityManager->flush();
        if ($flagIsNull) {
            $this->entityManager->getConnection()->executeStatement(
                'UPDATE entries SET synced_to_ticketsystem = NULL WHERE id = ?',
                [$oldestPending->getId()],
            );
        }

        $ids = self::idsOf($this->entryRepository->findByUserAndTicketSystemToSync($this->userId(), $this->ticketSystemId(), 1));

        self::assertSame([$oldestPending->getId()], $ids);
    }

    /**
     * @return iterable<string, array{?int, bool}>
     */
    public static function pendingEntryProvider(): iterable
    {
        yield 'never pushed' => [null, false];
        yield 'edited after its push' => [900041, false];
        yield 'flag is NULL' => [null, true];
    }

    /**
     * #1097: only the last SYNC_WINDOW_DAYS days up to today are pushed; an
     * older pending entry is no longer caught up, and a future one waits for
     * its day.
     */
    #[DataProvider('outsideWindowProvider')]
    public function testFindByUserAndTicketSystemToSyncSkipsEntriesOutsideTheWindow(int $daysAgo): void
    {
        $outside = $this->persistEntry('ABC-50', $this->daysAgo($daysAgo), self::NINE, self::TEN);
        $this->entityManager->flush();

        $ids = self::idsOf($this->entryRepository->findByUserAndTicketSystemToSync($this->userId(), $this->ticketSystemId(), 50));

        self::assertNotContains($outside->getId(), $ids);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function outsideWindowProvider(): iterable
    {
        yield 'one day before the window' => [self::SYNC_WINDOW_DAYS + 1];
        yield 'tomorrow' => [-1];
    }

    /**
     * #1097: both ends of the window count: today and the day SYNC_WINDOW_DAYS ago.
     */
    #[DataProvider('windowEdgeProvider')]
    public function testFindByUserAndTicketSystemToSyncReturnsEntriesOnTheWindowEdges(int $daysAgo): void
    {
        $onEdge = $this->persistEntry('ABC-55', $this->daysAgo($daysAgo), self::NINE, self::TEN);
        $this->entityManager->flush();

        $ids = self::idsOf($this->entryRepository->findByUserAndTicketSystemToSync($this->userId(), $this->ticketSystemId(), 50));

        self::assertContains($onEdge->getId(), $ids);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function windowEdgeProvider(): iterable
    {
        yield 'today' => [0];
        yield 'first day of the window' => [self::SYNC_WINDOW_DAYS];
    }

    /**
     * #1097: the oldest pending entry inside the window comes first, ahead of
     * a later one; an older entry outside the window does not take its place.
     */
    public function testFindByUserAndTicketSystemToSyncReturnsTheOldestPendingEntryInsideTheWindow(): void
    {
        $this->persistEntry('ABC-51', $this->daysAgo(self::SYNC_WINDOW_DAYS + 1), self::NINE, self::TEN);
        $oldestInWindow = $this->persistEntry('ABC-52', $this->daysAgo(self::SYNC_WINDOW_DAYS), self::NINE, self::TEN);
        $this->persistEntry('ABC-53', $this->daysAgo(2), self::NINE, self::TEN);
        $this->entityManager->flush();

        $ids = self::idsOf($this->entryRepository->findByUserAndTicketSystemToSync($this->userId(), $this->ticketSystemId(), 1));

        self::assertSame([$oldestInWindow->getId()], $ids);
    }

    /**
     * #1097: an entry without a duration has nothing to book as a worklog.
     */
    public function testFindByUserAndTicketSystemToSyncSkipsZeroDurationEntries(): void
    {
        $zeroDuration = $this->persistEntry('ABC-54', $this->daysAgo(1), self::NINE, self::TEN)->setDuration(0);
        $this->entityManager->flush();

        $ids = self::idsOf($this->entryRepository->findByUserAndTicketSystemToSync($this->userId(), $this->ticketSystemId(), 50));

        self::assertNotContains($zeroDuration->getId(), $ids);
    }

    private function userId(): int
    {
        $userId = $this->user->getId();
        self::assertIsInt($userId);

        return $userId;
    }

    private function ticketSystemId(): int
    {
        $ticketSystemId = $this->ticketSystem->getId();
        self::assertIsInt($ticketSystemId);

        return $ticketSystemId;
    }

    /**
     * #937: a ticket of the internal Jira project is booked on the internal
     * ticket system, so neither sync query of the project's own ticket system
     * may return it. A mirror (original key set) stays excluded as before.
     *
     * @param int|null $internalSystemOffset added to the own system's id; 0 makes the internal system the own one
     */
    #[DataProvider('internalTicketProvider')]
    public function testSyncQueriesSkipTicketsBookedOnASeparateInternalSystem(string $internalKey, ?int $internalSystemOffset, string $ticket, ?string $originalKey, bool $expectedCandidate): void
    {
        $ticketSystemId = $this->ticketSystem->getId();
        $userId = $this->user->getId();
        self::assertIsInt($ticketSystemId);
        self::assertIsInt($userId);
        $this->project->setInternalJiraProjectKey($internalKey);
        $this->project->setInternalJiraTicketSystem(null === $internalSystemOffset ? null : (string) ($ticketSystemId + $internalSystemOffset));

        $day = $this->daysAgo(1);
        $entry = $this->persistEntry($ticket, $day, self::NINE, self::TEN)->setInternalJiraTicketOriginalKey($originalKey);
        $this->entityManager->flush();

        $candidates = self::idsOf($this->entryRepository->findJiraSyncCandidates($this->user, $this->ticketSystem, new DateTime($day), new DateTime($day)));
        $toSync = self::idsOf($this->entryRepository->findByUserAndTicketSystemToSync($userId, $ticketSystemId, 50));

        self::assertSame($expectedCandidate, in_array($entry->getId(), $candidates, true), 'findJiraSyncCandidates');
        self::assertSame($expectedCandidate, in_array($entry->getId(), $toSync, true), 'findByUserAndTicketSystemToSync');
    }

    /**
     * @return iterable<string, array{string, ?int, string, ?string, bool}>
     */
    public static function internalTicketProvider(): iterable
    {
        yield 'internal ticket without original key' => ['INT, ops', 1000, 'INT-11', null, false];
        yield 'second listed key' => ['INT, ops', 1000, 'OPS-12', null, false];
        yield 'ordinary ticket on the same project' => ['INT, ops', 1000, 'ABC-30', null, true];
        yield 'key is only a prefix of the project' => ['INT', 1000, 'INTX-1', null, true];
        yield 'internal system is the own system' => ['INT', 0, 'INT-11', null, true];
        yield 'no internal system' => ['INT', null, 'INT-11', null, true];
        yield 'mirrored entry' => ['INT', 1000, 'INT-11', 'EXT-1', false];
    }

    /**
     * #1118: a project that mirrors into an internal Jira that books worklogs books
     * every entry there after its remap. While the remap is pending (an external
     * ticket without an original key), neither query of the project's own ticket
     * system may return the entry, or the pending push and the sync book it on the
     * own Jira. An entry that holds a worklog id stays a candidate of the sync run,
     * which compares it on the own Jira (booked there while the internal Jira booked
     * none) and parks it when that Jira does not hold it; the pending push, which
     * posts a new worklog when it finds none, still skips it (#941).
     */
    #[DataProvider('pendingRemapProvider')]
    public function testSyncQueriesSkipEntriesWaitingForTheirInternalRemap(bool $separateSystem, bool $internalBooks, string $ticket, ?int $worklogId, bool $expectedCandidate, bool $expectedToSync): void
    {
        $userId = $this->user->getId();
        self::assertIsInt($userId);
        $this->ticketSystem->setType(TicketSystemType::JIRA)->setBookTime(true);
        $internal = $separateSystem ? $this->persistTicketSystem($internalBooks) : $this->ticketSystem;
        $this->project->setInternalJiraProjectKey('INT')->setInternalJiraTicketSystem((string) $internal->getId());

        $day = $this->daysAgo(1);
        $entry = $this->persistEntry($ticket, $day, self::NINE, self::TEN)->setWorklogId($worklogId);
        $this->entityManager->flush();

        $candidates = self::idsOf($this->entryRepository->findJiraSyncCandidates($this->user, $this->ticketSystem, new DateTime($day), new DateTime($day)));
        $toSync = self::idsOf($this->entryRepository->findByUserAndTicketSystemToSync($userId, $this->ticketSystemId(), 50));

        self::assertSame($expectedCandidate, in_array($entry->getId(), $candidates, true), 'findJiraSyncCandidates');
        self::assertSame($expectedToSync, in_array($entry->getId(), $toSync, true), 'findByUserAndTicketSystemToSync');
    }

    /**
     * @return iterable<string, array{bool, bool, string, ?int, bool, bool}>
     */
    public static function pendingRemapProvider(): iterable
    {
        yield 'external ticket, separate internal system' => [true, true, 'EXT-1', null, false, false];
        yield 'external ticket with a worklog id' => [true, true, 'EXT-1', 42, true, false];
        yield 'external ticket, internal system books no worklogs' => [true, false, 'EXT-1', null, true, true];
        yield 'external ticket, internal system is the own one' => [false, true, 'EXT-1', null, false, false];
        yield 'external ticket with a worklog id, internal system is the own one' => [false, true, 'EXT-1', 42, true, false];
        yield 'internal ticket, internal system is the own one' => [false, true, 'INT-11', null, true, true];
    }

    /**
     * #1118: a mirrored entry whose worklog was never booked in the internal Jira (the
     * booking after its remap failed) is a candidate of the internal ticket system's
     * run, which books it then; the own system's run and a linked mirror stay as before.
     */
    #[DataProvider('unbookedMirrorProvider')]
    public function testTheInternalSystemsRunTakesAMirroredEntryWithoutAWorklogId(bool $separateSystem, bool $internalBooks, ?int $worklogId, bool $onInternalRun, int $expectedCount): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA)->setBookTime(true);
        $internal = $separateSystem ? $this->persistTicketSystem($internalBooks) : $this->ticketSystem;
        $this->project->setInternalJiraProjectKey('INT')->setInternalJiraTicketSystem((string) $internal->getId());

        $day = $this->daysAgo(1);
        $entry = $this->persistEntry('INT-5', $day, self::NINE, self::TEN)->setInternalJiraTicketOriginalKey('EXT-1')->setWorklogId($worklogId);
        $this->entityManager->flush();

        $candidates = self::idsOf($this->entryRepository->findJiraSyncCandidates($this->user, $onInternalRun ? $internal : $this->ticketSystem, new DateTime($day), new DateTime($day)));

        self::assertCount($expectedCount, array_keys($candidates, $entry->getId(), true));
    }

    /**
     * @return iterable<string, array{bool, bool, ?int, bool, int}>
     */
    public static function unbookedMirrorProvider(): iterable
    {
        yield 'separate internal system, its run' => [true, true, null, true, 1];
        yield 'separate internal system, the own run' => [true, true, null, false, 0];
        yield 'linked mirror' => [true, true, 42, true, 0];
        yield 'internal system books no worklogs' => [true, false, null, true, 0];
        yield 'internal system is the own one' => [false, true, null, true, 1];
    }

    /**
     * #1118: the entries the sync run and the pending push remap instead of pushing:
     * those waiting for their remap without a worklog id, found from the project's own
     * ticket system and from the internal one it mirrors into.
     */
    public function testFindPendingInternalRemapsReturnsUnlinkedEntriesWaitingForTheirRemap(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA)->setBookTime(true);
        $internal = $this->persistTicketSystem(true);
        $this->project->setInternalJiraProjectKey('INT')->setInternalJiraTicketSystem((string) $internal->getId());
        $day = $this->daysAgo(1);
        $pending = $this->persistEntry('EXT-1', $day, self::NINE, self::TEN);
        $linked = $this->persistEntry('EXT-2', $day, self::TEN, '11:00')->setWorklogId(42);
        $mirrored = $this->persistEntry('INT-5', $day, '11:00', '12:00')->setInternalJiraTicketOriginalKey('EXT-3');
        $internalTicket = $this->persistEntry('INT-6', $day, '12:00', '13:00');
        $agent = $this->persistEntry('EXT-4', $day, '13:00', '14:00', EntrySource::AGENT);
        $this->entityManager->flush();

        $created = [$pending->getId(), $linked->getId(), $mirrored->getId(), $internalTicket->getId(), $agent->getId()];

        // Fixture entries of the user on the project wait for their remap as well.
        foreach ([$this->ticketSystem, $internal] as $ticketSystem) {
            $inRange = $this->entryRepository->findPendingInternalRemaps($this->user, $ticketSystem, new DateTime($day), new DateTime($day));
            $inWindow = $this->entryRepository->findPendingInternalRemapsToSync($this->user, $ticketSystem, 50);

            self::assertSame([$pending->getId()], array_values(array_intersect(self::idsOf($inRange), $created)), $ticketSystem->getName());
            self::assertSame([$pending->getId()], array_values(array_intersect(self::idsOf($inWindow), $created)), $ticketSystem->getName());
        }
    }

    private function persistTicketSystem(bool $booksTime): TicketSystem
    {
        $ticketSystem = new TicketSystem()
            ->setName('internal mirror')->setUrl('https://internal.example.com')
            ->setType(TicketSystemType::JIRA)->setBookTime($booksTime);
        $ticketSystem->setTicketUrl('https://internal.example.com/browse/{ticket}');
        $ticketSystem->setLogin('internal');
        $ticketSystem->setPassword('internal');
        $this->entityManager->persist($ticketSystem);
        $this->entityManager->flush();

        return $ticketSystem;
    }

    /**
     * An entry whose ticket is empty or "0" has no ticket for the app (SaveEntryAction,
     * WorklogWriteService::push skips it), so neither sync query may return it: a
     * candidate that push() skips is counted as an item error on every run (#1095).
     */
    #[DataProvider('ticketProvider')]
    public function testSyncQueriesReturnOnlyEntriesWithAPushableTicket(string $ticket, bool $expectedCandidate): void
    {
        $ticketSystemId = $this->ticketSystem->getId();
        $userId = $this->user->getId();
        self::assertIsInt($ticketSystemId);
        self::assertIsInt($userId);

        // The first day of the sync window puts the entry first in the oldest-first,
        // limited result of findByUserAndTicketSystemToSync() (#1097).
        $day = $this->daysAgo(self::SYNC_WINDOW_DAYS);
        $entry = $this->persistEntry($ticket, $day, self::NINE, self::TEN);
        $this->entityManager->flush();

        $candidates = self::idsOf($this->entryRepository->findJiraSyncCandidates($this->user, $this->ticketSystem, new DateTime($day), new DateTime($day)));
        $toSync = self::idsOf($this->entryRepository->findByUserAndTicketSystemToSync($userId, $ticketSystemId, 50));

        self::assertSame($expectedCandidate, in_array($entry->getId(), $candidates, true), 'findJiraSyncCandidates');
        self::assertSame($expectedCandidate, in_array($entry->getId(), $toSync, true), 'findByUserAndTicketSystemToSync');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function ticketProvider(): iterable
    {
        yield 'empty ticket' => ['', false];
        yield 'ticket "0"' => ['0', false];
        yield 'ordinary ticket' => ['ABC-40', true];
        yield 'ticket starting with 0' => ['0ABC-1', true];
    }

    /**
     * #937: the exclusion is scoped to the project with the internal key; another
     * project on the same ticket system that books real INT-* tickets keeps them.
     */
    public function testSyncQueriesKeepInternalLookingTicketsOfOtherProjects(): void
    {
        $ticketSystemId = $this->ticketSystem->getId();
        self::assertIsInt($ticketSystemId);
        $this->project->setInternalJiraProjectKey('INT')->setInternalJiraTicketSystem((string) ($ticketSystemId + 1000));
        $otherProject = $this->entityManager->getRepository(Project::class)->createQueryBuilder('p')
            ->where('p.id != :id')->setParameter('id', $this->project->getId())
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();
        self::assertInstanceOf(Project::class, $otherProject, 'second fixture project missing');
        $otherProject->setTicketSystem($this->ticketSystem)->setInternalJiraProjectKey(null);

        $entry = $this->persistEntry('INT-11', '2030-03-05', self::NINE, self::TEN)->setProject($otherProject);
        $this->entityManager->flush();

        $ids = self::idsOf($this->entryRepository->findJiraSyncCandidates($this->user, $this->ticketSystem, new DateTime('2030-03-01'), new DateTime('2030-03-31')));

        self::assertContains($entry->getId(), $ids);
    }

    public function testFindByWorklogIdsAndTicketSystemKeysLinkedEntriesByWorklogId(): void
    {
        $human = $this->persistEntry('ABC-20', self::IN_RANGE_DAY, self::NINE, self::TEN)->setWorklogId(900001);
        $agentWalltime = $this->persistEntry('ABC-21', self::IN_RANGE_DAY, self::TEN, '11:00', EntrySource::AGENT)->setWorklogId(900002);
        $this->persistEntry('ABC-22', self::IN_RANGE_DAY, '11:00', '12:00')->setWorklogId(900003);
        $this->entityManager->flush();

        $found = $this->entryRepository->findByWorklogIdsAndTicketSystem([900001, 900002, 900099], $this->ticketSystem);

        self::assertEqualsCanonicalizing([900001, 900002], array_keys($found));
        self::assertSame($human, $found[900001]);
        self::assertSame($agentWalltime, $found[900002]);
        self::assertSame([], $this->entryRepository->findByWorklogIdsAndTicketSystem([], $this->ticketSystem));
    }

    /**
     * CodeRabbit on #1130: a request links an entry the run already loaded to another worklog.
     * Doctrine does not refresh the managed entry, whose field still names the old worklog; the
     * result is keyed by the worklog the database links, the one the query matched.
     */
    #[DataProvider('provideLinkedEntryLookups')]
    public function testTheLinkedEntryLookupsKeyByTheLinkInTheDatabase(bool $bookedOn): void
    {
        $entry = $this->persistEntry('ABC-23', self::IN_RANGE_DAY, self::NINE, self::TEN)->setWorklogId(900001);
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement('UPDATE entries SET worklog_id = 900005 WHERE id = ?', [$entry->getId()]);

        $found = $bookedOn
            ? $this->entryRepository->findByWorklogIdsBookedOn([900005], $this->ticketSystem)
            : $this->entryRepository->findByWorklogIdsAndTicketSystem([900005], $this->ticketSystem);

        self::assertSame(900001, $entry->getWorklogId(), 'the managed entry keeps the link it was loaded with');
        self::assertSame([900005], array_keys($found));
        self::assertSame($entry, $found[900005]);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideLinkedEntryLookups(): iterable
    {
        yield 'findByWorklogIdsAndTicketSystem' => [false];
        yield 'findByWorklogIdsBookedOn' => [true];
    }

    /**
     * #1135: an entry of a project that mirrors into an internal Jira books its worklog there
     * when it is mirrored (original key set) or carries a ticket of the internal project. The
     * linked-entry lookups of the internal ticket system find it, so its worklog does not look
     * unlinked to that system's sync, verify and import. An entry still waiting for its remap
     * holds a worklog of the own Jira and is not found there.
     */
    #[DataProvider('provideMirroredWorklogLookups')]
    public function testTheLinkedEntryLookupsOfAnInternalSystemFindItsMirroredWorklogs(bool $batched, string $ticket, ?string $originalKey, bool $internalBooks, bool $expectedFound): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA)->setBookTime(true);
        $internal = $this->persistTicketSystem($internalBooks);
        $this->project->setInternalJiraProjectKey('INT, ops')->setInternalJiraTicketSystem((string) $internal->getId());
        $entry = $this->persistEntry($ticket, self::IN_RANGE_DAY, self::NINE, self::TEN)
            ->setInternalJiraTicketOriginalKey($originalKey)
            ->setWorklogId(900020);
        $this->entityManager->flush();

        $found = $batched
            ? $this->entryRepository->findByWorklogIdsAndTicketSystem([900020], $internal)[900020] ?? null
            : $this->entryRepository->findOneByWorklogIdAndTicketSystem(900020, $internal);

        self::assertSame($expectedFound ? $entry : null, $found);
    }

    /**
     * @return iterable<string, array{bool, string, ?string, bool, bool}>
     */
    public static function provideMirroredWorklogLookups(): iterable
    {
        foreach (['findByWorklogIdsAndTicketSystem' => true, 'findOneByWorklogIdAndTicketSystem' => false] as $finder => $batched) {
            yield $finder . ': mirrored entry' => [$batched, 'INT-5', 'EXT-1', true, true];
            yield $finder . ': ticket of the internal project' => [$batched, 'OPS-6', null, true, true];
            yield $finder . ': mirrored entry outside the listed keys' => [$batched, 'OLD-7', 'EXT-1', true, true];
            yield $finder . ': entry waiting for its remap' => [$batched, 'EXT-2', null, true, false];
            yield $finder . ': internal system books no worklogs' => [$batched, 'INT-5', 'EXT-1', false, false];
        }
    }

    /**
     * Own review of #1151: worklog ids are per Jira, so a mirrored entry counts as linked on the
     * internal Jira only while nothing says its worklog sits elsewhere. Its sync state names the
     * Jira its worklog was booked on: the project's own Jira (the booking after the remap failed)
     * or an internal Jira the project mirrored into before (the setting changed since).
     */
    #[DataProvider('provideMirroredWorklogStates')]
    public function testTheLinkedEntryLookupsSkipAMirroredEntryWhoseWorklogSitsOnAnotherJira(bool $batched, ?string $stateOn, bool $expectedFound): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA)->setBookTime(true);
        $internal = $this->persistTicketSystem(true);
        $this->project->setInternalJiraProjectKey('INT')->setInternalJiraTicketSystem((string) $internal->getId());
        $entry = $this->persistEntry('INT-5', self::IN_RANGE_DAY, self::NINE, self::TEN)
            ->setInternalJiraTicketOriginalKey('EXT-1')
            ->setWorklogId(900021);
        if (null !== $stateOn) {
            $this->entityManager->persist(new WorklogSyncState()
                ->setEntry($entry)
                ->setTicketSystem(match ($stateOn) {
                    'internal' => $internal,
                    'own' => $this->ticketSystem,
                    default => $this->persistFormerInternalTicketSystem(),
                })
                ->setStatus(WorklogSyncStatus::IN_SYNC)
                ->setBasePayload([])
                ->setBaseUpdatedAt('U1')
                ->setLastSyncedAt(new DateTimeImmutable('2026-07-01 08:00:00')));
        }

        $this->entityManager->flush();

        $found = $batched
            ? $this->entryRepository->findByWorklogIdsAndTicketSystem([900021], $internal)[900021] ?? null
            : $this->entryRepository->findOneByWorklogIdAndTicketSystem(900021, $internal);

        self::assertSame($expectedFound ? $entry : null, $found);
    }

    private function persistFormerInternalTicketSystem(): TicketSystem
    {
        $ticketSystem = new TicketSystem()
            ->setName('former internal mirror')->setUrl('https://former.example.com')
            ->setType(TicketSystemType::JIRA)->setBookTime(true);
        $ticketSystem->setTicketUrl('https://former.example.com/browse/{ticket}');
        $ticketSystem->setLogin('former');
        $ticketSystem->setPassword('former');
        $this->entityManager->persist($ticketSystem);

        return $ticketSystem;
    }

    /**
     * @return iterable<string, array{bool, ?string, bool}>
     */
    public static function provideMirroredWorklogStates(): iterable
    {
        foreach (['findByWorklogIdsAndTicketSystem' => true, 'findOneByWorklogIdAndTicketSystem' => false] as $finder => $batched) {
            yield $finder . ': state on the internal Jira' => [$batched, 'internal', true];
            yield $finder . ': no state' => [$batched, null, true];
            yield $finder . ': state on the own Jira' => [$batched, 'own', false];
            yield $finder . ': state on a former internal Jira' => [$batched, 'former', false];
        }
    }
}
