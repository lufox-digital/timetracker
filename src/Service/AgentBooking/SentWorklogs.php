<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\WorklogSyncState;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Sync\EntryWorklogProjector;
use App\Service\Sync\InternalTicketRemapper;
use App\Service\Sync\WorklogCommentCodec;
use Doctrine\ORM\EntityManagerInterface;

use function array_replace;
use function in_array;

/**
 * Compares an entry of the rule with the worklog that the ticket system took over last (ADR-031),
 * without asking the ticket system.
 */
final readonly class SentWorklogs
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private InternalTicketRemapper $internalTicketRemapper,
        private JiraOAuthApiFactory $jiraOAuthApiFactory,
        private EntryWorklogProjector $entryWorklogProjector,
        private WorklogCommentCodec $worklogCommentCodec,
    ) {
    }

    /**
     * Whether the ticket system has to hold the values of the entry and does not. Only for an entry
     * that the rule owns: any other one is sent by who changed it.
     */
    public function misses(Entry $entry): bool
    {
        if (!$entry->isOwnedByRule() || !$this->isBooked($entry)) {
            return false;
        }

        $state = $this->entityManager->getRepository(WorklogSyncState::class)->findOneBy(['entry' => $entry]);

        return null === $entry->getWorklogId()
            || !$state instanceof WorklogSyncState
            || $state->getBasePayload() !== $this->sentValues($entry);
    }

    /**
     * The values that the ticket system gives back for the entry. The comment of a worklog has other
     * words for an empty text, and gives a part of an activity with a colon back as text.
     *
     * @return array<string, mixed>
     */
    private function sentValues(Entry $entry): array
    {
        $comment = $this->worklogCommentCodec->encode($entry->getId(), $entry->getActivity()?->getName(), $entry->getDescription());

        return array_replace($this->entryWorklogProjector->project($entry)->toArray(), ['comment' => WorklogCommentCodec::decode($comment)]);
    }

    /** Whether a save of the entry books a worklog for its person. */
    private function isBooked(Entry $entry): bool
    {
        $project = $entry->getProject();
        $user = $entry->getUser();
        if (!$project instanceof Project || !$user instanceof User || in_array($entry->getTicket(), ['', '0'], true)) {
            return false;
        }

        $ticketSystem = $this->internalTicketRemapper->internalTicketSystem($project) ?? $project->getTicketSystem();

        return $ticketSystem instanceof TicketSystem
            && InternalTicketRemapper::booksWorklogs($ticketSystem)
            && $this->jiraOAuthApiFactory->create($user, $ticketSystem)->canWriteWorklogs();
    }
}
