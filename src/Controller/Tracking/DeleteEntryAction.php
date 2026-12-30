<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Tracking;

use App\Entity\Entry;
use App\Entity\User;
use App\Event\EntryEvent;
use App\Exception\InvalidBookingRuleException;
use App\Model\JsonResponse;
use App\Model\Response;
use App\Response\Error;
use App\Security\ApiToken\RequireScope;
use App\Service\AgentBooking\AgentUnits;
use App\Service\AgentBooking\BookingTransaction;
use App\Service\AgentBooking\HumanShare;
use App\Util\RequestEntityHelper;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\Attribute\Required;
use Throwable;

final class DeleteEntryAction extends BaseTrackingController
{
    private ?EventDispatcherInterface $eventDispatcher = null;

    private AgentUnits $agentUnits;

    private BookingTransaction $bookingTransaction;

    #[Required]
    public function setEventDispatcher(EventDispatcherInterface $eventDispatcher): void
    {
        $this->eventDispatcher = $eventDispatcher;
    }

    #[Required]
    public function setAgentUnits(AgentUnits $agentUnits): void
    {
        $this->agentUnits = $agentUnits;
    }

    #[Required]
    public function setBookingTransaction(BookingTransaction $bookingTransaction): void
    {
        $this->bookingTransaction = $bookingTransaction;
    }

    /**
     * @throws BadRequestException When request parameters are invalid
     */
    #[RequireScope('entries:write')]
    #[Route(path: '/tracking/delete', name: 'timetracking_delete_attr', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(
        Request $request,
        #[CurrentUser]
        User $currentUser,
    ): Response|JsonResponse|Error {
        $entry = $this->resolveEntry($request);
        if ($entry instanceof Error) {
            return $entry;
        }

        if (!$this->mayDelete($entry, $currentUser)) {
            return new Error(
                $this->translator->trans('You are not allowed to delete this entry.'),
                \Symfony\Component\HttpFoundation\Response::HTTP_FORBIDDEN,
            );
        }

        // ADR-025: an agent entry and its delegated human estimate are one logged
        // session — deleting one half deletes both, so no orphan half survives; several
        // agent entries can share the human one (ADR-031). Each entry that goes passes
        // the ownership check of the requested one. If the caller may not delete one of
        // them, refuse the whole request rather than silently delete a part.
        $toDelete = $this->agentUnits->deletedWith($entry);
        foreach ($toDelete as $doomed) {
            if (!$this->mayDelete($doomed, $currentUser)) {
                return new Error(
                    $this->translator->trans('This entry is paired with an entry you are not allowed to delete.'),
                    \Symfony\Component\HttpFoundation\Response::HTTP_FORBIDDEN,
                );
            }
        }

        $recalculated = null;
        $human = $entry->getUnitEntry();
        if ($human instanceof Entry) {
            $takenOut = $this->takeOut((int) $entry->getId(), (int) $human->getUserId());
            if ($takenOut instanceof Error) {
                return $takenOut;
            }

            [$toDelete, $recalculated] = $takenOut;
        }

        // The owners' days are what changed — recalculate their classes, not the
        // deleter's (an admin/PL may be removing someone else's entry).
        $affectedDays = [];
        foreach ($toDelete as $doomed) {
            $ownerId = $doomed->getUserId() ?? 0;
            $day = $doomed->getDay()->format('Y-m-d');
            $affectedDays[$ownerId . '|' . $day] = [$ownerId, $day];
        }

        // Dispatch events before removal (subscriber handles Jira worklog deletion)
        if ($this->eventDispatcher instanceof EventDispatcherInterface) {
            foreach ($toDelete as $doomed) {
                $this->eventDispatcher->dispatch(new EntryEvent($doomed), EntryEvent::DELETED);
            }
        }

        $deletedIds = array_map(static fn (Entry $doomed): ?int => $doomed->getId(), $toDelete);

        $manager = $this->managerRegistry->getManager();
        foreach ($toDelete as $doomed) {
            $manager->remove($doomed);
        }
        $manager->flush();

        foreach ($affectedDays as [$ownerId, $day]) {
            $this->calculateClasses($ownerId, $day);
        }

        return new JsonResponse([
            'success' => true,
            'deleted' => $deletedIds,
            ...($recalculated instanceof HumanShare ? ['recalculated' => ['id' => $recalculated->joinedWith, 'human_minutes' => $recalculated->humanMinutes]] : []),
        ]);
    }

    /**
     * Prepares the deletion of an entry of a unit under the lock of the person (ADR-031). The
     * worklogs are deleted after it, so no booking waits for the ticket system.
     *
     * @return array{non-empty-list<Entry>, HumanShare|null}|Error
     */
    private function takeOut(int $entryId, int $userId): array|Error
    {
        try {
            [$toDelete, $share] = $this->bookingTransaction->run($userId, fn (): array => $this->agentUnits->takeOut($entryId));
        } catch (InvalidBookingRuleException $exception) {
            return new Error($exception->getMessage(), \Symfony\Component\HttpFoundation\Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (Throwable $throwable) {
            if ($throwable instanceof RetryableException || BookingTransaction::isLostRace($throwable)) {
                return new Error($this->translator->trans('Could not delete the entry. Please try again.'), \Symfony\Component\HttpFoundation\Response::HTTP_CONFLICT);
            }

            throw $throwable;
        }

        return [] === $toDelete ? $this->notFoundError() : [$toDelete, $share];
    }

    private function notFoundError(): Error
    {
        return new Error(
            $this->translator->trans('No entry for id.'),
            \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND,
        );
    }

    /**
     * Resolve the entry to delete from the request, reading the id from the merged
     * payload so form (SPA) and JSON (API/token) clients behave identically. A
     * missing/invalid id is a client error, not a silent success — the old code
     * returned {"success":true} without deleting anything when the id could not be
     * read (e.g. from a JSON body).
     */
    private function resolveEntry(Request $request): Entry|Error
    {
        $entryId = (int) $request->getPayload()->get('id', 0);
        if ($entryId <= 0) {
            return new Error(
                $this->translator->trans('No entry id provided.'),
                \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST,
            );
        }

        $entry = RequestEntityHelper::findById($this->managerRegistry, Entry::class, (string) $entryId);

        return $entry instanceof Entry ? $entry : $this->notFoundError();
    }

    /**
     * Ownership (mirrors GetEntryAction): a developer may only delete their own
     * entries; admins and project leads (ROLE_ADMIN — PL carries it) may delete any.
     * Without this, any authenticated principal — including an entries:write API
     * token — could delete another user's entry by id.
     */
    private function mayDelete(Entry $entry, User $currentUser): bool
    {
        if ($entry->getUserId() === $currentUser->getId()) {
            return true;
        }
        if ($this->isGranted('ROLE_ADMIN')) {
            return true;
        }

        return $currentUser->getType()->isPl();
    }
}
