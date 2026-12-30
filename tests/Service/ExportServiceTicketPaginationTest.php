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
use App\Exception\Integration\Jira\JiraApiException;
use App\Repository\UserRepository;
use App\Service\ClockInterface;
use App\Service\ExportService;
use App\Service\FrozenClock;
use App\Service\Integration\Jira\JiraCloudApiService;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Security\TokenEncryptionService;
use Closure;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use ReflectionProperty;
use Stringable;
use Symfony\Component\Routing\RouterInterface;
use Tests\Traits\TokenEncryptionTestTrait;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function is_int;
use function min;
use function preg_match;
use function range;
use function str_starts_with;

/**
 * The export reads the Jira data of its tickets in chunks of 500 keys, each
 * chunk page by page (#1083): Jira Server caps a search page and Jira Cloud
 * pages by cursor, so a single search request returns the first page only.
 * A chunk whose search fails loses only the data of its own tickets.
 *
 * @internal
 */
#[CoversClass(ExportService::class)]
final class ExportServiceTicketPaginationTest extends TestCase
{
    use TokenEncryptionTestTrait;

    /** More than the 5000 issues Jira Cloud allows as `maxResults` of one search. */
    private const int TICKETS = 5001;

    /** Largest `key in (...)` list the export may put into one JQL. */
    private const int MAX_KEYS_PER_SEARCH = 500;

    /** Issues per page the doubles return, whatever `maxResults` asks for. */
    private const int PAGE_CAP = 100;

    /** @var list<int> number of keys in each searched JQL */
    private array $keyCounts = [];

    /** @var list<array<string, mixed>> every search body the doubles received */
    private array $searchBodies = [];

    /** A search whose JQL starts with this prefix fails, as a Jira error would. */
    private ?string $failingJqlPrefix = null;

    public function testServerExportReadsTheTitlesOfAllTicketsBeyondTheFirstPage(): void
    {
        $this->assertEveryTitleIsRead($this->serverJira());
    }

    public function testCloudExportReadsTheTitlesOfAllTicketsBeyondTheFirstPage(): void
    {
        $this->assertEveryTitleIsRead($this->cloudJira());
    }

    /**
     * Jira Server answers `key in (...)` with 400 when one key does not exist,
     * unless the body carries `"validateQuery": false` (a JSON boolean).
     */
    public function testServerExportAsksJiraToIgnoreUnknownKeys(): void
    {
        $this->enrich($this->serverJira(), 3);

        self::assertNotSame([], $this->searchBodies);
        foreach ($this->searchBodies as $body) {
            self::assertTrue(array_key_exists('validateQuery', $body), 'Server search body without validateQuery');
            self::assertFalse($body['validateQuery']);
        }
    }

    /** Jira Cloud `search/jql` has no `validateQuery` field and rejects unknown fields. */
    public function testCloudExportSendsNoValidateQuery(): void
    {
        $this->enrich($this->cloudJira(), 3);

        self::assertNotSame([], $this->searchBodies);
        foreach ($this->searchBodies as $body) {
            self::assertFalse(array_key_exists('validateQuery', $body), 'Cloud search body with validateQuery');
        }
    }

    public function testServerExportKeepsTheTitlesOfTheChunksThatDidNotFail(): void
    {
        $this->assertOnlyTheFailingChunkLosesItsTitles($this->serverJira());
    }

    public function testCloudExportKeepsTheTitlesOfTheChunksThatDidNotFail(): void
    {
        $this->assertOnlyTheFailingChunkLosesItsTitles($this->cloudJira());
    }

    /**
     * Three chunks (500, 500, 1 tickets); the search of the second fails.
     */
    private function assertOnlyTheFailingChunkLosesItsTitles(JiraOAuthApiService $jira): void
    {
        $tickets = 2 * self::MAX_KEYS_PER_SEARCH + 1;
        $this->failingJqlPrefix = 'key in (TT-' . (self::MAX_KEYS_PER_SEARCH + 1) . ',';
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            /** @param array<mixed> $context */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        $enriched = $this->enrich($jira, $tickets, $logger);

        self::assertSame(
            array_map(static fn (int $i): ?string => $i > self::MAX_KEYS_PER_SEARCH && $i <= 2 * self::MAX_KEYS_PER_SEARCH ? null : 'Title of TT-' . $i, range(1, $tickets)),
            array_map(static fn (Entry $entry): ?string => $entry->getTicketTitle(), $enriched),
        );
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        $context = $logger->records[0]['context'];
        self::assertSame(7, $context['ticketSystemId'] ?? null);
        self::assertSame(2, $context['chunk'] ?? null);
        self::assertSame(3, $context['chunks'] ?? null);
        self::assertSame('TT-' . (self::MAX_KEYS_PER_SEARCH + 1), $context['firstTicket'] ?? null);
        self::assertInstanceOf(JiraApiException::class, $context['exception'] ?? null);
    }

    private function assertEveryTitleIsRead(JiraOAuthApiService $jira): void
    {
        $enriched = $this->enrich($jira, self::TICKETS);

        self::assertSame(
            array_map(static fn (int $i): string => 'Title of TT-' . $i, range(1, self::TICKETS)),
            array_map(static fn (Entry $entry): ?string => $entry->getTicketTitle(), $enriched),
        );
        self::assertSame([], array_values(array_filter($this->keyCounts, static fn (int $count): bool => $count > self::MAX_KEYS_PER_SEARCH)), 'key lists longer than ' . self::MAX_KEYS_PER_SEARCH);
    }

