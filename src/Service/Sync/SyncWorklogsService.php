<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Sync;

use App\Dto\Jira\JiraUserIdentity;
use App\Dto\Jira\JiraWorkLog;
use App\Entity\Activity;
use App\Entity\Entry;
use App\Entity\SyncRun;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\UserTicketsystem;
use App\Entity\WorklogSyncState;
use App\Enum\SyncAction;
use App\Enum\SyncItemKind;
use App\Enum\SyncRunStatus;
use App\Enum\SyncRunType;
use App\Enum\WorklogCreateAttemptReason;
use App\Enum\WorklogField;
use App\Enum\WorklogSyncStatus;
use App\Enum\WriteOutcome;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Exception\Integration\Jira\JiraWorklogCreateOpenException;
use App\Exception\Integration\Jira\JiraWorklogLeftUnauthorizedException;
use App\Repository\EntryRepository;
use App\Repository\UserTicketsystemRepository;
use App\Repository\WorklogSyncStateRepository;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Tracking\DayClassService;
use App\Service\Tracking\EntryVersionGuard;
use App\ValueObject\Sync\PullResult;
use App\ValueObject\Sync\WorklogSnapshot;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function date;
use function in_array;
use function mb_substr;
use function spl_object_id;
use function sprintf;

use const PHP_INT_MAX;

/**
 * ADR-023 (amended): opt-in, per-user bidirectional sync. Every Jira operation runs under an
 * accountable person's own token — the author's when they opted their own worklogs in
 * (`users_ticket_systems.sync_enabled`), else a PO's when the PO opted into sync-all
 * (`sync_all`, PO is ROLE_PL/ADMIN) and can see the worklog. There is no central sync user,
 * no cursor and no worklog feed: a date window is rescanned per run, idempotent via worklog id.
 * Jira's own permission model is the access control. Never dispatches EntryEvent — sync writes
 * must not echo back to Jira.
 */
class SyncWorklogsService extends AbstractSyncRunService
{
    /** Open worklog creates (#1110) a run decides besides those of its own pushes. */
    private const int LOST_CREATES_PER_RUN = 50;

    /**
     * The open creates the cron decided once for its ticket system, by the user whose entries
     * they are; null outside the cron (#1110).
     *
     * @var array<int, list<array{OpenWorklogCreate, WorklogCreateAttemptReason}>>|null
     */
    private ?array $lostCreatesByAuthor = null;

    public function __construct(
        EntityManagerInterface $entityManager,
        private readonly EntryRepository $entryRepository,
        private readonly WorklogSyncStateRepository $worklogSyncStateRepository,
        private readonly JiraOAuthApiFactory $jiraOAuthApiFactory,
        private readonly EntryWorklogProjector $entryWorklogProjector,
        private readonly RemoteWorklogReader $remoteWorklogReader,
        private readonly RemoteReadGapClaimer $remoteReadGapClaimer,
        private readonly ReconciliationService $reconciliationService,
        private readonly WorklogWriteService $worklogWriteService,
        private readonly InternalTicketRemapper $internalTicketRemapper,
        private readonly EntryPullApplier $entryPullApplier,
        private readonly ImportWorklogsService $importWorklogsService,
        private readonly JiraAuthorMapper $jiraAuthorMapper,
        private readonly DayClassService $dayClassService,
        private readonly UserTicketsystemRepository $userTicketsystemRepository,
        private readonly RoleHierarchyInterface $roleHierarchy,
        ClockInterface $clock,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?WorklogCreateReconciler $worklogCreateReconciler = null,
        private readonly ?WorklogCreateAttempts $worklogCreateAttempts = null,
    ) {
        parent::__construct($entityManager, $clock);
    }

    /**
     * Sync one target user's worklogs under an accountable token owner (ADR-023 amendment).
     * When the owner is the target it is a self-sync; otherwise a PO acts under their own token.
     */
    public function syncUser(User $targetUser, User $tokenOwner, TicketSystem $ticketSystem, DateTimeImmutable $from, DateTimeImmutable $to, bool $dryRun = false): SyncRun
    {
        $syncRun = new SyncRun()
            ->setType(SyncRunType::SYNC)
            ->setStatus(SyncRunStatus::RUNNING)
            ->setTicketSystem($ticketSystem)
            ->setTriggeredBy($tokenOwner)
            ->setScope([
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
                'dry_run' => $dryRun,
                'target' => $targetUser->getUsername(),
            ])
            ->setCounters([])
            ->setStartedAt($this->now());

        return $this->executeRun($syncRun, function () use ($syncRun, $targetUser, $tokenOwner, $ticketSystem, $from, $to, $dryRun): void {
            $api = $this->jiraOAuthApiFactory->create($tokenOwner, $ticketSystem);
            $context = new SyncRunContext($syncRun, $ticketSystem, $api, $dryRun, $tokenOwner);
            [$jql, $matchesAuthor] = $this->buildRead($api, $targetUser, $tokenOwner, $ticketSystem, $from, $to);
            $this->runUserSync($context, $targetUser, $matchesAuthor, $jql, $from, $to);
        });
    }

    /**
     * Cron entry point: run both opt-in passes for a ticket system and return every run.
     *
     * @return list<SyncRun>
     */
    public function syncTicketSystem(TicketSystem $ticketSystem, DateTimeImmutable $from, DateTimeImmutable $to, bool $dryRun = false): array
    {
        // The open creates are decided once for the ticket system, not once per user run;
        // each user run reports those of its own user's entries (#1110).
        $this->lostCreatesByAuthor = $dryRun ? null : $this->decideLostCreates($ticketSystem);
        try {
            return $this->syncTicketSystemUsers($ticketSystem, $from, $to, $dryRun);
        } finally {
            $this->lostCreatesByAuthor = null;
        }
    }

    /**
     * @return list<SyncRun>
     */
    private function syncTicketSystemUsers(TicketSystem $ticketSystem, DateTimeImmutable $from, DateTimeImmutable $to, bool $dryRun): array
    {
        $runs = [];

        // Pass 1 — self-sync: authors who opted their own worklogs in, under their own token.
        $selfEnabled = $this->userTicketsystemRepository->findSyncEnabled($ticketSystem);
        foreach ($selfEnabled as $userTicketsystem) {
            $user = $userTicketsystem->getUser();
            if ($user instanceof User) {
                $runs[] = $this->syncUser($user, $user, $ticketSystem, $from, $to, $dryRun);
            }
        }

        // Pass 2 — PO sync-all: cover everyone else the PO can see, under the PO's token.
        // Authors already covered by an earlier PO are skipped, so overlapping sync-all
        // POs don't produce duplicate runs / redundant Jira calls for the same author:
        // the first PO (repository order) takes responsibility for a shared author.
        $excludeAuthorKeys = $this->selfEnabledAuthorKeys($selfEnabled);
        $coveredAuthors = [];
        foreach ($this->userTicketsystemRepository->findSyncAllOwners($ticketSystem) as $ownerTicketsystem) {
            $partyOwner = $ownerTicketsystem->getUser();
            if (!$partyOwner instanceof User) {
                continue;
            }
            if (!$this->isProjectOwner($partyOwner)) {
                continue;
            }

            foreach ($this->discoverPoAuthors($partyOwner, $ticketSystem, $excludeAuthorKeys, $from, $to) as $authorUser) {
                $authorKey = $authorUser->getId() ?? spl_object_id($authorUser);
                if (isset($coveredAuthors[$authorKey])) {
                    continue;
                }

                $coveredAuthors[$authorKey] = true;
                $runs[] = $this->syncUser($authorUser, $partyOwner, $ticketSystem, $from, $to, $dryRun);
            }
        }

        return $runs;
    }

