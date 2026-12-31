<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service;

use App\Dto\ExportTicketOptions;
use App\Dto\ExportTicketResult;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\TicketSystemType;
use App\Exception\ExportTicketDataException;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Exception\Integration\Jira\JiraRequestDeadlineException;
use App\Repository\EntryRepository;
use App\Repository\UserRepository;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\Persistence\ManagerRegistry;
use Exception;
use Generator;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use JsonException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;

use function array_chunk;
use function array_filter;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_object;
use function is_string;
use function preg_match;
use function sprintf;

class ExportService
{
    /**
     * Ticket keys per `key in (...)` search, and the page size of that search.
     * Jira Server 9.12.3 answered `maxResults` 5000 with 1000 issues (its
     * `jira.search.views.default.max`), so a 500-key chunk fits one Server
     * page; Jira Cloud rejects `maxResults` above 5000 (#1083). The chunk size
     * is a precaution: no limit on the length of a JQL key list was measured.
     */
    private const int TICKET_SEARCH_CHUNK_SIZE = 500;

    /** An issue key as a JQL key list takes it. Jira Server lets its administrator allow more than ASCII letters in the project key. */
    private const string ISSUE_KEY_PATTERN = '/^[\p{L}\p{N}_]+-\d+$/u';

    public function __construct(private readonly ManagerRegistry $managerRegistry, private readonly JiraOAuthApiFactory $jiraOAuthApiFactory, private readonly LoggerInterface $logger = new NullLogger())
    {
    }

    /**
     * Returns entries filtered and ordered.
     *
     * @param array<int, int>|null $arProjects
     * @param array<int, int>|null $arUsers
     *
     * @return list<array<string, int|string|null>>
     */
    public function getEntries(User $currentUser, string $strStart = '', string $strEnd = '', ?array $arProjects = null, ?array $arUsers = null): array
    {
        $objectRepository = $this->managerRegistry->getRepository(Entry::class);
        assert($objectRepository instanceof EntryRepository);

        $arFilter = [];

        if ('' !== $strStart) {
            $arFilter['start'] = $strStart;
        }

        if ('' !== $strEnd) {
            $arFilter['end'] = $strEnd;
        }

        if (is_array($arProjects) && [] !== $arProjects) {
            $arFilter['projects'] = $arProjects;
        }

        if (is_array($arUsers) && [] !== $arUsers) {
            $arFilter['users'] = $arUsers;
        }

        // Add user filter to the filters array
        $arFilter['user'] = $currentUser->getId();

        $arEntries = $objectRepository->getFilteredEntries(
            $arFilter,
            0, // offset
            0, // limit (0 = no limit)
        );

        $arApi = [];

        $arReturn = [];
        foreach ($arEntries as $arEntry) {
            if (!$arEntry instanceof Entry) {
                continue;
            }

            $arReturn[] = $this->buildEntryRow($arEntry, $arApi, $currentUser);
        }

        return $arReturn;
    }

    /**
     * @param array<int, mixed> $arApi
     *
     * @return array<string, int|string|null>
     */
    private function buildEntryRow(Entry $entry, array &$arApi, User $currentUser): array
    {
        return [
            'id' => $entry->getId(),
            'user' => $entry->getUser() instanceof User ? $entry->getUser()->getUsername() : '',
            'customer' => $entry->getCustomer() instanceof Customer ? $entry->getCustomer()->getName() : '',
            'project' => $entry->getProject() instanceof Project ? $entry->getProject()->getName() : '',
            'activity' => $entry->getActivity() instanceof Activity ? $entry->getActivity()->getName() : '',
            'description' => $entry->getDescription(),
            'start' => $entry->getStart()->format('Y-m-d H:i:s'),
            'end' => $entry->getEnd()->format('Y-m-d H:i:s'),
            'ticket' => $entry->getTicket(),
            'ticket_url' => $this->getTicketUrl($entry, $arApi, $currentUser),
            'worklog_url' => $this->getWorklogUrl($entry, $arApi, $currentUser),
            // ADR-025: keep the source axis and the responsible user on the export
            // row so controlling can report human vs agent hours side by side.
            'source' => $entry->getSource()->value,
            'responsible' => $entry->getResponsibleUser() instanceof User ? $entry->getResponsibleUser()->getUsername() : '',
        ];
    }

