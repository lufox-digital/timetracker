<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Fixtures\Jira;

use App\Entity\TicketSystem;
use App\Entity\User;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Security\TokenEncryptionService;
use Doctrine\Persistence\ManagerRegistry;
use GuzzleHttp\Client;
use SensitiveParameter;
use Symfony\Component\Routing\RouterInterface;

/**
 * The Jira API service of the application, with a FileJira behind its requests.
 */
final class FileJiraApi extends JiraOAuthApiService
{
    public function __construct(
        User $user,
        TicketSystem $ticketSystem,
        ManagerRegistry $managerRegistry,
        RouterInterface $router,
        TokenEncryptionService $tokenEncryptionService,
        private readonly FileJira $fileJira,
    ) {
        parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService);
    }

    protected function getClient(string $tokenMode = 'user', #[SensitiveParameter] ?string $oAuthToken = null): Client
    {
        return new Client();
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function getResponse(string $method, string $url, array $data = [], bool $bounded = false): object
    {
        return $this->fileJira->request($method, $url, $data);
    }
}