    /**
     * Whether the user is a project owner (ROLE_PL or ROLE_ADMIN) — gates PO sync-all.
     */
    private function isProjectOwner(User $user): bool
    {
        $reachable = $this->roleHierarchy->getReachableRoleNames($user->getRoles());

        return in_array('ROLE_PL', $reachable, true) || in_array('ROLE_ADMIN', $reachable, true);
    }

    /**
     * The remote author keys of self-sync-enabled users — excluded from PO coverage.
     *
     * @param list<UserTicketsystem> $selfEnabled
     *
     * @return array<string, true>
     */
    private function selfEnabledAuthorKeys(array $selfEnabled): array
    {
        $keys = [];
        foreach ($selfEnabled as $userTicketsystem) {
            $remoteAccountId = $userTicketsystem->getRemoteAccountId();
            if (null !== $remoteAccountId && '' !== $remoteAccountId) {
                $keys[$remoteAccountId] = true;
            }

            $username = $userTicketsystem->getUser()?->getUsername();
            if (null !== $username && '' !== $username) {
                $keys[$username] = true;
            }
        }

        return $keys;
    }

    /**
     * Read the PO-visible worklogs (broad, date-only) and map each covered author to a TT
     * or shadow user. Self-sync-enabled authors are excluded (pass 1 owns them).
     *
     * @param array<string, true> $excludeAuthorKeys
     *
     * @return list<User>
     */
    private function discoverPoAuthors(User $partyOwner, TicketSystem $ticketSystem, array $excludeAuthorKeys, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $api = $this->jiraOAuthApiFactory->create($partyOwner, $ticketSystem);
        $jql = sprintf('worklogDate >= "%s" AND worklogDate <= "%s"', $from->format('Y-m-d'), $to->format('Y-m-d'));

        /** @var array<string, JiraWorkLog> $representatives one worklog per covered author key */
        $representatives = [];
        $matchesAuthor = static function (JiraWorkLog $jiraWorkLog) use ($excludeAuthorKeys, &$representatives): bool {
            $key = $jiraWorkLog->authorAccountId ?? $jiraWorkLog->authorName;
            if (null === $key || isset($excludeAuthorKeys[$key])) {
                return false;
            }

            $representatives[$key] ??= $jiraWorkLog;

            return true;
        };

        // The reader applies range + normalization; its returned records tell us which author
        // keys actually have an in-range worklog, so we skip authors with nothing to sync.
        // Discovery problems must not be silent: a truncated search or failed issue
        // fetch means some authors may be missing from this PO pass — log them.
        $onNotice = function (string $type, ?string $issueKey = null): void {
            $this->logger?->warning('PO sync-all author discovery notice', ['type' => $type, 'issue' => $issueKey]);
        };
        $records = $this->remoteWorklogReader->readForAuthor($api, $matchesAuthor, $jql, $from, $to, $onNotice);
        $survivingKeys = [];
        foreach ($records as $record) {
            $author = $record['author'];
            if (null !== $author) {
                $survivingKeys[$author] = true;
            }
        }

        $authors = [];
        foreach ($representatives as $key => $representative) {
            if (!isset($survivingKeys[$key])) {
                continue;
            }

            $author = $this->jiraAuthorMapper->find($representative, $ticketSystem) ?? $this->jiraAuthorMapper->createShadow($representative, $ticketSystem);
            $authors[spl_object_id($author)] = $author;
        }

        return array_values($authors);
    }

    /**
     * Build the target's read JQL and author predicate — self via currentUser(), a PO target
     * via the target's remote identity.
     *
     * @return array{string, callable(JiraWorkLog): bool}
     */
    private function buildRead(JiraOAuthApiService $api, User $targetUser, User $tokenOwner, TicketSystem $ticketSystem, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if ($targetUser === $tokenOwner) {
            $myself = $api->getMyself();
            $jql = sprintf(
                'worklogAuthor = currentUser() AND worklogDate >= "%s" AND worklogDate <= "%s"',
                $from->format('Y-m-d'),
                $to->format('Y-m-d'),
            );

            return [$jql, $myself->matchesWorklogAuthor(...)];
        }

        $identity = $this->targetIdentity($targetUser, $ticketSystem);
        $jql = sprintf(
            'worklogAuthor = "%s" AND worklogDate >= "%s" AND worklogDate <= "%s"',
            $identity->accountId ?? $identity->name ?? '',
            $from->format('Y-m-d'),
            $to->format('Y-m-d'),
        );

        return [$jql, $identity->matchesWorklogAuthor(...)];
    }

    /**
     * The target's Jira identity for this ticket system — durable remote_account_id, username fallback.
     */
    private function targetIdentity(User $targetUser, TicketSystem $ticketSystem): JiraUserIdentity
    {
        $remoteAccountId = null;
        foreach ($targetUser->getUserTicketsystems() as $userTicketsystem) {
            if ($userTicketsystem->getTicketSystem() === $ticketSystem) {
                $remoteAccountId = $userTicketsystem->getRemoteAccountId();
                break;
            }
        }

        return new JiraUserIdentity(accountId: $remoteAccountId, name: $targetUser->getUsername());
    }

    /**
     * Reconcile the target's TT entries against their remote worklogs and execute every
     * matrix row under the run's token (ADR-023 §2, minus the feed).
     *
     * @param callable(JiraWorkLog): bool $matchesAuthor
     */
    private function runUserSync(SyncRunContext $context, User $targetUser, callable $matchesAuthor, string $jql, DateTimeImmutable $from, DateTimeImmutable $to): void
    {
        // A failed issue fetch, a worklog that could not be normalized or a capped issue search
        // can hide worklogs that still exist in Jira; their entries must then not be concluded
        // deleted (or moved) in Jira.
        $gaps = new RemoteReadGaps();
        $triedSince = $this->worklogCreateReconciler?->tries() ?? 0;
        $this->worklogCreateReconciler?->forgetDecidedWorklogs();
        $onNotice = function (string $type, ?string $issueKey = null, ?Throwable $throwable = null, ?int $worklogId = null) use ($context, $gaps): void {
            $gaps->record($type, $worklogId);
            $this->onRemoteNotice($context->syncRun, $type, $issueKey, $throwable, $worklogId);
        };
        $remoteByWorklogId = $this->remoteWorklogReader->readForAuthor(
            $context->api,
            $matchesAuthor,
            $jql,
            $from,
            $to,
            $onNotice,
        );

        $entries = $this->entryRepository->findJiraSyncCandidates($targetUser, $context->ticketSystem, $from, $to);
        $this->remoteReadGapClaimer->claimOwned($gaps, $entries, $context->ticketSystem);

        // A refused token ends the run; the days it changed until then are still classified.
        try {
            $absentEntries = $this->reconcileOwnedEntries($context, $entries, $remoteByWorklogId, $onNotice);
            $this->poolUnmatchedRemote($context, $remoteByWorklogId);

            $heldLookalikes = [];
            foreach ($absentEntries as $absentEntry) {
                $this->processDeletedWorklog($context, $absentEntry, $gaps, $heldLookalikes);
            }

            $this->reportHeldLookalikes($context, $heldLookalikes);

            $this->handleUnmatched($context, $targetUser);
            $this->remapPendingEntries($context, $targetUser, $from, $to);

            $this->settleLostCreates($context, $targetUser, $triedSince);
        } finally {
            $this->classifyAffectedDays($context);
        }
    }

