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
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Routing\RouterInterface;

use function array_filter;
use function array_values;
use function is_array;
use function is_int;
use function sprintf;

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
        $this->timeLimits($bounded); // Refuses a request that the deadline of the web request has no time for.

        return $this->fileJira->request($method, $url, $data);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<object>
     */
    protected function getResponseArray(string $url, array $data = []): array
    {
        $ids = $data['ids'] ?? null;
        if ('worklog/list' !== $url || !is_array($ids)) {
            throw new RuntimeException(sprintf('The file Jira does not serve %s.', $url));
        }

        $this->timeLimits();

        return $this->fileJira->worklogsWithId(array_values(array_filter($ids, is_int(...))));
    }
}
