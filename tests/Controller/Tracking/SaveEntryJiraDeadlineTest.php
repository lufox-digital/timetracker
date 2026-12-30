<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Controller\Tracking\SaveEntryAction;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Integration\Jira\JiraRequestDeadline;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;
use Tests\AbstractWebTestCase;
use Tests\Traits\SavesTrackingEntries;

/**
 * The factory of the application, which other tests replace: without the deadline of the container, its
 * clients silently keep the limits of a single request.
 *
 * @internal
 */
#[CoversClass(SaveEntryAction::class)]
#[CoversClass(JiraOAuthApiFactory::class)]
final class SaveEntryJiraDeadlineTest extends AbstractWebTestCase
{
    use SavesTrackingEntries;

    public function testTheClientsOfTheApplicationShareTheDeadlineThatASaveStarts(): void
    {
        $this->logInSession('unittest');
        $this->client->disableReboot();
        $this->saved(['ticket' => 'SA-1']);
        $factory = self::getContainer()->get(JiraOAuthApiFactory::class);
        self::assertInstanceOf(JiraOAuthApiFactory::class, $factory);

        $api = $factory->create(new User(), new TicketSystem()->setUrl('https://jira.example.com'));

        $deadline = new ReflectionProperty(JiraOAuthApiService::class, 'jiraRequestDeadline')->getValue($api);
        self::assertInstanceOf(JiraRequestDeadline::class, $deadline);
        self::assertSame(JiraRequestDeadline::REQUEST_SECONDS, $deadline->requestSeconds());
    }
}
