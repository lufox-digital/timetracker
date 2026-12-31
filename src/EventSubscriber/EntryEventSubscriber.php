<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\WorklogSyncState;
use App\Enum\EntrySource;
use App\Enum\WorklogNotBookedReason;
use App\Enum\WriteOutcome;
use App\Event\EntryEvent;
use App\Event\WorklogNotBooked;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Exception\Integration\Jira\JiraTicketNotFoundException;
use App\Service\AgentBooking\SerialWorklogSender;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Sync\InternalTicketRemapper;
use App\Service\Sync\WorklogCreateReconciler;
use App\Service\Sync\WorklogWriteService;
use App\Service\Tracking\EntryVersionGuard;
use Closure;
use Doctrine\Persistence\ManagerRegistry;
use Exception;
use JsonException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

use function array_filter;
use function in_array;
use function is_string;
use function spl_object_id;

/**
 * Handles entry-related events.
 *
 * Worklog synchronization deliberately uses the legacy JiraOAuthApiService
 * (via JiraOAuthApiFactory): it is the only Jira integration path wired into
 * the service container; the newer JiraIntegrationService stack stays
 * excluded until token encryption is production-ready.
 *
 * Projects with an internal Jira project key get the v4 "internal ticket
 * system" behavior: time booked on an external ticket is mirrored to an
 * issue in the internal Jira (found by summary, created on demand), the
 * entry's ticket is rewritten to the internal issue key and the external
 * key is preserved in internalJiraTicketOriginalKey ("ext. ticket").
 */
class EntryEventSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly JiraOAuthApiFactory $jiraOAuthApiFactory,
        private readonly ManagerRegistry $managerRegistry,
        private readonly WorklogWriteService $worklogWriteService,
        private readonly InternalTicketRemapper $internalTicketRemapper,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?WorklogCreateReconciler $worklogCreateReconciler = null,
        private readonly ?SerialWorklogSender $serialWorklogSender = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            EntryEvent::CREATED => 'onEntryCreated',
            EntryEvent::UPDATED => 'onEntryUpdated',
            EntryEvent::DELETED => 'onEntryDeleted',
            EntryEvent::SYNCED => 'onEntrySynced',
            EntryEvent::SYNC_FAILED => 'onEntrySyncFailed',
        ];
    }

    public function onEntryCreated(EntryEvent $entryEvent): void
    {
        $this->logger?->info('Entry created');
        $this->send($entryEvent, $this->sendCreated(...));
    }

    private function sendCreated(EntryEvent $entryEvent, Entry $entry, ?Entry $previousEntry): void
    {
        $entryEvent->startSend();

        // Check if automatic JIRA sync is needed
        if ($this->shouldAutoSync($entry)) {
            try {
                $this->syncWorklog($entryEvent, $entry, $previousEntry);
                if (null === $entryEvent->getWorklogFailure()) {
                    $this->logger?->info('Entry auto-synced to JIRA');
                }
            } catch (Exception $e) {
                if ($this->serialWorklogSender?->repeatsAfter($e) ?? false) {
                    throw $e;
                }

                $entryEvent->setWorklogFailure($e->getMessage());
                $this->logger?->error('Auto-sync to JIRA failed', ['exception' => $e]);
            }
        }
    }

    public function onEntryUpdated(EntryEvent $entryEvent): void
    {
        $this->logger?->info('Entry updated');
        $this->send($entryEvent, $this->sendUpdated(...));
    }

    private function sendUpdated(EntryEvent $entryEvent, Entry $entry, ?Entry $previousEntry): void
    {
        $entryEvent->startSend();

        // ADR-025 §7: an entry re-attributed to the agent leaves the human labour line.
        // Its worklog would otherwise stay booked in Jira, and since the sync ignores
        // agent entries, nothing else would ever take it down. An agent entry still
        // linked to a worklog (a withdrawal Jira refused, #1137) is withdrawn on its next
        // save, so the save after the reconnect removes it.
        if ($previousEntry instanceof Entry && $this->agentWalltimeStillBooked($entry, $previousEntry)) {
            try {
                if ($this->withdrawWorklog($entryEvent, $entry, $previousEntry)) {
                    $this->logger?->info('JIRA worklog withdrawn from agent walltime entry');
                } else {
                    // Error, not warning (see onEntryDeleted): the worklog is still booked
                    // on the human labour line and needs removing in Jira.
                    $this->logger?->error('JIRA worklog of agent walltime entry was not withdrawn', ['entry' => $entry->getId(), 'worklog' => $previousEntry->getWorklogId()]);
                }
            } catch (Exception $e) {
                $this->logger?->error('JIRA worklog withdrawal failed', ['exception' => $e]);
            }
        }

        // A create whose answer was lost (#1110) is decided first, whether or not the entry is
        // still pushed: an entry that left the push path has its worklog deleted.
        $this->settleLostCreates($entry, false);

        // Sync on every update (v4 parity): the lease-checked push creates a
        // new worklog or updates the existing one based on the worklog id,
        // so entries that were never synced are caught up on their next save.
        if ($this->shouldAutoSync($entry, $previousEntry)) {
            try {
                $this->withdrawOrSync($entryEvent, $entry, $previousEntry);
                if (null === $entryEvent->getWorklogFailure()) {
                    $this->logger?->info('JIRA worklog updated');
                }
            } catch (Exception $e) {
                if ($this->serialWorklogSender?->repeatsAfter($e) ?? false) {
                    throw $e;
                }

                $entryEvent->setWorklogFailure($e->getMessage());
                // Error, not warning: see onEntryDeleted — a warning is swallowed by
                // prod's fingers_crossed(action_level: error) handler, hiding a failed
                // Jira sync entirely.
                $this->logger?->error('JIRA worklog update failed', ['exception' => $e]);
            }
        }
    }

    public function onEntryDeleted(EntryEvent $entryEvent): void
    {
        $entry = $entryEvent->getEntry();

        $this->logger?->info('Entry deleted');

        // A create whose answer may have been lost (#1110) has its worklog deleted with the
        // entry. The delete never waits for it: what stays open is retried by every sync run,
        // and the import holds the worklog back meanwhile.
        if (!$this->settleLostCreates($entry, true)) {
            $entryEvent->setWorklogFailure('The ticket system may hold a worklog of an earlier create without an answer.');
        }

        // Delete from JIRA if synced
        if ($entry->getSyncedToTicketsystem() && null !== $entry->getWorklogId()) {
            try {
                if (!$this->deleteWorklog($entryEvent, $entry)) {
                    $entryEvent->setWorklogFailure('No ticket system confirmed that the worklog is gone.');
                }

                $this->logger?->info('JIRA worklog deleted');
            } catch (Exception $e) {
                $entryEvent->setWorklogFailure($e->getMessage());
                // Error, not warning: prod's fingers_crossed handler only flushes
                // at error level, so a warning here would leave an orphaned Jira
                // worklog with no trace while the entry delete still reports success.
                $this->logger?->error('JIRA worklog deletion failed', ['exception' => $e]);
            }
        } elseif (null !== $entry->getWorklogId()) {
            $entryEvent->setWorklogFailure('The entry names a worklog but is not marked as sent, so the worklog is not deleted.');
        }
    }

    public function onEntrySynced(EntryEvent $entryEvent): void
    {
        $this->logger?->info('Entry synced to JIRA');
    }

    public function onEntrySyncFailed(EntryEvent $entryEvent): void
    {
        $context = $entryEvent->getContext();
        $exception = $context['exception'] ?? null;

        if ($exception instanceof Throwable) {
            $this->logger?->error('Entry sync to JIRA failed', ['exception' => $exception]);
        } else {
            $this->logger?->error('Entry sync to JIRA failed');
        }

        // Could trigger notification or retry logic here
    }

    /**
     * Sends the saved entry. One that the booking rule wrote (ADR-031) can be saved by several
     * requests at once, so its sends run one after the other.
     *
     * @param Closure(EntryEvent, Entry, ?Entry): void $send
     */
    private function send(EntryEvent $entryEvent, Closure $send): void
    {
        $entry = $entryEvent->getEntry();
        $previousEntry = $this->getPreviousEntry($entryEvent);
        if (null === $entry->getRuleVersion() || !$this->serialWorklogSender instanceof SerialWorklogSender) {
            $send($entryEvent, $entry, $previousEntry);

            return;
        }

        $this->serialWorklogSender->send($entry, $previousEntry, static function (?Entry $sentBefore) use ($send, $entryEvent, $entry): void {
            $send($entryEvent, $entry, $sentBefore);
        });
    }

    /**
     * The pre-mutation snapshot of an updated entry, if the dispatcher
     * provided one (used for v4-parity worklog cleanup on ticket changes).
     */
    private function getPreviousEntry(EntryEvent $entryEvent): ?Entry
    {
        $previous = $entryEvent->getContext()['previous'] ?? null;

        return $previous instanceof Entry ? $previous : null;
    }

    private function syncWorklog(EntryEvent $entryEvent, Entry $entry, ?Entry $previousEntry = null): void
    {
        $user = $entry->getUser();
        $project = $entry->getProject();
        if (!$user instanceof User || !$project instanceof Project) {
            return;
        }

        // v4 "internal ticket system": mirror the external ticket into the
        // internal Jira and book the worklog there.
        $remapLeft = false;
        $internalTicketSystem = $this->internalTicketRemapper->internalTicketSystem($project);
        if ($internalTicketSystem instanceof TicketSystem) {
            $this->noticeNotBooked($entryEvent, $internalTicketSystem, function () use ($entryEvent, $entry, $previousEntry, $project, $user, $internalTicketSystem, &$remapLeft): void {
                // An entry changed elsewhere during the remap is not remapped:
                // its worklog is not booked under the external key either.
                if (!$this->internalTicketRemapper->remap($entry, $project, $user, $internalTicketSystem)) {
                    $remapLeft = true;
                    $entryEvent->reportWorklogNotBooked(new WorklogNotBooked($entry, $internalTicketSystem, WorklogNotBookedReason::FAILED));

                    return;
                }

                // With the previous snapshot, a changed ticket moves the worklog
                // off the old internal issue instead of pushing its id to the
                // new one (#936).
                $this->bookWorklog($entryEvent, $entry, $previousEntry, $user, $internalTicketSystem);
            });
        }

        // Regular path: the project's own ticket system decides via its
        // book_time/type flags. v4 ran both paths, so a ticket of a separate
        // internal Jira was also pushed to the own Jira, with an internal key
        // and the internal worklog id; it belongs to the internal system only
        // (#937). An entry whose remap was left for its next save is still
        // to be mirrored: its external key books nowhere until then.
        $ownTicketSystem = $project->getTicketSystem();
        if ($remapLeft || !$ownTicketSystem instanceof TicketSystem || !$this->canBookOn($ownTicketSystem)) {
            return;
        }

        if (!$project->isInternalJiraTicket($entry->getTicket())) {
            $this->noticeNotBooked($entryEvent, $ownTicketSystem, function () use ($entryEvent, $entry, $previousEntry, $user, $ownTicketSystem): void {
                $this->bookWorklog($entryEvent, $entry, $previousEntry, $user, $ownTicketSystem);
            });

            return;
        }

        // The ticket changed from an external one to an internal one: a
        // worklog the previous ticket left on the own Jira is removed there,
        // or the time stays booked in both Jiras (the same delete the own step
        // sent before #937). A successful internal delete has already cleared
        // the previous id. A previous id can still name an internal worklog
        // when an earlier remap failed (#941); Jira scopes a worklog id to its
        // issue, so the delete on the external issue then answers 404.
        if ($previousEntry instanceof Entry
            && null !== $previousEntry->getWorklogId()
            && !$project->isInternalJiraTicket($previousEntry->getTicket())
        ) {
            $this->noticeUnauthorized($entryEvent, $ownTicketSystem, function () use ($entryEvent, $entry, $previousEntry, $user, $ownTicketSystem): void {
                $this->deleteOnOwnTicketSystem($entryEvent, $entry, $previousEntry, $user, $ownTicketSystem);
            });
        }
    }

    /**
     * Deletes the worklog that the ticket before left on the project's own Jira, after the entry
     * changed to a ticket of the internal one.
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     */
    private function deleteOnOwnTicketSystem(EntryEvent $entryEvent, Entry $entry, Entry $previousEntry, User $user, TicketSystem $ownTicketSystem): void
    {
        $withdrawn = (int) $previousEntry->getWorklogId();
        if (!$this->worklogWriteService->delete($this->jiraApi($user, $ownTicketSystem), $previousEntry)) {
            $this->logger?->warning('Worklog on the own ticket system not removed after a change to an internal ticket; it may be booked twice', [
                'entry' => $previousEntry->getId(),
                'worklog' => $previousEntry->getWorklogId(),
            ]);
        } elseif (!$this->namesWorklog($previousEntry) && [] !== $entryEvent->getWorklogsNotBooked() && $entry->getWorklogId() === $withdrawn) {
            // Deleted, and the internal Jira booked nothing instead. The id alone does not tell
            // that: a worklog that the internal Jira booked can have the same one.
            $entry->setWorklogId(null);
            $this->worklogWriteService->storeWithdrawal($entry, $withdrawn);
        }
    }

    /**
     * Runs a Jira call and, when Jira refuses the user's token, records the
     * ticket system on the event so the save response can ask the user to
     * connect it (#911). The exception still propagates to be logged.
     *
     * @param callable(): void $jiraCall
     */
    private function noticeUnauthorized(EntryEvent $entryEvent, TicketSystem $ticketSystem, callable $jiraCall): void
    {
        try {
            $jiraCall();
        } catch (JiraApiUnauthorizedException $jiraApiUnauthorizedException) {
            $entryEvent->requireJiraAuthorization($ticketSystem);

            throw $jiraApiUnauthorizedException;
        }
    }

    /**
     * Runs the booking of the entry on a ticket system and, when it fails, records that on the
     * event, so the save response can tell the user (#1251). A refused token is recorded as the
     * authorization to renew instead. The exception still propagates to be logged.
     *
     * @param callable(): void $booking
     */
    private function noticeNotBooked(EntryEvent $entryEvent, TicketSystem $ticketSystem, callable $booking): void
    {
        try {
            $this->noticeUnauthorized($entryEvent, $ticketSystem, $booking);
        } catch (JiraApiUnauthorizedException $jiraApiUnauthorizedException) {
            throw $jiraApiUnauthorizedException;
        } catch (Exception $exception) {
            $entryEvent->reportWorklogNotBooked(new WorklogNotBooked($entryEvent->getEntry(), $ticketSystem, WorklogNotBookedReason::FAILED));

            throw $exception;
        }
    }

    /**
     * The Jira client of a save or a deletion, whose answer waits for it: every request has a time
     * limit. One that Jira may still carry out after it books nothing twice
     * (docs/worklog-create-outbox.md, "Time limits of a save").
     */
    private function jiraApi(User $user, TicketSystem $ticketSystem): JiraOAuthApiService
    {
        $api = $this->jiraOAuthApiFactory->create($user, $ticketSystem);
        $api->boundRequests();

        return $api;
    }

    /** Whether a ticket system confirms that the worklog is gone. The one that booked it can have it on another ticket. */
    private function isGone(JiraOAuthApiService $api, Entry $entry, bool $isBookedHere): bool
    {
        return $this->worklogWriteService->delete($api, $entry)
            && !($isBookedHere && $this->namesWorklog($entry) && $api->listsWorklog((int) $entry->getWorklogId()));
    }

    /**
     * @param TicketSystem|null $bookedOn the one that has the worklog, when that is known: only it is asked
     *
     * @return bool whether the worklog is gone: deleted on one system, or reported
     *              missing by every system tried
     */
    private function deleteWorklog(EntryEvent $entryEvent, Entry $entry, ?TicketSystem $bookedOn = null): bool
    {
        $user = $entry->getUser();
        $project = $entry->getProject();
        if (!$user instanceof User || !$project instanceof Project) {
            return false;
        }

        // Delete on the systems the worklog could have been booked on, mirroring
        // syncWorklog's targets. An either/or (internal xor own) orphaned worklogs
        // whenever the two disagreed — e.g. a stray internal key that booked on the
        // own system but would delete only on the (missing) internal one.
        $ticketSystems = $this->bookableTicketSystems($project);
        if ($bookedOn instanceof TicketSystem) {
            $ticketSystems = array_filter($ticketSystems, static fn (TicketSystem $ticketSystem): bool => $ticketSystem->getId() === $bookedOn->getId());
        }

        if ([] === $ticketSystems) {
            return false;
        }

        $lastError = null;
        $goneEverywhereTried = true;
        foreach ($ticketSystems as $ticketSystem) {
            // deleteEntryJiraWorkLog nulls the worklog id once it removes the entry
            // (and keeps it on a not-found, since another system may hold the
            // worklog), so stop as soon as it is gone.
            if (null === $entry->getWorklogId()) {
                break;
            }

            try {
                // A refusal is recorded on the event like every other Jira call here (#1137).
                $this->noticeUnauthorized($entryEvent, $ticketSystem, function () use ($user, $ticketSystem, $entry, $bookedOn, &$goneEverywhereTried): void {
                    $api = $this->jiraApi($user, $ticketSystem);
                    $goneEverywhereTried = $this->isGone($api, $entry, $bookedOn instanceof TicketSystem) && $goneEverywhereTried;
                });
            } catch (JiraApiException|JsonException $exception) {
                // Keep trying the remaining systems — a failure on one (auth,
                // network, wrong instance, a response body that is not JSON) must
                // not prevent cleanup on another.
                $lastError = $exception;
                $goneEverywhereTried = false;
            }
        }

        $this->managerRegistry->getManager()->flush();

        // The worklog id survived every attempt AND a call failed: nothing cleaned
        // it up, so surface the error (onEntryDeleted logs it) instead of reporting
        // success. A still-set id with no error means the worklog was simply not
        // found anywhere — nothing to delete.
        if (null !== $entry->getWorklogId() && null !== $lastError) {
            throw $lastError;
        }

        return null === $entry->getWorklogId() || $goneEverywhereTried;
    }

    /**
     * The Jira ticket systems a worklog for $project may live on: the internal
     * mirror system (when the project has a valid internal key) and/or the
     * project's own ticket system, each filtered to those that accept bookings.
     * Booking and deletion share this set so they can never target a different
     * system and leave an orphaned worklog behind.
     *
     * @return list<TicketSystem>
     */
    private function bookableTicketSystems(Project $project): array
    {
        $candidates = [];

        $internal = $this->internalTicketRemapper->internalTicketSystem($project);
        if ($internal instanceof TicketSystem) {
            $candidates[] = $internal;
        }

        $own = $project->getTicketSystem();
        if ($own instanceof TicketSystem && $this->canBookOn($own)) {
            $candidates[] = $own;
        }

        // Dedupe: the internal and own system can be the same row/instance, which
        // would otherwise book/delete twice. Key by id when persisted, else by
        // object identity.
        $unique = [];
        foreach ($candidates as $candidate) {
            $unique[$candidate->getId() ?? spl_object_id($candidate)] = $candidate;
        }

        return array_values($unique);
    }

    /**
     * Decides the entry's creates whose answer may have been lost (#1110). Best effort: what
     * stays open is logged as an error and decided again by the next save or sync run.
     *
     * @return bool whether none stays open
     */
    private function settleLostCreates(Entry $entry, bool $goingAway): bool
    {
        $entryId = $entry->getId();
        if (null === $entryId || !$this->worklogCreateReconciler instanceof WorklogCreateReconciler) {
            return true;
        }

        try {
            $open = $this->worklogCreateReconciler->settle($entryId, $entry, $goingAway);
            foreach ($open as [$attempt, $reason]) {
                $this->logger?->error('Worklog create whose answer may have been lost is not resolved', ['entry' => $entryId, 'issue' => $attempt->issueKey, 'reason' => $reason->message()]);
            }
        } catch (Exception $exception) {
            $this->logger?->error('Worklog create whose answer may have been lost could not be checked', ['entry' => $entryId, 'exception' => $exception]);

            return false;
        }

        return [] === $open;
    }

    private function agentWalltimeStillBooked(Entry $entry, Entry $previousEntry): bool
    {
        return EntrySource::AGENT === $entry->getSource()
            && null !== $previousEntry->getWorklogId();
    }

    /**
     * Deletes the worklog through the pre-save snapshot, whose ticket is the one the
     * worklog lives on, and unlinks the entry once it is gone. A delete that did not
     * happen leaves the link in place so the worklog is not lost track of.
     *
     * The entry's sync state goes first, whatever the delete does: an agent entry is
     * never pushed, so a parked conflict could not be resolved — and resolving it as
     * "remote wins" on the unlinked worklog would delete the entry.
     *
     * @return bool whether the worklog is gone
     */
    private function withdrawWorklog(EntryEvent $entryEvent, Entry $entry, Entry $previousEntry): bool
    {
        $objectManager = $this->managerRegistry->getManager();
        $syncState = $this->managerRegistry->getRepository(WorklogSyncState::class)->findOneBy(['entry' => $entry]);
        if ($syncState instanceof WorklogSyncState) {
            $objectManager->remove($syncState);
            $objectManager->flush();
        }

        if (!$this->deleteWorklog($entryEvent, $previousEntry)) {
            return false;
        }

        $entry->setWorklogId(null);
        $entry->setSyncedToTicketsystem(false);
        $objectManager->flush();

        return true;
    }

    private function withdrawOrSync(EntryEvent $entryEvent, Entry $entry, ?Entry $previousEntry): void
    {
        if ($this->isTicketRemoved($entry, $previousEntry)) {
            $this->withdrawFromRemovedTicket($entryEvent, $entry, $previousEntry);

            return;
        }

        $this->syncWorklog($entryEvent, $entry, $previousEntry);
    }

    /**
     * Whether the save removed the ticket that has the worklog. One linked since the snapshot is another worklog.
     *
     * @phpstan-assert-if-true Entry $previousEntry
     */
    private function isTicketRemoved(Entry $entry, ?Entry $previousEntry): bool
    {
        return $previousEntry instanceof Entry
            && in_array($entry->getTicket(), ['', '0'], true)
            && !in_array($previousEntry->getTicket(), ['', '0'], true)
            && null !== $previousEntry->getWorklogId()
            && $entry->getWorklogId() === $previousEntry->getWorklogId();
    }

    /**
     * Deletes the worklog of a removed ticket through the pre-save snapshot. The ticket stays at the
     * entry until its worklog is deleted: when Jira fails, it goes back, and the next save that removes
     * it tries again. When no ticket system takes the deletion, the answer names what stays there.
     */
    private function withdrawFromRemovedTicket(EntryEvent $entryEvent, Entry $entry, Entry $previousEntry): void
    {
        $worklogId = (int) $previousEntry->getWorklogId();
        $objectManager = $this->managerRegistry->getManager();
        $syncState = $this->managerRegistry->getRepository(WorklogSyncState::class)->findOneBy(['entry' => $entry]);
        $bookedOn = $syncState?->getTicketSystem();
        $reason = WorklogNotBookedReason::WORKLOG_LEFT;
        $failure = 'No ticket system confirmed that the worklog is gone.';
        try {
            if ($this->deleteWorklog($entryEvent, $previousEntry, $bookedOn)) {
                $entry->setWorklogId(null);
                $this->worklogWriteService->storeWithdrawal($entry, $worklogId);
                $reason = null;
            }
        } catch (JiraApiException|JsonException $exception) {
            $failure = $exception->getMessage();
            $reason = $this->giveTicketBack($entry, $previousEntry) ? WorklogNotBookedReason::TICKET_KEPT : $reason;
        }

        if ($reason instanceof WorklogNotBookedReason) {
            $entryEvent->setWorklogFailure($failure);
            $this->logger?->error('JIRA worklog of a removed ticket was not deleted', ['entry' => $entry->getId(), 'worklog' => $worklogId, 'reason' => $reason->value, 'error' => $failure]);
            $ownTicketSystem = $previousEntry->hasInternalJiraTicketOriginalKey() ? null : $previousEntry->getProject()?->getTicketSystem();
            // The worklog of an earlier ticket can still be there; the sync state names that one.
            $issueKey = WorklogNotBookedReason::WORKLOG_LEFT === $reason ? $syncState?->getBasePayload()['issue_key'] ?? null : null;
            $entryEvent->reportWorklogNotBooked(new WorklogNotBooked($entry, $bookedOn ?? $ownTicketSystem, $reason, is_string($issueKey) ? $issueKey : $previousEntry->getTicket()));
        }

        // "Remote wins" on a parked conflict of an entry without a ticket would delete the entry. An entry
        // linked to another worklog meanwhile took that link, and the state is about it.
        if ($syncState instanceof WorklogSyncState && WorklogNotBookedReason::TICKET_KEPT !== $reason && in_array($entry->getWorklogId(), [null, $worklogId], true)) {
            $objectManager->remove($syncState);
        }

        $objectManager->flush();
    }

    /**
     * Puts the entry back on its ticket, with the project and the customer that the ticket belongs to. Not
     * an entry with agent entries (ADR-031): they are on one ticket, and nothing tells which they had.
     *
     * @return bool false also when the entry was changed or held by another write meanwhile, which stays
     */
    private function giveTicketBack(Entry $entry, Entry $previousEntry): bool
    {
        $project = $previousEntry->getProject();
        $customer = $previousEntry->getCustomer();
        if (null !== $entry->getRuleVersion() || $entry->getPairedEntry() instanceof Entry || !$project instanceof Project || !$customer instanceof Customer) {
            return false;
        }

        return EntryVersionGuard::applyUnlessChanged($this->managerRegistry->getManager(), $entry, static function () use ($entry, $previousEntry, $project, $customer): void {
            $entry->setTicket($previousEntry->getTicket())
                ->setInternalJiraTicketOriginalKey($previousEntry->getInternalJiraTicketOriginalKey())
                ->setProject($project)
                ->setCustomer($customer);
        });
    }

    private function shouldAutoSync(Entry $entry, ?Entry $previousEntry = null): bool
    {
        $project = $entry->getProject();
        if (!$project instanceof Project) {
            return false;
        }

        // The Jira client acts on behalf of the entry's user
        if (!$entry->getUser() instanceof User) {
            return false;
        }

        // ADR-025 §7: a Jira worklog is the human labour line. Agent walltime is
        // machine time and is never booked there; its delegated human estimate
        // (source=human) is the entry that syncs.
        if (EntrySource::AGENT === $entry->getSource()) {
            return false;
        }

        // Without a ticket, only the worklog of a ticket that the save removed is left to delete.
        if (in_array($entry->getTicket(), ['', '0'], true)) {
            return $this->isTicketRemoved($entry, $previousEntry);
        }

        // At least one bookable target must exist; the per-system gates in
        // syncWorklog() make the final call.
        return $project->getTicketSystem() instanceof TicketSystem
            || $project->hasInternalJiraProjectKey();
    }

    private function canBookOn(TicketSystem $ticketSystem): bool
    {
        return InternalTicketRemapper::booksWorklogs($ticketSystem);
    }

    private function namesWorklog(Entry $entry): bool
    {
        return null !== $entry->getWorklogId();
    }

    /**
     * An entry without a ticket can name a worklog that was left in Jira. When somebody deleted it there, the
     * entry is unlinked, so that the push books it on its new ticket. The push moves one that is still there.
     */
    private function unlinkDeletedWorklog(JiraOAuthApiService $api, Entry $entry, ?Entry $previousEntry): void
    {
        $worklogId = $previousEntry?->getWorklogId();
        if (null === $worklogId || $entry->getWorklogId() !== $worklogId || !in_array($previousEntry->getTicket(), ['', '0'], true)
            || !$api->canWriteWorklogs() || $api->listsWorklog($worklogId)
        ) {
            return;
        }

        $entry->setWorklogId(null);
        $this->worklogWriteService->storeWithdrawal($entry, $worklogId);
    }

    private function bookWorklog(EntryEvent $entryEvent, Entry $entry, ?Entry $previousEntry, User $user, TicketSystem $ticketSystem): void
    {
        if (in_array($entry->getTicket(), ['', '0'], true)) {
            return;
        }

        $api = $this->jiraApi($user, $ticketSystem);
        $this->unlinkDeletedWorklog($api, $entry, $previousEntry);

        // v4 parity (CrudController::shouldTicketBeDeleted): when the ticket
        // changed, the worklog on the previous ticket is removed; a new one
        // is created below.
        if ($previousEntry instanceof Entry
            && $previousEntry->getTicket() !== $entry->getTicket()
            && $entry->getInternalJiraTicketOriginalKey() !== $entry->getTicket()
            && null !== $previousEntry->getWorklogId()
        ) {
            // false means nothing was attempted (no connection, booking off):
            // the old worklog still exists, so its id must stay linked. Only the
            // withdrawn worklog is unlinked: a link stored since the snapshot (the
            // takeover of a lost create, #1110) names the worklog the entry books.
            $withdrawn = $previousEntry->getWorklogId();
            if ($this->worklogWriteService->delete($api, $previousEntry) && $entry->getWorklogId() === $withdrawn) {
                $entry->setWorklogId(null);
                // Deleted for certain: a worklog that this Jira does not have keeps its id in the
                // snapshot, as it can be on another ticket system.
                if (!$this->namesWorklog($previousEntry)) {
                    $this->worklogWriteService->storeWithdrawal($entry, $withdrawn);
                }
            }
        }

        $outcome = null;
        try {
            $outcome = $this->worklogWriteService->push($api, $entry, $ticketSystem);
        } catch (JiraTicketNotFoundException $jiraTicketNotFoundException) {
            // An answer, not a breakdown (#1251): the user is told, and what else the save has to
            // do on a ticket system goes on.
            $entryEvent->reportWorklogNotBooked(new WorklogNotBooked($entry, $ticketSystem, WorklogNotBookedReason::TICKET_NOT_FOUND));
            $entryEvent->setWorklogFailure($jiraTicketNotFoundException->getMessage());
            $this->logger?->info('Worklog not booked: the ticket system has no such ticket, or the user may not see it', ['entry' => $entry->getId()]);
        }

        if (in_array($outcome, [WriteOutcome::LEASE_LOST, WriteOutcome::REMOTE_MISSING], true)) {
            $entryEvent->reportWorklogNotBooked(new WorklogNotBooked($entry, $ticketSystem, WorklogNotBookedReason::PARKED));
        }

        if (WriteOutcome::LEASE_LOST === $outcome) {
            $this->logger?->info('Worklog push parked as conflict: remote changed since last sync', ['entry' => $entry->getId()]);
        } elseif (WriteOutcome::REMOTE_MISSING === $outcome) {
            $this->logger?->info('Worklog push parked: remote worklog gone (orphaned)', ['entry' => $entry->getId()]);
        } elseif (WriteOutcome::LINKED_ELSEWHERE === $outcome) {
            $this->logger?->info('Worklog push left: the entry was linked to another worklog meanwhile', ['entry' => $entry->getId()]);
        }

        // The push sets the worklog id and the synced flag on the
        // already-persisted entity (and may change sync state rows);
        // flush them or the next sync would create a duplicate worklog.
        $this->managerRegistry->getManager()->flush();
    }
}