    /**
     * Flushes the run's changes and recalculates the classes of the days they touched. Ids
     * exist only after the flush (same post-flush id rule as import). A manager a rejected row
     * closed saves nothing more.
     */
    private function classifyAffectedDays(SyncRunContext $context): void
    {
        if (!$this->entityManager->isOpen()) {
            return;
        }

        $this->entityManager->flush();

        foreach ($context->affectedDays as $affected) {
            $this->dayClassService->recalculate((int) $affected['user']->getId(), $affected['day']);
        }
    }

    /**
     * Entries of a project that mirrors into an internal Jira and still wait for their
     * remap are no candidates: their worklog belongs to the internal Jira (#1118). The
     * run remaps them instead, as their save would have, and books the worklog there
     * under the entry user's token. The internal Jira failing that, its refusal of the
     * token included, concerns that entry only: it is an error item and the run goes on.
     */
    private function remapPendingEntries(SyncRunContext $context, User $targetUser, DateTimeImmutable $from, DateTimeImmutable $to): void
    {
        foreach ($this->entryRepository->findPendingInternalRemaps($targetUser, $context->ticketSystem, $from, $to) as $entry) {
            if ($context->dryRun) {
                $context->syncRun->incrementCounter('would_remap');

                continue;
            }

            $internalTicketSystem = $this->remapPendingEntry($context, $entry);
            if ($internalTicketSystem instanceof TicketSystem) {
                $this->bookRemappedEntry($context, $entry, $internalTicketSystem);
            }
        }
    }

    /**
     * @return TicketSystem|null the internal ticket system to book the remapped entry on
     */
    private function remapPendingEntry(SyncRunContext $context, Entry $entry): ?TicketSystem
    {
        try {
            $internalTicketSystem = $this->internalTicketRemapper->remapPending($entry);
        } catch (JiraApiException|JsonException $exception) {
            $context->syncRun->incrementCounter('errors');
            $this->addItem($context->syncRun, SyncItemKind::ERROR, issueKey: $entry->getTicket(), entry: $entry, reason: mb_substr('internal ticket remap failed: ' . $this->exceptionReason($exception), 0, 255));

            return null;
        }

        // The version check left the remap: the entry stays pending, and the next
        // run tries again. Reported, so the run does not look complete.
        if (false === $internalTicketSystem) {
            $context->syncRun->incrementCounter('errors');
            $this->addItem($context->syncRun, SyncItemKind::ERROR, issueKey: $entry->getTicket(), entry: $entry, reason: 'internal ticket remap failed: ' . EntryPullApplier::CHANGED_MEANWHILE);

            return null;
        }

        return $internalTicketSystem;
    }

    /**
     * Books a remapped entry in the internal Jira. The remap is stored by then: a
     * booking that fails is a push error item, and the run of the internal ticket
     * system books the mirrored entry. Unlike pushOne(), no answer of the internal
     * Jira ends this run of another ticket system.
     */
    private function bookRemappedEntry(SyncRunContext $context, Entry $entry, TicketSystem $internalTicketSystem): void
    {
        try {
            $outcome = $this->internalTicketRemapper->bookRemapped($entry, $internalTicketSystem, false);
        } catch (JiraApiException|JsonException $exception) {
            // Another request books the remapped entry right now (#1144), as in pushOne().
            if ($exception instanceof JiraWorklogCreateOpenException && $this->isWorkedOnElsewhere($exception)) {
                $context->syncRun->incrementCounter('push_in_flight');

                return;
            }

            $this->reportedWithThePush($exception);
            $context->syncRun->incrementCounter('errors');
            $this->addItem($context->syncRun, SyncItemKind::ERROR, issueKey: $entry->getTicket(), entry: $entry, reason: $this->exceptionReason($exception));

            return;
        }

        $this->handleWriteOutcome($context, $entry, $entry->getTicket(), $outcome, 'remapped');
    }

    private function exceptionReason(JiraApiException|JsonException $exception): string
    {
        return $exception instanceof JiraApiException ? $this->refusalReason($exception) : mb_substr($this->itemReason($exception), 0, 255);
    }

    /**
     * Reconciles every candidate entry that already carries a worklog id (or creates the worklog
     * for one that never synced). Matched remote worklogs are removed from $remoteByWorklogId;
     * the entries whose worklog is absent from the read — and still absent on its own issue — are returned.
     *
     * @param list<Entry>                                                                                                                             $entries
     * @param array<int, array{snapshot: WorklogSnapshot, updated: ?string, author: ?string, issueKey: string, comment?: ?string, issueId?: ?string}> $remoteByWorklogId
     * @param callable(string, ?string=, ?Throwable=, ?int=): void                                                                                    $onNotice
     *
     * @return list<Entry>
     */
    private function reconcileOwnedEntries(SyncRunContext $context, array $entries, array &$remoteByWorklogId, callable $onNotice): array
    {
        $absentEntries = [];

        foreach ($entries as $entry) {
            $worklogId = $entry->getWorklogId();
            if (null === $worklogId || $worklogId <= 0) {
                // Never synced: create the worklog remotely under the token owner. A worklog
                // this run read and the push took over from a lost create (#1110) is the
                // entry's: no import candidate.
                $this->handlePush($context, $entry, (string) $entry->getTicket());
                $this->forgetWorklogsOfLostCreates($context, $entry, $remoteByWorklogId);

                continue;
            }

            if (isset($remoteByWorklogId[$worklogId])) {
                $record = $remoteByWorklogId[$worklogId];
                unset($remoteByWorklogId[$worklogId]);
                $this->reconcileAndExecute($context, $entry, $record['snapshot'], $this->synthesizeWorklog($worklogId, $record), $record['issueKey']);

                continue;
            }

            // The window the read covers is TT's, not Jira's: a worklog re-dated outside it
            // is missing from the read while still sitting on its issue. Read it there once
            // before its absence is allowed to mean anything.
            $record = $this->remoteWorklogReader->readOne($context->api, (string) $entry->getTicket(), $worklogId, $onNotice);
            if (null === $record) {
                $absentEntries[] = $entry;

                continue;
            }

            $this->reconcileAndExecute($context, $entry, $record['snapshot'], $this->synthesizeWorklog($worklogId, $record), $record['issueKey']);
        }

        return $absentEntries;
    }

