<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service;

use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\TicketSystemType;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Exception\SubticketSyncException;
use App\Repository\ProjectRepository;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Integration\Jira\JiraRequestDeadline;
use App\ValueObject\Sync\SubticketSyncResult;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ServerException;
use JsonException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Throwable;

use function array_filter;
use function array_map;
use function array_values;
use function assert;
use function explode;

class SubticketSyncService
{
    /** So many answers missed in a row end the requests to a ticket system in one run. */
    private const int MISSED_ANSWERS_TO_SKIP = 2;

    /** Seconds that a web request has for all its requests to Jira (JiraRequestDeadline). */
    public const int WEB_REQUEST_SECONDS = 20;

    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly JiraOAuthApiFactory $jiraOAuthApiFactory,
        private readonly ClockInterface $clock,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly JiraRequestDeadline $jiraRequestDeadline,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * For a web request, which PHP ends after some time. A console command has no such limit.
     */
    public function limitToWebRequest(): void
    {
        $this->jiraRequestDeadline->start(self::WEB_REQUEST_SECONDS);
    }

    /**
     * Clears the subtickets of active projects without a main ticket, which needs no Jira, and
     * returns the projects that a full run has to read from Jira.
     *
     * @throws SubticketSyncException When the database refuses it
     *
     * @return list<Project>
     */
    public function startFullRun(): array
    {
        $projectRepository = $this->managerRegistry->getRepository(Project::class);
        assert($projectRepository instanceof ProjectRepository);

        try {
            $projectRepository->clearSubticketsWithoutMainTicket($this->clock->now());

            return $projectRepository->findForSubticketSync();
        } catch (Throwable $throwable) {
            $this->logger->error('A full subticket sync could not start', ['exception' => $throwable]);

            throw new SubticketSyncException('An internal error occurred. The server log has the details.', 500, [], $throwable);
        }
    }

    /**
     * Syncs one project after the other. A failure is part of the result and does not stop the run.
     *
     * When a ticket system does not answer (see missedAnswers()), its other projects get the
     * same failure without a request: each of them could wait for a whole time limit. When the
     * time of a web request is used up, the project it cut off and the rest are not tried.
     *
     * @param list<Project>                                        $projects
     * @param (callable(Project, ?SubticketSyncResult): void)|null $onProject called twice for each project:
     *                                                                        with null before the sync, with
     *                                                                        the result after it
     *
     * @throws SubticketSyncException When a failure closed the entity manager, so nothing more can be stored
     * @throws DbalException          When $onProject reads from a database that does not answer
     *
     * @return list<SubticketSyncResult> One result for each project, in the given order
     */
    public function syncProjects(array $projects, ?callable $onProject = null): array
    {
        $onProject ??= static function (): void {
            // Nobody listens.
        };
        $results = [];
        $missed = [];
        $silentTicketSystems = [];
        foreach ($projects as $project) {
            $onProject($project, null);

            $ticketSystemId = (int) $project->getTicketSystem()?->getId();
            $silence = $silentTicketSystems[$ticketSystemId] ?? null;
            $result = match (true) {
                $silence instanceof SubticketSyncException => new SubticketSyncResult($project, failure: $silence),
                $this->jiraRequestDeadline->isUsedUp() => new SubticketSyncResult($project, tried: false),
                default => $this->syncInRun($project),
            };
            if ($result->tried) {
                $missed[$ticketSystemId] = $this->missedAnswers($missed[$ticketSystemId] ?? 0, $result->failure);
                if ($missed[$ticketSystemId] >= self::MISSED_ANSWERS_TO_SKIP) {
                    $silentTicketSystems[$ticketSystemId] = $result->failure;
                }
            }

            $results[] = $result;
            $onProject($project, $result);
        }

        return $results;
    }

    /**
     * @throws SubticketSyncException When the failure closed the entity manager
     */
    private function syncInRun(Project $project): SubticketSyncResult
    {
        try {
            return new SubticketSyncResult($project, $this->syncProjectSubtickets($project));
        } catch (SubticketSyncException $subticketSyncException) {
            if (!$this->canStore()) {
                throw $subticketSyncException;
            }

            if ($subticketSyncException->getCode() >= 502 && $this->jiraRequestDeadline->isUsedUp()) {
                return new SubticketSyncResult($project, tried: false);
            }

            return new SubticketSyncResult($project, failure: $subticketSyncException);
        }
    }

