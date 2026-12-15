<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Sync;

use App\Dto\Jira\JiraWorkLog;
use App\Entity\ApiToken;
use App\Entity\Contract;
use App\Entity\Entry;
use App\Entity\PersonioAbsenceImport;
use App\Entity\PersonioAttendanceExport;
use App\Entity\SyncRun;
use App\Entity\Team;
use App\Entity\User;
use App\Entity\UserTicketsystem;
use App\Enum\EntryClass;
use App\Enum\SyncRunStatus;
use App\Enum\SyncRunType;
use App\Enum\UserType;
use App\Service\Sync\JiraAuthorMapper;
use App\Service\Sync\ShadowUserMerger;
use DateTime;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AbstractWebTestCase;
use Tests\Traits\CreatesWorklogSyncFixtures;

use function hash;
use function implode;

/**
 * #1132: a shadow user the Jira import created is merged into the real user by an explicit
 * step: the account id moves to the real user's row, the shadow user's entries are
 * reassigned, and the shadow user is removed. Anything that makes the source look like a
 * real person, or the move ambiguous, refuses the merge and changes nothing.
 *
 * @internal
 *
 * @coversNothing
 */
final class ShadowUserMergerTest extends AbstractWebTestCase
{
    use CreatesWorklogSyncFixtures;

    private const string ACCOUNT_ID = '5b10ac8d82e05b22cc7d4ef5';

    private ShadowUserMerger $merger;

    private JiraAuthorMapper $mapper;

