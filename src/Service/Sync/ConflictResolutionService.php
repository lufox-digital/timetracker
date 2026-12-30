<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Sync;

use App\Dto\Jira\JiraWorkLog;
use App\Entity\Entry;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\WorklogSyncState;
use App\Enum\EntrySource;
use App\Enum\WorklogCreateAttemptReason;
use App\Enum\WorklogSyncStatus;
use App\Enum\WriteOutcome;
use App\Exception\Integration\Jira\JiraTicketNotFoundException;
use App\Exception\Integration\Jira\JiraWorklogCreateOpenException;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Tracking\DayClassService;
use App\Service\Tracking\EntryVersionGuard;
use App\ValueObject\Sync\ResolutionResult;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

use function array_map;
use function in_array;
use function sprintf;

/**
 * Resolves parked (CONFLICT / ORPHANED) worklog sync states by picking a winner
 * (ADR-023 §2): local wins via a forced lease-era write, remote wins by pulling the
 * LIVE remote worklog — or, when the remote is gone, by deleting the local entry.
 */
class ConflictResolutionService
{
    /**
     * The refusal for an entry that waits for its internal ticket remap (#1118); a
     * translation id of the messages catalog.
     */
    public const string WAITS_FOR_REMAP = 'The entry still has to be moved to the internal Jira. Please save the entry to move it.';

    /**
     * The refusal to delete an entry while a create of it is open (#1110): Jira may hold the
     * worklog that create booked; a translation id of the messages catalog.
     */
    public const string WAITS_FOR_LOST_CREATE = 'A worklog create of this entry may have reached Jira without an answer and is not decided yet. Please run a sync and resolve the conflict afterwards.';

    /**
     * The refusal of "local wins" while a create of the entry is being sent or decided by another
     * request, waits out an answer Jira may have lost, or was opened during the resolution
     * (#1142); a translation id of the messages catalog.
     */
    public const string CREATE_IN_FLIGHT = 'A worklog create of this entry is being sent or checked right now, or waits for an answer Jira may have lost. Please try again in a few minutes.';

    /**
     * The refusal of "local wins" for an entry whose ticket Jira does not have (#1251); a
     * translation id of the messages catalog.
     */
    public const string TICKET_NOT_FOUND = 'The ticket of this entry does not exist in the ticket system, or the connected user may not see it, so no worklog was booked. Please correct the ticket and save the entry.';

