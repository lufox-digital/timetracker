<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service;

use App\Dto\ExportTicketOptions;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\TicketSystemType;
use App\Exception\ExportTicketDataException;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Exception\Integration\Jira\JiraRequestDeadlineException;
use App\Repository\UserRepository;
use App\Service\ExportService;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use Closure;
use Doctrine\Persistence\ManagerRegistry;
use Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use ReflectionProperty;

use function array_map;
use function range;
use function str_contains;

/**
 * What the export does with an entry whose billable label Jira did not tell, and
 * how often it asks a ticket system that does not answer.
 *
 * @internal
 */
#[CoversClass(ExportService::class)]
final class ExportServiceTicketOptionsTest extends TestCase
{
    /** @var list<string> the calls the Jira doubles received, searches as their JQL */
    private array $calls = [];

    public function testFilterRemovesOnlyEntriesKnownToBeNotBillable(): void
    {
        $entries = [
            'billable' => $this->entry('TT-1'),
            'not billable' => $this->entry('TT-2'),
            'not returned' => $this->entry('TT-3'),
            'returned without labels' => $this->entry('TT-4'),
            'no ticket' => $this->entry(''),
            'no Jira' => new Entry()->setTicket('TT-1'),
            'Jira that books no time' => $this->entry('TT-1', $this->ticketSystem(2)->setBookTime(false)),
        ];
        $jira = $this->jira(static fn (): array => [
            (object) ['key' => 'TT-1', 'fields' => (object) ['labels' => ['billable']]],
            (object) ['key' => 'TT-2', 'fields' => (object) ['labels' => []]],
            (object) ['key' => 'TT-4', 'fields' => (object) []],
        ]);

        $result = $this->service($jira)->enrichEntriesWithTicketInformation(1, $entries, new ExportTicketOptions(billableColumn: true, onlyBillable: true))->entries;

        self::assertSame([$entries['billable'], $entries['not returned'], $entries['returned without labels']], $result);
        self::assertSame([true, null, null], array_map(static fn (Entry $entry): ?bool => $entry->getBillable(), $result));
    }

    /** An underscore is no valid character for the entry form, but a Jira Server can allow it. */
    public function testTicketThatIsNoIssueKeyIsNotSearchedAndStaysUnknown(): void
    {
        $entries = [$this->entry('TT-1'), $this->entry('MY_TT-2'), $this->entry('to be done'), $this->entry('TT-3)')];
        $jira = $this->jira(static fn (): array => []);

        $result = $this->service($jira)->enrichEntriesWithTicketInformation(1, $entries, new ExportTicketOptions(billableColumn: true, onlyBillable: true))->entries;

        self::assertSame($entries, $result);
        self::assertSame(['boundRequests', 'key in (TT-1,MY_TT-2)'], $this->calls);
    }

    public function testNoSearchWithoutAnIssueKey(): void
    {
        $this->service($this->jira(static fn (): array => []))
            ->enrichEntriesWithTicketInformation(1, [$this->entry('to be done')], new ExportTicketOptions(ticketTitles: true));

        self::assertSame(['boundRequests'], $this->calls);
    }

    /**
     * @param int $searches   of three chunks
     * @param int $unanswered tickets
     */
    #[DataProvider('failures')]
    public function testChunksAfterAFailedSearch(Exception $failure, int $searches, int $unanswered): void
    {
        $entries = array_map(fn (int $i): Entry => $this->entry('TT-' . $i), range(1, 1001));
        $jira = $this->jira(static function (string $jql) use ($failure): array {
            if (str_contains($jql, 'TT-1,')) {
                throw $failure;
            }

            return [(object) ['key' => 'TT-1001', 'fields' => (object) ['labels' => ['billable']]]];
        });

        $result = $this->service($jira)->enrichEntriesWithTicketInformation(1, $entries, new ExportTicketOptions(billableColumn: true));

        self::assertSame($entries, $result->entries);
        self::assertSame($unanswered, $result->unansweredTickets);
        self::assertNull($entries[0]->getBillable());
        self::assertSame(3 === $searches ? true : null, $entries[1000]->getBillable());
        self::assertCount($searches, array_filter($this->calls, static fn (string $call): bool => 'boundRequests' !== $call));
    }

    /** @return iterable<string, array{0: Exception, 1: int, 2: int}> */
    public static function failures(): iterable
    {
        $connect = new ConnectException('Connection timed out', new Request('POST', 'search/'));
        yield 'missing authorization' => [new JiraApiUnauthorizedException('401', 401, 'https://timetracker.example.test/connect'), 1, 0];
        yield 'no connection' => [new JiraApiException('Unknown Guzzle exception', 0, null, $connect), 1, 1001];
        yield 'time for all searches used up' => [new JiraRequestDeadlineException('The request was not sent'), 1, 1001];
        $brokenOff = new ResponseTimeoutException('Operation timed out', new Request('POST', 'search/'), new Response());
        yield 'answer broke off' => [new JiraApiException('Unknown Guzzle exception', $brokenOff->getCode(), null, $brokenOff), 1, 1001];
        foreach ([502, 503, 504] as $status) {
            yield 'gateway answers ' . $status => [self::serverError($status), 1, 1001];
        }

        yield 'error of Jira itself' => [self::serverError(500), 3, 0];
        yield 'refused search' => [new JiraApiException('Bad request', 400), 3, 0];
        yield 'unreadable answer' => [new JiraApiException('Unexpected non-object response from Jira API', 500), 3, 0];
    }

    private static function serverError(int $status): JiraApiException
    {
        return new JiraApiException('Unknown Guzzle exception', $status, null, new ServerException('Server error', new Request('POST', 'search/'), new Response($status)));
    }

