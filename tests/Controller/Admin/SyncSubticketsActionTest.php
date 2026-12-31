<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Admin;

use App\Dto\Jira\JiraAuthorizationRequest;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\UserTicketsystem;
use App\Enum\TicketSystemType;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Service\ClockInterface;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Integration\Jira\JiraRequestDeadline;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\AbstractWebTestCase;
use Tests\Service\TestClock;
use Throwable;

use function array_column;
use function assert;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * The answers of the two subticket routes and of the sync at save. The logged-in admin reads German.
 *
 * @internal
 *
 * @coversNothing
 */
final class SyncSubticketsActionTest extends AbstractWebTestCase
{
    private const string CONNECTION_MISSING_DE = 'Die Jira-Verbindung von i.myself (Projekt-Leitung) zu „testSystem“ fehlt oder ist nicht mehr gültig. i.myself muss diese Adresse in TimeTracker öffnen und den Zugriff erlauben: /jira/connect/1';

    private const string JIRA_FAILED_DE = 'Jira war nicht erreichbar oder hat keine brauchbare Antwort gegeben. Einzelheiten stehen im Server-Log.';

    private const string AUTHORIZE_URL = 'https://jira.example.com/authorize?state=secret-state';

    public function testSyncAllSucceedsWhenNoProjectNeedsASync(): void
    {
        // None of the seeded projects has a ticket system.
        self::assertSame(['success' => true, 'synced' => 0, 'failed' => [], 'not_tried' => []], $this->post('/projects/syncsubtickets', 200));
    }

    public function testSyncAllNamesEachFailedProjectAndSyncsTheOthers(): void
    {
        $this->bindToJira(1, 'ABC-1');
        $this->bindToJira(2, 'ABC-2');
        $this->bindToJira(3, 'ABC-3');
        $this->jiraAnswers(['ABC-1' => $this->refusal(), 'ABC-2' => new JiraApiException('cURL error 7: jira.internal port 443')]);

        $answer = $this->post('/projects/syncsubtickets', 200);

        self::assertSame([
            'success' => false,
            'synced' => 1,
            'failed' => [
                ['project_id' => 1, 'project' => 'Das Kuchenbacken', 'customer' => 'Der Bäcker von nebenan', 'reason' => self::CONNECTION_MISSING_DE],
                ['project_id' => 2, 'project' => 'Attack Server', 'customer' => 'Der Bäcker von nebenan', 'reason' => self::JIRA_FAILED_DE],
            ],
            'not_tried' => [],
        ], $answer);
        self::assertSame('ABC-3,ABC-3-SUB', $this->storedProject(3)['subtickets']);
    }

    public function testSyncAllNamesTheProjectsThatTheTimeOfTheRequestIsNotEnoughFor(): void
    {
        foreach ([1, 2, 3] as $projectId) {
            $this->bindToJira($projectId, 'ABC-' . $projectId);
        }

        $clock = new TestClock();
        self::getContainer()->set(JiraRequestDeadline::class, new JiraRequestDeadline($clock));
        $this->jiraAnswers([], static function () use ($clock): void {
            $clock->setTestNow($clock->now()->modify('+18 seconds'));
        });

        $answer = $this->post('/projects/syncsubtickets', 200);

        self::assertSame([
            'success' => false,
            'synced' => 1,
            'failed' => [],
            'not_tried' => [
                ['project_id' => 2, 'project' => 'Attack Server', 'customer' => 'Der Bäcker von nebenan', 'ticket_system_id' => 1],
                ['project_id' => 3, 'project' => 'GlobalProject', 'customer' => 'Der Globale Customer', 'ticket_system_id' => 1],
            ],
        ], $answer);
        self::assertSame('ABC-1,ABC-1-SUB', $this->storedProject(1)['subtickets']);
        self::assertSame('', $this->storedProject(2)['subtickets']);
    }

    public function testSyncAllTriesNoProjectWhenTheRequestWaitedTooLongForTheSession(): void
    {
        $this->bindToJira(1, 'ABC-1');
        $this->bindToJira(2, 'ABC-2');
        $asked = 0;
        $this->jiraAnswers([], static function () use (&$asked): void {
            ++$asked;
        });
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $this->client->setServerParameters(['REQUEST_TIME_FLOAT' => $clock->now()->getTimestamp() - 24.0]);

        $answer = $this->post('/projects/syncsubtickets', 200);

        self::assertSame(0, $asked);
        self::assertSame([false, 0, []], [$answer['success'] ?? null, $answer['synced'] ?? null, $answer['failed'] ?? null]);
        self::assertIsArray($answer['not_tried'] ?? null);
        self::assertSame([1, 2], array_column($answer['not_tried'], 'project_id'));
    }

