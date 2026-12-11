<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Sync;

use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Enum\WorklogField;
use App\ValueObject\Sync\PullResult;
use App\ValueObject\Sync\WorklogSnapshot;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;

use function in_array;
use function is_numeric;
use function mb_substr;
use function sprintf;

/**
 * Applies remote-changed worklog fields to a TT entry (ADR-023 §2 pull/merge).
 * Validation is all-or-nothing: every failable check runs before any mutation.
 *
 * A stored entry is changed only if no one else changed it since it was loaded, and the
 * change is stored at once (#1096). The check and the write run under a lock on the
 * entry's row, so no save can come between them. Stored at once, the pulled content
 * never waits in the unit of work while the caller writes to Jira; a version conflict
 * in a later flush could otherwise take the id Jira returned for that write with it.
 */
class EntryPullApplier
{
    public function __construct(
        private readonly TicketProjectResolver $ticketProjectResolver,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param list<WorklogField> $fields remote-changed fields to apply
     */
    public function apply(Entry $entry, WorklogSnapshot $remote, array $fields, TicketSystem $ticketSystem): PullResult
    {
        $pullIssueKey = in_array(WorklogField::ISSUE_KEY, $fields, true);
        $pullStarted = in_array(WorklogField::STARTED, $fields, true);
        $pullDuration = in_array(WorklogField::DURATION, $fields, true);
        $pullComment = in_array(WorklogField::COMMENT, $fields, true);

        $project = null;
        if ($pullIssueKey) {
            $resolution = $this->ticketProjectResolver->resolve($remote->issueKey, $ticketSystem);
            $project = $resolution->project;
            if (!$project instanceof Project) {
                return new PullResult(false, 'target project unresolved: ' . $resolution->reason);
            }
        }

        $dayBefore = $entry->getDay()->format('Y-m-d');

        // Compute new times before mutating (same setTimestamp idiom as import).
        $newDuration = $pullDuration ? $remote->durationMinutes : $entry->getDuration();
        $start = $pullStarted ? $remote->startedAtUtc() : $this->currentStart($entry);

        $end = (clone $start)->modify(sprintf('+%d minutes', $newDuration));
        if (($pullStarted || $pullDuration) && $end->format('Y-m-d') !== $start->format('Y-m-d')) {
            return new PullResult(false, 'worklog crosses midnight');
        }

        $mutate = fn () => $this->applyFields($entry, $remote, $project, $pullStarted || $pullDuration, $pullComment, $start, $end, $newDuration);
        if (!$this->applyUnlessChangedElsewhere($entry, $mutate)) {
            return new PullResult(false, 'the entry was changed in TimeTracker since it was read; it keeps that change, and the next run compares it with Jira again');
        }

        $dayAfter = $entry->getDay()->format('Y-m-d');

        return new PullResult(true, '', array_values(array_unique([$dayBefore, $dayAfter])));
    }

    private function applyFields(Entry $entry, WorklogSnapshot $remote, ?Project $project, bool $pullTimes, bool $pullComment, DateTime $start, DateTime $end, int $newDuration): void
    {
        if ($project instanceof Project) {
            $this->applyProject($entry, $remote->issueKey, $project);
        }

        if ($pullTimes) {
            $entry->setDay($start->format('Y-m-d'))
                ->setStart($start->format('H:i:s'))
                ->setEnd($end->format('H:i:s'))
                ->setDuration($newDuration);
        }

        if ($pullComment) {
            // $remote->comment is already the decoded description (RemoteWorklogNormalizer).
            $entry->setDescription(mb_substr($remote->comment, 0, Entry::DESCRIPTION_MAX_LENGTH));
        }
    }

    /**
     * Runs $mutate and stores the result, unless the entry's stored version is no longer
     * the one it was loaded with. An entry not stored yet has no version to compare and
     * is only changed.
     *
     * @param callable(): void $mutate
     *
     * @return bool whether the entry was changed
     */
    private function applyUnlessChangedElsewhere(Entry $entry, callable $mutate): bool
    {
        $entryId = $entry->getId();
        if (null === $entryId) {
            $mutate();

            return true;
        }

        return $this->entityManager->wrapInTransaction(function () use ($entry, $entryId, $mutate): bool {
            $stored = $this->entityManager->getConnection()->createQueryBuilder()
                ->select('version')
                ->from('entries')
                ->where('id = :id')
                ->setParameter('id', $entryId)
                ->forUpdate()
                ->fetchOne();
            if (!is_numeric($stored) || (int) $stored !== $entry->getVersion()) {
                return false;
            }

            $mutate();

            return true;
        });
    }

    /**
     * The entry's own day and start time as a timestamp (same setTimestamp idiom as import).
     */
    private function currentStart(Entry $entry): DateTime
    {
        $start = DateTime::createFromInterface($entry->getDay());
        $start->setTime(
            (int) $entry->getStart()->format('H'),
            (int) $entry->getStart()->format('i'),
            (int) $entry->getStart()->format('s'),
        );

        return $start;
    }

    private function applyProject(Entry $entry, string $issueKey, Project $project): void
    {
        $entry->setTicket($issueKey)->setProject($project);
        $customer = $project->getCustomer();
        if ($customer instanceof Customer) {
            $entry->setCustomer($customer);
        }
    }
}