    /**
     * The worklog the pushed entry is linked to, and those a decision on one of its lost
     * creates took over or deleted (#1110), are no import candidates. Any other worklog
     * carrying the entry's marker stays: while a create of the entry stays open the import's
     * hold-back reports it, else the import sees it as any other worklog.
     *
     * @param array<int, array{snapshot: WorklogSnapshot, updated: ?string, author: ?string, issueKey: string, comment?: ?string, issueId?: ?string}> $remoteByWorklogId
     */
    private function forgetWorklogsOfLostCreates(SyncRunContext $context, Entry $entry, array &$remoteByWorklogId): void
    {
        unset($remoteByWorklogId[(int) $entry->getWorklogId()]);
        if (!$this->worklogCreateReconciler instanceof WorklogCreateReconciler) {
            return;
        }

        foreach (array_keys($remoteByWorklogId) as $worklogId) {
            if ($this->worklogCreateReconciler->decidedWorklog((int) $context->ticketSystem->getId(), $worklogId)) {
                unset($remoteByWorklogId[$worklogId]);
            }
        }
    }

    /**
     * The cron's one pass over the open worklog creates of a ticket system (#1110), those tried
     * longest ago first, grouped by the user whose entries they are. A failure ends the pass
     * only: each user run still goes on.
     *
     * @return array<int, list<array{OpenWorklogCreate, WorklogCreateAttemptReason}>>
     */
    private function decideLostCreates(TicketSystem $ticketSystem): array
    {
        $byAuthor = [];
        if (!$this->worklogCreateReconciler instanceof WorklogCreateReconciler) {
            return $byAuthor;
        }

        try {
            foreach ($this->worklogCreateReconciler->settleOldest($ticketSystem, $this->worklogCreateReconciler->tries(), self::LOST_CREATES_PER_RUN) as $left) {
                $byAuthor[$left[0]->authorUserId ?? 0][] = $left;
            }
        } catch (Throwable $throwable) {
            // Reading the creates to decide failed (the database, most likely): the user runs
            // still go on.
            $this->logger?->error('Deciding the worklog creates whose answer may have been lost failed', ['ticket_system' => $ticketSystem->getId(), 'exception' => $throwable]);
        }

        return $byAuthor;
    }

    /**
     * Reports the open worklog creates of the target user's entries (#1110): the ones the cron
     * decided for the ticket system, or outside the cron those this run decides, tried longest
     * ago first, so creates a person has to resolve do not starve newer ones. Each one left
     * open is an error item; lost_push_open counts every open create of the ticket system.
     * A run reports only its own user's entries: whoever may read the run may see those.
     */
    private function settleLostCreates(SyncRunContext $context, User $targetUser, int $triedSince): void
    {
        if ($context->dryRun || !$this->worklogCreateReconciler instanceof WorklogCreateReconciler || !$this->worklogCreateAttempts instanceof WorklogCreateAttempts) {
            return;
        }

        $targetId = (int) $targetUser->getId();
        if (null !== $this->lostCreatesByAuthor) {
            // Decided by the cron before this run: a create the run's own push tried since was
            // resolved there, or reported left open by it.
            $reconciler = $this->worklogCreateReconciler;
            $leftOpen = array_values(array_filter(
                $this->lostCreatesByAuthor[$targetId] ?? [],
                static fn (array $left): bool => !$reconciler->triedAfter($left[0]->id, $triedSince),
            ));
            unset($this->lostCreatesByAuthor[$targetId]);
        } else {
            $leftOpen = $this->worklogCreateReconciler->settleOldest($context->ticketSystem, $triedSince, self::LOST_CREATES_PER_RUN, $targetId);
        }

        foreach ($leftOpen as [$attempt, $reason]) {
            $context->syncRun->incrementCounter('lost_push_unresolved');
            $context->syncRun->incrementCounter('errors');
            $entry = $this->entryRepository->find($attempt->entryRef);
            $this->addItem(
                $context->syncRun,
                SyncItemKind::ERROR,
                issueKey: $attempt->issueKey,
                remoteWorklogId: $attempt->answeredWorklogId,
                entry: $entry instanceof Entry ? $entry : null,
                reason: mb_substr(sprintf('worklog create of entry %d may have reached Jira without an answer and is not resolved: %s', $attempt->entryRef, $reason->message()), 0, 255),
            );
        }

        $open = $this->worklogCreateAttempts->countOpen((int) $context->ticketSystem->getId());
        if ($open > 0) {
            $context->syncRun->setCounters(['lost_push_open' => $open] + $context->syncRun->getCounters());
        }
    }

    /**
     * Whatever remains on the remote side has no matching entry — pool it for move-detection
     * (delete-by-absence relink) and unattended import.
     *
     * @param array<int, array{snapshot: WorklogSnapshot, updated: ?string, author: ?string, issueKey: string, comment?: ?string, issueId?: ?string}> $remoteByWorklogId
     */
    private function poolUnmatchedRemote(SyncRunContext $context, array $remoteByWorklogId): void
    {
        // The rows of creates whose answer may have been lost (#1110) are read before the
        // links: a decision that takes a worklog over stores the link and deletes the row in
        // one transaction, so one of the two reads sees it.
        $holdings = [];
        foreach ($remoteByWorklogId as $worklogId => $record) {
            $holdings[$worklogId] = $this->worklogCreateAttempts?->holdingAttempt((int) $context->ticketSystem->getId(), $record['issueKey'], $record['issueId'] ?? null, $record['comment'] ?? null);
        }

        $linkedEntries = $this->entryRepository->findByWorklogIdsAndTicketSystem(array_keys($remoteByWorklogId), $context->ticketSystem);
        foreach ($remoteByWorklogId as $worklogId => $record) {
            // A worklog that already belongs to a local entry outside the candidates (e.g.
            // agent walltime synced before ADR-025 §7 was enforced) is neither a move
            // target nor an import candidate.
            $linkedEntry = $linkedEntries[$worklogId] ?? null;
            if ($linkedEntry instanceof Entry) {
                $this->reportLinkedRemoteWorklog($context->syncRun, $linkedEntry, $worklogId, $record['issueKey']);

                continue;
            }

            // A worklog a create whose answer may have been lost (#1110) may have booked is
            // that entry's: neither a move target for an entry of this run nor an import
            // candidate.
            $holding = $holdings[$worklogId];
            if ($holding instanceof OpenWorklogCreate) {
                $context->syncRun->incrementCounter('lost_push_held');
                $this->addItem($context->syncRun, SyncItemKind::REMOTE_ONLY, issueKey: $record['issueKey'], remoteWorklogId: $worklogId, author: $record['author'], reason: $holding->heldReason(), payload: ['remote' => $record['snapshot']->toArray(), 'updated' => $record['updated']]);

                continue;
            }

            $context->unmatchedRemote[$worklogId] = [
                'worklog' => $this->synthesizeWorklog($worklogId, $record),
                'snapshot' => $record['snapshot'],
                'issueKey' => $record['issueKey'],
            ];
        }
    }