    public function testEveryTicketSystemIsAskedForItsOwnTickets(): void
    {
        $silent = $this->ticketSystem(1);
        $answering = $this->ticketSystem(2);
        $entries = [$this->entry('AA-1', $silent), $this->entry('BB-1', $answering), $this->entry('AA-2', $silent), $this->entry('BB-2', $answering)];
        $answer = [
            (object) ['key' => 'BB-1', 'fields' => (object) ['labels' => ['billable'], 'summary' => 'First']],
            (object) ['key' => 'BB-2', 'fields' => (object) ['labels' => [], 'summary' => 'Second']],
        ];
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturnCallback(function (User $user, TicketSystem $ticketSystem) use ($silent, $answer): JiraOAuthApiService {
            $this->calls[] = 'system ' . $ticketSystem->getId();

            return $this->jira(static fn (): array => $ticketSystem === $silent ? throw new JiraRequestDeadlineException('The request was not sent') : $answer);
        });

        $result = $this->serviceWith($factory)->enrichEntriesWithTicketInformation(1, $entries, new ExportTicketOptions(billableColumn: true, ticketTitles: true));

        self::assertSame(['system 1', 'boundRequests', 'key in (AA-1,AA-2)', 'system 2', 'boundRequests', 'key in (BB-1,BB-2)'], $this->calls);
        self::assertSame([null, true, null, false], array_map(static fn (Entry $entry): ?bool => $entry->getBillable(), $result->entries));
        self::assertSame([null, 'First', null, 'Second'], array_map(static fn (Entry $entry): ?string => $entry->getTicketTitle(), $result->entries));
        self::assertSame(2, $result->unansweredTickets);
    }

    /** The answered first search does not know its tickets: they are not among the ones without an answer. */
    public function testOnlyTicketsOfUnansweredSearchesCount(): void
    {
        // Every ticket is in two entries.
        $entries = array_map(fn (int $i): Entry => $this->entry('TT-' . $i), [...range(1, 501), ...range(1, 501)]);
        $entries[] = $this->entry('no issue key');
        $jira = $this->jira(static fn (string $jql): array => 'key in (TT-501)' === $jql ? throw new JiraRequestDeadlineException('The request was not sent') : []);

        $result = $this->service($jira)->enrichEntriesWithTicketInformation(1, $entries, new ExportTicketOptions(ticketTitles: true));

        self::assertSame(1, $result->unansweredTickets);
    }

    public function testFilterNeedsEverySearch(): void
    {
        $entries = array_map(fn (int $i): Entry => $this->entry('TT-' . $i), range(1, 501));
        $refusal = new JiraApiException('Bad request', 400);
        $jira = $this->jira(static fn (string $jql): array => 'key in (TT-501)' === $jql ? throw $refusal : []);
        $logger = $this->createMock(LoggerInterface::class);
        // Production keeps no lower level, and the user cannot tell the operator the cause.
        $logger->expects(self::once())->method('log')->with(LogLevel::ERROR, self::anything(), self::callback(static fn (array $context): bool => $refusal === $context['exception']));

        try {
            $this->service($jira, $logger)->enrichEntriesWithTicketInformation(1, $entries, new ExportTicketOptions(billableColumn: true, onlyBillable: true));
            self::fail('A failed search must end the filtered export.');
        } catch (ExportTicketDataException $exception) {
            self::assertSame('Company Jira', $exception->ticketSystem);
            self::assertSame($refusal, $exception->getPrevious());
        }
    }

    public function testFilterPassesAMissingAuthorizationOn(): void
    {
        $unauthorized = new JiraApiUnauthorizedException('401', 401, 'https://timetracker.example.test/connect');

        $this->expectExceptionObject($unauthorized);
        $this->service($this->jira(static fn (): array => throw $unauthorized))
            ->enrichEntriesWithTicketInformation(1, [$this->entry('TT-1')], new ExportTicketOptions(billableColumn: true, onlyBillable: true));
    }

    private function entry(string $ticket, ?TicketSystem $ticketSystem = null): Entry
    {
        return new Entry()->setTicket($ticket)->setProject(new Project()->setTicketSystem($ticketSystem ?? $this->ticketSystem(1)));
    }

    private function ticketSystem(int $id): TicketSystem
    {
        $ticketSystem = new TicketSystem()->setName('Company Jira')->setBookTime(true)->setType(TicketSystemType::JIRA);
        new ReflectionProperty(TicketSystem::class, 'id')->setValue($ticketSystem, $id);

        return $ticketSystem;
    }

    /** @param Closure(string): list<object> $search */
    private function jira(Closure $search): JiraOAuthApiService
    {
        $jira = self::createStub(JiraOAuthApiService::class);
        $jira->method('boundRequests')->willReturnCallback(function () use ($jira): JiraOAuthApiService {
            $this->calls[] = 'boundRequests';

            return $jira;
        });
        $jira->method('searchAllIssues')->willReturnCallback(function (string $jql) use ($search): array {
            $this->calls[] = $jql;

            return $search($jql);
        });

        return $jira;
    }

    private function service(JiraOAuthApiService $jira, ?LoggerInterface $logger = null): ExportService
    {
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($jira);

        return $this->serviceWith($factory, $logger);
    }

    private function serviceWith(JiraOAuthApiFactory $factory, ?LoggerInterface $logger = null): ExportService
    {
        $userRepository = self::createStub(UserRepository::class);
        $userRepository->method('find')->willReturn(new User());
        $doctrine = self::createStub(ManagerRegistry::class);
        $doctrine->method('getRepository')->willReturn($userRepository);

        return new ExportService($doctrine, $factory, $logger ?? new NullLogger());
    }
}
