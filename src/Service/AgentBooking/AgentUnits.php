<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\EntrySource;
use App\Event\EntryEvent;
use App\Exception\InvalidBookingRuleException;
use App\Service\Tracking\DayClassService;
use App\Service\Tracking\DeferredEntryEvents;
use App\Service\Tracking\EntryVersionGuard;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_all;
use function array_any;
use function array_diff;
use function array_filter;
use function array_intersect;
use function array_values;
use function in_array;

/**
 * Keeps the entries of a unit in line when one of them is changed or deleted (ADR-031). It has to
 * run in a BookingTransaction of the person, and its caller recalculates the classes of the day.
 */
final readonly class AgentUnits
{
    /** The fields that decide which unit an agent entry belongs to. */
    private const array PLACE = ['day', 'start', 'ticket', 'project', 'customer'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private HumanShareCalculator $humanShareCalculator,
        private DayClassService $dayClassService,
        private DeferredEntryEvents $deferredEntryEvents,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * The entries that go when $entry is deleted, itself first. It follows the links: a human entry
     * takes every entry that points to it along, the last agent entry an unchanged human entry.
     *
     * @return non-empty-list<Entry>
     */
    public function deletedWith(Entry $entry): array
    {
        $partner = $entry->getPairedEntry();
        if (EntrySource::AGENT === $entry->getSource() && $partner instanceof Entry) {
            $isLast = array_all($this->linkedTo($partner), static fn (Entry $linked): bool => $linked === $entry);

            return $isLast && (null === $partner->getRuleVersion() || $partner->isOwnedByRule()) ? [$entry, $partner] : [$entry];
        }

        $linked = $this->linkedTo($entry);
        if ($partner instanceof Entry && !in_array($partner, $linked, true)) {
            $linked[] = $partner;
        }

        return [$entry, ...$linked];
    }

    /**
     * Prepares the deletion of an entry of a unit: no booking joins a human entry that goes, and one
     * that stays is calculated again without the agent entry. The caller deletes the entries.
     *
     * @throws InvalidBookingRuleException
     *
     * @return array{list<Entry>, HumanShare|null} the entries to delete, none when the entry is gone
     *                                             already, and the new share of the human entry
     */
    public function takeOut(int $entryId): array
    {
        $entry = $this->entityManager->find(Entry::class, $entryId);
        if (!$entry instanceof Entry) {
            return [[], null];
        }

        $goes = $this->deletedWith($entry);
        $human = $entry->getUnitEntry();
        if (!$human instanceof Entry) {
            return [$goes, null];
        }

        if (in_array($human, $goes, true)) {
            $human->setRuleVersion(null);

            return [$goes, null];
        }

        $others = $this->otherAgentEntriesOf($human, $entry);
        $entry->leaveUnit($others[0] ?? null);
        $this->entityManager->flush();
        if ([] === $others || !$this->humanShareCalculator->mayChange($human, $others)) {
            return [$goes, null];
        }

        $share = $this->humanShareCalculator->forUnit($human, $others, $human, $this->text($human, $others, $entry->getDescription(), ''));
        $this->write($human, $share);

        return [$goes, $share];
    }

    /**
     * Brings the unit in line with a saved change of $entry.
     *
     * @param Entry        $previous the entry before the change
     * @param list<string> $changed  the fields of its content that changed
     *
     * @throws InvalidBookingRuleException
     */
    public function follow(Entry $entry, Entry $previous, array $changed): void
    {
        $human = $entry->getUnitEntry();
        if ($human === $entry) {
            $this->followHumanEntry($human, $previous, $changed);
        } elseif ($human instanceof Entry && [] !== $changed) {
            $others = $this->otherAgentEntriesOf($human, $entry);
            if ($this->humanShareCalculator->mayChange($human, $others)) {
                $this->followAgentEntry($entry, $previous, $human, $others, [] !== array_intersect($changed, self::PLACE) || !HumanShareCalculator::isAt($entry, $human));
            }
        }
    }

    /**
     * Takes an entry whose source changed out of its unit. Only a client with a token changes the
     * source of such an entry, and only while the rule is off, so nothing is calculated again.
     */
    public function release(Entry $entry, Entry $previous): void
    {
        $human = $previous->getUnitEntry();
        if (!$human instanceof Entry || $previous->getSource() === $entry->getSource()) {
            return;
        }

        if (EntrySource::AGENT === $previous->getSource()) {
            $entry->leaveUnit($this->humanShareCalculator->agentEntriesOf($human)[0] ?? null);
        } else {
            foreach ($this->humanShareCalculator->agentEntriesOf($entry) as $agentEntry) {
                $agentEntry->leaveUnit(null);
            }
        }

        $this->entityManager->flush();
    }

    /**
     * Sends the worklog of the unit again for an agent entry that is saved a second time: the first
     * save calculated the human entry, but its worklog can have failed.
     */
    public function sendAgain(Entry $entry): void
    {
        $human = $entry->getUnitEntry();
        if ($human instanceof Entry && $human !== $entry) {
            $this->announce(EntryEvent::UPDATED, $human, clone $human);
        }
    }

    /**
     * Stores the share as an entry of the rule, without an entry event.
     *
     * @return bool false when the share is the stored one, so the ticket system has it too
     */
    public function store(Entry $human, HumanShare $share): bool
    {
        $values = $share->entry;
        $previousVersion = null === $human->getId() ? null : $human->getVersion();
        $human->setDay($values->date)
            ->setStart($values->start)
            ->setEnd($values->end)
            ->setDuration($share->humanMinutes)
            ->setTicket($values->ticket)
            ->setInternalJiraTicketOriginalKey('' !== $values->extTicket ? $values->extTicket : null)
            ->setDescription($values->description)
            ->setTouchpoints($values->touchpoints)
            ->setProject($this->stored(Project::class, $values->project_id))
            ->setCustomer($this->stored(Customer::class, $values->customer_id))
            ->setActivity($this->stored(Activity::class, $values->activity_id));
        $this->entityManager->persist($human);
        $this->entityManager->flush();
        if ($previousVersion === $human->getVersion()) {
            return false;
        }

        $human->setRuleVersion($human->getVersion());
        $this->entityManager->flush();

        return true;
    }

    /**
     * The agent entries move with a changed ticket, project or customer. The rule keeps an entry
     * with nothing but a new text; a save in the web UI also ends the estimate, so it takes it over.
     *
     * @param list<string> $changed
     */
    private function followHumanEntry(Entry $human, Entry $previous, array $changed): void
    {
        [$ticket, $project, $customer] = [$human->getTicket(), $human->getProject(), $human->getCustomer()];
        foreach ([] === array_intersect($changed, ['ticket', 'project', 'customer']) ? [] : $this->humanShareCalculator->agentEntriesOf($human) as $agentEntry) {
            if (in_array('ticket', $changed, true)) {
                $agentEntry->setTicket($ticket);
            }

            if (in_array('project', $changed, true) && $project instanceof Project) {
                $agentEntry->setProject($project);
            }

            if (in_array('customer', $changed, true) && $customer instanceof Customer) {
                $agentEntry->setCustomer($customer);
            }
        }

        if ($previous->isOwnedByRule() && [] === array_diff($changed, ['description'])) {
            $human->setRuleVersion($human->getVersion());
        }

        $this->entityManager->flush();
    }

    /**
     * @param list<Entry> $others the other agent entries of the human entry
     * @param bool        $moved  whether what decides about its unit changed, now or while the rule was off
     *
     * @throws InvalidBookingRuleException
     */
    private function followAgentEntry(Entry $agentEntry, Entry $previous, Entry $human, array $others, bool $moved): void
    {
        $newText = $this->text($human, $others, $previous->getDescription(), $agentEntry->getDescription());
        if (!$moved || $this->humanShareCalculator->fits($agentEntry, $human, $others)) {
            $this->write($human, $this->humanShareCalculator->forUnit($human, [...$others, $agentEntry], $human, $newText));

            return;
        }

        $agentEntry->leaveUnit($others[0] ?? null);
        $this->entityManager->flush();
        // The touchpoints are on the human entry only, so they move with its last agent entry.
        $share = $this->humanShareCalculator->forAgentEntry($agentEntry, [] === $others ? $human->getTouchpoints() : null);
        $joined = null === $share->joinedWith ? null : $this->entityManager->find(Entry::class, $share->joinedWith);
        if ([] !== $others) {
            $this->write($human, $this->humanShareCalculator->forUnit($human, $others, $human, $this->text($human, $others, $previous->getDescription(), '')));
        } elseif ($joined instanceof Entry) {
            $this->removeAfterCommit($human);
        } else {
            // It has no other agent entry, so it moves along and keeps its worklog.
            $joined = $human;
            $share = $this->humanShareCalculator->forUnit($human, [$agentEntry], $agentEntry, $newText);
        }

        $joined ??= $this->newHumanEntry($agentEntry);
        $this->write($joined, $share);
        $agentEntry->joinUnitOf($joined);
        $this->entityManager->flush();
    }

    private function newHumanEntry(Entry $agentEntry): Entry
    {
        $human = new Entry()
            ->setSource(EntrySource::HUMAN)
            ->setEstimated(true)
            ->setLoggedBy($agentEntry->getLoggedBy())
            ->setResponsibleUser($agentEntry->getResponsibleUser());
        $user = $agentEntry->getUser();

        return $user instanceof User ? $human->setUser($user) : $human;
    }

    /**
     * No booking joins the entry from now on; its worklog is deleted outside the transaction. The
     * entry stays when the ticket system keeps the worklog, so that a person can delete both.
     */
    private function removeAfterCommit(Entry $human): void
    {
        $human->setRuleVersion(null);
        $this->entityManager->flush();
        $this->deferredEntryEvents->defer(function () use ($human): array {
            $entryEvent = new EntryEvent($human);
            $this->eventDispatcher->dispatch($entryEvent, EntryEvent::DELETED);
            if (null !== $entryEvent->getWorklogFailure()) {
                return $entryEvent->getTicketSystemsNeedingAuthorization();
            }

            [$userId, $day] = [(int) $human->getUserId(), $human->getDay()->format('Y-m-d')];
            $isRemoved = EntryVersionGuard::applyUnlessChanged($this->entityManager, $human, function () use ($human): void {
                $this->entityManager->remove($human);
            });
            if (!$isRemoved) {
                return $this->bookAgain($human);
            }

            $this->dayClassService->recalculate($userId, $day);

            return $entryEvent->getTicketSystemsNeedingAuthorization();
        });
    }

    /**
     * Sends an entry that somebody saved while its worklog was deleted.
     *
     * @return list<TicketSystem> the ticket systems that need a new authorization
     */
    private function bookAgain(Entry $human): array
    {
        if (false === $this->entityManager->getConnection()->fetchOne('SELECT 1 FROM entries WHERE id = ?', [$human->getId()])) {
            return [];
        }

        $this->entityManager->refresh($human);
        $entryEvent = new EntryEvent($human);
        $this->eventDispatcher->dispatch($entryEvent, EntryEvent::UPDATED);

        return $entryEvent->getTicketSystemsNeedingAuthorization();
    }

    /**
     * The text of the human entry after the text of one agent entry changed; $new is empty for an
     * agent entry that is gone.
     *
     * @param list<Entry> $others the other agent entries
     */
    private function text(Entry $human, array $others, string $old, string $new): JoinedText
    {
        $present = $human->getDescription();
        $without = JoinedText::replace($present, $old, '', Entry::DESCRIPTION_MAX_LENGTH)->text;
        // The old text can be one of another session too, a part of it, or span two of them.
        $isShared = array_any($others, static fn (Entry $other): bool => JoinedText::holds($present, $other->getDescription()) && !JoinedText::holds($without, $other->getDescription()));

        return $isShared
            ? JoinedText::of($present, $new, Entry::DESCRIPTION_MAX_LENGTH)
            : JoinedText::replace($present, $old, $new, Entry::DESCRIPTION_MAX_LENGTH);
    }

    /** Stores the share as an entry of the rule, and announces it after the commit. */
    private function write(Entry $human, HumanShare $share): void
    {
        $previous = null === $human->getId() ? null : clone $human;
        if ($this->store($human, $share)) {
            $this->announce($previous instanceof Entry ? EntryEvent::UPDATED : EntryEvent::CREATED, $human, $previous);
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function stored(string $class, ?int $id): object
    {
        return $this->entityManager->find($class, (int) $id) ?? throw new LogicException('An agent entry names a stored customer, project and activity.');
    }

    private function announce(string $name, Entry $entry, ?Entry $previous): void
    {
        $this->deferredEntryEvents->defer(function () use ($name, $entry, $previous): array {
            $entryEvent = new EntryEvent($entry, ['previous' => $previous]);
            $this->eventDispatcher->dispatch($entryEvent, $name);

            return $entryEvent->getTicketSystemsNeedingAuthorization();
        });
    }

    /**
     * Every entry that points to $human, in the order they were booked.
     *
     * @return list<Entry>
     */
    private function linkedTo(Entry $human): array
    {
        return $this->entityManager->getRepository(Entry::class)->findBy(['pairedEntry' => $human], ['id' => 'ASC']);
    }

    /**
     * @return list<Entry>
     */
    private function otherAgentEntriesOf(Entry $human, Entry $agentEntry): array
    {
        return array_values(array_filter($this->humanShareCalculator->agentEntriesOf($human), static fn (Entry $entry): bool => $entry !== $agentEntry));
    }
}