    /**
     * Lookalikes are held only under a run-wide gap, where no entry of the run may relink, so
     * none can have been taken by a relink; applying the hold after the loop keeps that true
     * even if the rules change. Reported, so a withheld Jira worklog never disappears silently.
     *
     * @param array<int, list<Entry>> $heldLookalikes by worklog id, the entries it may be the move of
     */
    private function reportHeldLookalikes(SyncRunContext $context, array $heldLookalikes): void
    {
        foreach ($heldLookalikes as $worklogId => $unverifiedEntries) {
            $candidate = $context->unmatchedRemote[$worklogId] ?? null;
            if (null === $candidate) {
                continue;
            }

            unset($context->unmatchedRemote[$worklogId]);
            $context->syncRun->incrementCounter('lookalike_held');
            $this->addItem(
                $context->syncRun,
                SyncItemKind::REMOTE_ONLY,
                issueKey: $candidate['issueKey'],
                remoteWorklogId: $worklogId,
                entry: $unverifiedEntries[0],
                author: $this->jiraAuthorMapper->remoteKey($candidate['worklog']),
                reason: 'held back from import: may be the move of an entry whose own worklog could not be verified in this run',
                payload: [
                    'remote' => $candidate['snapshot']->toArray(),
                    'updated' => $candidate['worklog']->updated,
                    'entries' => array_map(static fn (Entry $entry): ?int => $entry->getId(), $unverifiedEntries),
                ],
            );
        }
    }

    /**
     * Rebuild a JiraWorkLog from a reader record so the shared handlers (which are worklog-centric)
     * can run without a second remote fetch.
     *
     * @param array{snapshot: WorklogSnapshot, updated: ?string, author: ?string, issueKey: string, comment?: ?string, issueId?: ?string} $record
     */
    private function synthesizeWorklog(int $worklogId, array $record): JiraWorkLog
    {
        $snapshot = $record['snapshot'];

        return new JiraWorkLog(
            id: $worklogId,
            // The raw comment keeps the "#<entry id>: " marker the import checks (#1110).
            comment: $record['comment'] ?? $snapshot->comment,
            started: date('Y-m-d\TH:i:s.000O', $snapshot->startedTimestamp),
            timeSpentSeconds: $snapshot->durationMinutes * 60,
            updated: $record['updated'],
            authorAccountId: $record['author'],
            authorName: $record['author'],
            issueId: $record['issueId'] ?? null,
        );
    }

    /**
     * Translate a reader notice into a sync-run report item.
     */
    private function onRemoteNotice(SyncRun $syncRun, string $type, ?string $issueKey, ?Throwable $throwable, ?int $worklogId): void
    {
        if ('truncated' === $type) {
            $this->addItem($syncRun, SyncItemKind::TRUNCATED, reason: 'issue search hit its result cap; remaining changes are picked up by the next run');

            return;
        }

        $syncRun->incrementCounter('errors');
        $this->addItem($syncRun, SyncItemKind::ERROR, issueKey: $issueKey, remoteWorklogId: $worklogId, reason: mb_substr($throwable instanceof Throwable ? $this->itemReason($throwable) : '', 0, 255));
    }

    /**
     * Executes the ADR-023 §2 matrix row for a linked (entry, remote worklog) pair.
     */
    private function reconcileAndExecute(SyncRunContext $context, Entry $entry, WorklogSnapshot $remoteSnapshot, JiraWorkLog $worklog, string $issueKey): void
    {
        $state = $this->worklogSyncStateRepository->findOneBy(['entry' => $entry]);
        $base = $state instanceof WorklogSyncState ? WorklogSnapshot::fromArray($state->getBasePayload()) : null;
        $local = $this->entryWorklogProjector->project($entry);

        $decision = $this->reconciliationService->reconcile($base, $local, $remoteSnapshot);

        switch ($decision->action) {
            case SyncAction::NONE:
                $context->syncRun->incrementCounter('in_sync');
                if (!$state instanceof WorklogSyncState && !$context->dryRun) {
                    // Bootstrap for equal pairs without a base (pre-ADR entries).
                    $this->seedState($context, $entry, $remoteSnapshot, $worklog->updated ?? '');
                }

                break;
            case SyncAction::PUSH:
                $this->handlePush($context, $entry, $issueKey);
                break;
            case SyncAction::PULL:
                $this->handlePull($context, $entry, $state, $remoteSnapshot, $decision->fields, $worklog, $issueKey);
                break;
            case SyncAction::MERGE:
                $this->handleMerge($context, $entry, $state, $base, $remoteSnapshot, $worklog, $issueKey);
                break;
            case SyncAction::CONFLICT:
                $this->handleConflict($context, $entry, $state, $decision->fields, $worklog, $issueKey);
                break;
            case SyncAction::DIVERGED:
                $context->syncRun->incrementCounter('diverged');
                $this->addItem(
                    $context->syncRun,
                    SyncItemKind::DIVERGED,
                    issueKey: $issueKey,
                    remoteWorklogId: $worklog->id,
                    entry: $entry,
                    reason: $decision->reason,
                    payload: ['local' => $local->toArray(), 'remote' => $remoteSnapshot->toArray()],
                );
                break;
            default:
                break;
        }
    }

    private function handlePush(SyncRunContext $context, Entry $entry, string $issueKey): void
    {
        if ($context->dryRun) {
            $context->syncRun->incrementCounter('would_push');

            return;
        }

        $this->pushOne($context, $entry, $issueKey, 'pushed');
    }

    /**
     * Pushes one entry. Jira refusing this one entry (a 4xx answer such as 400 for a
     * closed issue, 403, 404) is an item error and the run goes on with the next entry
     * (#1095). What would fail every further call the same way still ends the run
     * FAILED: a missing or rejected authorization (401), rate limiting (429), Jira
     * failing on its side (5xx), and a failure without any HTTP answer (code 0:
     * connection refused, DNS, timeout).
     */
    private function pushOne(SyncRunContext $context, Entry $entry, string $issueKey, string $successCounter): void
    {
        try {
            $outcome = $this->worklogWriteService->push($context->api, $entry, $context->ticketSystem, false);
        } catch (JiraApiUnauthorizedException $jiraApiUnauthorizedException) {
            // The run stops for the reconnect; a worklog the push left in Jira is named
            // in the report, which the user reads (the log is for operators).
            if ($jiraApiUnauthorizedException instanceof JiraWorklogLeftUnauthorizedException) {
                $context->syncRun->incrementCounter('errors');
                $this->addItem($context->syncRun, SyncItemKind::ERROR, issueKey: $jiraApiUnauthorizedException->issueKey, remoteWorklogId: $jiraApiUnauthorizedException->worklogId, entry: $entry, reason: 'worklog left in Jira, remove it there: ' . $jiraApiUnauthorizedException->issueKey . ', worklog ' . $jiraApiUnauthorizedException->worklogId);
            }

            throw $jiraApiUnauthorizedException;
        } catch (JiraApiException $jiraApiException) {
            $code = $jiraApiException->getCode();
            if ($code < 400 || $code >= 500 || 429 === $code) {
                throw $jiraApiException;
            }

            // Another request books the entry, or decides its create, right now (#1144): the
            // entry is that request's, not an error of this run. A create waiting out a lost
            // answer still is one.
            if ($jiraApiException instanceof JiraWorklogCreateOpenException && $this->isWorkedOnElsewhere($jiraApiException)) {
                $context->syncRun->incrementCounter('push_in_flight');

                return;
            }

            $this->reportedWithThePush($jiraApiException);
            $context->syncRun->incrementCounter('errors');
            $this->addItem($context->syncRun, SyncItemKind::ERROR, issueKey: $issueKey, remoteWorklogId: $entry->getWorklogId(), entry: $entry, reason: $this->refusalReason($jiraApiException));

            return;
        }

        $this->handleWriteOutcome($context, $entry, $issueKey, $outcome, $successCounter);
    }