    /**
     * @param array<int, mixed> $arApi
     */
    private function getTicketUrl(Entry $entry, array &$arApi, User $currentUser): string
    {
        if ('' === $entry->getTicket()) {
            return '';
        }

        $project = $entry->getProject();
        if (!$project instanceof Project) {
            return '';
        }

        $ticketSystem = $project->getTicketSystem();
        if (!$ticketSystem instanceof TicketSystem) {
            return '';
        }

        if ($ticketSystem->getBookTime()
            && TicketSystemType::JIRA === $ticketSystem->getType()
        ) {
            $ticketSystemId = $ticketSystem->getId() ?? '';
            $arApi[$ticketSystemId] ??= $this->jiraOAuthApiFactory->create($currentUser, $ticketSystem);

            if (isset($arApi[$ticketSystemId])) {
                // Use the ticket system's URL template directly
                return sprintf($ticketSystem->getTicketUrl(), $entry->getTicket());
            }
        }

        return sprintf($ticketSystem->getTicketUrl(), $entry->getTicket());
    }

    /**
     * @param array<int, mixed> $arApi
     */
    private function getWorklogUrl(Entry $entry, array &$arApi, User $currentUser): string
    {
        if ('' === $entry->getTicket() || null === $entry->getWorklogId()) {
            return '';
        }

        $project = $entry->getProject();
        if (!$project instanceof Project) {
            return '';
        }

        $ticketSystem = $project->getTicketSystem();
        if (!$ticketSystem instanceof TicketSystem) {
            return '';
        }

        if (!$ticketSystem->getBookTime() || TicketSystemType::JIRA !== $ticketSystem->getType()) {
            return '';
        }

        $ticketSystemId = $ticketSystem->getId() ?? '';
        $arApi[$ticketSystemId] ??= $this->jiraOAuthApiFactory->create($currentUser, $ticketSystem);

        $apiService = $arApi[$ticketSystemId] ?? null;
        if (null === $apiService) {
            return '';
        }

        // Build worklog URL manually since getWorklogUrl method doesn't exist
        $baseUrl = rtrim($ticketSystem->getTicketUrl(), '/');
        $baseUrl = str_replace('%s', $entry->getTicket(), $baseUrl);

        return $baseUrl . '/worklog/' . $entry->getWorklogId();
    }

    /**
     * Export entries for a specific user and period.
     *
     * @param int                        $userId 0 for all users
     * @param int|null                   $year   null for all years; the month then has no effect
     * @param int                        $month  0 for all months
     * @param array<string, string>|null $arSort Sorting configuration
     *
     * @return Entry[]
     */
    public function exportEntries(int $userId, ?int $year, int $month, ?int $projectId = null, ?int $customerId = null, ?array $arSort = null): array
    {
        $objectRepository = $this->managerRegistry->getRepository(Entry::class);
        assert($objectRepository instanceof EntryRepository);

        return $objectRepository->findByDate($userId, $year, $month, $projectId, $customerId, $arSort);
    }

    /**
     * Counts the entries exportEntries() returns for the same period and filters.
     */
    public function countEntries(int $userId, ?int $year, int $month, ?int $projectId = null, ?int $customerId = null): int
    {
        $objectRepository = $this->managerRegistry->getRepository(Entry::class);
        assert($objectRepository instanceof EntryRepository);

        return $objectRepository->countByDate($userId, $year, $month, $projectId, $customerId);
    }

    /**
     * Export entries in batches for memory efficiency.
     *
     * @param array<string, string>|null $arSort Sorting configuration
     *
     * @return Generator<Entry[]>
     */
    public function exportEntriesBatched(int $userId, int $year, int $month, ?int $projectId = null, ?int $customerId = null, ?array $arSort = null, int $batchSize = 1000): Generator
    {
        $objectRepository = $this->managerRegistry->getRepository(Entry::class);
        assert($objectRepository instanceof EntryRepository);

        $offset = 0;
        do {
            $batch = $objectRepository->findByDatePaginated($userId, $year, $month, $projectId, $customerId, $arSort, $offset, $batchSize);
            if ([] !== $batch) {
                yield $batch;
            }

            $offset += $batchSize;
        } while (count($batch) === $batchSize);
    }