    /**
     * What "local wins" tells after closing an open create of the entry (#1130); %reason% is why
     * the create was open. A translation id of the messages catalog.
     */
    public const string CLOSED_CREATE = 'An earlier worklog create of this entry was still open and has been closed: %reason%. If Jira holds a worklog of that create, delete it there.';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly JiraOAuthApiFactory $jiraOAuthApiFactory,
        private readonly WorklogWriteService $worklogWriteService,
        private readonly InternalTicketRemapper $internalTicketRemapper,
        private readonly EntryPullApplier $entryPullApplier,
        private readonly EntryWorklogProjector $entryWorklogProjector,
        private readonly RemoteWorklogNormalizer $remoteWorklogNormalizer,
        private readonly DayClassService $dayClassService,
        private readonly ClockInterface $clock,
        private readonly ?WorklogCreateAttempts $worklogCreateAttempts = null,
        private readonly ?WorklogCreateReconciler $worklogCreateReconciler = null,
    ) {
    }

    public function resolve(WorklogSyncState $state, string $winner, User $actor): ResolutionResult
    {
        if (!in_array($state->getStatus(), [WorklogSyncStatus::CONFLICT, WorklogSyncStatus::ORPHANED], true)) {
            return new ResolutionResult(false, '', 'state is not parked');
        }

        if (!in_array($winner, ['local', 'remote'], true)) {
            return new ResolutionResult(false, '', sprintf('invalid winner "%s"; expected "local" or "remote"', $winner));
        }

        $entry = $state->getEntry();
        $ticketSystem = $state->getTicketSystem();
        if (!$entry instanceof Entry || !$ticketSystem instanceof TicketSystem) {
            return new ResolutionResult(false, '', 'state is incomplete');
        }

        // ADR-025 §7: agent walltime is not synced. "Local wins" could never push it, and
        // "remote wins" on a missing worklog would delete the agent entry. Nothing else
        // would ever clear such a state (parked before agent time stopped syncing), so
        // resolving it drops the state for either winner without touching Jira or the
        // entry; a worklog still in Jira is reported by the next sync run.
        if (EntrySource::AGENT === $entry->getSource()) {
            $this->entityManager->remove($state);
            $this->entityManager->flush();

            return new ResolutionResult(true, 'dropped_agent_state');
        }

        $api = $this->jiraOAuthApiFactory->create($this->tokenUser($entry, $ticketSystem, $actor), $ticketSystem);

        if ('local' === $winner) {
            return $this->resolveLocalWins($api, $state, $entry, $ticketSystem);
        }

        return $this->resolveRemoteWins($api, $state, $entry, $ticketSystem);
    }

    /**
     * Entry owner if connected, else the acting user.
     */
    private function tokenUser(Entry $entry, TicketSystem $ticketSystem, User $actor): User
    {
        $owner = $entry->getUser();
        if ($owner instanceof User) {
            foreach ($owner->getUserTicketsystems() as $userTicketsystem) {
                if ($userTicketsystem->getTicketSystem() === $ticketSystem
                    && '' !== $userTicketsystem->getAccessToken()
                    && !$userTicketsystem->getAvoidConnection()
                ) {
                    return $owner;
                }
            }
        }

        return $actor;
    }

    private function resolveLocalWins(JiraOAuthApiService $api, WorklogSyncState $state, Entry $entry, TicketSystem $ticketSystem): ResolutionResult
    {
        // The entry waits for its internal ticket remap (#1118): its worklog belongs to
        // the internal Jira, so local cannot win while it has none, nor while the own
        // Jira does not hold the worklog it names. That id may be one of the internal
        // Jira (#941), and the push would post the time here a second time.
        if ($this->internalTicketRemapper->isPending($entry)
            && (null === $entry->getWorklogId() || WorklogSyncStatus::ORPHANED === $state->getStatus())
        ) {
            return new ResolutionResult(false, '', self::WAITS_FOR_REMAP);
        }

        $wasOrphaned = WorklogSyncStatus::ORPHANED === $state->getStatus();

        // The entry's open creates are decided afresh; one left open is held while the forced push
        // runs, and closed only when the push wrote (#1130), so the answer names why it was open.
        // A create that cannot be held, or one that opens meanwhile, refuses the resolution for
        // the dialog to show (#1142), not as a Jira error. Trying again holds such a create once
        // its request is done.
        try {
            $held = $this->worklogCreateReconciler?->holdForLocalWins($entry, $api->getUserId()) ?? [];
        } catch (JiraWorklogCreateOpenException) {
            return $this->createInFlight($entry);
        }

        $result = null;
        try {
            $result = $this->pushLocal($api, $state, $entry, $ticketSystem, $wasOrphaned);
        } catch (JiraWorklogCreateOpenException) {
            $result = $this->createInFlight($entry);
        } finally {
            $closed = $this->worklogCreateReconciler?->endLocalWins($held, true === $result?->resolved) ?? [];
        }

        return $result->resolved
            ? new ResolutionResult(true, $result->action, closedCreates: array_map(static fn (WorklogCreateAttemptReason $reason): string => $reason->message(), $closed))
            : $result;
    }

    /**
     * The refusal of "local wins" while a create of the entry is open (#1142). The refused push
     * may have changed the entry in memory (the legacy write clears a stale worklog id before
     * its create); the entry is read back, or a later flush of this entity manager would write
     * that change over the link another request stored, and the next save books the entry a
     * second time.
     */
    private function createInFlight(Entry $entry): ResolutionResult
    {
        $this->entityManager->refresh($entry);

        return new ResolutionResult(false, '', self::CREATE_IN_FLIGHT);
    }

    private function pushLocal(JiraOAuthApiService $api, WorklogSyncState $state, Entry $entry, TicketSystem $ticketSystem, bool $wasOrphaned): ResolutionResult
    {
        try {
            $outcome = $this->worklogWriteService->forcePush($api, $entry, $ticketSystem);
        } catch (JiraTicketNotFoundException) {
            return new ResolutionResult(false, '', self::TICKET_NOT_FOUND);
        }

        if (WriteOutcome::WRITTEN !== $outcome) {
            return new ResolutionResult(false, '', WriteOutcome::LINKED_ELSEWHERE === $outcome
                ? 'entry linked to another worklog meanwhile; conflict remains parked — re-run resolution'
                : 'push skipped: entry has no pushable ticket or is agent walltime (never booked as a worklog)');
        }

        // forcePush's base refresh sets IN_SYNC and clears the conflict payload —
        // but it can no-op (worklog id missing after a zero-duration delete, or the
        // fresh read 404ing in a race). A still-parked state must not report success.
        if (WorklogSyncStatus::IN_SYNC !== $state->getStatus()) {
            $this->entityManager->flush();

            return new ResolutionResult(false, '', 'push succeeded but the sync base could not be refreshed; conflict remains parked — re-run resolution');
        }

        $this->entityManager->flush();

        return new ResolutionResult(true, $wasOrphaned ? 'recreated_local' : 'pushed_local');
    }

    private function resolveRemoteWins(JiraOAuthApiService $api, WorklogSyncState $state, Entry $entry, TicketSystem $ticketSystem): ResolutionResult
    {
        // Read for an orphaned entry too: a park may have raced a link, or the worklog came back
        // in Jira; deleting the entry would then drop time Jira still holds.
        $worklogId = $entry->getWorklogId();
        $live = null !== $worklogId && $worklogId > 0
            ? $api->getIssueWorklog($entry->getTicket(), $worklogId)
            : null;

        if ($live instanceof JiraWorkLog) {
            return $this->pullLiveRemote($state, $entry, $ticketSystem, $live);
        }

        // Remote is gone — remote winning means the deletion wins. Not for an entry
        // that waits for its internal ticket remap (#1118): the worklog it names may be
        // one of the internal Jira (#941), which still holds the time; its save runs
        // the remap.
        if ($this->internalTicketRemapper->isPending($entry)) {
            return new ResolutionResult(false, '', self::WAITS_FOR_REMAP);
        }

        return $this->deleteLocalEntry($entry);
    }

    /**
     * Pulls the LIVE remote (the stored conflict payload is display material and may be stale).
     */
    private function pullLiveRemote(WorklogSyncState $state, Entry $entry, TicketSystem $ticketSystem, JiraWorkLog $live): ResolutionResult
    {
        $remoteSnapshot = $this->remoteWorklogNormalizer->normalize($live, $entry->getTicket());
        $fields = $this->entryWorklogProjector->project($entry)->diff($remoteSnapshot);

        $pullResult = $this->entryPullApplier->apply($entry, $remoteSnapshot, $fields, $ticketSystem);
        if (!$pullResult->applied) {
            return new ResolutionResult(false, '', $pullResult->reason);
        }

        $state->setStatus(WorklogSyncStatus::IN_SYNC)
            ->setBasePayload($remoteSnapshot->toArray())
            ->setBaseUpdatedAt($live->updated ?? '')
            ->setConflictRemotePayload(null)
            ->setLastSyncedAt(DateTimeImmutable::createFromInterface($this->clock->now()));

        $this->entityManager->flush();
        $this->recalculateDays($entry->getUser(), $pullResult->affectedDays);

        return new ResolutionResult(true, 'pulled_remote');
    }

    private function deleteLocalEntry(Entry $entry): ResolutionResult
    {
        $owner = $entry->getUser();
        $day = $entry->getDay()->format('Y-m-d');

        $refusal = $this->removeUnlessACreateIsOpen($entry);
        if (null !== $refusal) {
            return new ResolutionResult(false, '', $refusal);
        }

        $this->recalculateDays($owner, [$day]);

        return new ResolutionResult(true, 'deleted_local');
    }

    /**
     * Removes the entry, its sync state cascading on delete. Under the entry's row lock and only
     * while no create of it is open (#1110): that create may have booked a worklog Jira holds,
     * and its decision would delete that worklog once the entry is gone. open() takes the same
     * lock before it writes its row. Returns the refusal, or null once the entry is removed.
     */
    private function removeUnlessACreateIsOpen(Entry $entry): ?string
    {
        if (!$this->worklogCreateAttempts instanceof WorklogCreateAttempts) {
            $this->entityManager->remove($entry);
            $this->entityManager->flush();

            return null;
        }

        $attempts = $this->worklogCreateAttempts;
        $openCreate = false;
        $removed = EntryVersionGuard::applyUnlessChanged($this->entityManager, $entry, function () use ($entry, $attempts, &$openCreate): void {
            $openCreate = $attempts->hasOpenLocked((int) $entry->getId());
            if (!$openCreate) {
                $this->entityManager->remove($entry);
            }
        });
        if (!$removed) {
            return EntryPullApplier::CHANGED_MEANWHILE;
        }

        return $openCreate ? self::WAITS_FOR_LOST_CREATE : null;
    }

    /**
     * @param list<string> $days Y-m-d
     */
    private function recalculateDays(?User $owner, array $days): void
    {
        if (!$owner instanceof User) {
            return;
        }

        foreach ($days as $day) {
            $this->dayClassService->recalculate((int) $owner->getId(), $day);
        }
    }
}