    /**
     * The run reports the create its push was refused for with that refusal, not a second time
     * as left open (#1144); also the one the refusal of the push's own create names (#1154).
     */
    private function reportedWithThePush(Throwable $throwable): void
    {
        if ($throwable instanceof JiraWorklogCreateOpenException && null !== $throwable->attemptId) {
            $this->worklogCreateReconciler?->markTried($throwable->attemptId);
        }
    }

    /**
     * Whether the push was refused for a create another request works on right now, or because
     * another request's create linked the entry meanwhile (#1144). A create counts as worked on
     * only while a lease is held under a token, checked now: one waiting out a lost answer, one
     * released, or one whose lease ran out since the push looked is nobody's, and an error of
     * this run (#1154). A refusal without a reason comes from the create's own outbox write, after
     * the push decided the entry's open creates: it names the row opened since, or none when the
     * entry was linked.
     */
    private function isWorkedOnElsewhere(JiraWorklogCreateOpenException $jiraWorklogCreateOpenException): bool
    {
        $reason = $jiraWorklogCreateOpenException->reason;
        $attemptId = $jiraWorklogCreateOpenException->attemptId;
        if (null === $attemptId) {
            return !$reason instanceof WorklogCreateAttemptReason;
        }

        return (!$reason instanceof WorklogCreateAttemptReason || WorklogCreateAttemptReason::BUSY === $reason)
            && $this->worklogCreateAttempts instanceof WorklogCreateAttempts
            && $this->worklogCreateAttempts->isWorkedOnNow($attemptId);
    }

    /**
     * @param list<WorklogField> $fields remote-changed fields to apply
     */
    private function handlePull(SyncRunContext $context, Entry $entry, ?WorklogSyncState $state, WorklogSnapshot $remoteSnapshot, array $fields, JiraWorkLog $worklog, string $issueKey): void
    {
        if ($context->dryRun) {
            $context->syncRun->incrementCounter('would_pull');

            return;
        }

        $pullResult = $this->entryPullApplier->apply($entry, $remoteSnapshot, $fields, $context->ticketSystem);
        if (!$pullResult->applied) {
            $context->syncRun->incrementCounter('errors');
            $this->addItem($context->syncRun, SyncItemKind::ERROR, issueKey: $issueKey, remoteWorklogId: $worklog->id, entry: $entry, reason: 'pull failed: ' . $pullResult->reason);

            return;
        }

        if ($state instanceof WorklogSyncState) {
            $this->refreshState($state, $context->ticketSystem, $remoteSnapshot, $worklog->updated ?? '');
        }

        $context->syncRun->incrementCounter('pulled');
        $this->queueAffectedDays($context, $entry, $pullResult->affectedDays);
    }

    private function handleMerge(SyncRunContext $context, Entry $entry, ?WorklogSyncState $state, ?WorklogSnapshot $base, WorklogSnapshot $remoteSnapshot, JiraWorkLog $worklog, string $issueKey): void
    {
        if ($context->dryRun) {
            $context->syncRun->incrementCounter('would_merge');

            return;
        }

        if (!$state instanceof WorklogSyncState || !$base instanceof WorklogSnapshot) {
            return; // MERGE is only ever decided with a base
        }

        $pullResult = $this->entryPullApplier->apply($entry, $remoteSnapshot, $base->diff($remoteSnapshot), $context->ticketSystem);
        if (!$pullResult->applied) {
            $context->syncRun->incrementCounter('errors');
            $this->addItem($context->syncRun, SyncItemKind::ERROR, issueKey: $issueKey, remoteWorklogId: $entry->getWorklogId(), entry: $entry, reason: 'merge pull failed: ' . $pullResult->reason);

            return;
        }

        $this->queueAffectedDays($context, $entry, $pullResult->affectedDays);

        // The merge holds the worklog the run read (#1133): it becomes the base the push's
        // lease compares, so only a change in Jira after that read parks the merge. Only the
        // base moves here: the lease write records the sync (status, sync time) on WRITTEN,
        // and a refused push records none.
        $state->setBasePayload($remoteSnapshot->toArray())->setBaseUpdatedAt($worklog->updated ?? '');
        $this->pushOne($context, $entry, $issueKey, 'merged');
    }

    private function handleWriteOutcome(SyncRunContext $context, Entry $entry, string $issueKey, WriteOutcome $outcome, string $successCounter): void
    {
        $syncRun = $context->syncRun;
        match ($outcome) {
            WriteOutcome::WRITTEN => $syncRun->incrementCounter($successCounter),
            WriteOutcome::LEASE_LOST => $this->parkWriteOutcome($syncRun, 'conflicts', SyncItemKind::CONFLICT, $issueKey, $entry, $entry->getWorklogId(), 'push lease lost: remote changed since base; parked as conflict'),
            WriteOutcome::REMOTE_MISSING => $this->parkWriteOutcome($syncRun, 'orphaned', SyncItemKind::LOCAL_ONLY, $issueKey, $entry, $entry->getWorklogId(), 'remote worklog missing during push; parked as orphaned'),
            WriteOutcome::SKIPPED => $this->parkWriteOutcome($syncRun, 'errors', SyncItemKind::ERROR, $issueKey, $entry, null, 'push skipped: entry has no pushable ticket or is agent walltime'),
            WriteOutcome::LINKED_ELSEWHERE => $this->parkWriteOutcome($syncRun, 'errors', SyncItemKind::ERROR, $issueKey, $entry, $entry->getWorklogId(), 'entry linked to another worklog during the push; compared again on the next run'),
        };
    }

    private function parkWriteOutcome(SyncRun $syncRun, string $counter, SyncItemKind $kind, string $issueKey, Entry $entry, ?int $remoteWorklogId, string $reason): void
    {
        $syncRun->incrementCounter($counter);
        $this->addItem($syncRun, $kind, issueKey: $issueKey, remoteWorklogId: $remoteWorklogId, entry: $entry, reason: $reason);
    }