    /**
     * Reads the billable label and the title of the entries' tickets from Jira.
     *
     * getBillable() of an entry is true or false where the label is known: an
     * entry without a ticket in a Jira ticket system that books time has none.
     * It is null where Jira did not say, because it does not return the ticket
     * or its search failed.
     *
     * With onlyBillable the entries known to be not billable are left out, and a
     * search that fails ends the export: its billable entries could not be told
     * from the others.
     *
     * @param Entry[] $entries
     *
     * @throws EntityNotFoundException      When there is no user with this id
     * @throws JiraApiUnauthorizedException With onlyBillable, when the user has not authorized TimeTracker in Jira
     * @throws ExportTicketDataException    With onlyBillable, when a search fails
     */
    public function enrichEntriesWithTicketInformation(int $userId, array $entries, ExportTicketOptions $options): ExportTicketResult
    {
        $fields = $options->jiraFields();
        if ([] === $fields) {
            return new ExportTicketResult($entries);
        }

        $objectRepository = $this->managerRegistry->getRepository(User::class);
        assert($objectRepository instanceof UserRepository);
        $user = $objectRepository->find($userId);
        if (!$user instanceof User) {
            throw EntityNotFoundException::fromClassNameAndIdentifier(User::class, ['id' => (string) $userId]);
        }

        if ($options->needsLabels()) {
            foreach ($entries as $entry) {
                if (!$this->jiraTicketSystemOf($entry) instanceof TicketSystem) {
                    $entry->setBillable(false);
                }
            }
        }

        $unansweredTickets = 0;
        foreach ($this->groupEntriesByTicketSystem($entries) as $ticketSystemData) {
            $jiraApi = $this->jiraOAuthApiFactory->create($user, $ticketSystemData['ticketSystem']);
            // The export waits for these searches one after the other.
            $jiraApi->boundRequests();

            [$ticketData, $unanswered] = $this->fetchTicketData($jiraApi, $ticketSystemData['ticketSystem'], $ticketSystemData['tickets'], $fields, $options->onlyBillable);
            $unansweredTickets += $unanswered;
            $this->applyTicketData($ticketSystemData['entries'], $ticketData, $options);
        }

        if ($options->onlyBillable) {
            $entries = array_values(array_filter($entries, static fn (Entry $entry): bool => false !== $entry->getBillable()));
        }

        return new ExportTicketResult($entries, $unansweredTickets);
    }

    /**
     * The Jira ticket system that books time and holds the entry's ticket, if any.
     */
    private function jiraTicketSystemOf(Entry $entry): ?TicketSystem
    {
        if ('' === $entry->getTicket()) {
            return null;
        }

        $ticketSystem = $entry->getProject()?->getTicketSystem();
        if (!$ticketSystem instanceof TicketSystem
            || !$ticketSystem->getBookTime()
            || TicketSystemType::JIRA !== $ticketSystem->getType()
        ) {
            return null;
        }

        return $ticketSystem;
    }

    /**
     * Groups entries by bookable Jira ticket system to minimize API calls.
     *
     * @param Entry[] $entries
     *
     * @return array<int|string, array{ticketSystem: TicketSystem, entries: list<Entry>, tickets: list<string>}>
     */
    private function groupEntriesByTicketSystem(array $entries): array
    {
        $entriesByTicketSystem = [];
        foreach ($entries as $entry) {
            $ticketSystem = $this->jiraTicketSystemOf($entry);
            if (!$ticketSystem instanceof TicketSystem) {
                continue;
            }

            // null is no array offset
            $key = $ticketSystem->getId() ?? '';
            $entriesByTicketSystem[$key] ??= [
                'ticketSystem' => $ticketSystem,
                'entries' => [],
                'tickets' => [],
            ];

            $entriesByTicketSystem[$key]['entries'][] = $entry;
            $entriesByTicketSystem[$key]['tickets'][] = $entry->getTicket();
        }

        return $entriesByTicketSystem;
    }

    /**
     * Searches Jira for the given tickets and maps ticket key to its fields object.
     * A ticket that Jira does not return is missing in the map.
     *
     * With $failOnError a failed search throws. Otherwise it is logged and
     * skipped: its tickets keep no Jira data, the other chunks keep theirs. After
     * a missing authorization or a search without an answer the remaining chunks
     * are not asked for, as they would fail the same way.
     *
     * @param list<string> $tickets
     * @param list<string> $fields
     *
     * @throws JiraApiUnauthorizedException
     * @throws ExportTicketDataException
     *
     * @return array{0: array<int|string, mixed>, 1: int} the fields objects, and the number of tickets that got no answer
     */
    private function fetchTicketData(JiraOAuthApiService $jiraOAuthApiService, TicketSystem $ticketSystem, array $tickets, array $fields, bool $failOnError): array
    {
        $ticketData = [];
        $unanswered = 0;

        // One text that is no issue key makes Jira refuse the search of its whole chunk.
        $keys = array_filter(array_unique($tickets), static fn (string $ticket): bool => 1 === preg_match(self::ISSUE_KEY_PATTERN, $ticket));

        // One search per chunk of keys, each read page by page: Jira Cloud
        // answers maxResults above 5000 with 400 and Jira Server caps a page (#1083).
        $chunks = array_chunk($keys, self::TICKET_SEARCH_CHUNK_SIZE);
        foreach ($chunks as $index => $chunk) {
            try {
                $ticketData += $this->searchTickets($jiraOAuthApiService, $chunk, $fields);
            } catch (Exception $exception) {
                $this->logFailedSearch($exception, $ticketSystem, $chunks, $index, $failOnError);

                if ($failOnError) {
                    throw $this->exportFailure($exception, $ticketSystem);
                }

                if ($exception instanceof JiraApiUnauthorizedException) {
                    break;
                }

                if ($this->gaveNoAnswer($exception)) {
                    $unanswered = count($keys) - $index * self::TICKET_SEARCH_CHUNK_SIZE;

                    break;
                }
            }
        }

        return [$ticketData, $unanswered];
    }

