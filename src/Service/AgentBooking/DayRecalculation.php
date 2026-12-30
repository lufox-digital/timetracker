<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Entity\Entry;
use App\Enum\AgentBookingSkip;
use App\Enum\EntrySource;
use App\Event\EntryEvent;
use App\Exception\AgentBookingSkippedException;
use App\Exception\InvalidBookingRuleException;
use App\Service\Tracking\DayClassService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Exception;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_any;
use function array_map;
use function array_merge;
use function array_slice;
use function count;
use function ksort;

/**
 * Applies the booking rule to the agent bookings that a day holds already (ADR-031): the human
 * entries of a unit become the oldest of them.
 */
final readonly class DayRecalculation
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ManagerRegistry $managerRegistry,
        private HumanShareCalculator $humanShareCalculator,
        private AgentUnits $agentUnits,
        private BookingTransaction $bookingTransaction,
        private SentWorklogs $sentWorklogs,
        private DayClassService $dayClassService,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * What the rule makes of the day. It writes nothing and asks no ticket system.
     *
     * @param string $day Y-m-d
     *
     * @throws InvalidBookingRuleException
     */
    public function plan(int $userId, string $day): RecalculatedDay
    {
        $this->entityManager->clear();
        $agentEntries = $this->entityManager->getRepository(Entry::class)->findBy(['user' => $userId, 'day' => new DateTime($day), 'source' => EntrySource::AGENT], ['id' => 'ASC']);
        $skipped = [];
        $humans = [];
        foreach ($agentEntries as $agentEntry) {
            $human = $agentEntry->getPairedEntry();
            if ($human instanceof Entry && EntrySource::HUMAN === $human->getSource()) {
                $humans[(int) $human->getId()] = $human;
            } else {
                $skipped[] = new SkippedEntry(AgentBookingSkip::NO_HUMAN_ENTRY, EntryValues::of($agentEntry));
            }
        }

        ksort($humans);
        $units = [];
        foreach ($humans as $human) {
            $linked = $this->humanShareCalculator->agentEntriesOf($human);
            $reason = $this->reasonToSkip($human, $linked, $userId, $day);
            if ($reason instanceof AgentBookingSkip || [] === $linked) {
                $skipped[] = new SkippedEntry($reason ?? AgentBookingSkip::NO_HUMAN_ENTRY, EntryValues::of($human, $linked));

                continue;
            }

            foreach ($units as $index => $unit) {
                if ($this->humanShareCalculator->areOneUnit($unit[0][0], $unit[0][1], $linked)) {
                    $units[$index][] = [$human, $linked];

                    continue 2;
                }
            }

            $units[] = [[$human, $linked]];
        }

        return new RecalculatedDay(array_map($this->planned(...), $units), $skipped, count($agentEntries));
    }

    /**
     * Carries out a plan. What the ticket system refuses, or what changed since the plan, stays as
     * it is and is listed; a later run goes on from there.
     */
    public function apply(int $userId, RecalculatedDay $plan): RecalculatedDay
    {
        $units = [];
        $failures = [];
        foreach ($plan->units as $unit) {
            if ($unit->needsWork()) {
                [$unit, $failed] = $this->recalculate($userId, $unit);
                $failures = [...$failures, ...$failed];
            }

            $units[] = $unit;
        }

        return new RecalculatedDay($units, $plan->skipped, $plan->agentEntries, $failures);
    }

    /**
     * Every entry of the person on the day with all its columns, as the database holds them.
     *
     * @param string $day Y-m-d
     *
     * @return list<array<string, mixed>>
     */
    public function storedRows(int $userId, string $day): array
    {
        return $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM entries WHERE user_id = ? AND day = ? ORDER BY id', [$userId, $day]);
    }

    /**
     * @param list<Entry> $agentEntries the agent entries that point to $human
     */
    private function reasonToSkip(Entry $human, array $agentEntries, int $userId, string $day): ?AgentBookingSkip
    {
        return match (true) {
            array_any([$human, ...$agentEntries], static fn (Entry $entry): bool => $entry->getUserId() !== $userId || $entry->getDay()->format('Y-m-d') !== $day) => AgentBookingSkip::ELSEWHERE,
            !$this->humanShareCalculator->isUntouched($human) => AgentBookingSkip::CHANGED,
            $this->humanShareCalculator->isParked($human) => AgentBookingSkip::PARKED,
            [] !== $agentEntries && !$this->humanShareCalculator->areTogether($human, $agentEntries) => AgentBookingSkip::SEVERAL_TICKETS,
            default => null,
        };
    }

    /**
     * @param non-empty-list<array{Entry, non-empty-list<Entry>}> $unit the human entries, each with its agent entries
     *
     * @throws InvalidBookingRuleException
     */
    private function planned(array $unit): RecalculatedUnit
    {
        [$human, $agentEntries] = $unit[0];
        $others = array_slice($unit, 1);
        $share = $this->humanShareCalculator->forJoined($human, $agentEntries, $others);
        $old = array_map(static fn (array $pair): EntryValues => EntryValues::of(...$pair), $unit);
        $new = $share->entry;

        return new RecalculatedUnit(
            (string) $agentEntries[0]->getCustomer()?->getName(),
            (string) $agentEntries[0]->getProject()?->getName(),
            $new->ticket,
            $this->humanShareCalculator->windowOf($agentEntries),
            $old,
            new EntryValues((int) $human->getId(), $new->start, $new->end, $share->humanMinutes, $human->getWorklogId(), $new->description, array_merge(...array_map(static fn (EntryValues $values): array => $values->agentEntries, $old))),
            $share->textShortened,
            [] !== $others || !self::holds($human, $share),
            $this->sentWorklogs->misses($human),
        );
    }

    private static function holds(Entry $human, HumanShare $share): bool
    {
        $values = $share->entry;

        return [$values->date, $values->start . ':00', $values->end . ':00', $share->humanMinutes, $values->ticket, $values->extTicket, $values->description, $values->project_id, $values->customer_id, $values->activity_id]
            === [$human->getDay()->format('Y-m-d'), $human->getStart()->format('H:i:s'), $human->getEnd()->format('H:i:s'), $human->getDuration(), $human->getTicket(), (string) $human->getInternalJiraTicketOriginalKey(), $human->getDescription(), $human->getProjectId(), $human->getCustomerId(), $human->getActivityId()];
    }

    /**
     * @return array{RecalculatedUnit, list<SkippedEntry>} the unit after the run, and what had to stay
     */
    private function recalculate(int $userId, RecalculatedUnit $unit): array
    {
        $kept = $unit->old[0];
        $stored = $this->freshEntry($kept->id);
        // The worklog of the entry still has these values when the new ones are sent.
        $sentBefore = $stored instanceof Entry ? clone $stored : null;
        $isChanged = false;
        $isShortened = false;
        $notJoined = [];
        $failures = [];
        foreach (array_slice($unit->old, 1) as $other) {
            try {
                $isShortened = $this->join($userId, $kept->id, $other->id) || $isShortened;
                $isChanged = true;
            } catch (Exception $exception) {
                $notJoined[] = $left = $this->storedValues($other);
                $failures[] = self::failure($exception, $other, $left);
            }
        }

        try {
            [$human, $isWritten] = $this->bookingTransaction->run($userId, fn (): array => $this->calculate($userId, $kept->id));
            $isChanged = $isChanged || $isWritten;
            if ($isChanged || $this->sentWorklogs->misses($human)) {
                $this->send($human, $sentBefore);
            }
        } catch (Exception $exception) {
            $failures[] = self::failure($exception, $kept, $this->storedValues($kept));
        }

        return [$unit->after($this->storedValues($kept), $isShortened, $isChanged, $notJoined), $failures];
    }

    /**
     * Deletes the worklog of a human entry as a deletion in the web UI does. Once it is gone, the
     * agent entries move to the entry that stays, which holds their minutes in the same transaction.
     *
     * @throws Exception when the entry has to stay
     *
     * @return bool whether the joined text is shortened
     */
    private function join(int $userId, int $keptId, int $otherId): bool
    {
        $other = $this->bookingTransaction->run($userId, fn (): Entry => $this->oneUnit($userId, $keptId, $otherId)[2]);
        $hadWorklog = null !== $other->getWorklogId();
        $entryEvent = new EntryEvent($other);
        $this->eventDispatcher->dispatch($entryEvent, EntryEvent::DELETED);
        if (null !== $entryEvent->getWorklogFailure()) {
            throw new AgentBookingSkippedException(AgentBookingSkip::REFUSED, $entryEvent->getWorklogFailure());
        }

        // Null, or the id of a worklog that no ticket system holds any more.
        $worklogId = $other->getWorklogId();
        try {
            return $this->bookingTransaction->run($userId, fn (): bool => $this->take($userId, $keptId, $otherId, $worklogId));
        } catch (Exception $exception) {
            if ($hadWorklog && null === $worklogId) {
                // A later run sends the worklog of an entry of the rule, but none of an entry from before the rule.
                $this->entityManager->getConnection()->executeStatement('UPDATE entries SET rule_version = version WHERE id = ? AND version = ? AND worklog_id IS NULL', [$otherId, $other->getVersion()]);
            }

            throw $exception;
        }
    }

    /**
     * Moves the agent entries of one human entry to the other one and removes it.
     *
     * @param int|null $worklogId the worklog of the entry that goes, as this run left it
     *
     * @throws AgentBookingSkippedException when the entries changed since then
     * @throws InvalidBookingRuleException
     *
     * @return bool whether the joined text is shortened
     */
    private function take(int $userId, int $keptId, int $otherId, ?int $worklogId): bool
    {
        [$human, $agentEntries, $other, $moving] = $this->oneUnit($userId, $keptId, $otherId);
        if ($other->getWorklogId() !== $worklogId) {
            throw self::changedMeanwhile();
        }

        $share = $this->humanShareCalculator->forJoined($human, $agentEntries, [[$other, $moving]]);
        foreach ($moving as $agentEntry) {
            $agentEntry->leaveUnit(null)->joinUnitOf($human);
        }

        $this->entityManager->flush();
        $this->entityManager->remove($other);
        $this->agentUnits->store($human, $share);
        $human->setRuleVersion($human->getVersion());
        $this->dayClassService->recalculate($userId, $share->entry->date);

        return $share->textShortened;
    }

    /**
     * Both human entries with their agent entries as they are stored now.
     *
     * @throws AgentBookingSkippedException when they are no unit any more
     * @throws InvalidBookingRuleException
     *
     * @return array{Entry, non-empty-list<Entry>, Entry, non-empty-list<Entry>}
     */
    private function oneUnit(int $userId, int $keptId, int $otherId): array
    {
        $human = $this->untouched($this->entityManager->find(Entry::class, $keptId));
        $other = $this->untouched($this->entityManager->find(Entry::class, $otherId));
        $agentEntries = $this->humanShareCalculator->agentEntriesOf($human);
        $moving = $this->humanShareCalculator->agentEntriesOf($other);
        $day = $human->getDay()->format('Y-m-d');
        if ([] === $agentEntries || [] === $moving
            || $this->reasonToSkip($human, $agentEntries, $userId, $day) instanceof AgentBookingSkip
            || $this->reasonToSkip($other, $moving, $userId, $day) instanceof AgentBookingSkip
            || !$this->humanShareCalculator->areOneUnit($human, $agentEntries, $moving)
        ) {
            throw self::changedMeanwhile();
        }

        return [$human, $agentEntries, $other, $moving];
    }

    /**
     * @throws InvalidBookingRuleException
     *
     * @return array{Entry, bool} the entry that stays, and whether it got other values
     */
    private function calculate(int $userId, int $keptId): array
    {
        $human = $this->untouched($this->entityManager->find(Entry::class, $keptId));
        $agentEntries = $this->humanShareCalculator->agentEntriesOf($human);
        if ([] === $agentEntries || !$this->humanShareCalculator->areTogether($human, $agentEntries)) {
            throw self::changedMeanwhile();
        }

        $share = $this->humanShareCalculator->forJoined($human, $agentEntries, []);
        $isWritten = $this->agentUnits->store($human, $share);
        $this->dayClassService->recalculate($userId, $share->entry->date);

        return [$human, $isWritten];
    }

    /**
     * Sends the worklog as a save does, through SerialWorklogSender.
     *
     * @throws AgentBookingSkippedException when the ticket system does not hold the values after it
     */
    private function send(Entry $human, ?Entry $sentBefore): void
    {
        $entryEvent = new EntryEvent($human, ['previous' => $sentBefore]);
        $this->eventDispatcher->dispatch($entryEvent, EntryEvent::UPDATED);
        $failure = $entryEvent->getWorklogFailure() ?? match (true) {
            $this->humanShareCalculator->isParked($human) => 'The worklog was changed or deleted in the ticket system, so it is parked for a decision.',
            $this->sentWorklogs->misses($human) => 'The ticket system holds no worklog with the new values.',
            default => null,
        };
        if (null !== $failure) {
            throw new AgentBookingSkippedException(AgentBookingSkip::REFUSED, $failure);
        }
    }

    /**
     * @throws AgentBookingSkippedException when somebody changed or deleted the entry since the plan
     */
    private function untouched(?Entry $human): Entry
    {
        return $human instanceof Entry && $this->humanShareCalculator->isUntouched($human) && !$this->humanShareCalculator->isParked($human)
            ? $human
            : throw self::changedMeanwhile();
    }

    private static function changedMeanwhile(): AgentBookingSkippedException
    {
        return new AgentBookingSkippedException(AgentBookingSkip::FAILED, 'The entries changed during the run.');
    }

    private static function failure(Exception $exception, EntryValues $before, EntryValues $now): SkippedEntry
    {
        $message = $exception->getMessage();
        if (null !== $before->worklogId && null === $now->worklogId) {
            $message .= ' The worklog is deleted already: run the command again, or save the entry in the web UI to book it again.';
        }

        return new SkippedEntry($exception instanceof AgentBookingSkippedException ? $exception->reason : AgentBookingSkip::FAILED, $now, $message);
    }

    /** The entry as it is stored now; a failed write before it closed the entity manager. */
    private function freshEntry(int $entryId): ?Entry
    {
        if (!$this->entityManager->isOpen()) {
            $this->managerRegistry->resetManager();
        }

        $this->entityManager->clear();

        return $this->entityManager->find(Entry::class, $entryId);
    }

    private function storedValues(EntryValues $values): EntryValues
    {
        $entry = $this->freshEntry($values->id);

        return $entry instanceof Entry ? EntryValues::of($entry, $this->humanShareCalculator->agentEntriesOf($entry)) : $values;
    }
}
