<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service;

use App\Dto\EntrySaveDto;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Repository\EntryRepository;
use App\Repository\ProjectRepository;
use DateTimeInterface;
use InvalidArgumentException;

use function array_intersect;
use function explode;
use function in_array;
use function intdiv;
use function preg_match;
use function sprintf;
use function strtoupper;
use function trim;

/**
 * Builds a merged EntrySaveDto for a PARTIAL update of an existing entry
 * (ADR-022 Phase 4): every field the caller omits keeps the entry's current
 * value, so an agent can change one thing ("set the description") without
 * blanking the rest. Shared by the update_entry MCP tool and PATCH
 * /api/v2/entries/{id}; both hand the DTO to SaveEntryAction, which enforces
 * ownership and does the actual persistence + Jira sync.
 *
 * Scoped to the caller's own entries: a foreign or unknown id yields null so
 * the caller answers "not found" (SaveEntryAction would also refuse, but this
 * keeps the not-found path explicit and leak-free).
 *
 * Lives in App\Service (no controller dependency — architecture rule): it only
 * reads the entry and produces the DTO; the caller invokes the controller.
 */
final readonly class EntryUpdateService
{
    private const int MINUTES_PER_DAY = 24 * 60;

    public function __construct(
        private EntryRepository $entryRepository,
        private ProjectRepository $projectRepository,
    ) {
    }

    /**
     * @param int|null    $projectId       new project id, or null to keep
     * @param int|null    $activityId      new activity id, or null to keep
     * @param string|null $ticket          new ticket, or null to keep
     * @param string|null $description     new description, or null to keep
     * @param string|null $date            new date Y-m-d, or null to keep
     * @param int|null    $durationMinutes recompute end from start + duration
     * @param string|null $start           new start H:i, or null to keep
     * @param string|null $end             new end H:i, or null to keep
     * @param bool        $durationMustFit refuse a duration that does not fit the end beside it, counted
     *                                     from the given or the current start
     *
     * @throws InvalidArgumentException on a malformed time, an overrun day, a new
     *                                  time that leaves less than a minute, or a
     *                                  duration that does not fit
     */
    public function mergedDto(
        int $entryId,
        int $userId,
        ?int $projectId = null,
        ?int $activityId = null,
        ?string $ticket = null,
        ?string $description = null,
        ?string $date = null,
        ?int $durationMinutes = null,
        ?string $start = null,
        ?string $end = null,
        bool $durationMustFit = false,
    ): ?EntrySaveDto {
        $entry = $this->entryRepository->find($entryId);
        if (!$entry instanceof Entry || $entry->getUserId() !== $userId) {
            return null;
        }

        [$start, $end, $durationMinutes] = $this->changedTimes($entry, $start, $end, $durationMinutes, $durationMustFit);
        [$startTime, $endTime] = $this->resolveTimes($entry, $start, $end, $durationMinutes);

        $customerId = $this->customerIdFor($projectId, $entry);

        $newTicket = null !== $ticket ? strtoupper(trim($ticket)) : $entry->getTicket();

        $entrySaveDto = new EntrySaveDto(
            id: $entryId,
            date: $date ?? $entry->getDay()->format('Y-m-d'),
            start: $startTime,
            end: $endTime,
            ticket: $newTicket,
            description: $description ?? $entry->getDescription(),
            project_id: $projectId ?? $entry->getProjectId(),
            customer_id: $customerId,
            activity_id: $activityId ?? $entry->getActivityId(),
            // SaveEntryAction writes extTicket on every save, so it must carry
            // the stored external key of a mirrored entry; a different ticket
            // ends the mirror relation and drops it (#1033). A caller that
            // repeats the current ticket has not changed it.
            extTicket: $newTicket === $entry->getTicket() ? (string) $entry->getInternalJiraTicketOriginalKey() : '',
            keepsDuration: null === $start && null === $end && null === $durationMinutes,
        );

        // The seconds of a kept time can leave less than a minute to the new
        // one. The entry would count 0 minutes, and the sync deletes the
        // worklog of such an entry.
        if ((null === $start) !== (null === $end) && $this->isShorterThanAMinute($entrySaveDto)) {
            throw new InvalidArgumentException(sprintf('The entry would be shorter than one minute, because it keeps its %s of %s; pass explicit start and end.', null === $start ? 'start' : 'end', null === $start ? $startTime : $endTime));
        }

        return $entrySaveDto;
    }

    /**
     * The given times and duration, with null for one that has not changed.
     *
     * @throws InvalidArgumentException when the duration must fit the end beside it and does not
     *
     * @return array{?string, ?string, ?int} start, end and duration
     */
    private function changedTimes(Entry $entry, ?string $start, ?string $end, ?int $durationMinutes, bool $durationMustFit): array
    {
        if ($durationMustFit && null !== $durationMinutes && null !== $end) {
            // The client sends back what it read, so none of the values has changed.
            if ($durationMinutes === $entry->getDuration() && $this->isShown($end, $entry->getEnd()) && null === $this->unlessShown($start, $entry->getStart())) {
                return [null, null, null];
            }

            if (!$this->fits($durationMinutes, $start ?? $entry->getStart()->format('H:i:s'), $end)) {
                throw new InvalidArgumentException('duration_minutes does not fit start and end. Leave out duration_minutes to set the times, or leave out end to set the duration.');
            }

            // Beside a kept start the duration would set the end again, with the seconds of the start.
            return [$start, $end, null === $start ? null : $durationMinutes];
        }

        // A client reads the times without their seconds, so one time that it
        // sends back as it read it has not changed. A pair is stored as sent.
        if (null === $start || null === $end) {
            return [$this->unlessShown($start, $entry->getStart()), $this->unlessShown($end, $entry->getEnd()), $durationMinutes];
        }

        return [$start, $end, $durationMinutes];
    }

    /**
     * Whether the save would count this duration for the two times. Times that are
     * no times or in the wrong order pass, because the save reports them. It takes
     * an empty time or "0" as not sent and keeps the stored one, so these do not fit.
     */
    private function fits(int $durationMinutes, string $start, string $end): bool
    {
        $times = new EntrySaveDto(start: trim($start), end: trim($end));
        if ([] !== array_intersect(['', '0'], [$times->start, $times->end])) {
            return false;
        }

        $startTime = $times->getStartAsDateTime();
        $endTime = $times->getEndAsDateTime();
        if (!$startTime instanceof DateTimeInterface || !$endTime instanceof DateTimeInterface || $startTime >= $endTime) {
            return true;
        }

        return Entry::minutesBetween($startTime, $endTime) === $durationMinutes;
    }

    /**
     * The time, or null when it is the stored one as the API shows it.
     */
    private function unlessShown(?string $time, DateTimeInterface $stored): ?string
    {
        return null !== $time && $this->isShown($time, $stored) ? null : $time;
    }

    /**
     * Whether the time is the stored one as the API shows it, also with one digit for the hour.
     */
    private function isShown(string $time, DateTimeInterface $stored): bool
    {
        return in_array(trim($time), [$stored->format('H:i'), $stored->format('G:i')], true);
    }

    /**
     * Whether SaveEntryAction would count 0 minutes. It refuses a start that is
     * not before the end itself.
     */
    private function isShorterThanAMinute(EntrySaveDto $entrySaveDto): bool
    {
        $start = $entrySaveDto->getStartAsDateTime();
        $end = $entrySaveDto->getEndAsDateTime();
        if (!$start instanceof DateTimeInterface || !$end instanceof DateTimeInterface || $start >= $end) {
            return false;
        }

        return 0 === Entry::minutesBetween($start, $end);
    }

    /**
     * The customer the saved entry gets: a new project brings its own (#1084),
     * otherwise the entry keeps its current one. A global project is offered
     * under every customer (ProjectRepository), so it keeps the entry's
     * customer when one is set, as v4 did. SaveEntryAction derives nothing — a
     * missing customer is a 400 there — so this must be sent.
     *
     * An entry without a customer (an imported worklog on a project without
     * one) reports 0 from Entry::getCustomerId(), which SaveEntryAction
     * refuses; such an entry takes the customer of its new or current project.
     * Where no customer can be found (an unknown project id, or a project
     * without a customer) the current value is sent and SaveEntryAction
     * reports the problem.
     */
    private function customerIdFor(?int $projectId, Entry $entry): ?int
    {
        $current = $entry->getCustomerId();
        $hasCustomer = null !== $current && $current > 0;
        if (null === $projectId && $hasCustomer) {
            return $current;
        }

        $project = null === $projectId ? $entry->getProject() : $this->projectRepository->find($projectId);
        if ($project instanceof Project && $project->getGlobal() && $hasCustomer) {
            return $current;
        }

        $customer = $project instanceof Project ? $project->getCustomer() : null;

        return $customer instanceof Customer ? $customer->getId() : $current;
    }

    /**
     * Resolve the new start/end, keeping the entry's current times unless the
     * caller overrides them. An explicit start+end pair wins (same precedence
     * as log_time); otherwise a duration re-derives the end from the (new or
     * current) start; otherwise the current times are kept, with the seconds
     * that a worklog of the ticket system can have.
     *
     * @throws InvalidArgumentException on a malformed time or a day overrun
     *
     * @return array{0: string, 1: string} [start, end], a kept time as "H:i:s"
     */
    private function resolveTimes(Entry $entry, ?string $start, ?string $end, ?int $durationMinutes): array
    {
        $currentStart = $entry->getStart()->format('H:i:s');
        $currentEnd = $entry->getEnd()->format('H:i:s');

        // Guarded here (not only via DTO constraints): the MCP path calls this
        // service without a validated request DTO, and silently ignoring a
        // non-positive duration would masquerade as "kept the times".
        if (null !== $durationMinutes && $durationMinutes <= 0) {
            throw new InvalidArgumentException('durationMinutes must be positive.');
        }

        // Precedence matches log_time: an explicit start+end pair wins over a
        // duration, so callers providing both forms get deterministic behavior.
        if (null !== $start && null !== $end) {
            return [trim($start), trim($end)];
        }

        if (null !== $durationMinutes) {
            $startTime = null !== $start ? trim($start) : $currentStart;
            $endMinutes = $this->minutesOfDay($startTime) + $durationMinutes;
            if ($endMinutes >= self::MINUTES_PER_DAY) {
                throw new InvalidArgumentException('The duration runs past midnight from the given start; pass explicit start and end, or split it across days.');
            }

            // The end has the seconds of the start, so the time between them is the duration.
            return [$startTime, sprintf('%02d:%02d:%s', intdiv($endMinutes, 60), $endMinutes % 60, explode(':', $startTime)[2] ?? '00')];
        }

        return [
            null !== $start ? trim($start) : $currentStart,
            null !== $end ? trim($end) : $currentEnd,
        ];
    }

    /**
     * @throws InvalidArgumentException when $time is not a valid HH:MM[:SS] clock value
     */
    private function minutesOfDay(string $time): int
    {
        if (1 !== preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim($time), $matches)) {
            throw new InvalidArgumentException(sprintf('Invalid start time "%s"; use HH:MM.', $time));
        }

        $hours = (int) $matches[1];
        $minutes = (int) $matches[2];
        if ($hours > 23 || $minutes > 59) {
            throw new InvalidArgumentException(sprintf('Invalid start time "%s"; use HH:MM.', $time));
        }

        return ($hours * 60) + $minutes;
    }
}
