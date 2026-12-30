<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Dto\EntrySaveDto;
use App\Entity\Entry;
use App\Enum\EntrySource;
use App\Enum\WorklogSyncStatus;
use App\Exception\InvalidBookingRuleException;
use App\Service\ClockInterface;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;

use function array_all;
use function array_map;
use function array_search;
use function array_sum;
use function array_values;
use function explode;
use function in_array;
use function intdiv;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function min;
use function sprintf;
use function usort;

/**
 * Finds the human entry an agent booking belongs to and calculates what it has to hold (ADR-031).
 * It saves nothing; it has to run in the transaction that holds the lock on the person.
 */
final readonly class HumanShareCalculator
{
    private const int LAST_MINUTE_OF_DAY = 24 * 60 - 1;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private BookingRule $bookingRule,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param Entry                                                         $agentEntry  the stored agent entry of the booking, not linked yet
     * @param array{prompts?: int, reviews?: int, interventions?: int}|null $touchpoints
     *
     * @throws InvalidBookingRuleException
     */
    public function forAgentEntry(Entry $agentEntry, ?array $touchpoints): HumanShare
    {
        $dayIsClosed = $this->isClosed($agentEntry);
        $human = $dayIsClosed ? null : $this->humanEntryOf($agentEntry);
        $earlier = $human instanceof Entry ? $this->agentEntriesOf($human) : [];

        $text = JoinedText::of($human?->getDescription() ?? '', '', Entry::DESCRIPTION_MAX_LENGTH)
            ->with([$agentEntry->getDescription()], self::textsOf($earlier), Entry::DESCRIPTION_MAX_LENGTH);

        return $this->share($human, [...$earlier, $agentEntry], $agentEntry, $text, self::sum($human?->getTouchpoints(), $touchpoints), $dayIsClosed);
    }

    /**
     * What the human entry of a unit has to hold after a change of its agent entries. It is on the
     * day, customer, project and ticket of $place: its own, or those of the agent entry it follows.
     *
     * @param non-empty-list<Entry> $agentEntries all agent entries of the unit now
     *
     * @throws InvalidBookingRuleException
     */
    public function forUnit(Entry $human, array $agentEntries, Entry $place, JoinedText $text): HumanShare
    {
        return $this->share($human, $agentEntries, $place, $text, $human->getTouchpoints(), $this->isClosed($place));
    }

    /**
     * What a human entry has to hold after it took over the agent entries of the others, or by its
     * own ones without others. It is where its first agent entry is.
     *
     * @param non-empty-list<Entry>                     $agentEntries the agent entries of $human
     * @param list<array{Entry, non-empty-list<Entry>}> $others       the other human entries of the unit, each with its agent entries
     *
     * @throws InvalidBookingRuleException
     */
    public function forJoined(Entry $human, array $agentEntries, array $others): HumanShare
    {
        $place = $this->placeOf($human, $agentEntries);
        $text = JoinedText::of($human->getDescription(), '', Entry::DESCRIPTION_MAX_LENGTH);
        $touchpoints = $human->getTouchpoints();
        foreach ($others as [$other, $itsAgentEntries]) {
            $text = $text->with(self::textsToTakeOver($other, $itsAgentEntries), self::textsOf($agentEntries), Entry::DESCRIPTION_MAX_LENGTH);
            $touchpoints = self::sum($touchpoints, $other->getTouchpoints());
            $agentEntries = [...$agentEntries, ...$itsAgentEntries];
        }

        return $this->share($human, $agentEntries, $place, $text, $touchpoints, $this->isClosed($place));
    }

    /**
     * Whether two human entries belong to one unit, by the agent entries that point to them.
     *
     * @param non-empty-list<Entry> $agentEntries the agent entries of $human
     * @param non-empty-list<Entry> $otherEntries the agent entries of the other human entry
     *
     * @throws InvalidBookingRuleException
     */
    public function areOneUnit(Entry $human, array $agentEntries, array $otherEntries): bool
    {
        return $this->fits(self::inOrderOfStart($otherEntries)[0], $this->placeOf($human, $agentEntries), $agentEntries);
    }

    /**
     * The start of the window of a unit, that of its first agent entry.
     *
     * @param non-empty-list<Entry> $agentEntries
     *
     * @throws InvalidBookingRuleException
     */
    public function windowOf(array $agentEntries): string
    {
        return self::clockTime($this->bookingRule->startOfWindow(self::minuteOfDay(self::inOrderOfStart($agentEntries)[0]->getStart())));
    }

    /**
     * Whether the rule may still change a human entry: nobody else changed it, its day is not
     * before yesterday, its worklog is not parked, and its agent entries are on its ticket.
     *
     * @param list<Entry> $agentEntries the agent entries that stay as they are
     */
    public function mayChange(Entry $human, array $agentEntries): bool
    {
        return $human->isOwnedByRule() && !$this->isClosed($human) && !$this->isParked($human) && self::areAt($human, $agentEntries);
    }

    /**
     * Whether the agent entries of a human entry are on one ticket, project and customer. A save
     * while the rule is off can move one of them and leaves the links.
     *
     * @param non-empty-list<Entry> $agentEntries
     */
    public function areTogether(Entry $human, array $agentEntries): bool
    {
        return self::areAt($this->placeOf($human, $agentEntries), $agentEntries);
    }

    /** Whether an agent entry is on the day, customer, project and ticket of a human entry. */
    public static function isAt(Entry $agentEntry, Entry $human): bool
    {
        return $agentEntry->getDay()->format('Y-m-d') === $human->getDay()->format('Y-m-d')
            && $agentEntry->getCustomerId() === $human->getCustomerId()
            && $agentEntry->getProjectId() === $human->getProjectId()
            && self::isOnTicketOf($agentEntry, $human);
    }

    /**
     * Whether nobody but an agent wrote a human entry: the rule wrote it last, or it is from before
     * the rule and still as it was booked.
     */
    public function isUntouched(Entry $human): bool
    {
        return $human->isOwnedByRule() || (
            null === $human->getRuleVersion()
            && 1 === $human->getVersion()
            && $human->isEstimated()
            && EntrySource::HUMAN === $human->getSource()
        );
    }

    /** Whether a person has to decide about the worklog of an entry first. */
    public function isParked(Entry $human): bool
    {
        return false !== $this->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM worklog_sync_state WHERE entry_id = ? AND status IN (?, ?)',
            [$human->getId(), WorklogSyncStatus::CONFLICT->value, WorklogSyncStatus::ORPHANED->value],
        );
    }

    /**
     * Whether an agent entry belongs to the unit that the other agent entries form.
     *
     * @param list<Entry> $others the other agent entries of the human entry
     *
     * @throws InvalidBookingRuleException
     */
    public function fits(Entry $agentEntry, Entry $human, array $others): bool
    {
        return [] !== $others
            && self::isAt($agentEntry, $human)
            && $this->bookingRule->windowOf(self::minuteOfDay($agentEntry->getStart())) === $this->bookingRule->windowOf(min(array_map(static fn (Entry $entry): int => self::minuteOfDay($entry->getStart()), $others)));
    }

    /**
     * The agent entries that point to a human entry, in the order they were booked.
     *
     * @return list<Entry>
     */
    public function agentEntriesOf(Entry $human): array
    {
        return array_values($this->entityManager->getRepository(Entry::class)->findBy(['pairedEntry' => $human, 'source' => EntrySource::AGENT], ['id' => 'ASC']));
    }

    /**
     * @param non-empty-list<Entry>                                         $agentEntries
     * @param Entry                                                         $place        names the day, customer, project and ticket
     * @param array{prompts?: int, reviews?: int, interventions?: int}|null $touchpoints
     *
     * @throws InvalidBookingRuleException
     */
    private function share(?Entry $human, array $agentEntries, Entry $place, JoinedText $text, ?array $touchpoints, bool $dayIsClosed): HumanShare
    {
        $agentEntries = self::inOrderOfStart($agentEntries);
        $agentMinutes = array_sum(array_map(static fn (Entry $entry): int => $entry->getDuration(), $agentEntries));
        $humanMinutes = min($this->bookingRule->humanMinutes($agentMinutes), self::LAST_MINUTE_OF_DAY);
        // An entry ends on its own day, so a late one starts earlier than its agent did.
        $start = min(self::minuteOfDay($agentEntries[0]->getStart()), self::LAST_MINUTE_OF_DAY - $humanMinutes);
        // A mirrored entry carries the ticket of the mirror issue while its agent entries name the own one.
        $ticketOf = $human instanceof Entry && self::isOnTicketOf($place, $human) ? $human : $place;

        return new HumanShare(
            new EntrySaveDto(
                id: $human?->getId(),
                date: $place->getDay()->format('Y-m-d'),
                start: self::clockTime($start),
                end: self::clockTime($start + $humanMinutes),
                ticket: $ticketOf->getTicket(),
                description: $text->text,
                project_id: $place->getProjectId(),
                customer_id: $place->getCustomerId(),
                activity_id: self::mainActivity($agentEntries),
                extTicket: $ticketOf === $human ? (string) $human->getInternalJiraTicketOriginalKey() : '',
                source: EntrySource::HUMAN->value,
                estimated: true,
                touchpoints: $touchpoints,
                version: $human?->getVersion(),
            ),
            $humanMinutes,
            $agentMinutes,
            $human?->getId(),
            $text->shortened,
            $dayIsClosed,
        );
    }

    /**
     * The entry that names the day, customer, project and ticket of a unit: the human entry, or its
     * first agent entry when somebody moved that one alone.
     *
     * @param non-empty-list<Entry> $agentEntries
     */
    private function placeOf(Entry $human, array $agentEntries): Entry
    {
        $first = self::inOrderOfStart($agentEntries)[0];

        return self::isAt($first, $human) ? $human : $first;
    }

    /**
     * @param list<Entry> $agentEntries
     */
    private static function areAt(Entry $place, array $agentEntries): bool
    {
        return array_all($agentEntries, static fn (Entry $agentEntry): bool => self::isAt($agentEntry, $place));
    }

    /**
     * @param non-empty-list<Entry> $agentEntries
     *
     * @return non-empty-list<Entry>
     */
    private static function inOrderOfStart(array $agentEntries): array
    {
        usort($agentEntries, static fn (Entry $a, Entry $b): int => self::minuteOfDay($a->getStart()) <=> self::minuteOfDay($b->getStart()));

        return $agentEntries;
    }

    /**
     * @param list<Entry> $agentEntries
     *
     * @return list<string>
     */
    private static function textsOf(array $agentEntries): array
    {
        return array_map(static fn (Entry $entry): string => $entry->getDescription(), $agentEntries);
    }

    /**
     * The full texts of its agent entries, or the one text that somebody wrote for the human entry.
     *
     * @param non-empty-list<Entry> $agentEntries
     *
     * @return list<string>
     */
    private static function textsToTakeOver(Entry $human, array $agentEntries): array
    {
        $texts = self::textsOf($agentEntries);
        $joined = JoinedText::of('', '', Entry::DESCRIPTION_MAX_LENGTH)->with($texts, [], Entry::DESCRIPTION_MAX_LENGTH);

        return $joined->text === $human->getDescription() ? $texts : [$human->getDescription()];
    }

    private function isClosed(Entry $entry): bool
    {
        return $entry->getDay()->format('Y-m-d') < $this->clock->today()->modify('-1 day')->format('Y-m-d');
    }

    /** Whether an agent entry names the ticket of the human entry, or the one that it mirrors. */
    private static function isOnTicketOf(Entry $agentEntry, Entry $human): bool
    {
        $ticket = $agentEntry->getTicket();
        if (self::isNoTicket($ticket)) {
            return self::isNoTicket($human->getTicket());
        }

        return in_array($ticket, [$human->getTicket(), $human->getInternalJiraTicketOriginalKey()], true);
    }

    private static function isNoTicket(string $ticket): bool
    {
        return in_array($ticket, ['', '0'], true);
    }

    /**
     * The human entry of the unit as it is stored now, if the rule may still change it.
     *
     * @throws InvalidBookingRuleException
     */
    private function humanEntryOf(Entry $agentEntry): ?Entry
    {
        $ticket = $agentEntry->getTicket();
        $hasTicket = !self::isNoTicket($ticket);
        // The start of the human entry can lie before its window (see LAST_MINUTE_OF_DAY), so the
        // window is that of its first agent entry.
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            sprintf(
                <<<'SQL'
                    SELECT h.id, MIN(a.start) AS first_start
                    FROM entries h
                    JOIN entries a ON a.paired_entry_id = h.id AND a.source = 'agent'
                    WHERE h.user_id = ? AND h.day = ? AND h.customer_id = ? AND h.project_id = ?
                      AND h.source = 'human' AND h.estimated = 1 AND h.rule_version = h.version
                      AND %s
                      AND NOT EXISTS (SELECT 1 FROM worklog_sync_state s WHERE s.entry_id = h.id AND s.status IN (?, ?))
                    GROUP BY h.id
                    ORDER BY h.id
                    SQL,
                $hasTicket ? '(h.ticket = ? OR h.internal_jira_ticket_original_key = ?)' : "h.ticket IN ('', '0')",
            ),
            [
                $agentEntry->getUserId(),
                $agentEntry->getDay()->format('Y-m-d'),
                $agentEntry->getCustomerId(),
                $agentEntry->getProjectId(),
                ...($hasTicket ? [$ticket, $ticket] : []),
                WorklogSyncStatus::CONFLICT->value,
                WorklogSyncStatus::ORPHANED->value,
            ],
        );

        $window = $this->bookingRule->windowOf(self::minuteOfDay($agentEntry->getStart()));
        foreach ($rows as $row) {
            if (is_string($row['first_start']) && is_numeric($row['id']) && $this->bookingRule->windowOf(self::minuteOfTime($row['first_start'])) === $window) {
                $human = $this->freshlyOwned((int) $row['id']);
                if ($human instanceof Entry && self::areAt($human, $this->agentEntriesOf($human))) {
                    return $human;
                }
            }
        }

        return null;
    }

    private function freshlyOwned(int $entryId): ?Entry
    {
        $entry = $this->entityManager->find(Entry::class, $entryId);
        if (!$entry instanceof Entry) {
            return null;
        }

        // The day classes of the agent entry may have loaded it before another writer changed it.
        $this->entityManager->refresh($entry);

        return $entry->isOwnedByRule() && !$this->isParked($entry) ? $entry : null;
    }

    /**
     * The activity with the most agent minutes; of two equal ones the one that started earlier.
     *
     * @param non-empty-list<Entry> $agentEntries in the order of their start
     */
    private static function mainActivity(array $agentEntries): int
    {
        $minutes = [];
        foreach ($agentEntries as $entry) {
            $minutes[$entry->getActivityId()] = ($minutes[$entry->getActivityId()] ?? 0) + $entry->getDuration();
        }

        return (int) array_search(max($minutes), $minutes, true);
    }

    /**
     * @param array{prompts?: int, reviews?: int, interventions?: int}|null $present
     * @param array{prompts?: int, reviews?: int, interventions?: int}|null $added
     *
     * @return array{prompts?: int, reviews?: int, interventions?: int}|null
     */
    private static function sum(?array $present, ?array $added): ?array
    {
        if (null === $present || null === $added) {
            return $present ?? $added;
        }

        foreach (['prompts', 'reviews', 'interventions'] as $kind) {
            if (is_int($added[$kind] ?? null)) {
                $present[$kind] = ($present[$kind] ?? 0) + $added[$kind];
            }
        }

        return $present;
    }

    private static function minuteOfDay(DateTimeInterface $time): int
    {
        return self::minuteOfTime($time->format('H:i'));
    }

    private static function minuteOfTime(string $time): int
    {
        [$hours, $minutes] = explode(':', $time);

        return (int) $hours * 60 + (int) $minutes;
    }

    private static function clockTime(int $minuteOfDay): string
    {
        return sprintf('%02d:%02d', intdiv($minuteOfDay, 60), $minuteOfDay % 60);
    }
}
