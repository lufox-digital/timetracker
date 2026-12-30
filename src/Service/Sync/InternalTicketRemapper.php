<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Sync;

use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\EntrySource;
use App\Enum\TicketSystemType;
use App\Enum\WriteOutcome;
use App\Exception\Integration\Jira\JiraApiException;
use App\Repository\EntryRepository;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Tracking\EntryVersionGuard;
use App\Service\Util\TicketService;
use Doctrine\Persistence\ManagerRegistry;
use JsonException;
use Psr\Log\LoggerInterface;

use function count;
use function in_array;
use function is_array;
use function is_object;
use function is_string;
use function preg_match;
use function sprintf;

/**
 * The v4 "internal ticket system": a project with an internal Jira project key
 * mirrors time booked on an external ticket into an issue of the internal Jira
 * (found by summary, created on demand). The entry's ticket is rewritten to the
 * internal issue key, the external key is kept in internalJiraTicketOriginalKey
 * ("ext. ticket"), and the worklog is booked in the internal Jira.
 *
 * Until that remap is done, the entry carries the external ticket without an
 * original key. Its worklog belongs to the internal Jira, so nothing may book it
 * on the project's own one (#1118): the save path, the pending push after an
 * authorization and the sync run remap it instead.
 */
class InternalTicketRemapper
{
    public function __construct(
        private readonly JiraOAuthApiFactory $jiraOAuthApiFactory,
        private readonly ManagerRegistry $managerRegistry,
        private readonly WorklogWriteService $worklogWriteService,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Whether worklogs are booked on the ticket system: a Jira system with time booking
     * switched on. The save path, the sync queries and the remap share this rule.
     */
    public static function booksWorklogs(TicketSystem $ticketSystem): bool
    {
        return $ticketSystem->getBookTime() && TicketSystemType::JIRA === $ticketSystem->getType();
    }

    /**
     * The internal ticket system the project mirrors into, when it books worklogs.
     */
    public function internalTicketSystem(Project $project): ?TicketSystem
    {
        if (!$project->hasInternalJiraProjectKey()) {
            return null;
        }

        $ticketSystem = $this->managerRegistry
            ->getRepository(TicketSystem::class)
            ->find((int) $project->getInternalJiraTicketSystem());

        return $ticketSystem instanceof TicketSystem && self::booksWorklogs($ticketSystem) ? $ticketSystem : null;
    }

    /**
     * Whether the entry waits for its remap: its project mirrors into a ticket system
     * that books worklogs, and the entry carries a ticket that is neither mirrored (no
     * original key) nor one of the internal project itself. The sync queries apply the
     * same rule (EntryRepository::excludePendingInternalRemaps()); the sync run still
     * compares such an entry that holds a worklog id on the own ticket system, and
     * ConflictResolutionService resolves it while that system holds its worklog.
     */
    public function isPending(Entry $entry): bool
    {
        $project = $entry->getProject();

        return $project instanceof Project
            && EntrySource::HUMAN === $entry->getSource()
            && !$entry->hasInternalJiraTicketOriginalKey()
            && !in_array($entry->getTicket(), ['', '0'], true)
            && !$project->hasInternalJiraTicketPrefix($entry->getTicket())
            && $this->internalTicketSystem($project) instanceof TicketSystem;
    }

    /**
     * Runs the remap the entry waits for; bookRemapped() then books its worklog in the
     * internal Jira, as its save would have. An entry that holds a worklog id is left to
     * its next save: only the save knows the ticket that worklog was booked on, so a push
     * from here could book the time a second time.
     *
     * The remap is stored before the worklog is booked. A booking that fails leaves a
     * mirrored entry without a worklog id; the internal ticket system's sync run books
     * it (EntryRepository::findJiraSyncCandidates()).
     *
     * @throws JiraApiException when Jira fails the lookup or the mirror issue
     * @throws JsonException    when a response body is not JSON
     *
     * @return TicketSystem|false|null the internal ticket system to book the remapped entry on;
     *                                 false when the version check left the remap (another
     *                                 write changed or held the entry since it was read);
     *                                 null when the entry is not to be remapped here
     */
    public function remapPending(Entry $entry): TicketSystem|false|null
    {
        $user = $entry->getUser();
        $project = $entry->getProject();
        if (!$user instanceof User || !$project instanceof Project || null !== $entry->getWorklogId() || !$this->isPending($entry)) {
            return null;
        }

        $internalTicketSystem = $this->internalTicketSystem($project);
        if (!$internalTicketSystem instanceof TicketSystem) {
            return null;
        }

        return $this->remap($entry, $project, $user, $internalTicketSystem) ? $internalTicketSystem : false;
    }

    /**
     * Books the worklog of an entry remapPending() remapped in the internal Jira, under
     * the entry user's token, as the save does.
     *
     * @param bool $requestPath false for a sync run, which decides the entry's open creates
     *                          also when a save would leave them as they are (#1154)
     *
     * @throws JiraApiException when Jira fails the worklog
     * @throws JsonException    when a response body is not JSON
     */
    public function bookRemapped(Entry $entry, TicketSystem $internalTicketSystem, bool $requestPath = true): WriteOutcome
    {
        $user = $entry->getUser();
        if (!$user instanceof User) {
            return WriteOutcome::SKIPPED;
        }

        $outcome = $this->worklogWriteService->push($this->jiraOAuthApiFactory->create($user, $internalTicketSystem), $entry, $internalTicketSystem, $requestPath);
        $this->managerRegistry->getManager()->flush();

        return $outcome;
    }

    /**
     * The pending push after an authorization (#1097), for the entries that wait for
     * their remap on a project that books on, or mirrors into, the ticket system just
     * connected: like the push, it transfers one entry. It tries up to $candidates of
     * them, oldest first, and stops after the first one remapped, whether its booking
     * succeeds or not. A failed remap is logged and the next candidate is tried; a
     * failed booking is logged, and the internal ticket system's sync run books it.
     *
     * @return bool whether an entry was remapped
     */
    public function remapPendingOf(User $user, TicketSystem $ticketSystem, int $candidates): bool
    {
        $entryRepository = $this->managerRegistry->getRepository(Entry::class);
        if (!$entryRepository instanceof EntryRepository) {
            return false;
        }

        foreach ($entryRepository->findPendingInternalRemapsToSync($user, $ticketSystem, $candidates) as $entry) {
            try {
                $internalTicketSystem = $this->remapPending($entry);
            } catch (JiraApiException|JsonException $exception) {
                $this->logger?->warning('Internal ticket remap of a pending entry failed; its next save or sync run tries again', ['entry' => $entry->getId(), 'exception' => $exception]);

                continue;
            }

            if ($internalTicketSystem instanceof TicketSystem) {
                $this->bookRemappedLogged($entry, $internalTicketSystem);

                return true;
            }
        }

        return false;
    }

    private function bookRemappedLogged(Entry $entry, TicketSystem $internalTicketSystem): void
    {
        try {
            $this->bookRemapped($entry, $internalTicketSystem);
        } catch (JiraApiException|JsonException $exception) {
            $this->logger?->warning('Booking of a remapped entry in the internal Jira failed; the sync run of the internal ticket system books it', ['entry' => $entry->getId(), 'exception' => $exception]);
        }
    }

    /**
     * Finds (by summary) or creates the mirror issue in the internal Jira
     * project and rewrites the entry to it, keeping the external ticket in
     * internalJiraTicketOriginalKey (v4: CrudController::handleInternalJiraTicketSystem).
     *
     * This runs after the save committed, after Jira calls, so another writer may
     * have changed the entry meanwhile (#1118). The entry is rewritten only while
     * it is as this request read it, under a row lock; otherwise it keeps the
     * other change, and its next save remaps it. Until then the entry itself is
     * not touched: a change left in it would be written by any later flush of
     * the request, past the version check, or fail that flush.
     *
     * @throws JiraApiException when Jira fails the search or the creation
     * @throws JsonException    when a response body is not JSON
     *
     * @return bool whether the entry names the mirror issue
     */
    public function remap(Entry $entry, Project $project, User $user, TicketSystem $internalTicketSystem): bool
    {
        // A ticket of the internal project itself (a continued mirrored entry
        // without its ext. ticket, or an internal key typed by hand) is the
        // mirror issue already: searching for it by summary finds nothing and
        // would create a second internal issue named after it (#898).
        if (!$entry->hasInternalJiraTicketOriginalKey()
            && 1 === preg_match(TicketService::TICKET_REGEXP, $entry->getTicket(), $matches)
            && $project->matchesInternalJiraProject($matches[1])
        ) {
            return true;
        }

        // when an already-mirrored entry is edited, the internal issue must
        // be looked up by the original external key
        $externalTicket = $entry->hasInternalJiraTicketOriginalKey()
            ? (string) $entry->getInternalJiraTicketOriginalKey()
            : $entry->getTicket();

        $api = $this->jiraOAuthApiFactory->create($user, $internalTicketSystem);
        // A save waits for the remap, which reads one issue and creates at most one.
        $api->boundRequests();

        // The setting may list several internal projects ("A, B"); search all
        // of them. Both values are user input, so they are quoted as JQL
        // strings (#935). The ticket is searched as a phrase, so its parts must
        // stand together ("EXT" and "1" apart elsewhere in a summary do not
        // match), and the oldest mirror wins when several issues match.
        $searchResult = $api->searchTicket(
            sprintf(
                'project in (%s) AND summary ~ %s ORDER BY created ASC',
                implode(', ', array_map($this->jqlString(...), $project->getInternalJiraProjectKeys())),
                $this->jqlString('"' . $externalTicket . '"'),
            ),
            ['key', 'summary'],
            1,
        );

        // Without an `issues` list the answer does not say whether the mirror
        // issue exists; creating one could duplicate it.
        if (!is_object($searchResult) || !property_exists($searchResult, 'issues') || !is_array($searchResult->issues)) {
            throw new JiraApiException('Jira returned a mirror issue search without issues.', 500);
        }

        $issues = $searchResult->issues;

        if (count($issues) > 0) {
            $issue = reset($issues);
        } else {
            // issue does not exist in the internal Jira, create it - with
            // the EXTERNAL key as its summary (relevant when an already
            // mirrored entry is edited and the mirror issue vanished: the
            // entry's ticket holds the internal key at this point). A copy
            // carries it, see above.
            $mirrored = clone $entry;
            $mirrored->setTicket($externalTicket);
            $issue = $api->createTicket($mirrored);
        }

        if (!is_object($issue) || !property_exists($issue, 'key') || !is_string($issue->key) || '' === $issue->key) {
            throw new JiraApiException('Unexpected response from Jira when resolving the internal ticket', 500);
        }

        $internalTicket = $issue->key;
        $objectManager = $this->managerRegistry->getManager();
        $ownedByRule = $entry->isOwnedByRule();
        $remapped = EntryVersionGuard::applyUnlessChanged($objectManager, $entry, static function () use ($objectManager, $entry, $externalTicket, $internalTicket, $ownedByRule): void {
            $entry->setInternalJiraTicketOriginalKey($externalTicket);
            $entry->setTicket($internalTicket);
            if ($ownedByRule) {
                // The remap is nobody's edit: the booking rule keeps the entry (ADR-031).
                $objectManager->flush();
                $entry->setRuleVersion($entry->getVersion());
            }
        });
        if (!$remapped) {
            $this->logger?->warning('Entry changed or held by another write during its internal ticket remap; its next save remaps it', ['entry' => $entry->getId()]);

            return false;
        }

        $objectManager->flush();

        return true;
    }

    /**
     * A JQL string literal: double-quoted, with backslash and double quote
     * escaped.
     */
    private function jqlString(string $value): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }
}
