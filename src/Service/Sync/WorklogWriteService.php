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
use App\Entity\WorklogSyncState;
use App\Enum\EntrySource;
use App\Enum\WorklogCreateAttemptReason;
use App\Enum\WorklogSyncStatus;
use App\Enum\WriteOutcome;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiInvalidResourceException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Exception\Integration\Jira\JiraTicketNotFoundException;
use App\Exception\Integration\Jira\JiraWorklogLeftUnauthorizedException;
use App\Repository\WorklogSyncStateRepository;
use App\Service\Integration\Jira\JiraOAuthApiService;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

use function array_find;
use function in_array;
use function is_int;
use function is_numeric;
use function spl_object_id;
use function sprintf;

/**
 * Lease-checked (read-compare-write) Jira worklog writes (ADR-023 §1). Wraps the legacy
 * write (which owns payload format, guards and id storage) with the CAS protocol and
 * base-state maintenance. The ~seconds window between compare and write is accepted.
 */
class WorklogWriteService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly WorklogSyncStateRepository $worklogSyncStateRepository,
        private readonly RemoteWorklogNormalizer $remoteWorklogNormalizer,
        private readonly ClockInterface $clock,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?WorklogCreateReconciler $worklogCreateReconciler = null,
        private readonly ?WorklogCreateAttempts $worklogCreateAttempts = null,
    ) {
    }

    /**
     * @throws JiraApiException
     * @throws JiraTicketNotFoundException     when Jira has no such ticket; the entry's link is stored by then
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    public function push(JiraOAuthApiService $api, Entry $entry, TicketSystem $ticketSystem, bool $requestPath = true): WriteOutcome
    {
        $ticket = $entry->getTicket();
        if ('' === $ticket || '0' === $ticket || $this->isAgentWalltime($entry)) {
            return WriteOutcome::SKIPPED;
        }

        $worklogId = $entry->getWorklogId();
        if (null === $worklogId || $worklogId <= 0) {
            return $this->written($api, $entry, $ticketSystem, $this->settleLostCreates($api, $entry, $requestPath) ? true : $this->writeAndStoreId($api, $entry));
        }

        $state = $this->worklogSyncStateRepository->findOneBy(['entry' => $entry]);
        $remote = $api->getIssueWorklog($ticket, $worklogId);

        if (!$remote instanceof JiraWorkLog) {
            $moved = $this->moveToTicket($api, $entry, $state, $requestPath);
            if (null !== $moved) {
                return $this->written($api, $entry, $ticketSystem, $moved);
            }

            if ($state instanceof WorklogSyncState) {
                $state->setStatus(WorklogSyncStatus::ORPHANED);
            }

            return WriteOutcome::REMOTE_MISSING;
        }

        if ($state instanceof WorklogSyncState && ($remote->updated ?? '') !== $state->getBaseUpdatedAt()) {
            $state->setStatus(WorklogSyncStatus::CONFLICT);
            $state->setConflictRemotePayload([
                'comment' => $remote->comment,
                'started' => $remote->started,
                'timeSpentSeconds' => $remote->timeSpentSeconds,
                'updated' => $remote->updated,
            ]);

            return WriteOutcome::LEASE_LOST;
        }

        // State missing = pre-ADR entry: bootstrap the base with this first lease-era write.
        return $this->written($api, $entry, $ticketSystem, $this->writeWorklog($api, $entry));
    }

    /**
     * Forced lease-era write (ADR-023 §2 conflict resolution): identical to push() but
     * skips the lease comparison. The legacy write nulls a stale worklogId and re-creates,
     * so this also covers orphaned recreation.
     *
     * @throws JiraApiException
     * @throws JiraTicketNotFoundException     when Jira has no such ticket; the entry's link is stored by then
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    public function forcePush(JiraOAuthApiService $api, Entry $entry, TicketSystem $ticketSystem): WriteOutcome
    {
        $ticket = $entry->getTicket();
        if ('' === $ticket || '0' === $ticket || $this->isAgentWalltime($entry)) {
            return WriteOutcome::SKIPPED;
        }

        return $this->written($api, $entry, $ticketSystem, $this->settleLostCreates($api, $entry, true) ? true : $this->writeAndStoreId($api, $entry));
    }

    /**
     * Decides the entry's earlier creates whose answer may have been lost (#1110) before a
     * create: while one is open, Jira may already hold the entry's worklog, so nothing is
     * booked.
     *
     * @throws JiraApiException when a create stays open (409), or Jira refuses the token
     * @throws JsonException    when a response body is not JSON
     *
     * @return bool whether the entry took over the worklog of such a create, with its current
     *              values written to it
     */
    private function settleLostCreates(JiraOAuthApiService $api, Entry $entry, bool $requestPath): bool
    {
        $entryId = $entry->getId();
        if (null === $entryId || !$this->worklogCreateReconciler instanceof WorklogCreateReconciler) {
            return false;
        }

        $loadedLink = $entry->getWorklogId();
        $open = $this->worklogCreateReconciler->settle($entryId, $entry, false, $requestPath, $api->getUserId());
        if ([] !== $open) {
            // A create another request is busy with clears up by itself; one left open for
            // another reason is named first, as it needs a person, then one nobody works on (one
            // waiting out a lost answer, or whose lease ran out), which a sync run reports too
            // (#1144, #1154).
            $named = array_find($open, static fn (array $left): bool => WorklogCreateAttemptReason::BUSY !== $left[1])
                ?? array_find($open, fn (array $left): bool => !($this->worklogCreateAttempts?->isWorkedOnNow($left[0]->id) ?? true))
                ?? $open[0];
            [$attempt, $reason] = $named;

            throw WorklogCreateReconciler::notBooked($entryId, $attempt, $reason);
        }

        return $entry->getWorklogId() !== $loadedLink && null !== $entry->getWorklogId();
    }

    /**
     * The outcome of a write: the base is refreshed for the worklog the entry names,
     * never for one another request unlinked it from meanwhile.
     *
     * @param JiraWorkLog|bool $linked see writeWorklog()
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     */
    private function written(JiraOAuthApiService $api, Entry $entry, TicketSystem $ticketSystem, JiraWorkLog|bool $linked): WriteOutcome
    {
        if (false === $linked) {
            return WriteOutcome::LINKED_ELSEWHERE;
        }

        $this->refreshBase($api, $entry, $ticketSystem, $linked instanceof JiraWorkLog ? $linked : null);

        return WriteOutcome::WRITTEN;
    }

    /**
     * #941: the entry's worklog is not on its ticket. When it still sits on another issue
     * of this Jira (a ticket change whose delete on the old issue never ran), it is
     * deleted there and booked anew on the ticket. Only the entry's own worklog moves
     * (JiraOAuthApiService::findEntryWorklog), only while its lease holds (changed in
     * Jira since the base, it stays parked for a human, ADR-023 §1; without a base, as
     * for a pre-ADR entry, there is no lease to check), and only when this user writes
     * worklogs to this Jira at all, or the write after the delete would book nothing.
     *
     * A lookup that fails says nothing about the worklog. A save passes the failure on, so its
     * answer names it and the next save looks again; a sync run parks the entry.
     *
     * Every path that cannot finish before the delete keeps the worklog id. Pending changes
     * are flushed before the delete, so a failing flush surfaces while the old id still
     * holds. After the delete the old id names nothing: it is cleared and flushed before the new write, so
     * when that write fails the stored entry has no id and the next save or sync books it
     * anew instead of parking the deleted id as orphaned.
     *
     * @throws JiraApiException                when the delete or the new write fails, or the lookup of a save
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     *
     * @return JiraWorkLog|bool|null null when the worklog was not moved; otherwise as writeWorklog()
     */
    private function moveToTicket(JiraOAuthApiService $api, Entry $entry, ?WorklogSyncState $state, bool $requestPath): JiraWorkLog|bool|null
    {
        $worklogId = (int) $entry->getWorklogId();
        if (!$api->canWriteWorklogs()) {
            return null;
        }

        try {
            $found = $api->findEntryWorklog($entry);
        } catch (JiraApiUnauthorizedException $jiraApiUnauthorizedException) {
            // A refused token is not a missing worklog: the caller asks for a reconnect.
            throw $jiraApiUnauthorizedException;
        } catch (JiraApiException|JsonException $exception) {
            if ($requestPath) {
                throw $exception;
            }

            $this->logger?->error('Worklog lookup failed; worklog stays parked as missing', ['entry' => $entry->getId(), 'worklog' => $worklogId, 'exception' => $exception]);

            return null;
        }

        if (!$found instanceof JiraWorkLog
            || ($state instanceof WorklogSyncState && ($found->updated ?? '') !== $state->getBaseUpdatedAt())
            || !$api->doesTicketExist($entry->getTicket())
        ) {
            return null;
        }

        // Store what is pending first: a failing flush must surface while the old id
        // still names a worklog, not between the delete and the new write.
        $this->entityManager->flush();
        $synced = $entry->getSyncedToTicketsystem();
        $api->deleteIssueWorklog((string) $found->issueId, $worklogId);
        $entry->setWorklogId(null);
        $cleared = $this->storeLink($entry, $worklogId, $synced);
        $this->entityManager->flush();
        // Linked elsewhere meanwhile: the entry names that worklog, none is booked.
        $linked = $cleared ? $this->writeAndStoreId($api, $entry) : false;
        $this->logger?->info('Worklog moved to the entry\'s ticket', ['entry' => $entry->getId(), 'worklog' => $worklogId, 'fromIssueId' => $found->issueId]);

        return $linked;
    }

    /**
     * Writes the worklog and stores the id Jira returned at once. A base read that
     * follows can fail; without this flush the save path never reaches its own flush,
     * the new id is lost, and the next save creates a second worklog.
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     *
     * @return JiraWorkLog|bool see writeWorklog()
     */
    private function writeAndStoreId(JiraOAuthApiService $api, Entry $entry): JiraWorkLog|bool
    {
        $linked = $this->writeWorklog($api, $entry);
        $this->entityManager->flush();

        return $linked;
    }

    /**
     * The legacy write sets the worklog id Jira returned, which can be a new one: it books
     * anew when the stored id names a worklog Jira no longer has.
     *
     * When another request linked the entry meanwhile, the entry keeps that link, and a
     * worklog this write booked is deleted again, or Jira holds the time twice.
     *
     * A ticket Jira does not have books nothing (#1251). The row keeps the worklog it names: the
     * caller clears the id in memory also when this Jira only did not find the worklog, which can
     * then be on the Jira of the project before. One that was deleted is out of the row already
     * (storeWithdrawal()). An entry without a worklog must not count as sent, or no later push
     * takes it up.
     *
     * @throws JiraApiException            when the write fails, or a worklog it booked for an entry
     *                                     linked elsewhere cannot be deleted again
     * @throws JiraTicketNotFoundException when Jira has no such ticket and the entry was not
     *                                     linked elsewhere meanwhile
     * @throws JsonException               when a response body is not JSON
     *
     * @return JiraWorkLog|bool false when the entry does not name the written worklog, true when nothing was
     *                          sent, otherwise the worklog as Jira answered to an update; of a new one only
     *                          the id, as the answer to a create can hold a time of the change that differs
     *                          from the stored one (milliseconds, on a Jira Server with MySQL)
     */
    private function writeWorklog(JiraOAuthApiService $api, Entry $entry): JiraWorkLog|bool
    {
        $worklogId = $entry->getWorklogId();
        $synced = $entry->getSyncedToTicketsystem();
        $ticket = $entry->getTicket();
        $ticketNotFound = null;
        $answer = null;
        try {
            $answer = $api->updateEntryJiraWorkLog($entry);
        } catch (JiraTicketNotFoundException $jiraTicketNotFoundException) {
            $ticketNotFound = $jiraTicketNotFoundException;
            [$rowWorklogId, $rowSynced] = $this->loadedLink($entry, $worklogId, $synced);
            $worklogId ??= $rowWorklogId;
            $entry->setWorklogId($worklogId);
            $entry->setSyncedToTicketsystem($rowSynced && null !== $worklogId);
        }

        $writtenId = $entry->getWorklogId();
        if ($this->storeLink($entry, $worklogId, $synced)) {
            if ($ticketNotFound instanceof JiraTicketNotFoundException) {
                throw $ticketNotFound;
            }

            if (!$answer instanceof JiraWorkLog) {
                return true;
            }

            return $writtenId === $worklogId ? $answer : new JiraWorkLog(id: $writtenId);
        }

        if (null !== $writtenId && $writtenId !== $worklogId) {
            $this->deleteUnlinked($api, $entry, $ticket, $writtenId);
        }

        return false;
    }

    /**
     * @throws JiraApiException when Jira does not delete the worklog
     */
    private function deleteUnlinked(JiraOAuthApiService $api, Entry $entry, string $ticket, int $worklogId): void
    {
        try {
            $api->deleteIssueWorklog($ticket, $worklogId);
        } catch (JiraApiUnauthorizedException $jiraApiUnauthorizedException) {
            // The run stops for the reconnect, and its failure item keeps no message
            // (it can hold the authorize URL): the worklog left in Jira is named by
            // the exception, for the run report, and here.
            $this->logger?->error('Worklog booked for an entry linked elsewhere meanwhile not deleted: Jira refused the token; remove it in Jira', ['entry' => $entry->getId(), 'issue' => $ticket, 'worklog' => $worklogId]);

            throw new JiraWorklogLeftUnauthorizedException($ticket, $worklogId, $jiraApiUnauthorizedException);
        } catch (JiraApiException|JsonException $exception) {
            throw new JiraApiException(sprintf('Entry %d was linked to another worklog during the push; worklog %d it booked on %s could not be deleted, remove it in Jira.', (int) $entry->getId(), $worklogId, $ticket), $this->cleanupFailureCode($exception), null, $exception);
        }

        if (null !== $entry->getId()) {
            $this->worklogCreateAttempts?->deleteAnswered($entry->getId(), $worklogId);
        }

        $this->logger?->warning('Worklog booked for an entry linked elsewhere meanwhile deleted again', ['entry' => $entry->getId(), 'worklog' => $worklogId]);
    }

    /**
     * The code of a failed delete of a worklog booked for an entry linked elsewhere.
     * Jira refusing this worklog is an error of this entry (409). A failure every
     * further call would meet too (rate limiting, Jira failing, no answer at all)
     * keeps its code, so a sync run stops on it as on any other write.
     */
    private function cleanupFailureCode(JiraApiException|JsonException $exception): int
    {
        $code = $exception instanceof JiraApiException ? (int) $exception->getCode() : 409;

        return $code < 400 || $code >= 500 || 429 === $code ? $code : 409;
    }

    /**
     * Stores the entry's link to its worklog in the database at once, outside the flush.
     * The flush carries every pending change of the caller; one refused there (another
     * writer moved an entry's version, #1096) must not take the id of a worklog that
     * now exists in Jira down with it, or the next sync books the entry a second time
     * and imports the first worklog as a new entry. The link is no entry content, so no
     * version check applies to it.
     *
     * Only a link the Jira call changed is stored, and only over the link this request
     * loaded (#1118): another request may have linked the entry to a newer worklog
     * meanwhile, which a loaded link must not replace. The entry then takes the stored
     * link. The flush does not write the link either, for the same reason. A link
     * the Jira call kept is checked against the row as well: the write was then not
     * the entry's own either, and its worklog must not become the entry's base.
     *
     * @return bool whether the row holds the entry's link; false when the entry was
     *              linked elsewhere and now carries that link
     */
    private function storeLink(Entry $entry, ?int $capturedWorklogId, bool $capturedSynced): bool
    {
        $entryId = $entry->getId();
        $worklogId = $entry->getWorklogId();
        $synced = $entry->getSyncedToTicketsystem();
        [$loadedWorklogId, $loadedSynced] = $this->loadedLink($entry, $capturedWorklogId, $capturedSynced);
        if (null === $entryId) {
            return true;
        }

        $connection = $this->entityManager->getConnection();
        if ($worklogId === $loadedWorklogId && $synced === $loadedSynced) {
            // Nothing to write, but the row may have been linked elsewhere meanwhile:
            // the write then was not the entry's own either.
            return $this->holdsLinkResolvingItsCreate($connection, $entry, $entryId);
        }

        // The create that booked this worklog is done once its link is stored (#1110): its
        // outbox row goes in the same transaction.
        $stored = $connection->transactional(function (Connection $connection) use ($worklogId, $synced, $entryId, $loadedWorklogId): int {
            $stored = (int) $connection->executeStatement(
                'UPDATE entries SET worklog_id = ?, synced_to_ticketsystem = ? WHERE id = ? AND worklog_id <=> ?',
                [$worklogId, $synced, $entryId, $loadedWorklogId],
                [ParameterType::INTEGER, ParameterType::BOOLEAN, ParameterType::INTEGER, ParameterType::INTEGER],
            );
            if ($stored > 0 && null !== $worklogId) {
                $this->worklogCreateAttempts?->deleteAnswered($entryId, $worklogId);
            }

            return $stored;
        });
        // No row matched, or the row held these values already.
        if (0 === $stored && !$this->holdsLinkResolvingItsCreate($connection, $entry, $entryId)) {
            return false;
        }

        $this->markStored($entry, $worklogId, $synced);

        return true;
    }

    /**
     * holdsLink(), and a create whose worklog the row holds is done (#1110).
     */
    private function holdsLinkResolvingItsCreate(Connection $connection, Entry $entry, int $entryId): bool
    {
        $worklogId = $entry->getWorklogId();
        $holds = $this->holdsLink($connection, $entry, $entryId);
        if (null !== $worklogId && $entry->getWorklogId() === $worklogId) {
            $this->worklogCreateAttempts?->deleteAnswered($entryId, $worklogId);
        }

        return $holds;
    }

    /**
     * Whether the row holds the entry's link. When it holds another, the entry was
     * linked elsewhere meanwhile and takes the stored link.
     */
    private function holdsLink(Connection $connection, Entry $entry, int $entryId): bool
    {
        $worklogId = $entry->getWorklogId();
        $synced = $entry->getSyncedToTicketsystem();
        $row = $connection->fetchAssociative('SELECT worklog_id, synced_to_ticketsystem FROM entries WHERE id = ?', [$entryId]);
        $storedId = is_numeric($row['worklog_id'] ?? null) ? (int) $row['worklog_id'] : null;
        $storedSynced = (bool) ($row['synced_to_ticketsystem'] ?? false);
        if ($storedId === $worklogId && $storedSynced === $synced) {
            return true;
        }

        $this->logger?->warning('Worklog link not stored: the entry was linked elsewhere meanwhile', ['entry' => $entryId, 'worklog' => $worklogId, 'stored' => $storedId]);
        $entry->setWorklogId($storedId);
        $entry->setSyncedToTicketsystem($storedSynced);
        $this->markStored($entry, $storedId, $storedSynced);

        return false;
    }

    /** The unit of work takes the link as the row's state, so the flush does not write it. */
    private function markStored(Entry $entry, ?int $worklogId, bool $synced): void
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();
        if ($unitOfWork->isInIdentityMap($entry)) {
            $unitOfWork->setOriginalEntityProperty(spl_object_id($entry), 'worklogId', $worklogId);
            $unitOfWork->setOriginalEntityProperty(spl_object_id($entry), 'syncedToTicketsystem', $synced);
        }
    }

    /**
     * The link the entry's row holds as far as this request knows: as loaded, or as
     * this request last stored it (the unit of work's original data). Not the
     * entity's own value before the Jira call: callers clear it in memory without
     * storing it (the delete before a ticket change books anew), and a guard on that
     * value would miss the row. An entity the unit of work does not manage has only
     * the captured value.
     *
     * @return array{?int, bool}
     */
    private function loadedLink(Entry $entry, ?int $capturedWorklogId, bool $capturedSynced): array
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();
        if (!$unitOfWork->isInIdentityMap($entry)) {
            return [$capturedWorklogId, $capturedSynced];
        }

        $original = $unitOfWork->getOriginalEntityData($entry);
        $worklogId = $original['worklogId'] ?? null;

        return [is_int($worklogId) ? $worklogId : null, (bool) ($original['syncedToTicketsystem'] ?? false)];
    }

    /**
     * ADR-025 §7: a ticket-system worklog is the human labour line; agent walltime is
     * never written there, whichever caller asks.
     */
    private function isAgentWalltime(Entry $entry): bool
    {
        return EntrySource::AGENT === $entry->getSource();
    }

    /**
     * Stores that the entry's worklog is deleted, before a new one is booked. When that booking fails,
     * the row then names no worklog, so the next save books the entry instead of parking the deleted
     * worklog as orphaned. An entry linked to another worklog meanwhile takes that link.
     *
     * @param Entry $entry without the id of the deleted worklog
     */
    public function storeWithdrawal(Entry $entry, int $deletedWorklogId): void
    {
        $synced = $entry->getSyncedToTicketsystem();
        $entry->setSyncedToTicketsystem(false);
        $this->storeLink($entry, $deletedWorklogId, $synced);
    }

    /**
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     *
     * @return bool whether Jira confirmed the worklog is gone (deleted, or not found)
     */
    public function delete(JiraOAuthApiService $api, Entry $entry): bool
    {
        return $api->deleteEntryJiraWorkLog($entry);
    }

    /**
     * Stores the worklog as Jira holds it after the write: the next push compares with it. The
     * answer to an update says so itself; Jira is read only when the answer does not.
     *
     * @param JiraWorkLog|null $answer null when this push wrote nothing: nothing was sent, or the entry took
     *                                 over the worklog of a lost create, which has its base already
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     */
    private function refreshBase(JiraOAuthApiService $api, Entry $entry, TicketSystem $ticketSystem, ?JiraWorkLog $answer): void
    {
        $worklogId = $entry->getWorklogId();
        if (null === $worklogId || $worklogId <= 0) {
            return;
        }

        $fresh = $answer instanceof JiraWorkLog && !in_array($answer->started, [null, ''], true) && !in_array($answer->updated, [null, ''], true)
            ? $answer
            : $this->readWritten($api, $entry, $worklogId, $answer instanceof JiraWorkLog);
        if (!$fresh instanceof JiraWorkLog) {
            return;
        }

        $state = $this->worklogSyncStateRepository->findOneBy(['entry' => $entry]);
        if (!$state instanceof WorklogSyncState) {
            $state = new WorklogSyncState()->setEntry($entry);
            $this->entityManager->persist($state);
        }

        // The state names the Jira the worklog was just written on, also when an earlier write
        // put it on another one (a mirrored entry first synced on its own Jira): the linked-entry
        // lookups trust it (#1135).
        $state->setTicketSystem($ticketSystem)
            ->setStatus(WorklogSyncStatus::IN_SYNC)
            ->setBasePayload($this->remoteWorklogNormalizer->normalize($fresh, $entry->getTicket())->toArray())
            ->setBaseUpdatedAt($fresh->updated ?? '')
            ->setConflictRemotePayload(null)
            ->setLastSyncedAt(DateTimeImmutable::createFromInterface($this->clock->now()));
    }

    /**
     * Reads the worklog of the entry. When that fails after a write, the base from before the write
     * goes: with it, the next push would take this write for an edit in Jira and park the entry.
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     */
    private function readWritten(JiraOAuthApiService $api, Entry $entry, int $worklogId, bool $written): ?JiraWorkLog
    {
        try {
            return $api->getIssueWorklog($entry->getTicket(), $worklogId);
        } catch (JiraApiException|JsonException $exception) {
            $state = $written ? $this->worklogSyncStateRepository->findOneBy(['entry' => $entry]) : null;
            if ($state instanceof WorklogSyncState) {
                $this->entityManager->remove($state);
                $this->entityManager->flush();
            }

            throw $exception;
        }
    }
}
