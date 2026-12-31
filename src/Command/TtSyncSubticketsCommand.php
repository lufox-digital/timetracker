<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Command;

use App\Entity\Project;
use App\Exception\SubticketSyncException;
use App\Repository\ProjectRepository;
use App\Service\SubticketSyncService;
use App\ValueObject\Sync\SubticketSyncResult;
use Doctrine\DBAL\Exception as DbalException;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function array_filter;
use function array_map;
use function count;
use function ctype_digit;
use function sprintf;

#[AsCommand(name: 'tt:sync-subtickets', description: 'Update project subtickets from Jira')]
class TtSyncSubticketsCommand extends Command
{
    /**
     * @throws LogicException
     */
    public function __construct(private readonly SubticketSyncService $subticketSyncService, private readonly ProjectRepository $projectRepository)
    {
        parent::__construct();
    }

    /**
     * @throws InvalidArgumentException
     *
     * @psalm-return 0|1
     */
    public function __invoke(#[Argument(description: 'ID or name of a single project to update', name: 'project')]
        ?string $project, InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);

        if (null === $project || '' === $project) {
            try {
                $projects = $this->subticketSyncService->startFullRun();
            } catch (SubticketSyncException $subticketSyncException) {
                $symfonyStyle->error($subticketSyncException->getMessage());

                return Command::FAILURE;
            }
        } else {
            $projects = $this->findProjects($project);
            if ([] === $projects) {
                $symfonyStyle->error('Project does not exist');

                return Command::FAILURE;
            }

            if (count($projects) > 1) {
                $symfonyStyle->error('Several projects have this name. Name one of them by its ID:');
                $symfonyStyle->table(['ID', 'Project', 'Customer'], array_map(static fn (Project $match): array => [
                    $match->getId(),
                    OutputFormatter::escape($match->getName()),
                    OutputFormatter::escape((string) $match->getCustomer()?->getName()),
                ], $projects));

                return Command::FAILURE;
            }
        }

        $output->writeln('Found ' . count($projects) . ' projects to sync', OutputInterface::VERBOSITY_VERBOSE);

        try {
            $results = $this->subticketSyncService->syncProjects(
                $projects,
                fn (Project $current, ?SubticketSyncResult $result) => $this->report($output, $current, $result),
            );
        } catch (SubticketSyncException $subticketSyncException) {
            $symfonyStyle->error('The run ended early, because nothing more could be stored. ' . $subticketSyncException->getMessage());

            return Command::FAILURE;
        } catch (DbalException $dbalException) {
            $symfonyStyle->error('The run ended early, because of a database error: ' . $dbalException->getMessage());

            return Command::FAILURE;
        }

        $failed = count(array_filter($results, static fn (SubticketSyncResult $result): bool => $result->failure instanceof SubticketSyncException));
        if ($failed > 0) {
            $symfonyStyle->error(sprintf('%d of %d projects could not be synced.', $failed, count($results)));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * The project with this ID or, when no project has it, the projects with this name. A name
     * is unique only within a customer.
     *
     * @return list<Project>
     */
    private function findProjects(string $idOrName): array
    {
        $project = ctype_digit($idOrName) ? $this->projectRepository->findOneById((int) $idOrName) : null;

        return $project instanceof Project ? [$project] : $this->projectRepository->findBy(['name' => $idOrName], ['id' => 'ASC']);
    }

    private function report(OutputInterface $output, Project $project, ?SubticketSyncResult $result): void
    {
        $idAndName = (int) $project->getId() . ' ' . $project->getName();
        if (!$result instanceof SubticketSyncResult) {
            $output->writeln(OutputFormatter::escape('Syncing ' . $idAndName), OutputInterface::VERBOSITY_VERBOSE);

            return;
        }

        if ($result->failure instanceof SubticketSyncException) {
            $output->writeln(OutputFormatter::escape(sprintf('%s (%s): %s', $idAndName, (string) $project->getCustomer()?->getName(), $result->failure->getMessage())));

            return;
        }

        $output->writeln(' ' . count($result->subtickets) . ' subtickets found', OutputInterface::VERBOSITY_VERBOSE);
        if ([] !== $result->subtickets) {
            $output->writeln(' ' . implode(',', $result->subtickets), OutputInterface::VERBOSITY_VERY_VERBOSE);
        }
    }
}