    private int $worklogId = 9000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorklogSyncFixtures();
        $merger = self::getContainer()->get(ShadowUserMerger::class);
        self::assertInstanceOf(ShadowUserMerger::class, $merger);
        $this->merger = $merger;
        $this->mapper = new JiraAuthorMapper($this->entityManager);
    }

    public function testMergeMovesTheAccountIdAndTheEntriesAndRemovesTheShadowUser(): void
    {
        $shadow = $this->createShadow();
        $entry = $this->createImportedEntry($shadow, '2026-07-01');
        $entry->setLoggedBy($shadow);
        $entry->setResponsibleUser($shadow);
        $target = $this->createConnectedUser('jdoe', null);
        $this->entityManager->flush();
        $shadowId = (int) $shadow->getId();
        $entryId = (int) $entry->getId();
        $versionBefore = $entry->getVersion();
        $connection = $this->entityManager->getConnection();
        $connection->insert('worklog_create_attempts', ['entry_ref' => $entryId, 'ticket_system_id' => (int) $this->ticketSystem->getId(), 'issue_key' => 'TIM-1', 'sent_by_user_id' => $shadowId, 'author_user_id' => $shadowId, 'state' => 'pending']);
        $attemptId = (int) $connection->lastInsertId();

        $plan = $this->merger->merge($shadow, $target);

        self::assertSame([], $plan->refusals);
        self::assertSame(1, $plan->entries);
        $this->entityManager->clear();
        $targetRow = $this->row((int) $target->getId());
        self::assertSame(self::ACCOUNT_ID, $targetRow?->getRemoteAccountId());
        $merged = $this->entityManager->find(Entry::class, $entryId);
        self::assertInstanceOf(Entry::class, $merged);
        self::assertSame($target->getId(), $merged->getUser()?->getId());
        self::assertSame($target->getId(), $merged->getLoggedBy()?->getId());
        self::assertSame($target->getId(), $merged->getResponsibleUser()?->getId());
        // Both columns are ON DELETE SET NULL: only the update makes them name the target.
        self::assertEquals(
            ['sent_by_user_id' => $target->getId(), 'author_user_id' => $target->getId()],
            $connection->fetchAssociative('SELECT sent_by_user_id, author_user_id FROM worklog_create_attempts WHERE id = ?', [$attemptId]),
        );
        self::assertGreaterThan($versionBefore, $merged->getVersion(), 'the owner is content of the entry');
        self::assertNull($this->entityManager->find(User::class, $shadowId));
        self::assertNull($this->row($shadowId));

        $ticketSystem = $this->entityManager->find($this->ticketSystem::class, $this->ticketSystem->getId());
        self::assertNotNull($ticketSystem);
        $found = $this->mapper->find(new JiraWorkLog(id: 1, authorAccountId: self::ACCOUNT_ID), $ticketSystem);
        self::assertSame($target->getId(), $found?->getId(), 'the import now maps the account id to the real user');
    }

    public function testTheDayClassesOfTheUserAreRecalculatedWithTheMovedEntries(): void
    {
        $shadow = $this->createShadow();
        $moved = $this->createImportedEntry($shadow, '2026-07-01')->setStart('10:30:00')->setEnd('11:00:00');
        $moved->setDuration(30);
        $target = $this->createConnectedUser('jdoe', null);
        $own = $this->createSyncEntry($target, '2026-07-01');
        $this->entityManager->flush();
        $movedId = (int) $moved->getId();
        $ownId = (int) $own->getId();

        $this->merger->merge($shadow, $target);

        $this->entityManager->clear();
        self::assertSame(EntryClass::DAYBREAK, $this->entityManager->find(Entry::class, $ownId)?->getClass());
        self::assertSame(EntryClass::PAUSE, $this->entityManager->find(Entry::class, $movedId)?->getClass());
    }

    public function testATargetWithoutARowOnTheTicketSystemTakesOverTheShadowRow(): void
    {
        $shadow = $this->createShadow();
        $target = new User()->setUsername('jdoe');
        $this->entityManager->persist($target);
        $this->entityManager->flush();

        $plan = $this->merger->merge($shadow, $target);

        self::assertSame([], $plan->refusals);
        $this->entityManager->clear();
        self::assertSame(self::ACCOUNT_ID, $this->row((int) $target->getId())?->getRemoteAccountId());
    }

    public function testTheTargetAlreadyHoldingTheSameAccountIdKeepsIt(): void
    {
        $shadow = $this->createShadow();
        $target = $this->createConnectedUser('jdoe', null);
        $this->entityManager->flush();
        // Two rows with one id: what the issue's rule of #1130 avoids, but an admin edit may cause.
        $this->row((int) $target->getId())?->setRemoteAccountId(self::ACCOUNT_ID);
        $this->entityManager->flush();

        $plan = $this->merger->merge($shadow, $target);

        self::assertSame([], $plan->refusals);
        $this->entityManager->clear();
        self::assertSame(self::ACCOUNT_ID, $this->row((int) $target->getId())?->getRemoteAccountId());
    }

    public function testThePreviewWritesNothing(): void
    {
        $shadow = $this->createShadow();
        $this->createImportedEntry($shadow, '2026-07-01');
        $target = $this->createConnectedUser('jdoe', null);
        $this->entityManager->flush();
        $shadowId = (int) $shadow->getId();

        $plan = $this->merger->plan($shadow, $target);

        self::assertSame([], $plan->refusals);
        self::assertSame(1, $plan->entries);
        self::assertSame([['ticketSystem' => $this->ticketSystem->getName(), 'accountId' => self::ACCOUNT_ID]], $plan->accountIds);
        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->find(User::class, $shadowId));
        self::assertSame(self::ACCOUNT_ID, $this->row($shadowId)?->getRemoteAccountId());
        self::assertNull($this->row((int) $target->getId())?->getRemoteAccountId());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'the same user' => ['same', 'are the same'];
        yield 'an active source' => ['active', 'is active'];
        yield 'a source with a local password' => ['password', 'has a password'];
        yield 'a source with a Jira token' => ['token', 'has a Jira connection'];
        yield 'a source without a Jira account id' => ['no-account', 'holds no Jira account id'];
        yield 'a source with a contract' => ['contract', '(contracts)'];
        yield 'a source with an API token' => ['api-token', '(API tokens)'];
        yield 'a source leading a team' => ['team-lead', '(team leads)'];
        yield 'a source leading a project' => ['project-lead', '(project leads)'];
        yield 'a source leading a project technically' => ['technical-lead', '(technical leads)'];
        yield 'a source that triggered a sync run' => ['sync-run', '(sync runs)'];
        yield 'a source with a Personio export' => ['personio-export', '(Personio exports)'];
        yield 'a source with a Personio import' => ['personio-import', '(Personio imports)'];
        yield 'a source in a team' => ['team', '(teams)'];
        yield 'a source of another type than the default' => ['type', 'is of type DEV'];
        yield 'a source with an abbreviation' => ['abbr', '(an abbreviation)'];
        yield 'a source with a TOTP secret' => ['totp', '(a TOTP secret)'];
        yield 'a source with a passkey user handle' => ['webauthn', '(a passkey user handle)'];
        yield 'a source with a Personio employee id' => ['personio-id', '(a Personio employee id)'];
        yield 'a source owning an entry without a worklog' => ['unlinked-entry', 'owns 1 entry without a Jira worklog'];
        yield 'a source owning an entry not synced to Jira' => ['unsynced-entry', 'owns 1 entry not synced'];
        yield 'a target holding another account id' => ['other-account', 'holds another Jira account id'];
        yield 'a third user holding the account id' => ['third-holder', 'john.roe also holds'];
        yield 'a worklog both users hold an entry for' => ['collision', 'same 1 Jira worklog'];
    }

    #[DataProvider('refusals')]
    public function testARefusedMergeChangesNothing(string $case, string $reason): void
    {
        $shadow = $this->createShadow();
        $entry = $this->createImportedEntry($shadow, '2026-07-01');
        $entry->setWorklogId(4711);
        $target = $this->createConnectedUser('jdoe', 'other-account' === $case ? 'another-account' : null);
        match ($case) {
            'same' => $target = $shadow,
            'active' => $shadow->setActive(true),
            'password' => $shadow->setPassword('$2y$13$hash'),
            'token' => $this->row((int) $shadow->getId())?->setAccessToken('encrypted-token'),
            'no-account' => $this->row((int) $shadow->getId())?->setRemoteAccountId(null),
            'contract' => $this->entityManager->persist(new Contract()->setUser($shadow)->setStart(new DateTime('2026-01-01'))
                ->setHours0(0)->setHours1(8)->setHours2(8)->setHours3(8)->setHours4(8)->setHours5(8)->setHours6(0)),
            'api-token' => $this->entityManager->persist(new ApiToken($shadow, 'token', hash('sha256', 'shadow-token'), ['entries:read'], new DateTimeImmutable())),
            'team-lead' => $this->entityManager->persist(new Team()->setName('Shadow lead')->setLeadUser($shadow)),
            'project-lead' => $this->project->setProjectLead($shadow),
            'technical-lead' => $this->project->setTechnicalLead($shadow),
            'sync-run' => $this->entityManager->persist(new SyncRun()->setType(SyncRunType::VERIFY)->setStatus(SyncRunStatus::COMPLETED)
                ->setTicketSystem($this->ticketSystem)->setTriggeredBy($shadow)->setScope([])->setCounters([])->setStartedAt(new DateTimeImmutable('2026-07-01 08:00:00'))),
            'personio-export' => $this->entityManager->persist(new PersonioAttendanceExport()->setUser($shadow)->setDay(new DateTimeImmutable('2026-07-01'))
                ->setPeriodIds(['1001'])->setBasePayload([])->setLastExportedAt(new DateTimeImmutable('2026-07-01 08:00:00'))),
            'personio-import' => $this->entityManager->persist(new PersonioAbsenceImport()->setUser($shadow)->setAbsenceId('abs-1')
                ->setEntryIds([])->setSignature([])->setLastImportedAt(new DateTimeImmutable('2026-07-01 08:00:00'))),
            'team' => $this->addToNewTeam($shadow),
            'type' => $shadow->setType(UserType::DEV),
            'abbr' => $shadow->setAbbr('JDO'),
            'totp' => $shadow->setTotpSecret('encrypted-secret', null),
            'webauthn' => $shadow->setWebauthnUserHandle('00000000-0000-4000-8000-000000001132'),
            'personio-id' => $shadow->setPersonioEmployeeId(1132),
            'unlinked-entry' => $entry->setWorklogId(null),
            'unsynced-entry' => $entry->setSyncedToTicketsystem(false),
            'third-holder' => $this->createConnectedUser('john.roe', self::ACCOUNT_ID),
            'collision' => $this->createImportedEntry($target, '2026-07-01')->setWorklogId(4711),
            default => null,
        };
        $this->entityManager->flush();
        $shadowId = (int) $shadow->getId();
        $entryId = (int) $entry->getId();

        $plan = $this->merger->plan($shadow, $target);
        self::assertStringContainsString($reason, implode(' ', $plan->refusals));

        try {
            $this->merger->merge($shadow, $target);
            self::fail('the merge must be refused');
        } catch (DomainException) {
        }

        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->find(User::class, $shadowId));
        self::assertSame($shadowId, $this->entityManager->find(Entry::class, $entryId)?->getUser()?->getId());
    }

    private function createShadow(): User
    {
        $shadow = $this->mapper->createShadow(new JiraWorkLog(id: 1, authorAccountId: self::ACCOUNT_ID, authorEmail: 'jane.doe@example.com'), $this->ticketSystem);
        $this->entityManager->flush();

        return $shadow;
    }

    /** An entry as ImportWorklogsService::createEntry() leaves it: linked to its worklog and synced. */
    private function createImportedEntry(User $user, string $day): Entry
    {
        return $this->createSyncEntry($user, $day)->setWorklogId(++$this->worklogId)->setSyncedToTicketsystem(true);
    }

    private function addToNewTeam(User $user): void
    {
        $team = new Team()->setName('Shadow team');
        $this->entityManager->persist($team);
        $user->addTeam($team);
    }

    private function createConnectedUser(string $username, ?string $accountId): User
    {
        $user = new User()->setUsername($username);
        $this->entityManager->persist($user);
        $row = new UserTicketsystem()
            ->setUser($user)->setTicketSystem($this->ticketSystem)
            ->setAccessToken('encrypted-token')->setTokenSecret('')
            ->setRemoteAccountId($accountId);
        $this->entityManager->persist($row);
        $this->entityManager->flush();

        return $user;
    }

    private function row(int $userId): ?UserTicketsystem
    {
        return $this->entityManager->getRepository(UserTicketsystem::class)
            ->findOneBy(['user' => $userId, 'ticketSystem' => $this->ticketSystem->getId()]);
    }
}
