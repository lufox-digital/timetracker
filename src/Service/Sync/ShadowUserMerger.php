<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Sync;

use App\Dto\Sync\ShadowUserMergePlan;
use App\Entity\ApiToken;
use App\Entity\Contract;
use App\Entity\Entry;
use App\Entity\PersonioAbsenceImport;
use App\Entity\PersonioAttendanceExport;
use App\Entity\Project;
use App\Entity\SyncRun;
use App\Entity\Team;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\UserTicketsystem;
use App\Entity\WorklogCreateAttempt;
use App\Enum\UserType;
use App\Service\Tracking\DayClassService;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;

use function implode;
use function in_array;
use function sprintf;

/**
 * Merges a shadow user the Jira import created (JiraAuthorMapper::createShadow) into the
 * real user once that person has an account (#1132, ADR-023 §3): the Jira account id moves
 * to the real user's ticket-system row, so the import maps the person's worklogs to them,
 * the shadow user's entries are reassigned, and the shadow user is removed.
 *
 * A shadow user is an ordinary inactive user without a password, so nothing but its shape
 * tells it from a deactivated colleague: everything that only a real person has (a token, a
 * contract, a team, an API token, a user type other than the default, an abbreviation, a
 * second factor, a Personio id, an entry the import did not create, ...) refuses the merge,
 * as does any account id the move would make ambiguous. A refused merge changes nothing.
 */