    /**
     * @param list<WorklogField> $fields
     */
    private function handleConflict(SyncRunContext $context, Entry $entry, ?WorklogSyncState $state, array $fields, JiraWorkLog $worklog, string $issueKey): void
    {
        if ($state instanceof WorklogSyncState && !$context->dryRun) {
            $state->setStatus(WorklogSyncStatus::CONFLICT);
            $state->setConflictRemotePayload([
                'comment' => $worklog->comment,
                'started' => $worklog->started,
                'timeSpentSeconds' => $worklog->timeSpentSeconds,
                'updated' => $worklog->updated,
            ]);
        }

        $context->syncRun->incrementCounter('conflicts');
        $this->addItem(
            $context->syncRun,
            SyncItemKind::CONFLICT,
            issueKey: $issueKey,
            remoteWorklogId: $worklog->id,
            entry: $entry,
            reason: 'both sides changed the same field(s); parked',
            payload: ['fields' => array_map(static fn (WorklogField $worklogField): string => $worklogField->value, $fields)],
        );
    }

    /**
     * A linked entry whose remote worklog is absent from the rescanned window — a remote delete
     * (or a move: a delete+create pair with identical start and duration is a relink).
     *
     * @param RemoteReadGaps          $gaps           what the remote read could not see: where a gap may
     *                                                hide the worklog, nothing is deleted, parked or relinked
     * @param array<int, list<Entry>> $heldLookalikes collects, by worklog id, the remote worklogs that
     *                                                may be the move of entries left unverified
     */
    private function processDeletedWorklog(SyncRunContext $context, Entry $entry, RemoteReadGaps $gaps, array &$heldLookalikes): void
    {
        // The entry the run reconciled, never a lookup by worklog id: another entry may hold the
        // same id, and the absence concerns this one.
        $deletedWorklogId = (int) $entry->getWorklogId();

        // The user may have deleted the entry, or linked it to another worklog, since the run
        // loaded it; deleting an entry deletes its worklog in Jira, so the read found none. The
        // absence then no longer concerns the entry, and nothing is done.
        if (!$this->entryRepository->stillLinkedTo($entry, $deletedWorklogId)) {
            return;
        }

        // A create of this entry whose answer may have been lost (#1110) may have booked the
        // worklog that replaces this one, which is held back above: until that create is
        // decided, the old worklog's absence says nothing about the entry.
        if ($this->hasOpenCreate($entry)) {
            $context->syncRun->incrementCounter('absence_lost_push');

            return;
        }

        $projection = $this->entryWorklogProjector->project($entry);
        $mayConclude = $gaps->allowsConclusionAbout($deletedWorklogId);

        // Move detection first: a delete+create pair with identical start and duration is a relink.
        foreach ($context->unmatchedRemote as $candidateWorklogId => $candidate) {
            if ($candidate['snapshot']->startedTimestamp !== $projection->startedTimestamp
                || $candidate['snapshot']->durationMinutes !== $projection->durationMinutes
            ) {
                continue;
            }

            if ($mayConclude) {
                $this->relink($context, $entry, $candidateWorklogId, $candidate);

                return;
            }

            // Only a run-wide gap can hide a real move: then the lookalike may be this entry's
            // worklog, moved where the read could not see, and importing it would duplicate the
            // entry. A worklog Jira returned but could not normalize, and that a local entry
            // claims, still sits where that entry says, so a lookalike of it is a separate
            // booking and stays importable.
            if ($gaps->hidesMoves()) {
                $heldLookalikes[$candidateWorklogId][] = $entry;
            }
        }

        if (!$mayConclude) {
            $context->syncRun->incrementCounter('absence_unverified');

            return;
        }

        $state = $this->worklogSyncStateRepository->findOneBy(['entry' => $entry]);
        $base = $state instanceof WorklogSyncState ? WorklogSnapshot::fromArray($state->getBasePayload()) : null;

        if ($base instanceof WorklogSnapshot && $projection->equals($base)) {
            $this->deleteLocalEntry($context, $entry, $state, $deletedWorklogId);

            return;
        }

        // Local dirty or no base: park instead of deleting local work.
        $this->parkOrphaned($context, $entry, $state, $deletedWorklogId);
    }

    private function parkOrphaned(SyncRunContext $context, Entry $entry, ?WorklogSyncState $state, int $deletedWorklogId): void
    {
        if ($context->dryRun) {
            $context->syncRun->incrementCounter('would_orphan');

            return;
        }

        // Written at once under the entry's row lock, and only while the entry is as the run read
        // it, still linked to the absent worklog, and no create of it is open: a save, a link or
        // a create since then keeps it from being parked, as for the deletion.
        $openCreate = false;
        $parked = EntryVersionGuard::applyUnlessChanged($this->entityManager, $entry, function () use ($entry, $state, &$openCreate): void {
            $openCreate = $this->worklogCreateAttempts?->hasOpenLocked((int) $entry->getId()) ?? false;
            if (!$openCreate && $state instanceof WorklogSyncState) {
                $state->setStatus(WorklogSyncStatus::ORPHANED);
            }
        });
        if (!$parked) {
            $context->syncRun->incrementCounter('errors');
            $this->addItem($context->syncRun, SyncItemKind::ERROR, issueKey: $entry->getTicket(), remoteWorklogId: $deletedWorklogId, entry: $entry, reason: 'park failed: ' . EntryPullApplier::CHANGED_MEANWHILE);

            return;
        }

        if ($openCreate) {
            $context->syncRun->incrementCounter('absence_lost_push');

            return;
        }

        $context->syncRun->incrementCounter('orphaned');
        $this->addItem($context->syncRun, SyncItemKind::LOCAL_ONLY, issueKey: $entry->getTicket(), remoteWorklogId: $deletedWorklogId, entry: $entry, reason: 'remote worklog absent; local entry modified — parked');
    }

    private function hasOpenCreate(Entry $entry): bool
    {
        return [] !== ($this->worklogCreateAttempts?->openFor((int) $entry->getId()) ?? []);
    }

    private function deleteLocalEntry(SyncRunContext $context, Entry $entry, WorklogSyncState $state, int $deletedWorklogId): void
    {
        if ($context->dryRun) {
            $context->syncRun->incrementCounter('would_delete_local');

            return;
        }

        $user = $entry->getUser();
        $day = $entry->getDay()->format('Y-m-d');
        $ticket = $entry->getTicket();
        // Removed under the entry's row lock, and only while the entry is as the run read it: a
        // save or a decision on a lost create that linked it since keeps it. A create opened
        // since keeps it too: open() locks the same row before it writes its outbox row.
        $openCreate = false;
        $removed = EntryVersionGuard::applyUnlessChanged($this->entityManager, $entry, function () use ($entry, $state, &$openCreate): void {
            $openCreate = $this->worklogCreateAttempts?->hasOpenLocked((int) $entry->getId()) ?? false;
            if ($openCreate) {
                return;
            }

            // The state too, which the database deletes with the entry: a managed object that
            // names a removed entry fails the run's next flush, and so would the item with it.
            $this->entityManager->remove($state);
            $this->entityManager->remove($entry);
        });
        if (!$removed) {
            $context->syncRun->incrementCounter('errors');
            $this->addItem($context->syncRun, SyncItemKind::ERROR, issueKey: $ticket, remoteWorklogId: $deletedWorklogId, entry: $entry, reason: 'delete failed: ' . EntryPullApplier::CHANGED_MEANWHILE);

            return;
        }

        if ($openCreate) {
            $context->syncRun->incrementCounter('absence_lost_push');

            return;
        }

        if ($user instanceof User) {
            $context->affectedDays[spl_object_id($user) . '|' . $day] = ['user' => $user, 'day' => $day];
        }

        $this->addItem($context->syncRun, SyncItemKind::LOCAL_ONLY, issueKey: $ticket, remoteWorklogId: $deletedWorklogId, reason: 'remote worklog absent; local entry removed');
        $context->syncRun->incrementCounter('deleted_local');
    }