    #[DataProvider('webRequestsThatSync')]
    public function testEachWebRequestThatSyncsLimitsItsTime(string $path): void
    {
        $this->bindToJira(1, 'ABC-1');
        $seconds = [];
        $this->jiraAnswers([], static function () use (&$seconds): void {
            $deadline = self::getContainer()->get(JiraRequestDeadline::class);
            self::assertInstanceOf(JiraRequestDeadline::class, $deadline);
            $seconds[] = $deadline->requestSeconds();
        });

        '' === $path ? $this->saveProject('ABC-1') : $this->post($path, 200);

        self::assertSame([JiraRequestDeadline::REQUEST_SECONDS], $seconds);
    }

    /** @return iterable<string, array{string}> */
    public static function webRequestsThatSync(): iterable
    {
        yield 'all projects' => ['/projects/syncsubtickets'];
        yield 'one project' => ['/projects/1/syncsubtickets'];
        yield 'the save of a project' => [''];
    }

    public function testSyncAllAnswers500WhenNothingMoreCanBeStored(): void
    {
        $this->bindToJira(1, 'ABC-1');
        $entityManager = $this->entityManager();
        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('boundRequests')->willReturnSelf();
        $api->method('getSubtickets')->willReturnCallback(static function () use ($entityManager): never {
            $entityManager->close();

            throw new RuntimeException('SQLSTATE[40001] deadlock');
        });
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);