    /**
     * Fetch subtickets from Jira and update the project record's "subtickets" field.
     *
     * The project lead user's Jira tokens are used for access.
     *
     * @throws SubticketSyncException The only exception that leaves this method. 404: no such project;
     *                                400: the project or the Jira connection of its lead is not set up;
     *                                502: Jira gave no usable answer; 504: none in
     *                                time, or no connection; 500: anything else
     *
     * @return list<string> Array of subticket keys
     */
    public function syncProjectSubtickets(int|Project $projectOrProjectId): array
    {
        try {
            return $this->sync($this->resolveProject($projectOrProjectId));
        } catch (SubticketSyncException $subticketSyncException) {
            throw $subticketSyncException;
        } catch (Throwable $throwable) {
            $this->logger->error('Subticket sync failed', [
                'project' => $projectOrProjectId instanceof Project ? $projectOrProjectId->getId() : $projectOrProjectId,
                'exception' => $throwable,
            ]);

            throw new SubticketSyncException('An internal error occurred. The server log has the details.', 500, [], $throwable);
        }
    }

    /**
     * @throws SubticketSyncException
     *
     * @return list<string>
     */
    private function sync(Project $project): array
    {
        $ticketSystem = $project->getTicketSystem();
        if (!$ticketSystem instanceof TicketSystem) {
            throw new SubticketSyncException('No ticket system configured for project', 400);
        }

        $mainTickets = $this->mainTickets($project);
        if ([] === $mainTickets) {
            // A ticket-system-bound project with no main ticket has no subtickets;
            // clear the list but still record that a sync ran.
            $project->setSubtickets('');
            $this->persistSynced($project);

            return [];
        }

        if (TicketSystemType::JIRA !== $ticketSystem->getType()) {
            throw new SubticketSyncException('Subtickets can only be read from Jira. The ticket system "%ticketSystem%" is of another type.', 400, ['%ticketSystem%' => $ticketSystem->getName()]);
        }

        $projectLead = $project->getProjectLead();
        if (!$projectLead instanceof User) {
            throw new SubticketSyncException('The project has no project lead. Subtickets are read with the Jira connection of the project lead.', 400);
        }

        $allSubtickets = $this->readFromJira($project, $projectLead, $ticketSystem, $mainTickets);

        natcasesort($allSubtickets);

        // Convert array to comma-separated string for storage
        $project->setSubtickets(implode(',', $allSubtickets));
        $this->persistSynced($project);

        return array_values($allSubtickets);
    }

    /**
     * The ticket numbers to collect subtickets for. The column can hold an empty text or empty list entries.
     *
     * @return list<string>
     */
    private function mainTickets(Project $project): array
    {
        return array_values(array_filter(
            array_map(trim(...), explode(',', (string) $project->getJiraTicket())),
            static fn (string $mainTicket): bool => '' !== $mainTicket,
        ));
    }

    /**
     * @param list<string> $mainTickets
     *
     * @throws SubticketSyncException When the lead has no valid Jira connection or Jira gives no usable answer
     *
     * @return list<string>
     */
    private function readFromJira(Project $project, User $projectLead, TicketSystem $ticketSystem, array $mainTickets): array
    {
        $ids = ['project' => $project->getId(), 'user' => $projectLead->getId(), 'ticketSystem' => $ticketSystem->getId()];

        try {
            if ('' === (string) $projectLead->getTicketSystemAccessToken($ticketSystem)) {
                throw $this->noValidConnection($projectLead, $ticketSystem, $ids);
            }

            return $this->collectSubtickets($this->jiraOAuthApiFactory->create($projectLead, $ticketSystem)->boundRequests(), $mainTickets);
        } catch (JiraApiUnauthorizedException $jiraApiUnauthorizedException) {
            throw $this->noValidConnection($projectLead, $ticketSystem, $ids, $jiraApiUnauthorizedException);
        } catch (JiraApiException|JsonException $exception) {
            $this->logger->error('Subticket sync: Jira gave no usable answer', $ids + ['exception' => $exception]);

            throw $this->noUsableAnswer($exception);
        }
    }

    /**
     * In a web request, a slow Jira gets a text of its own, because the command can still read the project.
     */
    private function noUsableAnswer(Throwable $exception): SubticketSyncException
    {
        if ($this->jiraRequestDeadline->isUsedUp()) {
            return new SubticketSyncException('The time of one web request is not enough to read this project from Jira. The command tt:sync-subtickets has no such limit.', 502, [], $exception);
        }

        $cause = $this->guzzleFailure($exception);
        if ($this->jiraRequestDeadline->isRunning() && ($cause instanceof NetworkTimeoutException || $cause instanceof ResponseTimeoutException)) {
            return new SubticketSyncException(
                'Jira was reached, but gave no answer within %seconds% seconds, the limit in a web request. The command tt:sync-subtickets waits longer.',
                504,
                ['%seconds%' => (string) JiraRequestDeadline::REQUEST_SECONDS],
                $exception,
            );
        }

        return new SubticketSyncException('Jira could not be reached or did not give a usable answer. The server log has the details.', $this->countMissed(0, $exception) > 0 ? 504 : 502, [], $exception);
    }