    /**
     * @param list<list<string>> $chunks
     */
    private function logFailedSearch(Exception $exception, TicketSystem $ticketSystem, array $chunks, int $index, bool $failOnError): void
    {
        // A failure that ends the export is an error: production drops lower levels.
        $level = $failOnError && !$exception instanceof JiraApiUnauthorizedException ? LogLevel::ERROR : LogLevel::WARNING;
        $this->logger->log($level, 'Export: could not read the Jira data of one ticket chunk', [
            'ticketSystemId' => $ticketSystem->getId(),
            'chunk' => $index + 1,
            'chunks' => count($chunks),
            'firstTicket' => $chunks[$index][0],
            'exception' => $exception,
        ]);
    }

    /**
     * The exception that ends the export after a failed search.
     */
    private function exportFailure(Exception $exception, TicketSystem $ticketSystem): JiraApiUnauthorizedException|ExportTicketDataException
    {
        return $exception instanceof JiraApiUnauthorizedException ? $exception : new ExportTicketDataException($ticketSystem->getName(), $exception);
    }

    /**
     * Searches Jira for one chunk of issue keys and maps ticket key to its fields object.
     *
     * @param list<string> $keys
     * @param list<string> $fields
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     *
     * @return array<int|string, mixed>
     */
    private function searchTickets(JiraOAuthApiService $jiraOAuthApiService, array $keys, array $fields): array
    {
        // validateQuery false: Jira Server answers a key list naming a
        // missing issue with 400 unless told to ignore unknown keys.
        $issues = $jiraOAuthApiService->searchAllIssues(sprintf('key in (%s)', implode(',', $keys)), $fields, self::TICKET_SEARCH_CHUNK_SIZE, false);

        $ticketData = [];
        foreach ($issues as $issue) {
            if (!property_exists($issue, 'key') || !property_exists($issue, 'fields')) {
                continue;
            }

            $key = $issue->key;
            if (is_string($key) || is_int($key)) {
                $ticketData[$key] = $issue->fields;
            }
        }

        return $ticketData;
    }

    /**
     * Whether Jira gave no complete answer in time. A request that got an answer
     * fails with its HTTP status as code, also when the answer broke off. The
     * statuses 502, 503 and 504 come from a gateway that did not reach Jira.
     */
    private function gaveNoAnswer(Exception $exception): bool
    {
        $previous = $exception->getPrevious();

        return $exception instanceof JiraRequestDeadlineException
            || $previous instanceof ResponseTimeoutException
            || ($previous instanceof GuzzleException && in_array($exception->getCode(), [0, 502, 503, 504], true));
    }

    /**
     * Updates entries with the fetched ticket information.
     *
     * @param list<Entry>              $entries
     * @param array<int|string, mixed> $ticketData
     */
    private function applyTicketData(array $entries, array $ticketData, ExportTicketOptions $options): void
    {
        foreach ($entries as $entry) {
            $fields = $ticketData[$entry->getTicket()] ?? null;
            if (!is_object($fields)) {
                continue;
            }

            if ($options->needsLabels()) {
                $this->applyBillable($entry, $fields);
            }

            if ($options->ticketTitles) {
                $this->applyTicketTitle($entry, $fields);
            }
        }
    }

    /**
     * Marks the entry billable when the ticket carries the "billable" label.
     */
    private function applyBillable(Entry $entry, object $fields): void
    {
        if (!property_exists($fields, 'labels') || !is_array($fields->labels)) {
            return;
        }

        $entry->setBillable(in_array('billable', $fields->labels, true));
    }

    /**
     * Copies the ticket summary onto the entry.
     */
    private function applyTicketTitle(Entry $entry, object $fields): void
    {
        if (!property_exists($fields, 'summary')) {
            return;
        }

        $summary = $fields->summary;
        if (is_string($summary) || null === $summary) {
            $entry->setTicketTitle($summary);
        }
    }

    /**
     * Get username by user ID for filename generation.
     */
    public function getUsername(int $userId): ?string
    {
        $objectRepository = $this->managerRegistry->getRepository(User::class);
        assert($objectRepository instanceof UserRepository);
        $user = $objectRepository->find($userId);

        return $user instanceof User ? $user->getUsername() : null;
    }
}
