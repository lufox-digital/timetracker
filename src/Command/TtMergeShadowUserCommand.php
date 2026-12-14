<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Sync\ShadowUserMerger;
use DomainException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function sprintf;

/**
 * #1132: merges a shadow user the Jira import created into the real user once that person
 * has an account. Preview by default; --apply runs the merge.
 */
#[AsCommand(name: 'tt:merge-shadow-user', description: 'Merge a shadow user created by the Jira worklog import into the real user (ADR-023 §3)')]
class TtMergeShadowUserCommand extends Command
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly ShadowUserMerger $shadowUserMerger,
    ) {
        parent::__construct();
    }

    public function __invoke(
        #[Argument(description: 'Username of the shadow user the import created', name: 'shadow')]
        string $shadowUsername,
        #[Argument(description: 'Username of the real user who takes over its Jira account id and entries', name: 'user')]
        string $username,
        InputInterface $input,
        OutputInterface $output,
        #[Option(description: 'Run the merge (default: preview only)', name: 'apply')]
        bool $apply = false,
    ): int {
        $symfonyStyle = new SymfonyStyle($input, $output);

        $shadow = $this->userRepository->findOneBy(['username' => $shadowUsername]);
        if (!$shadow instanceof User) {
            $symfonyStyle->error(sprintf('No user "%s".', $shadowUsername));

            return Command::FAILURE;
        }

        $target = $this->userRepository->findOneBy(['username' => $username]);
        if (!$target instanceof User) {
            $symfonyStyle->error(sprintf('No user "%s".', $username));

            return Command::FAILURE;
        }

        $plan = $this->shadowUserMerger->plan($shadow, $target);
        $rows = [];
        foreach ($plan->accountIds as $accountId) {
            $rows[] = [$accountId['ticketSystem'], $accountId['accountId']];
        }
        $symfonyStyle->table(['Ticket system', 'Jira account id'], $rows);
        $symfonyStyle->text(sprintf('%d entr%s of %s move to %s; %s is then removed.', $plan->entries, 1 === $plan->entries ? 'y' : 'ies', $shadowUsername, $username, $shadowUsername));

        if ([] !== $plan->refusals) {
            $symfonyStyle->error(['The merge is refused:', ...$plan->refusals]);

            return Command::FAILURE;
        }

        if (!$apply) {
            $symfonyStyle->note('Preview only — re-run with --apply to merge.');

            return Command::SUCCESS;
        }

        try {
            $this->shadowUserMerger->merge($shadow, $target);
        } catch (DomainException $domainException) {
            $symfonyStyle->error($domainException->getMessage());

            return Command::FAILURE;
        }

        $symfonyStyle->success(sprintf('Merged %s into %s.', $shadowUsername, $username));

        return Command::SUCCESS;
    }
}