    /**
     * A rejected token refresh empties the stored tokens, so a refused connection is a missing one
     * from then on: both get the same text. The refusal of Jira holds an authorize URL that only
     * the lead can use, so the log gets the ids alone.
     *
     * The text names our own address that starts the connection, because the settings list only the
     * Jira systems that book worklogs. It is a path, as a console command does not know the host.
     *
     * @param array{project: int|null, user: int|null, ticketSystem: int|null} $ids
     */
    private function noValidConnection(User $projectLead, TicketSystem $ticketSystem, array $ids, ?JiraApiUnauthorizedException $refusal = null): SubticketSyncException
    {
        $this->logger->warning('Subticket sync: the project lead has no valid Jira connection', $ids);

        return new SubticketSyncException(
            'The Jira connection of %user% (project lead) to "%ticketSystem%" is missing or no longer valid. %user% has to open this address in TimeTracker and allow the access: %address%',
            400,
            [
                '%user%' => (string) $projectLead->getUsername(),
                '%ticketSystem%' => $ticketSystem->getName(),
                '%address%' => $this->urlGenerator->generate('jiraConnect', ['ticketSystem' => (int) $ticketSystem->getId()]),
            ],
            $refusal,
        );
    }

    /**
     * How many answers in a row a ticket system missed, now that one more project is synced.
     *
     * One slow project must not cost the others their sync, so a time limit that passed, ours or
     * the one of a proxy before Jira (504), counts as one. An address that takes no connection
     * counts as enough at once.
     */
    private function missedAnswers(int $before, ?SubticketSyncException $failure): int
    {
        if ($failure instanceof SubticketSyncException && !$failure->getPrevious() instanceof Throwable) {
            return $before; // Jira was not asked.
        }

        return $this->countMissed($before, $failure?->getPrevious());
    }

    private function guzzleFailure(?Throwable $cause): ?GuzzleException
    {
        for (; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof GuzzleException) {
                return $cause;
            }
        }

        return null;
    }

    private function countMissed(int $before, ?Throwable $failure): int
    {
        $cause = $this->guzzleFailure($failure);

        return match (true) {
            $cause instanceof ConnectException => self::MISSED_ANSWERS_TO_SKIP,
            $cause instanceof NetworkTimeoutException,
            $cause instanceof ResponseTimeoutException,
            $cause instanceof ServerException && 504 === $cause->getCode() => $before + 1,
            $cause instanceof NetworkException => $before,
            default => 0,
        };
    }

    /**
     * Doctrine closes the entity manager when a write fails.
     */
    private function canStore(): bool
    {
        $objectManager = $this->managerRegistry->getManager();

        return !$objectManager instanceof EntityManagerInterface || $objectManager->isOpen();
    }

    /**
     * Stamp the sync time and persist the project. Reached on any successful
     * completion — both the normal path and the "no main ticket → empty list"
     * path; every failure throws before this.
     */
    private function persistSynced(Project $project): void
    {
        $project->setSubticketsSyncedAt($this->clock->now());
        $em = $this->managerRegistry->getManager();
        $em->persist($project);
        $em->flush();
    }

    /**
     * @throws SubticketSyncException When the project does not exist
     */
    private function resolveProject(int|Project $projectOrProjectId): Project
    {
        $project = $projectOrProjectId instanceof Project
            ? $projectOrProjectId
            : $this->managerRegistry->getRepository(Project::class)->find($projectOrProjectId);

        if (!$project instanceof Project) {
            throw new SubticketSyncException('Project does not exist', 404);
        }

        return $project;
    }

    /**
     * Fetches the subtickets of all main tickets from Jira.
     *
     * @param list<string> $mainTickets
     *
     * @throws JiraApiException When fetching subtickets from Jira fails
     * @throws JsonException    When Jira answers with something else than JSON
     *
     * @return list<string>
     */
    private function collectSubtickets(JiraOAuthApiService $jiraOAuthApiService, array $mainTickets): array
    {
        $allSubtickets = [];
        foreach ($mainTickets as $mainTicket) {
            // we want to make it easy to find matching tickets,
            // so we put the main ticket in the subticket list as well
            $allSubtickets[] = $mainTicket;
            foreach ($jiraOAuthApiService->getSubtickets($mainTicket) as $subticket) {
                if ('' !== $subticket) {
                    $allSubtickets[] = $subticket;
                }
            }
        }

        return $allSubtickets;
    }
}
