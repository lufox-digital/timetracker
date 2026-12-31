<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service;

use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\TicketSystemType;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Exception\SubticketSyncException;
use App\Repository\ProjectRepository;
use App\Service\FrozenClock;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Integration\Jira\JiraRequestDeadline;
use App\Service\SubticketSyncService;
use App\ValueObject\Sync\SubticketSyncResult;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use JsonException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;
use RuntimeException;
use Stringable;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Throwable;

use function array_map;
use function assert;
use function in_array;
use function json_encode;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * @internal
 *
 * @coversNothing
 */
#[AllowMockObjectsWithoutExpectations]
final class SubticketSyncServiceTest extends TestCase
{
    // Fixed clock so the sync timestamp is deterministic.
    private const SYNC_TIME = '2024-01-15 12:00:00';

    private function createService(
        ManagerRegistry $managerRegistry,
        JiraOAuthApiFactory $jiraOAuthApiFactory,
        LoggerInterface $logger = new NullLogger(),
        ?JiraRequestDeadline $jiraRequestDeadline = null,
    ): SubticketSyncService {
        $urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnMap([
            ['jiraConnect', ['ticketSystem' => 0], UrlGeneratorInterface::ABSOLUTE_PATH, '/jira/connect/0'],
            ['jiraConnect', ['ticketSystem' => 1], UrlGeneratorInterface::ABSOLUTE_PATH, '/jira/connect/1'],
        ]);

        return new SubticketSyncService($managerRegistry, $jiraOAuthApiFactory, new FrozenClock(self::SYNC_TIME), $urlGenerator, $jiraRequestDeadline ?? new JiraRequestDeadline(new FrozenClock(self::SYNC_TIME)), $logger);
    }

    public function testProjectNotFoundThrows404(): void
    {
        $repo = $this->createMock(ObjectRepository::class);
        $repo->method('find')->willReturn(null);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($repo);
        $factory = $this->createMock(JiraOAuthApiFactory::class);
        assert($factory instanceof JiraOAuthApiFactory);

        $subticketSyncService = $this->createService($registry, $factory);
        $this->expectException(Exception::class);
        $this->expectExceptionMessageIsOrContains('Project does not exist');
        $this->expectExceptionCode(404);
        $subticketSyncService->syncProjectSubtickets(123);
    }

    public function testNoTicketSystemConfigured(): void
    {
        $project = $this->createConfiguredMock(Project::class, [
            'getTicketSystem' => null,
        ]);

        $subticketSyncService = $this->createServiceForProjectMock($project);
        $this->expectSyncException('No ticket system configured for project');
        $subticketSyncService->syncProjectSubtickets(1);
    }

    public function testNullMainTicketsClearsSubticketsIfPresent(): void
    {
        $project = $this->createMock(Project::class);
        $project->method('getTicketSystem')->willReturn($this->createMock(TicketSystem::class));
        $project->method('getJiraTicket')->willReturn(null);
        $project->method('getSubtickets')->willReturn('something');
        $project->expects(self::once())->method('setSubtickets')->with('');

        $repo = $this->createMock(ObjectRepository::class);
        $repo->method('find')->willReturn($project);

        $om = $this->createMock(ObjectManager::class);
        $om->expects(self::once())->method('persist')->with($project);
        $om->expects(self::once())->method('flush');

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($repo);
        $registry->method('getManager')->willReturn($om);
        $factory = $this->createMock(JiraOAuthApiFactory::class);
        assert($factory instanceof JiraOAuthApiFactory);

        $subticketSyncService = $this->createService($registry, $factory);
        $result = $subticketSyncService->syncProjectSubtickets(1);
        self::assertSame([], $result);
    }

    public function testNoProjectLeadThrows(): void
    {
        $project = $this->createMock(Project::class);
        $project->method('getTicketSystem')->willReturn($this->createJiraSystemMock());
        $project->method('getJiraTicket')->willReturn('ABC-1');
        $project->method('getProjectLead')->willReturn(null);
        $project->method('getName')->willReturn('P1');

        $subticketSyncService = $this->createServiceForProjectMock($project);
        $this->expectSyncException('The project has no project lead.');
        $subticketSyncService->syncProjectSubtickets(1);
    }