    /**
     * @param array{worklog: JiraWorkLog, snapshot: WorklogSnapshot, issueKey: string} $candidate
     */
    private function relink(SyncRunContext $context, Entry $entry, int $candidateWorklogId, array $candidate): void
    {
        unset($context->unmatchedRemote[$candidateWorklogId]);

        if ($context->dryRun) {
            $context->syncRun->incrementCounter('would_relink');

            return;
        }

        // The link is written under the version guard, with the move when the worklog
        // moved to another issue: a pull of another run that read the entry before
        // compares the link, and a relink refused because the entry changed meanwhile
        // leaves the entry with its old link and its base.
        $sameIssue = $entry->getTicket() === $candidate['snapshot']->issueKey;
        $pullResult = $this->applyRelink($context, $entry, $candidateWorklogId, $candidate, $sameIssue);
        if (!$pullResult->applied) {
            $context->syncRun->incrementCounter('errors');
            $this->addItem($context->syncRun, SyncItemKind::ERROR, issueKey: $candidate['issueKey'], remoteWorklogId: $candidateWorklogId, entry: $entry, reason: ($sameIssue ? 'relink failed: ' : 'relink issue move failed: ') . $pullResult->reason);

            return;
        }

        if (!$sameIssue) {
            $this->queueAffectedDays($context, $entry, $pullResult->affectedDays);
        }

        $state = $this->worklogSyncStateRepository->findOneBy(['entry' => $entry]);
        if ($state instanceof WorklogSyncState) {
            $this->refreshState($state, $context->ticketSystem, $candidate['snapshot'], $candidate['worklog']->updated ?? '');
        } else {
            $this->seedState($context, $entry, $candidate['snapshot'], $candidate['worklog']->updated ?? '');
        }

        $context->syncRun->incrementCounter('relinked');
    }

    /**
     * A worklog moved to an issue of no project cannot take the entry along, and the id of
     * the deleted worklog names nothing a later run reads: the entry is linked to the moved
     * worklog on its own ticket, under the same version check, and the move is reported.
     *
     * @param array{worklog: JiraWorkLog, snapshot: WorklogSnapshot, issueKey: string} $candidate
     */
    private function applyRelink(SyncRunContext $context, Entry $entry, int $candidateWorklogId, array $candidate, bool $sameIssue): PullResult
    {
        $pullResult = $this->entryPullApplier->apply($entry, $candidate['snapshot'], $sameIssue ? [] : [WorklogField::ISSUE_KEY], $context->ticketSystem, $candidateWorklogId);
        if ($sameIssue || !$pullResult->projectUnresolved) {
            return $pullResult;
        }

        $linked = $this->entryPullApplier->apply($entry, $candidate['snapshot'], [], $context->ticketSystem, $candidateWorklogId);
        if ($linked->applied) {
            $context->syncRun->incrementCounter('errors');
            $this->addItem($context->syncRun, SyncItemKind::ERROR, issueKey: $candidate['issueKey'], remoteWorklogId: $candidateWorklogId, entry: $entry, reason: 'relink issue move failed: ' . $pullResult->reason);
        }

        return $linked;
    }

    /**
     * Imports (or reports) remote worklogs that matched no entry and no move. Attribution is
     * constrained to the target user so a PO run books colleagues' work to the right person.
     */
    private function handleUnmatched(SyncRunContext $context, User $targetUser): void
    {
        if ([] === $context->unmatchedRemote) {
            return;
        }

        $activity = $context->ticketSystem->getSyncDefaultActivity();
        if (!$activity instanceof Activity) {
            foreach ($context->unmatchedRemote as $worklogId => $candidate) {
                $context->syncRun->incrementCounter('remote_only');
                $this->addItem(
                    $context->syncRun,
                    SyncItemKind::REMOTE_ONLY,
                    issueKey: $candidate['issueKey'],
                    remoteWorklogId: $worklogId,
                    author: $this->jiraAuthorMapper->remoteKey($candidate['worklog']),
                    reason: 'Jira worklog has no matching entry; no default import activity configured',
                    payload: ['remote' => $candidate['snapshot']->toArray(), 'updated' => $candidate['worklog']->updated],
                );
            }

            return;
        }

        $targetUsername = $targetUser->getUsername();
        $importRunContext = new ImportRunContext(
            syncRun: $context->syncRun,
            triggeredBy: $context->tokenOwner,
            ticketSystem: $context->ticketSystem,
            activity: $activity,
            targetUsernames: null !== $targetUsername ? [$targetUsername] : [],
            dryRun: $context->dryRun,
            rangeFrom: 0,
            rangeTo: PHP_INT_MAX,
            api: $context->api,
        );

        try {
            foreach ($context->unmatchedRemote as $candidate) {
                $this->importWorklogsService->processWorklog($importRunContext, $candidate['issueKey'], $candidate['worklog']);
            }

            $this->importWorklogsService->importPending($importRunContext);
        } finally {
            foreach ($importRunContext->affectedDays as $key => $affected) {
                $context->affectedDays[$key] = $affected;
            }
        }
    }

    private function seedState(SyncRunContext $context, Entry $entry, WorklogSnapshot $snapshot, string $updated): void
    {
        $state = new WorklogSyncState()->setEntry($entry);
        $this->refreshState($state, $context->ticketSystem, $snapshot, $updated);
        $state->setLastSyncRun($context->syncRun);
        $this->entityManager->persist($state);
    }

    /**
     * The state follows the worklog it was refreshed from, including the Jira it sits on: the
     * linked-entry lookups trust that Jira (#1135).
     */
    private function refreshState(WorklogSyncState $state, TicketSystem $ticketSystem, WorklogSnapshot $snapshot, string $updated): void
    {
        $state->setTicketSystem($ticketSystem)
            ->setStatus(WorklogSyncStatus::IN_SYNC)
            ->setBasePayload($snapshot->toArray())
            ->setBaseUpdatedAt($updated)
            ->setConflictRemotePayload(null)
            ->setLastSyncedAt($this->now());
    }

    /**
     * @param list<string> $days Y-m-d
     */
    private function queueAffectedDays(SyncRunContext $context, Entry $entry, array $days): void
    {
        $user = $entry->getUser();
        if (!$user instanceof User) {
            return;
        }

        foreach ($days as $day) {
            $context->affectedDays[spl_object_id($user) . '|' . $day] = ['user' => $user, 'day' => $day];
        }
    }
}