class ShadowUserMerger
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DayClassService $dayClassService,
    ) {
    }

    public function plan(User $shadow, User $target): ShadowUserMergePlan
    {
        $refusals = [];
        if ($shadow->getId() === $target->getId()) {
            $refusals[] = 'The shadow user and the user are the same.';
        }
        if ($shadow->getActive()) {
            $refusals[] = sprintf('%s is active; a shadow user the import created is inactive.', $shadow->getUsername());
        }
        if ($shadow->isLocalAccount()) {
            $refusals[] = sprintf('%s has a password; a shadow user the import created has none.', $shadow->getUsername());
        }
        if (UserType::USER !== $shadow->getType()) {
            $refusals[] = sprintf('%s is of type %s; a shadow user the import created keeps the type USER.', $shadow->getUsername(), $shadow->getType()->value);
        }
        $personal = $this->personalData($shadow);
        if ([] !== $personal) {
            $refusals[] = sprintf('%s has data only a real person has (%s).', $shadow->getUsername(), implode(', ', $personal));
        }
        $refusals = [...$refusals, ...$this->entryRefusals($shadow)];

        $accountIds = [];
        foreach ($this->rows($shadow) as $row) {
            if ('' !== $row->getAccessToken() || !in_array($row->getRefreshToken(), [null, ''], true)) {
                $refusals[] = sprintf('%s has a Jira connection; a shadow user the import created has none.', $shadow->getUsername());

                continue;
            }

            $accountId = $row->getRemoteAccountId();
            $ticketSystem = $row->getTicketSystem();
            if (null === $accountId || '' === $accountId || !$ticketSystem instanceof TicketSystem) {
                continue;
            }

            $accountIds[] = ['ticketSystem' => $ticketSystem->getName(), 'accountId' => $accountId];
            $refusals = [...$refusals, ...$this->accountIdRefusals($shadow, $target, $ticketSystem, $accountId)];
        }
        if ([] === $accountIds) {
            $refusals[] = sprintf('%s holds no Jira account id, so it is no shadow user the import created.', $shadow->getUsername());
        }

        $references = $this->otherReferences($shadow);
        if ([] !== $references) {
            $refusals[] = sprintf('%s is referenced as a real user is (%s); merge or remove these first.', $shadow->getUsername(), implode(', ', $references));
        }

        $collisions = $this->sharedWorklogs($shadow, $target);
        if (0 < $collisions) {
            $refusals[] = sprintf('Both users hold entries for the same %d Jira worklog(s); the merge would book them twice.', $collisions);
        }

        return new ShadowUserMergePlan($refusals, $this->count(Entry::class, 'user', $shadow), $accountIds);
    }

    /**
     * Runs the merge in one transaction.
     *
     * @throws DomainException when the plan refuses the merge; nothing is changed then
     */
    public function merge(User $shadow, User $target): ShadowUserMergePlan
    {
        $plan = $this->plan($shadow, $target);
        if ([] !== $plan->refusals) {
            throw new DomainException(implode(' ', $plan->refusals));
        }

        $this->entityManager->wrapInTransaction(function () use ($shadow, $target): void {
            $days = $this->entryDays($shadow);
            foreach ($this->rows($shadow) as $row) {
                $this->moveRow($row, $target);
            }

            // Bulk updates, so no entry listener or Jira push runs: the entries stay as they
            // are in Jira, only their owner in TimeTracker changes. The owner is content of
            // the entry, so its version moves on as a save moves it (#1118).
            foreach (['user', 'loggedBy', 'responsibleUser'] as $field) {
                $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.%s = :target, e.version = e.version + 1 WHERE e.%s = :shadow', Entry::class, $field, $field))
                    ->setParameter('target', $target)->setParameter('shadow', $shadow)->execute();
            }
            foreach (['sentBy', 'author'] as $field) {
                $this->entityManager->createQuery(sprintf('UPDATE %s a SET a.%s = :target WHERE a.%s = :shadow', WorklogCreateAttempt::class, $field, $field))
                    ->setParameter('target', $target)->setParameter('shadow', $shadow)->execute();
            }

            // Entities this manager already holds still name the shadow user: they are read
            // again, so no later flush writes the old owner back or trips over the removal.
            $this->refreshHolders($shadow);

            $this->entityManager->remove($shadow);
            $this->entityManager->flush();

            // The moved entries now share days with the user's own: pause and overlap marks
            // are recalculated there, as after an import.
            foreach ($days as $day) {
                $this->dayClassService->recalculate((int) $target->getId(), $day);
            }
        });

        return $plan;
    }

    /**
     * The target keeps a row it has: it takes the account id when it holds none, and the
     * shadow user's row goes. A target without a row on that ticket system takes over the
     * shadow user's row; connecting Jira later fills in its token.
     */
    private function moveRow(UserTicketsystem $row, User $target): void
    {
        $targetRow = $this->entityManager->getRepository(UserTicketsystem::class)
            ->findOneBy(['user' => $target, 'ticketSystem' => $row->getTicketSystem()]);
        if (!$targetRow instanceof UserTicketsystem) {
            $row->setUser($target);

            return;
        }

        if (in_array($targetRow->getRemoteAccountId(), [null, ''], true)) {
            $targetRow->setRemoteAccountId($row->getRemoteAccountId());
        }
        $this->entityManager->remove($row);
    }

    /**
     * @return list<string>
     */
    private function accountIdRefusals(User $shadow, User $target, TicketSystem $ticketSystem, string $accountId): array
    {
        $refusals = [];
        $holders = $this->entityManager->getRepository(UserTicketsystem::class)
            ->findBy(['ticketSystem' => $ticketSystem, 'remoteAccountId' => $accountId]);
        foreach ($holders as $holder) {
            $holderUser = $holder->getUser();
            if (!$holderUser instanceof User || $holderUser->getId() === $shadow->getId() || $holderUser->getId() === $target->getId()) {
                continue;
            }
            $refusals[] = sprintf('%s also holds the Jira account id %s on %s.', $holderUser->getUsername(), $accountId, $ticketSystem->getName());
        }

        $targetRow = $this->entityManager->getRepository(UserTicketsystem::class)
            ->findOneBy(['user' => $target, 'ticketSystem' => $ticketSystem]);
        $targetAccountId = $targetRow?->getRemoteAccountId();
        if (null !== $targetAccountId && '' !== $targetAccountId && $targetAccountId !== $accountId) {
            $refusals[] = sprintf('%s holds another Jira account id (%s) on %s.', $target->getUsername(), $targetAccountId, $ticketSystem->getName());
        }

        return $refusals;
    }

    /**
     * Fields of the user that only a person sets: createShadow() leaves them empty.
     * A passkey is tied to the user by the WebAuthn user handle, so a user without one has none.
     *
     * @return list<string>
     */
    private function personalData(User $user): array
    {
        $found = [];
        if (!in_array($user->getAbbr(), [null, ''], true)) {
            $found[] = 'an abbreviation';
        }
        if (!in_array($user->getTotpSecret(), [null, ''], true)) {
            $found[] = 'a TOTP secret';
        }
        if (!in_array($user->getWebauthnUserHandle(), [null, ''], true)) {
            $found[] = 'a passkey user handle';
        }
        if (null !== $user->getPersonioEmployeeId()) {
            $found[] = 'a Personio employee id';
        }

        return $found;
    }

    /**
     * Every entry the import creates is linked to its Jira worklog and marked synced
     * (ImportWorklogsService::createEntry()); an entry booked in TimeTracker is not, at first.
     *
     * @return list<string>
     */
    private function entryRefusals(User $user): array
    {
        $refusals = [];
        $unlinked = (int) $this->entityManager->createQuery(sprintf('SELECT COUNT(e.id) FROM %s e WHERE e.user = :user AND e.worklogId IS NULL', Entry::class))
            ->setParameter('user', $user)->getSingleScalarResult();
        if (0 < $unlinked) {
            $refusals[] = sprintf('%s owns %d entr%s without a Jira worklog; every entry the import creates is linked to one.', $user->getUsername(), $unlinked, 1 === $unlinked ? 'y' : 'ies');
        }
        $unsynced = (int) $this->entityManager->createQuery(sprintf('SELECT COUNT(e.id) FROM %s e WHERE e.user = :user AND (e.syncedToTicketsystem = false OR e.syncedToTicketsystem IS NULL)', Entry::class))
            ->setParameter('user', $user)->getSingleScalarResult();
        if (0 < $unsynced) {
            $refusals[] = sprintf('%s owns %d entr%s not synced to the ticket system; every entry the import creates is.', $user->getUsername(), $unsynced, 1 === $unsynced ? 'y' : 'ies');
        }

        return $refusals;
    }

    /**
     * What else points at the user; a shadow user the import created has none of these.
     *
     * @return list<string>
     */
    private function otherReferences(User $user): array
    {
        $checks = [
            'contracts' => [Contract::class, 'user'],
            'API tokens' => [ApiToken::class, 'user'],
            'team leads' => [Team::class, 'leadUser'],
            'project leads' => [Project::class, 'projectLead'],
            'technical leads' => [Project::class, 'technicalLead'],
            'sync runs' => [SyncRun::class, 'triggeredBy'],
            'Personio exports' => [PersonioAttendanceExport::class, 'user'],
            'Personio imports' => [PersonioAbsenceImport::class, 'user'],
        ];

        $found = [];
        foreach ($checks as $label => [$class, $field]) {
            if (0 < $this->count($class, $field, $user)) {
                $found[] = $label;
            }
        }
        if (0 < $user->getTeams()->count()) {
            $found[] = 'teams';
        }

        return $found;
    }

    /** Jira worklogs on one ticket system that an entry of each user is linked to. */
    private function sharedWorklogs(User $shadow, User $target): int
    {
        return (int) $this->entityManager->createQuery(sprintf(
            'SELECT COUNT(s.id) FROM %1$s s JOIN s.project sp, %1$s t JOIN t.project tp
             WHERE s.user = :shadow AND t.user = :target AND s.worklogId IS NOT NULL
             AND t.worklogId = s.worklogId AND tp.ticketSystem = sp.ticketSystem',
            Entry::class,
        ))->setParameter('shadow', $shadow)->setParameter('target', $target)->getSingleScalarResult();
    }

    private function refreshHolders(User $shadow): void
    {
        $identityMap = $this->entityManager->getUnitOfWork()->getIdentityMap();
        foreach ($identityMap[Entry::class] ?? [] as $entry) {
            if ($entry instanceof Entry && in_array($shadow, [$entry->getUser(), $entry->getLoggedBy(), $entry->getResponsibleUser()], true)) {
                $this->entityManager->refresh($entry);
            }
        }
        // An attempt does not expose its users; the few held ones are read again.
        foreach ($identityMap[WorklogCreateAttempt::class] ?? [] as $attempt) {
            $this->entityManager->refresh($attempt);
        }
    }

    /**
     * The days the user has entries on, as Y-m-d.
     *
     * @return list<string>
     */
    private function entryDays(User $user): array
    {
        /** @var list<array{day: DateTimeInterface}> $rows */
        $rows = $this->entityManager->createQuery(sprintf('SELECT DISTINCT e.day FROM %s e WHERE e.user = :user', Entry::class))
            ->setParameter('user', $user)->getResult();

        $days = [];
        foreach ($rows as $row) {
            $days[] = $row['day']->format('Y-m-d');
        }

        return $days;
    }

    /**
     * @param class-string $class
     */
    private function count(string $class, string $field, User $user): int
    {
        return (int) $this->entityManager->createQuery(sprintf('SELECT COUNT(x) FROM %s x WHERE x.%s = :user', $class, $field))
            ->setParameter('user', $user)->getSingleScalarResult();
    }

    /**
     * @return list<UserTicketsystem>
     */
    private function rows(User $user): array
    {
        return $this->entityManager->getRepository(UserTicketsystem::class)->findBy(['user' => $user]);
    }
}
