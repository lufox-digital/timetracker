<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Fixtures\Jira;

use App\Entity\TicketSystem;
use App\Entity\User;
use App\Service\ClockInterface;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Integration\Jira\JiraRequestDeadline;
use App\Service\Security\TokenEncryptionService;
use App\Service\Sync\WorklogCreateAttempts;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Container\ContainerInterface;
use Symfony\Component\Routing\RouterInterface;

use function assert;

/**
 * Builds the API service of every ticket system on one FileJira.
 */
final class FileJiraApiFactory extends JiraOAuthApiFactory
{
    /** @var array<int, FileJira> the Jiras of other ticket systems, by the id of the ticket system */
    private array $others = [];

    public function __construct(private readonly FileJira $fileJira)
    {
    }

    /** Wired as the container wires the factory of the application. */
    public static function in(ContainerInterface $container, FileJira $fileJira): self
    {
        $service = static fn (string $id): mixed => $container->get($id);
        $managerRegistry = $service('doctrine');
        $router = $service('router');
        $tokenEncryptionService = $service(TokenEncryptionService::class);
        $clock = $service(ClockInterface::class);
        $worklogCreateAttempts = $service(WorklogCreateAttempts::class);
        $jiraRequestDeadline = $service(JiraRequestDeadline::class);
        assert($managerRegistry instanceof ManagerRegistry && $router instanceof RouterInterface);
        assert($tokenEncryptionService instanceof TokenEncryptionService && $clock instanceof ClockInterface);
        assert($worklogCreateAttempts instanceof WorklogCreateAttempts && $jiraRequestDeadline instanceof JiraRequestDeadline);

        $factory = new self($fileJira);
        $factory->setDependencies($managerRegistry, $router, $tokenEncryptionService, $clock);
        $factory->setWorklogCreateAttempts($worklogCreateAttempts);
        $factory->setJiraRequestDeadline($jiraRequestDeadline);

        return $factory;
    }

    public function setJiraOf(int $ticketSystemId, FileJira $fileJira): void
    {
        $this->others[$ticketSystemId] = $fileJira;
    }

    public function create(User $user, TicketSystem $ticketSystem): JiraOAuthApiService
    {
        $api = new FileJiraApi($user, $ticketSystem, $this->managerRegistry, $this->router, $this->tokenEncryptionService, $this->others[(int) $ticketSystem->getId()] ?? $this->fileJira);
        $api->setWorklogCreateAttempts($this->worklogCreateAttempts);
        $api->setJiraRequestDeadline($this->jiraRequestDeadline);

        return $api;
    }
}
