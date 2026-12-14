<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Sync;

use App\Dto\Jira\JiraWorkLog;
use App\Entity\Contract;
use App\Entity\Entry;
use App\Entity\User;
use App\Entity\UserTicketsystem;
use App\Enum\EntryClass;
use App\Service\Sync\JiraAuthorMapper;
use App\Service\Sync\ShadowUserMerger;
use DateTime;
use DomainException;
use Tests\AbstractWebTestCase;
use Tests\Traits\CreatesWorklogSyncFixtures;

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
        $entry = $this->createSyncEntry($shadow, '2026-07-01');
        $entry->setLoggedBy($shadow);
        $target = $this->createConnectedUser('jdoe', null);
        $this->entityManager->flush();
        $shadowId = (int) $shadow->getId();
        $entryId = (int) $entry->getId();
        $versionBefore = $entry->getVersion();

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
        $moved = $this->createSyncEntry($shadow, '2026-07-01')->setStart('10:30:00')->setEnd('11:00:00');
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
        $this->createSyncEntry($shadow, '2026-07-01');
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
        yield 'a target holding another account id' => ['other-account', 'holds another Jira account id'];
        yield 'a third user holding the account id' => ['third-holder', 'john.roe also holds'];
        yield 'a worklog both users hold an entry for' => ['collision', 'same 1 Jira worklog'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testARefusedMergeChangesNothing(string $case, string $reason): void
    {
        $shadow = $this->createShadow();
        $entry = $this->createSyncEntry($shadow, '2026-07-01');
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
            'third-holder' => $this->createConnectedUser('john.roe', self::ACCOUNT_ID),
            'collision' => $this->createSyncEntry($target, '2026-07-01')->setWorklogId(4711),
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
        $shadow = $this->mapper->createShadow(new JiraWorkLog(id: 1, authorAccountId: self::ACCOUNT_ID, authorName: null, authorEmail: 'jane.doe@example.com'), $this->ticketSystem);
        $this->entityManager->flush();

        return $shadow;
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