    public function testNoTokenForTicketSystemThrows(): void
    {
        $ticketSystem = $this->createJiraSystemMock();
        $user = $this->createMock(User::class);
        $user->expects(self::once())->method('getTicketSystemAccessToken')->with($ticketSystem)->willReturn(null);
        $user->method('getUsername')->willReturn('dev');

        $project = $this->createMock(Project::class);
        $project->method('getTicketSystem')->willReturn($ticketSystem);
        $project->method('getJiraTicket')->willReturn('ABC-1');
        $project->method('getProjectLead')->willReturn($user);
        $project->method('getName')->willReturn('P1');

        $subticketSyncService = $this->createServiceForProjectMock($project);
        $this->expectSyncException('The Jira connection of dev (project lead) to "" is missing or no longer valid.');
        $subticketSyncService->syncProjectSubtickets(1);
    }

    public function testHappyPathMergesAndSortsSubtickets(): void
    {
        $ticketSystem = $this->createJiraSystemMock();
        $user = $this->createMock(User::class);
        $user->expects(self::once())->method('getTicketSystemAccessToken')->with($ticketSystem)->willReturn('tok');
        $user->method('getUsername')->willReturn('dev');

        $mock = $this->getMockBuilder(Project::class)
            ->onlyMethods(['getTicketSystem', 'getJiraTicket', 'getProjectLead', 'setSubtickets', 'setSubticketsSyncedAt'])
            ->getMock();
        $mock->method('getTicketSystem')->willReturn($ticketSystem);
        $mock->method('getJiraTicket')->willReturn('DEF-2, ABC-1');
        $mock->method('getProjectLead')->willReturn($user);
        $mock->expects(self::once())->method('setSubtickets')->with(self::callback(static function (string $arg): bool {
            $expected = ['ABC-1', 'ABC-2', 'DEF-2'];
            sort($expected);
            $actualArray = explode(',', $arg);
            sort($actualArray);

            return $expected === $actualArray;
        }));
        // The sync stamps the (frozen) sync time on the project.
        $mock->expects(self::once())->method('setSubticketsSyncedAt')->with(self::callback(
            static fn (DateTimeImmutable $when): bool => self::SYNC_TIME === $when->format('Y-m-d H:i:s'),
        ));

        $repo = $this->createMock(ObjectRepository::class);
        $repo->method('find')->willReturn($mock);

        $om = $this->createMock(ObjectManager::class);
        $om->expects(self::once())->method('persist')->with($mock);
        $om->expects(self::once())->method('flush');

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($repo);
        $registry->method('getManager')->willReturn($om);

        $jiraApi = $this->createMock(JiraOAuthApiService::class);
        $jiraApi->expects(self::once())->method('boundRequests')->willReturnSelf();
        $jiraApi->expects(self::exactly(2))
            ->method('getSubtickets')
            ->willReturnCallback(static fn (string $main): array => 'ABC-1' === $main ? ['ABC-2'] : []);

        $factory = $this->createMock(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($jiraApi);
        assert($factory instanceof JiraOAuthApiFactory);

        $subticketSyncService = $this->createService($registry, $factory);
        $result = $subticketSyncService->syncProjectSubtickets(1);

        self::assertSame(['ABC-1', 'ABC-2', 'DEF-2'], $result);
    }

    #[DataProvider('blankMainTickets')]
    public function testBlankMainTicketClearsWithoutAskingJira(string $blank): void
    {
        $project = $this->createProject(1, $this->createJiraSystem(1), $this->createLead())->setSubtickets('OLD-1');
        // The column can hold a blank text that no setter wrote.
        new ReflectionProperty(Project::class, 'jiraTicket')->setValue($project, $blank);

        self::assertSame([], $this->createLoopService([])->syncProjectSubtickets($project));
        self::assertSame([], $this->askedTickets);
        self::assertSame('', $project->getSubtickets());
        self::assertSame(self::SYNC_TIME, $project->getSubticketsSyncedAt()?->format('Y-m-d H:i:s'));
    }

    /** @return iterable<string, array{string}> */
    public static function blankMainTickets(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => [' '];
        yield 'commas' => [', ,'];
    }

    public function testEmptyPartsOfTheMainTicketListAreLeftOut(): void
    {
        $project = $this->createProject(1, $this->createJiraSystem(1), $this->createLead())->setJiraTicket('ABC-1, ,ABC-3,');

        self::assertSame(['ABC-1', 'ABC-3'], $this->createLoopService([])->syncProjectSubtickets($project));
        self::assertSame(['ABC-1', 'ABC-3'], $this->askedTickets);
    }

    public function testATicketSystemThatIsNotJiraIsRefusedWithoutARequest(): void
    {
        $otrs = $this->createJiraSystem(1)->setType(TicketSystemType::OTRS)->setName('Helpdesk');
        $project = $this->createProject(1, $otrs, $this->createLead());

        $failure = $this->failureOf($this->createLoopService([]), $project);

        self::assertSame(400, $failure->getCode());
        self::assertStringContainsString('Helpdesk', $failure->getMessage());
        self::assertSame([], $this->askedTickets);
    }

    public function testRefusedAndMissingConnectionGiveTheSameMessageWithTheLead(): void
    {
        $system = $this->createJiraSystem(1);
        $authorizeUrl = 'https://jira.example.com/authorize?state=secret-state';
        $refusal = new JiraApiUnauthorizedException('401 - Unauthorized. Please authorize: ' . $authorizeUrl, 401, $authorizeUrl);
        $logger = $this->createRecordingLogger();

        $refused = $this->failureOf($this->createLoopService(['ABC-1' => $refusal], $logger), $this->createProject(1, $system, $this->createLead()));
        $missing = $this->failureOf($this->createLoopService([], $logger), $this->createProject(1, $system, $this->createLead(token: '')));

        self::assertSame(400, $refused->getCode());
        self::assertSame(
            'The Jira connection of pat.lead (project lead) to "Jira 1" is missing or no longer valid. pat.lead has to open this address in TimeTracker and allow the access: /jira/connect/1',
            $refused->getMessage(),
        );
        self::assertSame($refused->getMessage(), $missing->getMessage());
        self::assertSame($refused->getCode(), $missing->getCode());

        self::assertCount(2, $logger->records);
        foreach ($logger->records as $record) {
            self::assertSame(['project' => 1, 'user' => 7, 'ticketSystem' => 1], $record['context']);
            self::assertStringNotContainsString('pat.lead', json_encode($record, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('secret-state', json_encode($record, JSON_THROW_ON_ERROR));
        }
    }

    #[DataProvider('jiraFailures')]
    public function testAJiraFailureIsA502WithAFixedText(Throwable $cause): void
    {
        $logger = $this->createRecordingLogger();
        $project = $this->createProject(1, $this->createJiraSystem(1), $this->createLead())->setSubtickets('OLD-1');

        $failure = $this->failureOf($this->createLoopService(['ABC-1' => $cause], $logger), $project);

        self::assertSame(502, $failure->getCode());
        self::assertSame('Jira could not be reached or did not give a usable answer. The server log has the details.', $failure->getMessage());
        self::assertSame($cause, $failure->getPrevious());
        self::assertSame('OLD-1', $project->getSubtickets());
        self::assertCount(1, $logger->records);
        self::assertSame($cause, $logger->records[0]['context']['exception'] ?? null);
    }

    /** @return iterable<string, array{Throwable}> */
    public static function jiraFailures(): iterable
    {
        yield 'answer with an error' => [new JiraApiException('Unknown Guzzle exception: 403 at jira.internal', 403)];
        yield 'HTML page instead of JSON' => [new JsonException('Syntax error')];
    }

    public function testAnyOtherFailureIsA500WithAFixedText(): void
    {
        $failure = $this->failureOf(
            $this->createLoopService(['ABC-1' => new RuntimeException('SQLSTATE[42S22] secret_column')]),
            $this->createProject(1, $this->createJiraSystem(1), $this->createLead()),
        );

        self::assertSame(500, $failure->getCode());
        self::assertSame('An internal error occurred. The server log has the details.', $failure->getMessage());
    }

    public function testTheRunGoesOnAfterAFailedProjectAndReportsEachResult(): void
    {
        $system = $this->createJiraSystem(1);
        $projects = [
            $this->createProject(1, $system, $this->createLead()),
            $this->createProject(2, $system, null),
            $this->createProject(3, $system, $this->createLead()),
        ];
        $service = $this->createLoopService(['ABC-1' => $this->answered503()]);

        $calls = [];
        $results = $service->syncProjects($projects, static function (Project $project, ?SubticketSyncResult $result) use (&$calls): void {
            $calls[] = [$project->getId(), $result?->failure?->getCode(), $result?->subtickets];
        });

        self::assertSame([502, 400, null], array_map(static fn (SubticketSyncResult $result): ?int => $result->failure?->getCode(), $results));
        self::assertSame($projects, array_map(static fn (SubticketSyncResult $result): Project => $result->project, $results));
        self::assertSame(['ABC-3'], $results[2]->subtickets);
        self::assertSame([
            [1, null, null], [1, 502, []],
            [2, null, null], [2, 400, []],
            [3, null, null], [3, null, ['ABC-3']],
        ], $calls);
    }

    #[DataProvider('refusedConnections')]
    public function testWithoutAConnectionTheOtherProjectsOfThatTicketSystemAreSkippedAtOnce(Throwable $cause): void
    {
        $silent = $this->createJiraSystem(1);
        $other = $this->createJiraSystem(2);
        $service = $this->createLoopService(['ABC-1' => new JiraApiException('Unknown Guzzle exception', 0, null, $cause)]);

        $results = $service->syncProjects([
            $this->createProject(1, $silent, $this->createLead()),
            $this->createProject(2, $silent, $this->createLead()),
            $this->createProject(3, $other, $this->createLead()),
        ]);

        self::assertSame(['ABC-1', 'ABC-3'], $this->askedTickets, 'project 2 must not wait for the same ticket system again');
        self::assertSame([504, 504, null], array_map(static fn (SubticketSyncResult $result): ?int => $result->failure?->getCode(), $results));
        self::assertSame($results[0]->failure?->getMessage(), $results[1]->failure?->getMessage());
    }

    /** @return iterable<string, array{Throwable}> */
    public static function refusedConnections(): iterable
    {
        $request = new Request('GET', 'https://jira.example.com/rest/api/latest/issue/ABC-1');

        yield 'refused' => [new ConnectException('cURL error 7', $request)];
        yield 'not made in time' => [new ConnectTimeoutException('cURL error 28', $request)];
    }

    /**
     * @param list<int>    $late  the projects whose request ends without an answer in time
     * @param list<string> $asked
     */
    #[DataProvider('lateAnswers')]
    public function testOnlyTwoLateAnswersInARowSkipTheOtherProjects(Throwable $cause, array $late, array $asked): void
    {
        $system = $this->createJiraSystem(1);
        $failures = [];
        foreach ($late as $id) {
            $failures['ABC-' . $id] = new JiraApiException('Unknown Guzzle exception', 0, null, $cause);
        }

        $results = $this->createLoopService($failures)->syncProjects(array_map(
            fn (int $id): Project => $this->createProject($id, $system, $this->createLead()),
            [1, 2, 3, 4],
        ));

        self::assertSame($asked, $this->askedTickets);
        foreach ($results as $result) {
            $answered = in_array((string) $result->project->getJiraTicket(), $asked, true) && !in_array($result->project->getId(), $late, true);
            self::assertSame($answered ? null : 504, $result->failure?->getCode());
        }
    }

    /** @return iterable<string, array{Throwable, list<int>, list<string>}> */
    public static function lateAnswers(): iterable
    {
        $request = new Request('GET', 'https://jira.example.com/rest/api/latest/issue/ABC-1');
        $causes = [
            'no answer in time' => new NetworkTimeoutException('cURL error 28', $request),
            'answer not complete in time' => new ResponseTimeoutException('cURL error 28', $request, new Response(200)),
            '504 of a proxy' => new ServerException('Gateway Time-out', $request, new Response(504)),
        ];

        foreach ($causes as $name => $cause) {
            yield $name . ', once' => [$cause, [1], ['ABC-1', 'ABC-2', 'ABC-3', 'ABC-4']];
            yield $name . ', twice in a row' => [$cause, [1, 2], ['ABC-1', 'ABC-2']];
            yield $name . ', twice with an answer in between' => [$cause, [1, 3], ['ABC-1', 'ABC-2', 'ABC-3', 'ABC-4']];
        }
    }

    public function testAProjectThatNeedsNoRequestIsNoAnswerInBetween(): void
    {
        $system = $this->createJiraSystem(1);
        $late = new JiraApiException('Unknown Guzzle exception', 0, null, new NetworkTimeoutException('cURL error 28', new Request('GET', 'https://jira.example.com')));

        $this->createLoopService(['ABC-1' => $late, 'ABC-3' => $late])->syncProjects([
            $this->createProject(1, $system, $this->createLead()),
            $this->createProject(2, $system, null),
            $this->createProject(3, $system, $this->createLead()),
            $this->createProject(4, $system, $this->createLead()),
        ]);

        self::assertSame(['ABC-1', 'ABC-3'], $this->askedTickets);
    }

    public function testAnAnswerWithAnErrorDoesNotSkipTheOtherProjects(): void
    {
        $system = $this->createJiraSystem(1);

        $this->createLoopService(['ABC-1' => $this->answered503(), 'ABC-2' => $this->answered503()])->syncProjects([
            $this->createProject(1, $system, $this->createLead()),
            $this->createProject(2, $system, $this->createLead()),
            $this->createProject(3, $system, $this->createLead()),
        ]);

        self::assertSame(['ABC-1', 'ABC-2', 'ABC-3'], $this->askedTickets);
    }

    public function testABrokenConnectionIsNoAnswerInBetween(): void
    {
        $system = $this->createJiraSystem(1);
        $request = new Request('GET', 'https://jira.example.com');
        $late = new JiraApiException('Unknown Guzzle exception', 0, null, new NetworkTimeoutException('cURL error 28', $request));
        $broken = new JiraApiException('Unknown Guzzle exception', 0, null, new NetworkException('cURL error 56', $request));

        $this->createLoopService(['ABC-1' => $late, 'ABC-2' => $broken, 'ABC-3' => $late])->syncProjects(array_map(
            fn (int $id): Project => $this->createProject($id, $system, $this->createLead()),
            [1, 2, 3, 4],
        ));

        self::assertSame(['ABC-1', 'ABC-2', 'ABC-3'], $this->askedTickets);
    }

    /**
     * @param array<string, int>       $seconds  what the requests for a main ticket take
     * @param array<string, Throwable> $failures
     * @param list<string>             $expected
     */
    #[DataProvider('runsInAWebRequest')]
    public function testAWebRequestNamesTheProjectsThatItsTimeIsNotEnoughFor(array $seconds, array $failures, array $expected, bool $limited = true): void
    {
        $system = $this->createJiraSystem(1);
        $service = $this->createLoopService($failures, seconds: $seconds);
        if ($limited) {
            $service->limitToWebRequest();
        }

        $results = $service->syncProjects([
            $this->createProject(1, $system, $this->createLead()),
            $this->createProject(2, $system, $this->createLead()),
            $this->createProject(3, $system, $this->createLead()),
            $this->createProject(4, $system, $this->createLead()),
        ]);

        self::assertSame($expected, array_map(
            static fn (SubticketSyncResult $result): string => $result->tried ? (string) ($result->failure?->getCode() ?? 'synced') : 'not tried',
            $results,
        ));
    }

    /** @return iterable<string, array{0: array<string, int>, 1: array<string, Throwable>, 2: list<string>, 3?: bool}> */
    public static function runsInAWebRequest(): iterable
    {
        $late = new JiraApiException('Unknown Guzzle exception', 0, null, new NetworkTimeoutException('cURL error 28', new Request('GET', 'https://jira.example.com')));
        $error = new JiraApiException('Unknown Guzzle exception', 500);

        yield 'enough for all' => [['ABC-1' => 4, 'ABC-2' => 4, 'ABC-3' => 4, 'ABC-4' => 4], [], ['synced', 'synced', 'synced', 'synced']];
        yield 'used up between two projects' => [['ABC-1' => 9, 'ABC-2' => 9], [], ['synced', 'synced', 'not tried', 'not tried']];
        yield 'used up during a project' => [['ABC-1' => 9, 'ABC-2' => 11], ['ABC-2' => $late], ['synced', 'not tried', 'not tried', 'not tried']];
        yield 'a failure with time left stays one' => [['ABC-1' => 9], ['ABC-1' => $error], ['502', 'synced', 'synced', 'synced']];
        yield 'a refused connection stays one without time left' => [['ABC-1' => 18], ['ABC-1' => new JiraApiUnauthorizedException('401 - Unauthorized', 401)], ['400', 'not tried', 'not tried', 'not tried']];
        yield 'silent within the time' => [['ABC-1' => 8, 'ABC-2' => 8], ['ABC-1' => $late, 'ABC-2' => $late], ['504', '504', '504', '504']];
        yield 'without a web request' => [['ABC-1' => 60, 'ABC-2' => 60], [], ['synced', 'synced', 'synced', 'synced'], false];
    }

    #[DataProvider('failuresWhileTimeIsLeft')]
    public function testOnlyASlowJiraInAWebRequestNamesTheCommand(Throwable $cause, bool $limited, int $status, bool $namesTheCommand): void
    {
        $service = $this->createLoopService(['ABC-1' => new JiraApiException('Unknown Guzzle exception', 0, null, $cause)], seconds: ['ABC-1' => 10]);
        if ($limited) {
            $service->limitToWebRequest();
        }

        $failure = $this->failureOf($service, $this->createProject(1, $this->createJiraSystem(1), $this->createLead()));

        self::assertSame($status, $failure->getCode());
        self::assertSame($namesTheCommand
            ? 'Jira was reached, but gave no answer within 10 seconds, the limit in a web request. The command tt:sync-subtickets waits longer.'
            : 'Jira could not be reached or did not give a usable answer. The server log has the details.', $failure->getMessage());
    }

    /** @return iterable<string, array{Throwable, bool, int, bool}> */
    public static function failuresWhileTimeIsLeft(): iterable
    {
        $request = new Request('GET', 'https://jira.example.com/rest/api/latest/search');

        yield 'no answer in time' => [new NetworkTimeoutException('cURL error 28', $request), true, 504, true];
        yield 'answer not complete in time' => [new ResponseTimeoutException('cURL error 28', $request, new Response(200)), true, 504, true];
        yield 'no answer in time, in the command' => [new NetworkTimeoutException('cURL error 28', $request), false, 504, false];
        yield 'no connection' => [new ConnectException('cURL error 7', $request), true, 504, false];
        yield 'no connection in time' => [new ConnectTimeoutException('cURL error 28', $request), true, 504, false];
        yield '504 of a proxy' => [new ServerException('Gateway Time-out', $request, new Response(504)), true, 504, false];
        yield 'answer with an error' => [new ServerException('Service Unavailable', $request, new Response(503)), true, 502, false];
    }

    public function testAProjectThatNeedsMoreThanAWebRequestSaysSo(): void
    {
        $late = new JiraApiException('Unknown Guzzle exception', 0, null, new NetworkTimeoutException('cURL error 28', new Request('GET', 'https://jira.example.com')));
        $service = $this->createLoopService(['ABC-1' => $late], seconds: ['ABC-1' => 20]);
        $service->limitToWebRequest();

        $failure = $this->failureOf($service, $this->createProject(1, $this->createJiraSystem(1), $this->createLead()));

        self::assertSame(502, $failure->getCode());
        self::assertStringContainsString('tt:sync-subtickets', $failure->getMessage());
    }

    public function testTheRunStopsWhenTheDatabaseTakesNoMoreWrites(): void
    {
        $system = $this->createJiraSystem(1);
        $service = $this->createLoopService(['ABC-1' => new RuntimeException('deadlock')], open: false);

        try {
            $service->syncProjects([
                $this->createProject(1, $system, $this->createLead()),
                $this->createProject(2, $system, $this->createLead()),
            ]);
            self::fail('A closed entity manager must end the run.');
        } catch (SubticketSyncException $subticketSyncException) {
            self::assertSame(500, $subticketSyncException->getCode());
            self::assertSame(['ABC-1'], $this->askedTickets);
        }
    }

    public function testAFullRunClearsProjectsWithoutAMainTicketAndSelectsTheOthers(): void
    {
        $project = $this->createProject(1, $this->createJiraSystem(1), $this->createLead());
        $repository = $this->createMock(ProjectRepository::class);
        $repository->expects(self::once())->method('clearSubticketsWithoutMainTicket')
            ->with(self::callback(static fn (DateTimeInterface $at): bool => self::SYNC_TIME === $at->format('Y-m-d H:i:s')));
        $repository->expects(self::once())->method('findForSubticketSync')->willReturn([$project]);
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($repository);

        self::assertSame([$project], $this->createService($registry, self::createStub(JiraOAuthApiFactory::class))->startFullRun());
    }

    public function testAFullRunThatCannotStartAnswersAFixedText(): void
    {
        $cause = new RuntimeException('Deadlock found when trying to get lock');
        $repository = self::createStub(ProjectRepository::class);
        $repository->method('clearSubticketsWithoutMainTicket')->willThrowException($cause);
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($repository);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::anything(), ['exception' => $cause]);

        try {
            $this->createService($registry, self::createStub(JiraOAuthApiFactory::class), $logger)->startFullRun();
            self::fail('A run that cannot start must say so.');
        } catch (SubticketSyncException $subticketSyncException) {
            self::assertSame(500, $subticketSyncException->getCode());
            self::assertSame('An internal error occurred. The server log has the details.', $subticketSyncException->getMessage());
        }
    }

    /** @var list<string> the main tickets Jira was asked for, in order */
    private array $askedTickets = [];

    /**
     * A service whose Jira answers without subtickets, or throws what $failures holds for a main ticket.
     *
     * @param array<string, Throwable> $failures
     * @param array<string, int>       $seconds  what the requests for a main ticket take
     */
    private function createLoopService(array $failures, LoggerInterface $logger = new NullLogger(), bool $open = true, array $seconds = []): SubticketSyncService
    {
        $clock = new TestClock();
        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('boundRequests')->willReturnSelf();
        $api->method('getSubtickets')->willReturnCallback(function (string $mainTicket) use ($failures, $clock, $seconds): array {
            $this->askedTickets[] = $mainTicket;
            $clock->setTestNow($clock->now()->modify(sprintf('+%d seconds', $seconds[$mainTicket] ?? 0)));
            if (isset($failures[$mainTicket])) {
                throw $failures[$mainTicket];
            }

            return [];
        });
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);

        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn($open);
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($entityManager);

        return $this->createService($registry, $factory, $logger, new JiraRequestDeadline($clock));
    }

    private function failureOf(SubticketSyncService $subticketSyncService, Project $project): SubticketSyncException
    {
        try {
            $subticketSyncService->syncProjectSubtickets($project);
        } catch (SubticketSyncException $subticketSyncException) {
            return $subticketSyncException;
        }

        self::fail('The sync must fail.');
    }

    private function answered503(): JiraApiException
    {
        return new JiraApiException('Unknown Guzzle exception', 503, null, new ServerException(
            'Service Unavailable',
            new Request('GET', 'https://jira.example.com/rest/api/latest/issue/ABC-1'),
            new Response(503),
        ));
    }

    private function createProject(int $id, TicketSystem $ticketSystem, ?User $lead): Project
    {
        return new Project()->setId($id)->setName('P' . $id)->setTicketSystem($ticketSystem)
            ->setProjectLead($lead)->setJiraTicket(sprintf('ABC-%d', $id));
    }

    private function createJiraSystem(int $id): TicketSystem
    {
        $ticketSystem = new TicketSystem()->setName('Jira ' . $id)->setType(TicketSystemType::JIRA);
        new ReflectionProperty(TicketSystem::class, 'id')->setValue($ticketSystem, $id);

        return $ticketSystem;
    }

    private function createLead(string $token = 'token'): User
    {
        $lead = self::createStub(User::class);
        $lead->method('getId')->willReturn(7);
        $lead->method('getUsername')->willReturn('pat.lead');
        $lead->method('getTicketSystemAccessToken')->willReturn($token);

        return $lead;
    }

    private function createJiraSystemMock(): TicketSystem
    {
        $ticketSystem = $this->createMock(TicketSystem::class);
        $ticketSystem->method('getType')->willReturn(TicketSystemType::JIRA);

        return $ticketSystem;
    }

    /**
     * @return AbstractLogger&object{records: list<array{message: string, context: array<mixed>}>}
     */
    private function createRecordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['message' => (string) $message, 'context' => $context];
            }
        };
    }

    /**
     * Creates the service with a repository that returns $project for any find().
     */
    private function createServiceForProjectMock(Project $project): SubticketSyncService
    {
        $repo = $this->createMock(ObjectRepository::class);
        $repo->method('find')->willReturn($project);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($repo);
        $factory = $this->createMock(JiraOAuthApiFactory::class);
        assert($factory instanceof JiraOAuthApiFactory);

        return $this->createService($registry, $factory);
    }

    private function expectSyncException(string $message): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessageIsOrContains($message);
        $this->expectExceptionCode(400);
    }
}
