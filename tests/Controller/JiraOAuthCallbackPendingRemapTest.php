<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use App\Dto\Jira\JiraAuthorizationRequest;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\TicketSystemType;
use App\Exception\Integration\Jira\JiraApiException;
use App\Service\ClockInterface;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Sync\WorklogCreateReconciler;
use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;

/**
 * #1118: after an authorization the callback pushes the user's pending entries
 * (#1097). An entry of a project that mirrors into an internal Jira and still waits
 * for its remap is remapped there instead of being pushed to the own Jira.
 *
 * @internal
 *
 * @coversNothing
 */
final class JiraOAuthCallbackPendingRemapTest extends AbstractWebTestCase
{
    /** @var list<string> worklogs booked, as "<system>:<ticket>" */
    private array $booked = [];

    private Connection $dbal;

    /** The internal Jira refuses the worklog: a closed issue, say. */
    private bool $internalPushRefused = false;

    private int $laterId;

    private int $entryId;

    protected function setUp(): void
    {
        parent::setUp();

        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $ownTicketSystem = $entityManager->find(TicketSystem::class, 1);
        $project = $entityManager->find(Project::class, 2);
        $user = $entityManager->find(User::class, 1);
        self::assertInstanceOf(TicketSystem::class, $ownTicketSystem);
        self::assertInstanceOf(Project::class, $project);
        self::assertInstanceOf(User::class, $user);
        $ownTicketSystem->setType(TicketSystemType::JIRA)->setBookTime(true);
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $internalTicketSystem = new TicketSystem()
            ->setName('internal mirror')->setUrl('https://internal.example.com')
            ->setType(TicketSystemType::JIRA)->setBookTime(true)
            ->setTicketUrl('https://internal.example.com/browse/{ticket}')
            ->setLogin('internal')->setPassword('internal');
        $entityManager->persist($internalTicketSystem);
        $entityManager->flush();
        $project->setTicketSystem($ownTicketSystem)->setInternalJiraProjectKey('INT')->setInternalJiraTicketSystem((string) $internalTicketSystem->getId());
        $entry = new Entry()
            ->setUser($user)->setProject($project)->setTicket('TIM-1')
            ->setDay(DateTime::createFromImmutable($clock->today()->modify('-30 days')))->setStart('00:00:00')->setEnd('01:00:00');
        $entry->setDuration(60);
        $entityManager->persist($entry);
        $later = new Entry()
            ->setUser($user)->setProject($project)->setTicket('TIM-2')
            ->setDay(DateTime::createFromImmutable($clock->today()->modify('-29 days')))->setStart('00:00:00')->setEnd('01:00:00');
        $later->setDuration(60);
        $entityManager->persist($later);
        $entityManager->flush();
        $this->entryId = (int) $entry->getId();
        $this->laterId = (int) $later->getId();
        $this->dbal = $entityManager->getConnection();

        $own = $this->jira('own');
        $internal = $this->jira('internal');
        $internalId = $internalTicketSystem->getId();
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturnCallback(
            static fn (User $user, TicketSystem $ticketSystem): JiraOAuthApiService => $ticketSystem->getId() === $internalId ? $internal : $own,
        );
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
    }

    public function testTheCallbackRemapsAPendingEntryInsteadOfPushingItToTheOwnJira(): void
    {
        $this->client->request(Request::METHOD_GET, '/jira/connect/1');
        $this->assertStatusCode(302);

        $this->client->request(Request::METHOD_GET, '/jiraoauthcallback', [
            'tsid' => 1,
            'oauth_token' => 'issued-token',
            'oauth_verifier' => 'verifier',
        ]);

        $this->assertStatusCode(302);
        // Like the push, the callback transfers one entry, the oldest of the two.
        self::assertSame(['internal:INT-5'], $this->booked);
        self::assertSame('INT-5', $this->dbal->fetchOne('SELECT ticket FROM entries WHERE id = ?', [$this->entryId]));
        self::assertSame('TIM-1', $this->dbal->fetchOne('SELECT internal_jira_ticket_original_key FROM entries WHERE id = ?', [$this->entryId]));
    }

    /**
     * The remap of the oldest entry is stored before its worklog is booked. A booking
     * the internal Jira refuses ends the callback's transfer all the same: it remaps
     * no further entry, and the internal ticket system's sync run books the mirror.
     */
    public function testABookingRefusedAfterTheRemapEndsTheTransfer(): void
    {
        $this->internalPushRefused = true;
        $this->client->request(Request::METHOD_GET, '/jira/connect/1');
        $this->assertStatusCode(302);

        $this->client->request(Request::METHOD_GET, '/jiraoauthcallback', [
            'tsid' => 1,
            'oauth_token' => 'issued-token',
            'oauth_verifier' => 'verifier',
        ]);

        $this->assertStatusCode(302);
        self::assertSame([], $this->booked);
        self::assertSame('INT-5', $this->dbal->fetchOne('SELECT ticket FROM entries WHERE id = ?', [$this->entryId]));
        self::assertSame('TIM-2', $this->dbal->fetchOne('SELECT ticket FROM entries WHERE id = ?', [$this->laterId]));
    }

    /**
     * #1110: before its push the callback decides the user's worklog creates whose answer may
     * have been lost, so such an entry takes its worklog over instead of being refused.
     */
    public function testTheCallbackDecidesTheUsersLostCreatesBeforeItsPush(): void
    {
        $reconciler = $this->createMock(WorklogCreateReconciler::class);
        $reconciler->expects(self::once())->method('settleOfAuthor')
            ->with(
                self::callback(static fn (User $user): bool => 1 === $user->getId()),
                self::callback(static fn (TicketSystem $ticketSystem): bool => 1 === $ticketSystem->getId()),
                10,
            )
            ->willReturn([]);
        self::getContainer()->set(WorklogCreateReconciler::class, $reconciler);
        $this->client->request(Request::METHOD_GET, '/jira/connect/1');
        $this->assertStatusCode(302);

        $this->client->request(Request::METHOD_GET, '/jiraoauthcallback', [
            'tsid' => 1,
            'oauth_token' => 'issued-token',
            'oauth_verifier' => 'verifier',
        ]);

        $this->assertStatusCode(302);
    }

    private function jira(string $system): JiraOAuthApiService
    {
        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('createAuthorizationRequest')->willReturn(
            new JiraAuthorizationRequest('https://jira.example.com/plugins/servlet/oauth/authorize?oauth_token=issued-token', 'issued-token'),
        );
        $api->method('searchTicket')->willReturnCallback(static function (): stdClass {
            $issue = new stdClass();
            $issue->key = 'INT-5';
            $result = new stdClass();
            $result->issues = [$issue];

            return $result;
        });
        $api->method('updateEntryJiraWorkLog')->willReturnCallback(function (Entry $entry) use ($system): void {
            if ('internal' === $system && $this->internalPushRefused) {
                throw new JiraApiException('Jira refused the worklog', 400);
            }

            $this->booked[] = $system . ':' . $entry->getTicket();
            $entry->setWorklogId(9001);
            $entry->setSyncedToTicketsystem(true);
        });

        return $api;
    }
}