    /**
     * Exports $tickets entries TT-1 … TT-$tickets with ticket titles through $jira.
     *
     * @return array<Entry>
     */
    private function enrich(JiraOAuthApiService $jira, int $tickets, ?AbstractLogger $logger = null): array
    {
        $ticketSystem = new TicketSystem()->setBookTime(true)->setType(TicketSystemType::JIRA);
        new ReflectionProperty(TicketSystem::class, 'id')->setValue($ticketSystem, 7);
        $project = new Project()->setTicketSystem($ticketSystem);
        $entries = array_map(static fn (int $i): Entry => new Entry()->setTicket('TT-' . $i)->setProject($project), range(1, $tickets));

        $userRepository = self::createStub(UserRepository::class);
        $userRepository->method('find')->willReturn(new User());
        $doctrine = self::createStub(ManagerRegistry::class);
        $doctrine->method('getRepository')->willReturn($userRepository);
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($jira);

        $service = null === $logger ? new ExportService($doctrine, $factory) : new ExportService($doctrine, $factory, $logger);

        return $service->enrichEntriesWithTicketInformation(1, $entries, new ExportTicketOptions(ticketTitles: true))->entries;
    }

    /**
     * The issues a `key in (...)` search body asks for, each titled after its key.
     *
     * @param array<string, mixed> $data
     *
     * @return list<object>
     */
    public function issuesOf(array $data): array
    {
        $this->searchBodies[] = $data;
        $jql = $data['jql'] ?? null;
        self::assertIsString($jql);
        if (null !== $this->failingJqlPrefix && str_starts_with($jql, $this->failingJqlPrefix)) {
            throw new JiraApiException('Jira is unavailable', 503);
        }

        self::assertSame(1, preg_match('/^key in \\((.+)\\)$/', $jql, $matches), $jql);
        $keys = explode(',', $matches[1]);
        $this->keyCounts[] = count($keys);

        return array_map(static fn (string $key): object => (object) ['key' => $key, 'fields' => (object) ['summary' => 'Title of ' . $key]], $keys);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function pageSize(array $data): int
    {
        $maxResults = $data['maxResults'] ?? null;
        self::assertIsInt($maxResults);
        self::assertGreaterThanOrEqual(1, $maxResults);

        return min($maxResults, self::PAGE_CAP);
    }

    /**
     * Jira Server/DC `POST search/`: offset pages, capped below what
     * `maxResults` asks for (the server's configured page maximum).
     */
    private function serverJira(): JiraOAuthApiService
    {
        return new class(new User(), new TicketSystem(), self::createStub(ManagerRegistry::class), self::createStub(RouterInterface::class), $this->createTokenEncryptionService(), $this->issuesOf(...)) extends JiraOAuthApiService {
            /** @param Closure(array<string, mixed>): list<object> $issuesOf */
            public function __construct(User $user, TicketSystem $ticketSystem, ManagerRegistry $managerRegistry, RouterInterface $router, TokenEncryptionService $tokenEncryptionService, private readonly Closure $issuesOf)
            {
                parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService);
            }

            /** @param array<string, mixed> $data */
            protected function post(string $url, array $data = []): object
            {
                ExportServiceTicketPaginationTest::assertSame('search/', $url);
                $issues = ($this->issuesOf)($data);
                $startAt = $data['startAt'] ?? null;
                ExportServiceTicketPaginationTest::assertIsInt($startAt);
                $pageSize = ExportServiceTicketPaginationTest::pageSize($data);

                return (object) ['startAt' => $startAt, 'maxResults' => $pageSize, 'total' => count($issues), 'issues' => array_slice($issues, $startAt, $pageSize)];
            }
        };
    }

    /**
     * Jira Cloud `POST search/jql`: cursor pages, 400 for `maxResults` above
     * 5000 (measured against Jira Cloud in #1083) and for the undocumented
     * `startAt` and `validateQuery` (the request schema has additionalProperties false).
     */
    private function cloudJira(): JiraOAuthApiService
    {
        return new class(new User(), new TicketSystem(), self::createStub(ManagerRegistry::class), self::createStub(RouterInterface::class), $this->createTokenEncryptionService(), new FrozenClock('2026-12-08 12:00:00'), $this->issuesOf(...)) extends JiraCloudApiService {
            /** @param Closure(array<string, mixed>): list<object> $issuesOf */
            public function __construct(User $user, TicketSystem $ticketSystem, ManagerRegistry $managerRegistry, RouterInterface $router, TokenEncryptionService $tokenEncryptionService, ClockInterface $clock, private readonly Closure $issuesOf)
            {
                parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService, $clock);
            }

            /** @param array<string, mixed> $data */
            protected function post(string $url, array $data = []): object
            {
                $maxResults = $data['maxResults'] ?? null;
                if ('search/jql' !== $url || isset($data['startAt']) || array_key_exists('validateQuery', $data) || !is_int($maxResults) || $maxResults > 5000) {
                    throw new JiraApiException('Invalid request payload', 400);
                }

                $issues = ($this->issuesOf)($data);
                $token = $data['nextPageToken'] ?? 'offset-0';
                ExportServiceTicketPaginationTest::assertIsString($token);
                $offset = (int) explode('-', $token)[1];
                $next = $offset + ExportServiceTicketPaginationTest::pageSize($data);
                $page = (object) ['issues' => array_slice($issues, $offset, $next - $offset), 'isLast' => $next >= count($issues)];
                if ($next < count($issues)) {
                    $page->nextPageToken = 'offset-' . $next;
                }

                return $page;
            }
        };
    }
}