        self::assertSame('Ein interner Fehler ist aufgetreten. Einzelheiten stehen im Server-Log.', $this->post('/projects/syncsubtickets', 500)['message'] ?? null);
    }

    /**
     * A 401 would read as a lost session in the browser, although the session is fine.
     */
    public function testSyncOneAnswers400WhenJiraRefusesTheLead(): void
    {
        $this->bindToJira(1, 'ABC-1');
        $this->jiraAnswers(['ABC-1' => $this->refusal()]);

        $answer = $this->post('/projects/1/syncsubtickets', 400);

        self::assertSame(self::CONNECTION_MISSING_DE, $answer['message'] ?? null);
        self::assertStringNotContainsString('secret-state', json_encode($answer, JSON_THROW_ON_ERROR));
    }

    /**
     * The settings list only the Jira systems that book worklogs, so the message itself leads to the others.
     */
    public function testTheLeadOfAJiraWithoutTimeBookingGetsTheAddressThatConnectsExactlyThatSystem(): void
    {
        $this->bindToJira(1, 'ABC-1');
        $entityManager = $this->entityManager();
        $lead = $entityManager->find(User::class, 3);
        $project = $entityManager->find(Project::class, 2);
        assert($lead instanceof User && $project instanceof Project);
        $jira = new TicketSystem()->setName('Jira without booking')->setType(TicketSystemType::JIRA)->setBookTime(false)
            ->setUrl('https://jira.example.com')->setLogin('')->setPassword('')->setPublicKey('')->setPrivateKey('');
        $entityManager->persist($jira);
        $project->setTicketSystem($jira)->setProjectLead($lead)->setJiraTicket('DEF-1')->setActive(true);
        $entityManager->flush();
        $jiraId = (int) $jira->getId();
        $entityManager->clear();

        $connected = [];
        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('createAuthorizationRequest')->willReturn(new JiraAuthorizationRequest(self::AUTHORIZE_URL, 'fresh'));
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturnCallback(static function (User $user, TicketSystem $ticketSystem) use (&$connected, $api): JiraOAuthApiService {
            $connected[] = [$user->getId(), $ticketSystem->getId()];

            return $api;
        });
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
        $this->client->disableReboot();

        $message = $this->post('/projects/2/syncsubtickets', 400)['message'] ?? null;

        self::assertIsString($message);
        self::assertStringEndsWith(': /jira/connect/' . $jiraId, $message);

        $this->logInSession('i.myself');
        $this->client->request('GET', '/jira/connect/' . $jiraId);

        $this->assertStatusCode(302);
        self::assertSame(self::AUTHORIZE_URL, $this->client->getResponse()->headers->get('Location'));
        self::assertSame([[3, $jiraId]], $connected);
    }

    #[DataProvider('failuresOfTheSync')]
    public function testSyncOneAnswersAFixedTextWhenTheSyncFails(Throwable $failure, int $status, string $message): void
    {
        $this->bindToJira(1, 'ABC-1');
        $this->jiraAnswers(['ABC-1' => $failure]);

        self::assertSame($message, $this->post('/projects/1/syncsubtickets', $status)['message'] ?? null);
    }

    /** @return iterable<string, array{Throwable, int, string}> */
    public static function failuresOfTheSync(): iterable
    {
        yield 'Jira answers with an error' => [new JiraApiException('Unknown Guzzle exception: 403 at jira.internal', 403), 502, self::JIRA_FAILED_DE];
        yield 'Jira does not answer in time' => [
            new JiraApiException('Unknown Guzzle exception', 0, null, new NetworkTimeoutException('cURL error 28', new Request('GET', 'https://jira.example.com'))), 504,
            'Jira wurde erreicht, hat aber nicht innerhalb von 10 Sekunden geantwortet, der Grenze in einer Web-Anfrage. Der Befehl tt:sync-subtickets wartet länger.',
        ];
        yield 'Jira answers with an HTML page' => [new JsonException('Syntax error', 4), 502, self::JIRA_FAILED_DE];
        yield 'anything else' => [new RuntimeException('SQLSTATE[42S22] secret_column', 42), 500, 'Ein interner Fehler ist aufgetreten. Einzelheiten stehen im Server-Log.'];
    }

    public function testSyncOneAnswers404ForAnUnknownProject(): void
    {
        self::assertSame('Das Projekt existiert nicht', $this->post('/projects/99999/syncsubtickets', 404)['message'] ?? null);
    }

    public function testSavingAProjectWithoutATicketNumberStoresNullAndAsksNothing(): void
    {
        $this->bindToJira(1, 'ABC-1', subtickets: 'ABC-2');
        $factory = $this->createMock(JiraOAuthApiFactory::class);
        $factory->expects(self::never())->method('create');
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);

        $answer = $this->saveProject('');

        self::assertArrayNotHasKey('message', $answer);
        $stored = $this->storedProject(1);
        self::assertNull($stored['jira_ticket']);
        self::assertSame('', $stored['subtickets']);
    }

    public function testAFailedSyncAtSaveIsReportedInTheLanguageOfTheAdmin(): void
    {
        $this->bindToJira(1, 'ABC-1');
        $this->jiraAnswers(['ABC-1' => $this->refusal()]);

        self::assertSame(self::CONNECTION_MISSING_DE, $this->saveProject('ABC-1')['message'] ?? null);
    }

    private function refusal(): JiraApiUnauthorizedException
    {
        return new JiraApiUnauthorizedException('401 - Unauthorized. Please authorize: ' . self::AUTHORIZE_URL, 401, self::AUTHORIZE_URL);
    }

    /**
     * Makes the project an active one on Jira, led by i.myself, who has a stored connection.
     */
    private function bindToJira(int $projectId, string $jiraTicket, string $subtickets = ''): void
    {
        $entityManager = $this->entityManager();
        $jira = $entityManager->find(TicketSystem::class, 1);
        $lead = $entityManager->find(User::class, 3);
        $project = $entityManager->find(Project::class, $projectId);
        assert($jira instanceof TicketSystem && $lead instanceof User && $project instanceof Project);

        $jira->setType(TicketSystemType::JIRA);
        if (null === $lead->getTicketSystemAccessToken($jira)) {
            $connection = new UserTicketsystem()->setUser($lead)->setTicketSystem($jira)->setAccessToken('token')->setTokenSecret('secret');
            $entityManager->persist($connection);
        }

        $project->setTicketSystem($jira)->setProjectLead($lead)->setJiraTicket($jiraTicket)->setSubtickets($subtickets)->setActive(true);
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * Jira answers with one subticket for each main ticket, or fails as $failures says.
     *
     * @param array<string, Throwable> $failures
     * @param (Closure(): void)|null   $onRequest
     */
    private function jiraAnswers(array $failures, ?Closure $onRequest = null): void
    {
        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('boundRequests')->willReturnSelf();
        $api->method('getSubtickets')->willReturnCallback(static function (string $mainTicket) use ($failures, $onRequest): array {
            if ($onRequest instanceof Closure) {
                $onRequest();
            }

            return isset($failures[$mainTicket]) ? throw $failures[$mainTicket] : [$mainTicket . '-SUB'];
        });
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
    }

    /** @return array<array-key, mixed> */
    private function saveProject(string $jiraTicket): array
    {
        return $this->post('/project/save', 200, [
            'id' => 1, 'name' => 'Das Kuchenbacken', 'customer' => 1, 'jiraId' => 'SA', 'jiraTicket' => $jiraTicket,
            'active' => true, 'global' => false, 'estimation' => '0m', 'billing' => 0, 'offer' => '', 'cost_center' => '',
            'ticket_system' => 1, 'project_lead' => 3, 'technical_lead' => 1,
            'additionalInformationFromExternal' => false, 'internalJiraTicketSystem' => '', 'internalJiraProjectKey' => '',
        ]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    private function post(string $path, int $expectedStatus, array $body = []): array
    {
        $this->client->request('POST', $path, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
        $this->assertStatusCode($expectedStatus);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        return $answer;
    }

    /** @return array<string, mixed> */
    private function storedProject(int $projectId): array
    {
        $row = $this->entityManager()->getConnection()->fetchAssociative('SELECT jira_ticket, subtickets FROM projects WHERE id = ?', [$projectId]);
        self::assertIsArray($row);

        return $row;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
