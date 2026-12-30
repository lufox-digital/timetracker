<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Repository;

use App\Dto\DatabaseResultDto;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\EntrySource;
use App\Enum\Period;
use App\Service\ClockInterface;
use App\Service\Sync\InternalTicketRemapper;
use App\Service\Util\TimeCalculationService;
use DateInterval;
use DateTime;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;

use function assert;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_object;
use function is_string;
use function sprintf;

/**
 * @extends ServiceEntityRepository<Entry>
 */
class EntryRepository extends ServiceEntityRepository
{
    private const string WHERE_USER = 'e.user = :user';

    private const string WHERE_TICKET_SYSTEM = 'p.ticketSystem = :ticketSystem';

    private const string WHERE_DAY = 'e.day = :day';

    private const string WHERE_ACTIVITY = 'e.activity = :activity';

    private const string WHERE_PROJECT = 'e.project = :project';

    private const string WHERE_CUSTOMER = 'e.customer = :customer';

    private const string WHERE_SOURCE = 'e.source = :source';

    private const string WHERE_HUMAN_SOURCE = 'e.source = :humanSource';

    private const string WHERE_DAY_UNTIL_END_OF_MONTH = 'e.day <= :endOfMonth';

    private const string WHERE_FIELD_TEMPLATE = 'e.%s = :%s';

    private const string FIELD_PLACEHOLDER = '{field}';

    /**
     * Days back from today that findByUserAndTicketSystemToSync() pushes (#1097).
     * Older entries are left alone: their tickets may be closed by now, and a
     * worklog on a years-old ticket surprises its readers. The bound also keeps
     * an entry that Jira keeps rejecting from blocking the oldest-first queue
     * for longer than this window.
     */
    private const int SYNC_WINDOW_DAYS = 30;

    public function __construct(
        ManagerRegistry $registry,
        private readonly TimeCalculationService $timeCalculationService,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct($registry, Entry::class);
    }

    /**
     * Priority 2: Add explicit type-safe repository method for mixed type handling.
     */
    public function findOneById(int $id): ?Entry
    {
        $result = $this->find($id);

        return $result instanceof Entry ? $result : null;
    }

    /**
     * Get all entries for specific day.
     *
     * @return list<Entry>
     */
    public function getEntriesForDay(User $user, string $day): array
    {
        $result = $this->createQueryBuilder('e')
            ->where(self::WHERE_USER)
            ->andWhere(self::WHERE_DAY)
            ->setParameter('user', $user)
            ->setParameter('day', $day)
            ->getQuery()
            ->getResult();

        assert(is_array($result) && array_is_list($result));
        /** @var list<Entry> $result */

        return $result;
    }

    /**
     * Get entries for a specific month.
     *
     * @return list<Entry>
     */
    public function getEntriesForMonth(User $user, string $startDate, string $endDate): array
    {
        $result = $this->createQueryBuilder('e')
            ->where(self::WHERE_USER)
            ->andWhere('e.day >= :startDate')
            ->andWhere('e.day <= :endDate')
            ->setParameter('user', $user)
            ->setParameter('startDate', $startDate)
            ->setParameter('endDate', $endDate)
            ->orderBy('e.day', 'ASC')
            ->addOrderBy('e.start', 'ASC')
            ->getQuery()
            ->getResult();

        assert(is_array($result) && array_is_list($result));
        /** @var list<Entry> $result */

        return $result;
    }

    /**
     * Count entries for a specific user.
     */
    public function getCountByUser(User $user): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->where(self::WHERE_USER)
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Delete entries for a specific user.
     */
    public function deleteByUserId(User $user): void
    {
        $this->createQueryBuilder('e')
            ->delete()
            ->where(self::WHERE_USER)
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();
    }

    /**
     * Delete entries for a specific activity.
     */
    public function deleteByActivityId(Activity $activity): void
    {
        $this->createQueryBuilder('e')
            ->delete()
            ->where(self::WHERE_ACTIVITY)
            ->setParameter('activity', $activity)
            ->getQuery()
            ->execute();
    }

    /**
     * Delete entries for a specific project.
     */
    public function deleteByProjectId(Project $project): void
    {
        $this->createQueryBuilder('e')
            ->delete()
            ->where(self::WHERE_PROJECT)
            ->setParameter('project', $project)
            ->getQuery()
            ->execute();
    }

    /**
     * Delete entries for a specific customer.
     */
    public function deleteByCustomerId(Customer $customer): void
    {
        $this->createQueryBuilder('e')
            ->delete()
            ->where(self::WHERE_CUSTOMER)
            ->setParameter('customer', $customer)
            ->getQuery()
            ->execute();
    }

    /**
     * Get entries with related entities for efficient data loading.
     *
     * @param array<string, mixed> $conditions
     */
    public function findEntriesWithRelations(array $conditions = []): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('e')
            ->leftJoin('e.user', 'u')
            ->leftJoin('e.customer', 'c')
            ->leftJoin('e.project', 'p')
            ->leftJoin('e.activity', 'a');

        foreach ($conditions as $field => $value) {
            $queryBuilder->andWhere(sprintf(self::WHERE_FIELD_TEMPLATE, $field, $field))
                ->setParameter($field, $value);
        }

        return $queryBuilder;
    }

    /**
     * Find entries by multiple IDs efficiently.
     *
     * @param int[] $ids
     *
     * @return list<Entry>
     */
    public function findByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $result = $this->createQueryBuilder('e')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        assert(is_array($result) && array_is_list($result));
        /** @var list<Entry> $result */

        return $result;
    }

    /**
     * Get total duration for entries matching conditions.
     *
     * @param array<string, mixed> $conditions
     */
    public function getTotalDuration(array $conditions = []): float
    {
        $queryBuilder = $this->createQueryBuilder('e')
            ->select('SUM(e.duration)');

        foreach ($conditions as $field => $value) {
            $queryBuilder->andWhere(sprintf(self::WHERE_FIELD_TEMPLATE, $field, $field))
                ->setParameter($field, $value);
        }

        return (float) $queryBuilder->getQuery()->getSingleScalarResult();
    }

    /**
     * Check if entry exists with given conditions.
     *
     * @param array<string, mixed> $conditions
     */
    public function existsWithConditions(array $conditions): bool
    {
        $queryBuilder = $this->createQueryBuilder('e')
            ->select('1');

        foreach ($conditions as $field => $value) {
            $queryBuilder->andWhere(sprintf(self::WHERE_FIELD_TEMPLATE, $field, $field))
                ->setParameter($field, $value);
        }

        return null !== $queryBuilder->setMaxResults(1)->getQuery()->getOneOrNullResult();
    }

    /**
     * Get database-agnostic date/time formatting functions.
     *
     * @return array{dateFormat: string, timeFormat: string}
     */
    private function getDateTimeFormats(): array
    {
        $platform = $this->getEntityManager()->getConnection()->getDatabasePlatform();

        // Check for MySQL/MariaDB platforms (MariaDB is detected as MySQL platform)
        if ($platform instanceof MySQLPlatform
            || $platform instanceof MariaDBPlatform) {
            return [
                'dateFormat' => "DATE_FORMAT(e.day, '%d/%m/%Y')",
                'timeFormat' => "DATE_FORMAT(e.{field},'%H:%i')",
            ];
        }

        // SQLite and other databases
        return [
            'dateFormat' => "strftime('%d/%m/%Y', e.day)",
            'timeFormat' => "strftime('%H:%M', e.{field})",
        ];
    }

    /**
     * Get database-agnostic SQL functions for date/year/month operations.
     *
     * @return array{yearFunction: string, monthFunction: string, weekFunction: string, concatFunction: string, ifFunction: string}
     */
    private function getDatabaseSpecificFunctions(): array
    {
        $platform = $this->getEntityManager()->getConnection()->getDatabasePlatform();

        // Check for MySQL/MariaDB platforms
        if ($platform instanceof MySQLPlatform
            || $platform instanceof MariaDBPlatform) {
            return [
                'yearFunction' => 'YEAR({field})',
                'monthFunction' => 'MONTH({field})',
                'weekFunction' => 'WEEK({field}, 1)',
                'concatFunction' => 'CONCAT({fields})',
                'ifFunction' => 'IF({condition}, {then}, {else})',
            ];
        }

        // SQLite and other databases
        return [
            'yearFunction' => "strftime('%Y', {field})",
            'monthFunction' => "strftime('%m', {field})",
            'weekFunction' => "strftime('%W', {field})",
            'concatFunction' => '({fields})',
            'ifFunction' => 'CASE WHEN {condition} THEN {then} ELSE {else} END',
        ];
    }

    /**
     * Generate database-agnostic YEAR expression.
     */
    protected function generateYearExpression(string $field): string
    {
        $platform = $this->getEntityManager()->getConnection()->getDatabasePlatform();

        // Check for MySQL/MariaDB platforms
        if ($platform instanceof MySQLPlatform
            || $platform instanceof MariaDBPlatform) {
            return sprintf('YEAR(%s)', $field);
        }

        return sprintf("strftime('%%Y', %s)", $field);
    }

    /**
     * Generate database-agnostic MONTH expression.
     */
    protected function generateMonthExpression(string $field): string
    {
        $platform = $this->getEntityManager()->getConnection()->getDatabasePlatform();

        // Check for MySQL/MariaDB platforms
        if ($platform instanceof MySQLPlatform
            || $platform instanceof MariaDBPlatform) {
            return sprintf('MONTH(%s)', $field);
        }

        return sprintf("strftime('%%m', %s)", $field);
    }

    /**
     * Generate database-agnostic WEEK expression.
     */
    protected function generateWeekExpression(string $field): string
    {
        $platform = $this->getEntityManager()->getConnection()->getDatabasePlatform();

        // Check for MySQL/MariaDB platforms
        if ($platform instanceof MySQLPlatform
            || $platform instanceof MariaDBPlatform) {
            return sprintf('WEEK(%s, 1)', $field);
        }

        return sprintf("strftime('%%W', %s)", $field);
    }

    /**
     * Execute raw SQL with optimized direct connection approach.
     *
     * @return list<array<string, mixed>>
     */
    public function getRawData(string $startDate, string $endDate, ?int $userId = null): array
    {
        $connection = $this->getEntityManager()->getConnection();

        // Get database-agnostic date/time formatting functions
        $formats = $this->getDateTimeFormats();
        $startTimeFormat = str_replace(self::FIELD_PLACEHOLDER, 'start', $formats['timeFormat']);
        $endTimeFormat = str_replace(self::FIELD_PLACEHOLDER, 'end', $formats['timeFormat']);

        $sql = [];
        $sql['select'] = "SELECT e.id,
            {$formats['dateFormat']} AS `date`,
            {$startTimeFormat} AS `start`,
             {$endTimeFormat} AS `end`,
            e.user_id AS user,
            e.customer_id AS customer,
            e.project_id AS project,
            e.activity_id AS activity,
            e.description,
            e.ticket,
            e.class,
            e.duration,
            e.source,
            e.responsible_user_id AS responsible,
            e.internal_jira_ticket_original_key as extTicket,
            u.abbr AS userAbbr,
            c.name AS customerName,
            p.name AS projectName,
            a.name AS activityName";

        $sql['from'] = 'FROM entries e';
        $sql['joins'] = 'LEFT JOIN users u ON e.user_id = u.id
                        LEFT JOIN customers c ON e.customer_id = c.id
                        LEFT JOIN projects p ON e.project_id = p.id
                        LEFT JOIN activities a ON e.activity_id = a.id';

        $sql['where'] = 'WHERE e.day >= ? AND e.day <= ?';
        $sql['order'] = 'ORDER BY e.day ASC, e.start ASC';

        $params = [1 => $startDate, 2 => $endDate];

        if (null !== $userId) {
            $sql['where'] .= ' AND e.user_id = ?';
            $params[3] = $userId;
        }

        // Modified: Use prepare and executeQuery with parameters
        $statement = $connection->prepare(implode(' ', $sql));
        foreach ($params as $key => $value) {
            $statement->bindValue($key, $value);
        }

        $result = $statement->executeQuery()->fetchAllAssociative(); // Use fetchAllAssociative for DBAL 3+

        $data = [];
        foreach ($result as $line) {
            // Type-safe transformation using DTO
            $transformedLine = DatabaseResultDto::transformEntryRow($line);
            // Ensure duration is numeric (int or float) for formatDuration
            $duration = is_numeric($transformedLine['duration']) ? (float) $transformedLine['duration'] : 0;
            $transformedLine['duration'] = $this->timeCalculationService->formatDuration($duration);
            $data[] = $transformedLine;
        }

        return $data;
    }

    /**
     * Get entries with pagination and filtering.
     *
     * @param array<string, mixed> $filters
     *
     * @return list<Entry>
     */
    public function getFilteredEntries(
        array $filters = [],
        int $offset = 0,
        int $limit = 50,
        string $orderBy = 'day',
        string $orderDirection = 'DESC',
    ): array {
        $queryBuilder = $this->findEntriesWithRelations();

        $this->applyFieldFilters($queryBuilder, $filters);

        // Apply ordering
        $validOrderFields = ['id', 'day', 'start', 'end', 'duration'];
        if (in_array($orderBy, $validOrderFields, true)) {
            $orderDirection = strtoupper($orderDirection);
            if (!in_array($orderDirection, ['ASC', 'DESC'], true)) {
                $orderDirection = 'DESC';
            }

            $queryBuilder->orderBy('e.' . $orderBy, $orderDirection);
        }

        // Apply pagination
        if ($limit > 0) {
            $queryBuilder->setMaxResults($limit);
        }

        if ($offset > 0) {
            $queryBuilder->setFirstResult($offset);
        }

        $result = $queryBuilder->getQuery()->getResult();

        assert(is_array($result) && array_is_list($result));
        /** @var list<Entry> $result */

        return $result;
    }

    /**
     * Get summary data for reporting.
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    public function getSummaryData(array $filters = []): array
    {
        $queryBuilder = $this->createQueryBuilder('e')
            ->select([
                'COUNT(e.id) as entryCount',
                'SUM(e.duration) as totalDuration',
                'AVG(e.duration) as avgDuration',
                'MIN(e.day) as minDate',
                'MAX(e.day) as maxDate',
            ]);

        $this->applyFieldFilters($queryBuilder, $filters);

        $rawResult = $queryBuilder->getQuery()->getSingleResult();

        /** @var array<string, mixed> $result */
        $result = is_array($rawResult) ? $rawResult : [];

        // Ensure numeric values with safe access
        $entryCountValue = $result['entryCount'] ?? 0;
        $entryCount = is_numeric($entryCountValue) ? (int) $entryCountValue : 0;
        $totalDurationValue = $result['totalDuration'] ?? 0;
        $totalDuration = is_numeric($totalDurationValue) ? (float) $totalDurationValue : 0.0;
        $avgDurationValue = $result['avgDuration'] ?? 0;
        $avgDuration = is_numeric($avgDurationValue) ? (float) $avgDurationValue : 0.0;

        return [
            'entryCount' => $entryCount,
            'totalDuration' => $totalDuration,
            'avgDuration' => $avgDuration,
            'minDate' => $result['minDate'] ?? null,
            'maxDate' => $result['maxDate'] ?? null,
        ];
    }

    /**
     * Get time summary grouped by criteria (for charts/reports).
     *
     * @param array<string, mixed> $filters
     *
     * @return list<array<string, mixed>>
     */
    public function getTimeSummaryByPeriod(
        string $period,
        array $filters = [],
        ?string $startDate = null,
        ?string $endDate = null,
    ): array {
        $connection = $this->getEntityManager()->getConnection();
        $functions = $this->getDatabaseSpecificFunctions();

        // Period function mapping
        $periodFunctions = [
            'year' => $functions['yearFunction'],
            'month' => $functions['monthFunction'],
            'week' => $functions['weekFunction'],
        ];

        if (!isset($periodFunctions[$period])) {
            throw new InvalidArgumentException('Invalid period: ' . $period);
        }

        $groupByFunction = str_replace(self::FIELD_PLACEHOLDER, 'e.day', $periodFunctions[$period]);

        $sql = "SELECT {$groupByFunction} as period_value,
                       SUM(e.duration) as total_duration,
                       COUNT(e.id) as entry_count
                FROM entries e
                WHERE 1 = 1";

        $params = [];
        $paramCounter = 1;

        // Add date range filters
        if (null !== $startDate) {
            $sql .= ' AND e.day >= ?';
            $params[$paramCounter++] = $startDate;
        }

        if (null !== $endDate) {
            $sql .= ' AND e.day <= ?';
            $params[$paramCounter++] = $endDate;
        }

        // Add additional filters
        foreach ($filters as $field => $value) {
            if (null !== $value && '' !== $value) {
                $sql .= sprintf(' AND e.%s = ?', $field);
                $params[$paramCounter++] = $value;
            }
        }

        $sql .= sprintf(' GROUP BY %s ORDER BY period_value', $groupByFunction);

        $statement = $connection->prepare($sql);
        foreach ($params as $key => $value) {
            $statement->bindValue($key, $value);
        }

        return $statement->executeQuery()->fetchAllAssociative();
    }

    /**
     * Bulk update entries.
     *
     * @param array<int>           $entryIds
     * @param array<string, mixed> $updateData
     */
    public function bulkUpdate(array $entryIds, array $updateData): int
    {
        if ([] === $entryIds || [] === $updateData) {
            return 0;
        }

        $queryBuilder = $this->getEntityManager()->createQueryBuilder()
            ->update(Entry::class, 'e')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $entryIds);

        foreach ($updateData as $field => $value) {
            $queryBuilder->set('e.' . $field, ':' . $field)
                ->setParameter($field, $value);
        }

        $result = $queryBuilder->getQuery()->execute();

        return is_numeric($result) ? (int) $result : 0;
    }

    /**
     * Query entries by filter array for pagination.
     *
     * @param array<string, mixed> $arFilter
     *
     * @phpstan-return Query<int, Entry>
     */
    public function queryByFilterArray(array $arFilter): Query
    {
        $queryBuilder = $this->createQueryBuilder('e')
            ->leftJoin('e.user', 'u')
            ->leftJoin('e.customer', 'c')
            ->leftJoin('e.project', 'p')
            ->leftJoin('e.activity', 'a');

        $this->applyRelationFilters($queryBuilder, $arFilter);
        $this->applyDateWindowFilters($queryBuilder, $arFilter);
        $this->applyFilterPagination($queryBuilder, $arFilter);

        // Several entries can start in the same minute. Only a unique order gives
        // a client that reads all pages each entry exactly once.
        $queryBuilder->orderBy('e.day', 'DESC')
            ->addOrderBy('e.start', 'DESC')
            ->addOrderBy('e.id', 'DESC');

        /* @phpstan-ignore-next-line */
        return $queryBuilder->getQuery();
    }

    /**
     * Applies generic field equality filters; startDate/endDate map to day range bounds.
     *
     * @param array<string, mixed> $filters
     */
    private function applyFieldFilters(QueryBuilder $queryBuilder, array $filters): void
    {
        foreach ($filters as $field => $value) {
            if (null === $value) {
                continue;
            }
            if ('' === $value) {
                continue;
            }
            if (in_array($field, ['startDate', 'endDate'], true)) {
                $operator = 'startDate' === $field ? '>=' : '<=';
                $queryBuilder->andWhere(sprintf('e.day %s :%s', $operator, $field))
                    ->setParameter($field, $value);
            } else {
                $queryBuilder->andWhere(sprintf(self::WHERE_FIELD_TEMPLATE, $field, $field))
                    ->setParameter($field, $value);
            }
        }
    }

    /**
     * Applies customer/project/activity/user filters; entity objects are compared
     * directly, scalar identifiers via IDENTITY() on the association.
     *
     * @param array<string, mixed> $arFilter
     */
    private function applyRelationFilters(QueryBuilder $queryBuilder, array $arFilter): void
    {
        foreach (['customer', 'project', 'activity', 'user'] as $field) {
            if (!isset($arFilter[$field])) {
                continue;
            }
            if ('' === $arFilter[$field]) {
                continue;
            }
            $dql = is_object($arFilter[$field])
                ? sprintf('e.%s = :%s', $field, $field)
                : sprintf('IDENTITY(e.%s) = :%s', $field, $field);

            $queryBuilder->andWhere($dql)
                ->setParameter($field, $arFilter[$field]);
        }
    }

    /**
     * @param array<string, mixed> $arFilter
     */
    private function applyDateWindowFilters(QueryBuilder $queryBuilder, array $arFilter): void
    {
        if (isset($arFilter['datestart']) && '' !== $arFilter['datestart']) {
            $queryBuilder->andWhere('e.day >= :datestart')
                ->setParameter('datestart', $arFilter['datestart']);
        }

        if (isset($arFilter['dateend']) && '' !== $arFilter['dateend']) {
            $queryBuilder->andWhere('e.day <= :dateend')
                ->setParameter('dateend', $arFilter['dateend']);
        }
    }

    /**
     * An account that may not see others (UserType::maySeeOtherUsers()) gets only
     * its own entries, whatever the other filters select: the caller sets
     * visibility_user.
     *
     * @param array<string, mixed> $arFilter
     */
    private function applyVisibilityFilter(QueryBuilder $queryBuilder, array $arFilter): void
    {
        $visibilityUser = $arFilter['visibility_user'] ?? null;
        if (is_int($visibilityUser) && $visibilityUser > 0) {
            $queryBuilder->andWhere('IDENTITY(e.user) = :visibility_user')
                ->setParameter('visibility_user', $visibilityUser);
        }
    }

    /**
     * Interpretation filters the relation/date filters don't cover: a
     * contains-search on the entry's own ticket/description columns, and a team
     * filter scoping to entries booked by a member of that team (the entry's
     * user is left-joined as `u` upstream).
     *
     * @param array<string, mixed> $arFilter
     */
    private function applyInterpretationExtraFilters(QueryBuilder $queryBuilder, array $arFilter): void
    {
        foreach (['ticket', 'description'] as $field) {
            $value = $arFilter[$field] ?? null;
            if (!is_string($value)) {
                continue;
            }
            if ('' === $value) {
                continue;
            }

            // Escape LIKE wildcards so a literal % / _ in the search text matches
            // itself instead of acting as a wildcard. Use a '|' escape char and
            // spell out ESCAPE explicitly — SQLite (used by the test suite) has no
            // default LIKE escape character, unlike MySQL/MariaDB.
            $escaped = str_replace(['|', '%', '_'], ['||', '|%', '|_'], $value);
            $queryBuilder->andWhere(sprintf("e.%s LIKE :%s ESCAPE '|'", $field, $field))
                ->setParameter($field, '%' . $escaped . '%');
        }

        $team = $arFilter['team'] ?? null;
        if (is_numeric($team) && (int) $team > 0) {
            $queryBuilder->andWhere(':team MEMBER OF u.teams')
                ->setParameter('team', (int) $team);
        }
    }

    /**
     * Applies pagination with safe casting.
     * Prefers 'start' (row offset) over calculating the offset from 'page'.
     *
     * @param array<string, mixed> $arFilter
     */
    private function applyFilterPagination(QueryBuilder $queryBuilder, array $arFilter): void
    {
        $maxResults = isset($arFilter['maxResults']) && is_numeric($arFilter['maxResults']) ? (int) $arFilter['maxResults'] : 50;
        if (isset($arFilter['start']) && is_numeric($arFilter['start'])) {
            $offset = (int) $arFilter['start'];
        } else {
            $page = isset($arFilter['page']) && is_numeric($arFilter['page']) ? (int) $arFilter['page'] : 0;
            $offset = $page * $maxResults;
        }

        $queryBuilder->setMaxResults($maxResults)
            ->setFirstResult($offset);
    }

    /**
     * Find overlapping entries for validation.
     *
     * @return list<Entry>
     */
    public function findOverlappingEntries(
        User $user,
        string $day,
        string $start,
        string $end,
        ?int $excludeId = null,
    ): array {
        $queryBuilder = $this->createQueryBuilder('e')
            ->where(self::WHERE_USER)
            ->andWhere(self::WHERE_DAY)
            // ADR-025 §6: an agent wall-clock entry never counts as a human
            // double-booking. Overlap is a human-attendance invariant, so the
            // query is scoped to human source (YAGNI guard: no caller today, but a
            // future human non-overlap rule must not reject against agent time).
            ->andWhere(self::WHERE_SOURCE)
            ->andWhere('(
                (e.start <= :start AND e.end > :start) OR
                (e.start < :end AND e.end >= :end) OR
                (e.start >= :start AND e.end <= :end)
            )')
            ->setParameter('user', $user)
            ->setParameter('day', $day)
            ->setParameter('source', EntrySource::HUMAN->value)
            ->setParameter('start', $start)
            ->setParameter('end', $end);

        if (null !== $excludeId) {
            $queryBuilder->andWhere('e.id != :excludeId')
                ->setParameter('excludeId', $excludeId);
        }

        $result = $queryBuilder->getQuery()->getResult();

        assert(is_array($result) && array_is_list($result));
        /** @var list<Entry> $result */

        return $result;
    }

    /**
     * Get entries by user for specified days.
     *
     * @return list<Entry>
     */
    public function getEntriesByUser(User $user, int $days, bool $showFuture = false): array
    {
        $queryBuilder = $this->createQueryBuilder('e')
            ->leftJoin('e.user', 'u')
            ->leftJoin('e.customer', 'c')
            ->leftJoin('e.project', 'p')
            ->leftJoin('e.activity', 'a')

            ->where(self::WHERE_USER)
            ->setParameter('user', $user)
            ->orderBy('e.day', 'ASC')
            ->addOrderBy('e.start', 'ASC');

        // Calculate date range using ClockInterface for testability
        $today = DateTime::createFromImmutable($this->clock->today());
        $startDate = clone $today;
        $startDate->sub(new DateInterval('P' . $days . 'D'));

        $queryBuilder->andWhere('e.day >= :startDate')
            ->setParameter('startDate', $startDate->format('Y-m-d'));

        if (!$showFuture) {
            $queryBuilder->andWhere('e.day <= :endDate')
                ->setParameter('endDate', $today->format('Y-m-d'));
        }

        $result = $queryBuilder->getQuery()->getResult();
        assert(is_array($result) && array_is_list($result));

        /** @var list<Entry> $result */
        return $result;
    }

    /**
     * Find entries by date with filter support.
     *
     * @param int|null                   $year   null for the entries of all years; the month then has no effect. 0 is the year 0 and finds
     *                                           nothing: a caller that casts an unreadable year to int must not get every entry
     * @param array<string, string>|null $arSort
     *
     * @return list<Entry>
     */
    public function findByDate(
        int $user,
        ?int $year,
        ?int $month = null,
        ?int $project = null,
        ?int $customer = null,
        ?array $arSort = null,
        ?EntrySource $source = null,
    ): array {
        $queryBuilder = $this->findEntriesWithRelations();

        $this->applyDateRangeCriteria($queryBuilder, $user, $year, $month, $project, $customer);

        if ($source instanceof EntrySource) {
            $queryBuilder->andWhere(self::WHERE_SOURCE)
                ->setParameter('source', $source->value);
        }

        $this->applySortOrder($queryBuilder, $arSort);

        $result = $queryBuilder->getQuery()->getResult();
        assert(is_array($result) && array_is_list($result));

        /** @var list<Entry> $result */
        return $result;
    }

    /**
     * Counts the entries findByDate() returns for the same period and filters.
     */
    public function countByDate(int $user, ?int $year, ?int $month = null, ?int $project = null, ?int $customer = null): int
    {
        $queryBuilder = $this->createQueryBuilder('e')->select('COUNT(e.id)');
        $this->applyDateRangeCriteria($queryBuilder, $user, $year, $month, $project, $customer);

        return (int) $queryBuilder->getQuery()->getSingleScalarResult();
    }

    /**
     * Restricts the query to the given year/month and optional user/project/customer.
     */
    private function applyDateRangeCriteria(
        QueryBuilder $queryBuilder,
        int $user,
        ?int $year,
        ?int $month,
        ?int $project,
        ?int $customer,
    ): void {
        if (null !== $year) {
            // Use date range instead of YEAR function for DQL compatibility
            $startOfYear = sprintf('%04d-01-01', $year);
            $endOfYear = sprintf('%04d-12-31', $year);
            $queryBuilder->andWhere('e.day >= :startOfYear')
                ->andWhere('e.day <= :endOfYear')
                ->setParameter('startOfYear', $startOfYear)
                ->setParameter('endOfYear', $endOfYear);
        }

        if (0 !== $user) {
            $queryBuilder->andWhere(self::WHERE_USER)
                ->setParameter('user', $user);
        }

        if (null !== $year && null !== $month && $month > 0) {
            // Use date range instead of MONTH function for DQL compatibility
            $startOfMonth = sprintf('%04d-%02d-01', $year, $month);
            $lastDay = (int) (new DateTime(sprintf('%d-%d-01', $year, $month))->format('t'));
            $endOfMonth = sprintf('%04d-%02d-%02d', $year, $month, $lastDay);
            $queryBuilder->andWhere('e.day >= :startOfMonth')
                ->andWhere(self::WHERE_DAY_UNTIL_END_OF_MONTH)
                ->setParameter('startOfMonth', $startOfMonth)
                ->setParameter('endOfMonth', $endOfMonth);
        }

        if (null !== $project) {
            $queryBuilder->andWhere(self::WHERE_PROJECT)
                ->setParameter('project', $project);
        }

        if (null !== $customer) {
            $queryBuilder->andWhere(self::WHERE_CUSTOMER)
                ->setParameter('customer', $customer);
        }
    }

    /**
     * Applies the requested sort order, falling back to day/start descending.
     *
     * @param array<string, string|bool>|null $arSort
     */
    private function applySortOrder(QueryBuilder $queryBuilder, ?array $arSort): void
    {
        if (null === $arSort || [] === $arSort) {
            $queryBuilder->orderBy('e.day', 'DESC')
                ->addOrderBy('e.start', 'DESC');

            return;
        }

        foreach ($arSort as $field => $direction) {
            // Handle both string and boolean values for direction
            if (is_bool($direction)) {
                $direction = $direction ? 'ASC' : 'DESC';
            } else {
                $direction = 'ASC' === strtoupper($direction) ? 'ASC' : 'DESC';
            }

            $queryBuilder->addOrderBy($this->mapSortField($field), $direction);
        }
    }

    /**
     * Maps logical field names to proper DQL expressions.
     */
    private function mapSortField(string|int $field): string
    {
        return match ($field) {
            'user.username' => 'u.username',
            'entry.day' => 'e.day',
            'entry.start' => 'e.start',
            'entry.end' => 'e.end',
            default => 'e.' . $field,
        };
    }

    /**
     * Find entries by date with pagination for memory efficiency.
     *
     * @param array<string, string>|null $arSort
     *
     * @return list<Entry>
     */
    public function findByDatePaginated(
        int $user,
        int $year,
        ?int $month = null,
        ?int $project = null,
        ?int $customer = null,
        ?array $arSort = null,
        int $offset = 0,
        int $limit = 1000,
    ): array {
        $queryBuilder = $this->findEntriesWithRelations();

        $this->applyDateRangeCriteria($queryBuilder, $user, $year, $month, $project, $customer);
        $this->applySortOrder($queryBuilder, $arSort);

        // Apply pagination
        $queryBuilder->setFirstResult($offset)
            ->setMaxResults($limit);

        $result = $queryBuilder->getQuery()->getResult();
        assert(is_array($result) && array_is_list($result));

        /** @var list<Entry> $result */
        return $result;
    }

    /**
     * Gets work by user for period. Ported in September 2025 from the
     * since-removed OptimizedEntryRepository.
     *
     * @return array{duration: int, count: int}
     */
    public function getWorkByUser(int $userId, Period $period = Period::DAY, ?EntrySource $source = null): array
    {
        $queryBuilder = $this->createQueryBuilder('e')
            ->select('COUNT(e.id) as count, COALESCE(SUM(e.duration), 0) as duration')
            ->where(self::WHERE_USER)
            ->setParameter('user', $userId);

        if ($source instanceof EntrySource) {
            $queryBuilder->andWhere(self::WHERE_SOURCE)
                ->setParameter('source', $source->value);
        }

        $this->applyPeriodFilter($queryBuilder, $period);

        $result = $queryBuilder->getQuery()->getSingleResult();

        if (!is_array($result)) {
            return ['duration' => 0, 'count' => 0];
        }

        $duration = $result['duration'] ?? 0;
        $count = $result['count'] ?? 0;

        assert(is_numeric($duration));
        assert(is_numeric($count));

        return [
            'duration' => (int) $duration,
            'count' => (int) $count,
        ];
    }

    /**
     * Gets activities with time for a specific ticket.
     *
     * @return array<int, array{name: string, total_time: int}>
     */
    public function getActivitiesWithTime(string $ticket, ?EntrySource $source = null): array
    {
        if ('' === $ticket || '0' === $ticket) {
            return [];
        }

        $connection = $this->getEntityManager()->getConnection();

        // ADR-025: source-aware so a controlling view can slice human vs agent
        // rather than fold them; null keeps the all-sources total (back-compat).
        $sql = 'SELECT a.name, SUM(e.duration) as total_time
                FROM entries e
                LEFT JOIN activities a ON e.activity_id = a.id
                WHERE e.ticket = ?';
        $params = [$ticket];
        if ($source instanceof EntrySource) {
            $sql .= ' AND e.source = ?';
            $params[] = $source->value;
        }

        $sql .= ' GROUP BY e.activity_id, a.name
                ORDER BY total_time DESC';

        $result = $connection->executeQuery($sql, $params)->fetchAllAssociative();

        return array_map(static function (array $row): array {
            $name = $row['name'];
            $totalTime = $row['total_time'];

            return [
                'name' => is_string($name) ? $name : '',
                'total_time' => is_numeric($totalTime) ? (int) $totalTime : 0,
            ];
        }, $result);
    }

    /**
     * Gets users with time for a specific ticket.
     *
     * @return array<int, array{username: string, total_time: int}>
     */
    public function getUsersWithTime(string $ticket, ?EntrySource $source = null): array
    {
        if ('' === $ticket || '0' === $ticket) {
            return [];
        }

        $connection = $this->getEntityManager()->getConnection();

        // ADR-025: source-aware so a controlling view can slice human vs agent
        // rather than fold them; null keeps the all-sources total (back-compat).
        $sql = 'SELECT u.username, SUM(e.duration) as total_time
                FROM entries e
                LEFT JOIN users u ON e.user_id = u.id
                WHERE e.ticket = ?';
        $params = [$ticket];
        if ($source instanceof EntrySource) {
            $sql .= ' AND e.source = ?';
            $params[] = $source->value;
        }

        $sql .= ' GROUP BY e.user_id, u.username
                ORDER BY total_time DESC';

        $result = $connection->executeQuery($sql, $params)->fetchAllAssociative();

        return array_map(static function (array $row): array {
            $username = $row['username'];
            $totalTime = $row['total_time'];

            return [
                'username' => is_string($username) ? $username : '',
                'total_time' => is_numeric($totalTime) ? (int) $totalTime : 0,
            ];
        }, $result);
    }

    /**
     * Converts working days to calendar days. Ported in September 2025 from
     * the since-removed OptimizedEntryRepository.
     */
    public function getCalendarDaysByWorkDays(int $workingDays): int
    {
        if ($workingDays <= 0) {
            return 0;
        }

        $days = 0;
        $date = $this->clock->today();
        $currentDayOfWeek = (int) $date->format('N');

        // For Monday (1), we need to count back through the weekend
        // to reach the previous Friday for the first working day
        if (1 === $currentDayOfWeek) {
            // Count the weekend (Saturday and Sunday) as calendar days
            $days = 2;
            // Move date to previous Friday
            $date = $date->sub(new DateInterval('P3D'));
            --$workingDays;
            ++$days; // Count Friday as well
        }

        // Now handle the remaining working days
        while ($workingDays > 0) {
            $date = $date->sub(new DateInterval('P1D'));
            ++$days;
            $dayOfWeek = (int) $date->format('N');

            if ($dayOfWeek < 6) { // Monday to Friday
                --$workingDays;
            }
        }

        return $days;
    }

    /**
     * Applies period filter to query builder.
     */
    private function applyPeriodFilter(QueryBuilder $queryBuilder, Period $period): void
    {
        $today = $this->clock->today();

        switch ($period) {
            case Period::DAY:
                $queryBuilder->andWhere('e.day = :today')
                    ->setParameter('today', $today->format('Y-m-d'));
                break;

            case Period::WEEK:
                $startOfWeek = $today->modify('monday this week');
                $endOfWeek = $startOfWeek->modify('+6 days');

                $queryBuilder->andWhere('e.day BETWEEN :start AND :end')
                    ->setParameter('start', $startOfWeek->format('Y-m-d'))
                    ->setParameter('end', $endOfWeek->format('Y-m-d'));
                break;

            case Period::MONTH:
                $startOfMonth = $today->format('Y-m-01');
                $lastDay = $today->format('t');
                $endOfMonth = $today->format('Y-m-') . $lastDay;

                $queryBuilder->andWhere('e.day >= :startOfMonth')
                    ->andWhere(self::WHERE_DAY_UNTIL_END_OF_MONTH)
                    ->setParameter('startOfMonth', $startOfMonth)
                    ->setParameter('endOfMonth', $endOfMonth);
                break;

            default:
                // All Period cases are handled above; no filter for anything else.
                break;
        }
    }

    /**
     * Finds entries by recent days of user. Ported in September 2025 from the
     * since-removed OptimizedEntryRepository.
     *
     * @return list<Entry>
     */
    public function findByRecentDaysOfUser(User $user, int $days = 3): array
    {
        $fromDate = $this->calculateFromDate($days);

        $result = $this->findEntriesWithRelations()
            ->andWhere(self::WHERE_USER)
            ->andWhere('e.day >= :fromDate')
            ->setParameter('user', $user)
            ->setParameter('fromDate', $fromDate->format('Y-m-d'))
            ->orderBy('e.day', 'ASC')
            ->addOrderBy('e.start', 'ASC')
            ->getQuery()
            ->getResult();

        assert(is_array($result) && array_is_list($result));

        /** @var list<Entry> $result */
        return $result;
    }

    /**
     * Finds the user's entries on the ticket system that still need a worklog
     * push, oldest first (#1097). Pending means the sync flag is false or NULL:
     * an entry edited after its push keeps its worklog id while the flag is
     * reset, so the worklog id alone does not mark an entry as synced. Only
     * entries with a duration on the last SYNC_WINDOW_DAYS days up to today
     * count.
     *
     * @return list<Entry>
     */
    public function findByUserAndTicketSystemToSync(int $userId, int $ticketSystemId, int $limit = 50): array
    {
        $today = $this->clock->today();
        $queryBuilder = $this->createQueryBuilder('e')
            ->leftJoin('e.user', 'u')
            ->leftJoin('e.customer', 'c')
            ->leftJoin('e.project', 'p')
            ->leftJoin('e.activity', 'a')

            ->where('e.user = :userId')
            ->andWhere('p.ticketSystem = :ticketSystemId')
            ->andWhere('e.internalJiraTicketOriginalKey IS NULL OR e.internalJiraTicketOriginalKey = :emptyString')
            // ADR-025 §7: agent walltime is never booked as a worklog.
            ->andWhere(self::WHERE_HUMAN_SOURCE)
            ->andWhere('e.syncedToTicketsystem = false OR e.syncedToTicketsystem IS NULL')
            ->andWhere('e.duration > 0')
            ->andWhere('e.day >= :syncFromDay')
            ->andWhere('e.day <= :syncToDay')
            ->setParameter('userId', $userId)
            ->setParameter('ticketSystemId', $ticketSystemId)
            ->setParameter('emptyString', '')
            ->setParameter('humanSource', EntrySource::HUMAN->value)
            ->setParameter('syncFromDay', $today->modify(sprintf('-%d days', self::SYNC_WINDOW_DAYS))->format('Y-m-d'))
            ->setParameter('syncToDay', $today->format('Y-m-d'))
            ->orderBy('e.day', 'ASC')
            ->addOrderBy('e.start', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->setMaxResults($limit);
        $this->excludeEntriesWithoutTicket($queryBuilder);
        $this->excludeSeparateInternalJiraTickets($queryBuilder, $ticketSystemId);
        $this->excludePendingInternalRemaps($queryBuilder, $ticketSystemId);
        $result = $queryBuilder->getQuery()->getResult();

        assert(is_array($result) && array_is_list($result));
        /** @var list<Entry> $result */

        return $result;
    }

    /**
     * Entries eligible for worklog verification/sync (ADR-023): the user's entries in the
     * day range whose project books on the given ticket system, with a ticket set
     * (neither empty nor "0").
     * Entries booked on a separate internal Jira are excluded: internal-mirror
     * remaps and tickets of the internal project (ADR-023 §7, #937). The run of an
     * internal ticket system takes the mirrored entries whose worklog was never booked
     * there (#1118).
     *
     * @return list<Entry>
     */
    public function findJiraSyncCandidates(User $user, TicketSystem $ticketSystem, DateTimeInterface $from, DateTimeInterface $to): array
    {
        $queryBuilder = $this->createQueryBuilder('e')
            ->join('e.project', 'p')
            ->where(self::WHERE_USER)
            ->andWhere('e.day >= :fromDay')
            ->andWhere('e.day <= :toDay')
            // ADR-025 §7: agent walltime is never pushed or reconciled as a worklog.
            ->andWhere(self::WHERE_HUMAN_SOURCE)
            ->setParameter('user', $user)
            ->setParameter('ticketSystem', $ticketSystem)
            ->setParameter('emptyString', '')
            ->setParameter('humanSource', EntrySource::HUMAN->value)
            ->setParameter('fromDay', $from->format('Y-m-d'))
            ->setParameter('toDay', $to->format('Y-m-d'))
            ->orderBy('e.day', 'ASC')
            ->addOrderBy('e.start', 'ASC');
        $this->ownEntriesOrUnbookedMirrors($queryBuilder, (int) $ticketSystem->getId());
        $this->excludeEntriesWithoutTicket($queryBuilder);
        $this->excludeSeparateInternalJiraTickets($queryBuilder, (int) $ticketSystem->getId());
        $this->excludePendingInternalRemaps($queryBuilder, (int) $ticketSystem->getId(), keepLinked: true);
        $result = $queryBuilder->getQuery()->getResult();

        assert(is_array($result) && array_is_list($result));
        /** @var list<Entry> $result */

        return $result;
    }

    /**
     * The entries of the projects that book on the ticket system, without the mirrored
     * ones (ADR-023 §7), and the mirrored entries of the projects that mirror into it
     * whose worklog was never booked there (#1118): their remap is stored before their
     * booking, so a booking that failed leaves them without a worklog id, and this run
     * books them. A mirrored entry with a worklog id is not compared with Jira.
     */
    private function ownEntriesOrUnbookedMirrors(QueryBuilder $queryBuilder, int $ticketSystemId): void
    {
        $own = '(' . self::WHERE_TICKET_SYSTEM . ' AND (e.internalJiraTicketOriginalKey IS NULL OR e.internalJiraTicketOriginalKey = :emptyString))';
        // Of the projects that book on this ticket system and mirror into another one,
        // the mirrored entries are left out by excludeSeparateInternalJiraTickets().
        $mirroringInto = $this->mirroringProjects($ticketSystemId, true);
        if ([] === $mirroringInto) {
            $queryBuilder->andWhere($own);

            return;
        }

        $queryBuilder
            ->andWhere($own . ' OR (e.project IN (:unbookedMirrorProjects) AND e.internalJiraTicketOriginalKey IS NOT NULL AND e.internalJiraTicketOriginalKey != :emptyString AND e.worklogId IS NULL)')
            ->setParameter('unbookedMirrorProjects', $mirroringInto);
    }

    /**
     * Excludes entries without a ticket. "0" counts as no ticket, as everywhere the
     * app reads a ticket (SaveEntryAction, WorklogWriteService::push): a candidate
     * that push() then skips would be counted as an item error on every run (#1095).
     */
    private function excludeEntriesWithoutTicket(QueryBuilder $queryBuilder): void
    {
        $queryBuilder
            ->andWhere('e.ticket IS NOT NULL')
            ->andWhere('e.ticket NOT IN (:noTicket)')
            ->setParameter('noTicket', ['', '0']);
    }

    /**
     * Excludes, inside the query, the tickets of each project on this ticket
     * system that books its internal Jira project on a separate ticket system
     * (#937). The keys and the rule come from Project, so the save path and
     * the sync queries agree on which tickets are internal; filtering inside
     * the query keeps a LIMIT window filled with real candidates.
     */
    private function excludeSeparateInternalJiraTickets(QueryBuilder $queryBuilder, int $ticketSystemId): void
    {
        $projects = $this->getEntityManager()->getRepository(Project::class)->createQueryBuilder('ip')
            ->where('ip.ticketSystem = :internalCheckTicketSystem')
            ->andWhere('ip.internalJiraProjectKey IS NOT NULL')
            ->setParameter('internalCheckTicketSystem', $ticketSystemId)
            ->getQuery()
            ->getResult();
        assert(is_array($projects));

        foreach ($projects as $index => $project) {
            if (!$project instanceof Project || !$project->hasSeparateInternalJiraTicketSystem()) {
                continue;
            }

            // The project part of a ticket is the text before its first "-";
            // without a "-", SUBSTRING yields '' and matches no key.
            $queryBuilder
                ->andWhere(sprintf("e.project != :internalProject%1\$d OR UPPER(SUBSTRING(e.ticket, 1, LOCATE('-', e.ticket) - 1)) NOT IN (:internalKeys%1\$d)", $index))
                ->setParameter('internalProject' . $index, $project->getId())
                ->setParameter('internalKeys' . $index, $project->getInternalJiraProjectKeys());
        }
    }

    /**
     * Excludes the entries that wait for their internal ticket remap (#1118). A project
     * of this ticket system that mirrors into an internal ticket system booking worklogs
     * books every ticket outside its internal project there, after the remap, and never
     * on this system (InternalTicketRemapper::isPending()). A mirrored entry (original
     * key set) is excluded by the queries already.
     *
     * With $keepLinked, a waiting entry that holds a worklog id stays: the sync run
     * compares it on this system, which holds its worklog when it was booked here while
     * the internal ticket system booked none, and parks it without a write when this
     * system does not (the id may name an internal worklog, #941). The pending push
     * leaves it out, as it posts a new worklog when it finds none.
     */
    private function excludePendingInternalRemaps(QueryBuilder $queryBuilder, int $ticketSystemId, bool $keepLinked = false): void
    {
        $linked = $keepLinked ? ' OR e.worklogId IS NOT NULL' : '';
        foreach ($this->mirroringProjects($ticketSystemId, false) as $index => $project) {
            $queryBuilder
                ->andWhere(sprintf("e.project != :remapProject%1\$d%2\$s OR UPPER(SUBSTRING(e.ticket, 1, LOCATE('-', e.ticket) - 1)) IN (:remapKeys%1\$d)", $index, $linked))
                ->setParameter('remapProject' . $index, $project->getId())
                ->setParameter('remapKeys' . $index, $project->getInternalJiraProjectKeys());
        }
    }

    /**
     * The user's entries in the day range that wait for their internal ticket remap
     * (#1118) and hold no worklog id, oldest first, on the projects that book on the
     * ticket system or mirror into it: the sync run and the pending push remap them
     * (InternalTicketRemapper::remapPending()) instead of pushing them.
     *
     * @return list<Entry>
     */
    public function findPendingInternalRemaps(User $user, TicketSystem $ticketSystem, DateTimeInterface $from, DateTimeInterface $to, ?int $limit = null): array
    {
        $projects = $this->mirroringProjects((int) $ticketSystem->getId(), true);
        if ([] === $projects) {
            return [];
        }

        $queryBuilder = $this->createQueryBuilder('e')
            ->where(self::WHERE_USER)
            ->andWhere('e.day >= :fromDay')
            ->andWhere('e.day <= :toDay')
            ->andWhere('e.internalJiraTicketOriginalKey IS NULL OR e.internalJiraTicketOriginalKey = :emptyString')
            ->andWhere(self::WHERE_HUMAN_SOURCE)
            ->andWhere('e.worklogId IS NULL')
            ->setParameter('user', $user)
            ->setParameter('fromDay', $from->format('Y-m-d'))
            ->setParameter('toDay', $to->format('Y-m-d'))
            ->setParameter('emptyString', '')
            ->setParameter('humanSource', EntrySource::HUMAN->value)
            ->orderBy('e.day', 'ASC')
            ->addOrderBy('e.start', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->setMaxResults($limit);
        $pending = $queryBuilder->expr()->orX();
        foreach ($projects as $index => $project) {
            $pending->add(sprintf("e.project = :pendingProject%1\$d AND UPPER(SUBSTRING(e.ticket, 1, LOCATE('-', e.ticket) - 1)) NOT IN (:pendingKeys%1\$d)", $index));
            $queryBuilder
                ->setParameter('pendingProject' . $index, $project->getId())
                ->setParameter('pendingKeys' . $index, $project->getInternalJiraProjectKeys());
        }

        $queryBuilder->andWhere($pending);
        $this->excludeEntriesWithoutTicket($queryBuilder);
        $result = $queryBuilder->getQuery()->getResult();

        assert(is_array($result) && array_is_list($result));
        /** @var list<Entry> $result */

        return $result;
    }

    /**
     * findPendingInternalRemaps() over the days the pending push covers (#1097).
     *
     * @return list<Entry>
     */
    public function findPendingInternalRemapsToSync(User $user, TicketSystem $ticketSystem, int $limit): array
    {
        $today = $this->clock->today();

        return $this->findPendingInternalRemaps($user, $ticketSystem, $today->modify(sprintf('-%d days', self::SYNC_WINDOW_DAYS)), $today, $limit);
    }

    /**
     * The projects with an internal Jira project key whose internal ticket system books
     * worklogs and that book on the given ticket system (or, with $orMirroringInto, mirror
     * into it).
     *
     * @return list<Project>
     */
    private function mirroringProjects(int $ticketSystemId, bool $orMirroringInto): array
    {
        $projects = $this->getEntityManager()->getRepository(Project::class)->createQueryBuilder('mp')
            ->where($orMirroringInto ? 'mp.ticketSystem = :mirrorTicketSystem OR mp.internalJiraTicketSystem = :mirrorTicketSystem' : 'mp.ticketSystem = :mirrorTicketSystem')
            ->andWhere('mp.internalJiraProjectKey IS NOT NULL')
            ->setParameter('mirrorTicketSystem', $ticketSystemId)
            ->getQuery()
            ->getResult();
        assert(is_array($projects));

        $mirroring = [];
        foreach ($projects as $project) {
            if (!$project instanceof Project || !$project->hasInternalJiraProjectKey()) {
                continue;
            }

            $internal = $this->getEntityManager()->find(TicketSystem::class, (int) $project->getInternalJiraTicketSystem());
            if ($internal instanceof TicketSystem && InternalTicketRemapper::booksWorklogs($internal)) {
                $mirroring[] = $project;
            }
        }

        return $mirroring;
    }

    /**
     * Whether the stored entry still names the worklog, read from the database: another request
     * may have deleted the entry or linked it to another worklog since it was loaded.
     */
    public function stillLinkedTo(Entry $entry, int $worklogId): bool
    {
        $storedWorklogId = $this->getEntityManager()->getConnection()->fetchOne('SELECT worklog_id FROM entries WHERE id = ?', [(int) $entry->getId()]);

        return is_numeric($storedWorklogId) && (int) $storedWorklogId === $worklogId;
    }

    /**
     * Entry already linked to the given Jira worklog on this ticket system, if any (import dedupe),
     * including a mirrored entry whose worklog lives here (#1135).
     */
    public function findOneByWorklogIdAndTicketSystem(int $worklogId, TicketSystem $ticketSystem): ?Entry
    {
        $queryBuilder = $this->createQueryBuilder('e')
            ->join('e.project', 'p')
            ->where('e.worklogId = :worklogId')
            ->setParameter('worklogId', $worklogId)
            ->orderBy('e.id', 'ASC')
            ->setMaxResults(1);
        $this->worklogOnTicketSystem($queryBuilder, $ticketSystem);

        /** @var Entry|null */
        return $queryBuilder->getQuery()->getOneOrNullResult();
    }

    /**
     * Entries already linked to any of the given Jira worklogs on this ticket system, keyed
     * by worklog id — the batched form of {@see self::findOneByWorklogIdAndTicketSystem()}.
     *
     * @param list<int> $worklogIds
     *
     * @return array<int, Entry>
     */
    public function findByWorklogIdsAndTicketSystem(array $worklogIds, TicketSystem $ticketSystem): array
    {
        if ([] === $worklogIds) {
            return [];
        }

        $queryBuilder = $this->createQueryBuilder('e')
            ->join('e.project', 'p')
            ->where('e.worklogId IN (:worklogIds)')
            ->setParameter('worklogIds', $worklogIds)
            ->addSelect('e.worklogId AS linkedWorklogId')
            ->orderBy('e.id', 'ASC');
        $this->worklogOnTicketSystem($queryBuilder, $ticketSystem);

        return $this->keyByLinkedWorklog($queryBuilder->getQuery()->getResult());
    }

    /**
     * Limits a linked-entry lookup to the entries whose worklog lives on the ticket system: those
     * of projects that book on it, and those of projects that mirror into it whose worklog was
     * booked there (#1135). A project mirroring into an internal Jira that books worklogs books a
     * mirrored entry (original key set) and a ticket of its internal project there; an entry still
     * waiting for its remap holds a worklog of the project's own Jira. Worklog ids are per Jira,
     * so an entry of such a project matched by id alone could claim another Jira's worklog: an
     * entry whose sync state names another Jira (its booking after the remap failed, or the
     * project mirrored into another internal Jira before) is not matched. An entry without a
     * sync state, booked before ADR-023, is matched by its ticket alone.
     */
    private function worklogOnTicketSystem(QueryBuilder $queryBuilder, TicketSystem $ticketSystem): void
    {
        $queryBuilder->setParameter('ticketSystem', $ticketSystem);
        $onTicketSystem = $queryBuilder->expr()->orX(self::WHERE_TICKET_SYSTEM);
        $ticketSystemId = (string) $ticketSystem->getId();
        foreach ($this->mirroringProjects((int) $ticketSystemId, true) as $index => $project) {
            if ($project->getInternalJiraTicketSystem() !== $ticketSystemId) {
                continue;
            }

            $onTicketSystem->add(sprintf("e.project = :mirroredProject%1\$d AND (e.internalJiraTicketOriginalKey != :noOriginalKey OR UPPER(SUBSTRING(e.ticket, 1, LOCATE('-', e.ticket) - 1)) IN (:mirroredKeys%1\$d)) AND NOT EXISTS (SELECT mws%1\$d.id FROM App\\Entity\\WorklogSyncState mws%1\$d WHERE mws%1\$d.entry = e AND mws%1\$d.ticketSystem != :ticketSystem)", $index));
            $queryBuilder
                ->setParameter('mirroredProject' . $index, $project->getId())
                ->setParameter('mirroredKeys' . $index, $project->getInternalJiraProjectKeys())
                ->setParameter('noOriginalKey', '');
        }

        $queryBuilder->andWhere($onTicketSystem);
    }

    /**
     * Keys the entries by the worklog the database links, which the query matched: the field of
     * an entry the unit of work already manages keeps the link it was loaded with, and a request
     * may have linked the entry to another worklog since (#1110).
     *
     * @return array<int, Entry>
     */
    private function keyByLinkedWorklog(mixed $result): array
    {
        assert(is_array($result));

        $byWorklogId = [];
        foreach ($result as $row) {
            assert(is_array($row) && ($row[0] ?? null) instanceof Entry && is_numeric($row['linkedWorklogId'] ?? null));
            $byWorklogId[(int) $row['linkedWorklogId']] = $row[0];
        }

        return $byWorklogId;
    }

    /**
     * Entries linked to any of the given worklogs of this Jira, keyed by worklog id: those of
     * projects on this ticket system and those of projects mirroring into it, whose entries book
     * here (#1118). A mirrored project's entries may hold a worklog of the internal Jira under
     * the project's own ticket system too; a match there keeps a create open, never decides it.
     *
     * @param list<int> $worklogIds
     *
     * @return array<int, Entry>
     */
    public function findByWorklogIdsBookedOn(array $worklogIds, TicketSystem $ticketSystem): array
    {
        if ([] === $worklogIds) {
            return [];
        }

        $result = $this->createQueryBuilder('e')
            ->join('e.project', 'p')
            ->where('e.worklogId IN (:worklogIds)')
            ->andWhere('p.ticketSystem = :ticketSystem OR p.internalJiraTicketSystem = :ticketSystemId')
            ->setParameter('worklogIds', $worklogIds)
            ->setParameter('ticketSystem', $ticketSystem)
            ->setParameter('ticketSystemId', (string) $ticketSystem->getId())
            ->addSelect('e.worklogId AS linkedWorklogId')
            ->getQuery()
            ->getResult();

        return $this->keyByLinkedWorklog($result);
    }

    /**
     * Unlinked entry matching user+ticket+day+duration — the ADR-023 probable-duplicate heuristic.
     */
    public function findUnlinkedDuplicate(User $user, string $ticket, DateTimeInterface $day, int $durationMinutes): ?Entry
    {
        /** @var Entry|null */
        return $this->createQueryBuilder('e')
            ->where(self::WHERE_USER)
            ->andWhere('e.ticket = :ticket')
            ->andWhere(self::WHERE_DAY)
            ->andWhere('e.duration = :duration')
            ->andWhere('e.worklogId IS NULL')
            ->setParameter('user', $user)
            ->setParameter('ticket', $ticket)
            ->setParameter('day', $day->format('Y-m-d'))
            ->setParameter('duration', $durationMinutes)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Gets entry summary data for display.
     *
     * @param array<string, array<string, mixed>> $data
     *
     * @return array<string, array<string, mixed>>
     */
    public function getEntrySummary(int $entryId, int $userId, array $data): array
    {
        $entry = $this->find($entryId);
        if (!$entry instanceof Entry) {
            return $data;
        }

        $connection = $this->getEntityManager()->getConnection();

        // Get customer summary
        if ($entry->getCustomer() instanceof Customer) {
            $sql = 'SELECT COUNT(e.id) as entries, SUM(e.duration) as total,
                          SUM(CASE WHEN e.user_id = ? THEN e.duration ELSE 0 END) as own,
                          c.name as name
                   FROM entries e
                   LEFT JOIN customers c ON e.customer_id = c.id
                   WHERE e.customer_id = ? AND e.source = ?';

            $result = $connection->executeQuery($sql, [$userId, $entry->getCustomer()->getId(), EntrySource::HUMAN->value])->fetchAssociative();
            if (false !== $result) {
                $entries = $result['entries'] ?? 0;
                $total = $result['total'] ?? 0;
                $own = $result['own'] ?? 0;

                assert(is_numeric($entries));
                assert(is_numeric($total));
                assert(is_numeric($own));

                $data['customer'] = [
                    'scope' => 'customer',
                    'name' => $result['name'] ?? '',
                    'entries' => (int) $entries,
                    'total' => (int) $total,
                    'own' => (int) $own,
                    'estimation' => 0,
                ];
            }
        }

        // Get project summary
        if ($entry->getProject() instanceof Project) {
            $sql = 'SELECT COUNT(e.id) as entries, SUM(e.duration) as total,
                          SUM(CASE WHEN e.user_id = ? THEN e.duration ELSE 0 END) as own,
                          p.name as name, p.estimation as estimation
                   FROM entries e
                   LEFT JOIN projects p ON e.project_id = p.id
                   WHERE e.project_id = ? AND e.source = ?';

            $result = $connection->executeQuery($sql, [$userId, $entry->getProject()->getId(), EntrySource::HUMAN->value])->fetchAssociative();
            if (false !== $result) {
                $entries = $result['entries'] ?? 0;
                $total = $result['total'] ?? 0;
                $own = $result['own'] ?? 0;
                $estimation = $result['estimation'] ?? 0;

                assert(is_numeric($entries));
                assert(is_numeric($total));
                assert(is_numeric($own));
                assert(is_numeric($estimation));

                $data['project'] = [
                    'scope' => 'project',
                    'name' => $result['name'] ?? '',
                    'entries' => (int) $entries,
                    'total' => (int) $total,
                    'own' => (int) $own,
                    'estimation' => (int) $estimation,
                ];
            }
        }

        // Get activity summary
        if ($entry->getActivity() instanceof Activity) {
            $sql = 'SELECT COUNT(e.id) as entries, SUM(e.duration) as total,
                          SUM(CASE WHEN e.user_id = ? THEN e.duration ELSE 0 END) as own,
                          a.name as name
                   FROM entries e
                   LEFT JOIN activities a ON e.activity_id = a.id
                   WHERE e.activity_id = ? AND e.source = ?';

            $result = $connection->executeQuery($sql, [$userId, $entry->getActivity()->getId(), EntrySource::HUMAN->value])->fetchAssociative();
            if (false !== $result) {
                $entries = $result['entries'] ?? 0;
                $total = $result['total'] ?? 0;
                $own = $result['own'] ?? 0;

                assert(is_numeric($entries));
                assert(is_numeric($total));
                assert(is_numeric($own));

                $data['activity'] = [
                    'scope' => 'activity',
                    'name' => $result['name'] ?? '',
                    'entries' => (int) $entries,
                    'total' => (int) $total,
                    'own' => (int) $own,
                    'estimation' => 0,
                ];
            }
        }

        // Get ticket summary
        if (!in_array($entry->getTicket(), ['', '0'], true)) {
            $sql = 'SELECT COUNT(e.id) as entries, SUM(e.duration) as total,
                          SUM(CASE WHEN e.user_id = ? THEN e.duration ELSE 0 END) as own
                   FROM entries e
                   WHERE e.ticket = ? AND e.source = ?';

            $result = $connection->executeQuery($sql, [$userId, $entry->getTicket(), EntrySource::HUMAN->value])->fetchAssociative();
            if (false !== $result) {
                $entries = $result['entries'] ?? 0;
                $total = $result['total'] ?? 0;
                $own = $result['own'] ?? 0;

                assert(is_numeric($entries));
                assert(is_numeric($total));
                assert(is_numeric($own));

                $data['ticket'] = [
                    'scope' => 'ticket',
                    'name' => $entry->getTicket(),
                    'entries' => (int) $entries,
                    'total' => (int) $total,
                    'own' => (int) $own,
                    'estimation' => 0,
                ];
            }
        }

        return $data;
    }

    /**
     * Finds entries by day.
     *
     * @return list<Entry>
     */
    public function findByDay(int $userId, string $day, ?EntrySource $source = null): array
    {
        $queryBuilder = $this->createQueryBuilder('e')
            ->leftJoin('e.user', 'u')
            ->leftJoin('e.customer', 'c')
            ->leftJoin('e.project', 'p')
            ->leftJoin('e.activity', 'a')
            ->where('e.user = :userId')
            ->andWhere(self::WHERE_DAY)
            ->setParameter('userId', $userId)
            ->setParameter('day', $day)
            ->orderBy('e.start', 'ASC');

        if ($source instanceof EntrySource) {
            $queryBuilder->andWhere(self::WHERE_SOURCE)
                ->setParameter('source', $source->value);
        }

        $result = $queryBuilder->getQuery()->getResult();

        assert(is_array($result) && array_is_list($result));
        /** @var list<Entry> $result */

        return $result;
    }

    /**
     * Calculates from date based on working days.
     */
    private function calculateFromDate(int $workingDays): DateTimeInterface
    {
        $today = $this->clock->today();

        if ($workingDays <= 0) {
            return $today;
        }

        $daysToSubtract = $this->getCalendarDaysByWorkDays($workingDays);

        return $today->sub(new DateInterval('P' . $daysToSubtract . 'D'));
    }

    /**
     * Finds entries by filter array.
     *
     * @param array<string, mixed> $arFilter
     *
     * @return list<Entry>
     */
    public function findByFilterArray(array $arFilter): array
    {
        $queryBuilder = $this->findEntriesWithRelations();

        // Apply filters similar to queryByFilterArray but return results directly
        $this->applyRelationFilters($queryBuilder, $arFilter);
        $this->applyDateWindowFilters($queryBuilder, $arFilter);
        $this->applyInterpretationExtraFilters($queryBuilder, $arFilter);
        $this->applyVisibilityFilter($queryBuilder, $arFilter);

        // Apply limit if specified with safe casting
        if (isset($arFilter['maxResults']) && is_numeric($arFilter['maxResults'])) {
            $queryBuilder->setMaxResults((int) $arFilter['maxResults']);
        }

        // Apply pagination with safe casting
        // Prefer 'start' (row offset) over calculating from 'page'
        if (isset($arFilter['start']) && is_numeric($arFilter['start'])) {
            $queryBuilder->setFirstResult((int) $arFilter['start']);
        } elseif (isset($arFilter['page']) && is_numeric($arFilter['page'])) {
            $page = (int) $arFilter['page'];
            $maxResults = isset($arFilter['maxResults']) && is_numeric($arFilter['maxResults']) ? (int) $arFilter['maxResults'] : 50;
            $offset = $page * $maxResults;
            $queryBuilder->setFirstResult($offset);
        }

        $queryBuilder->orderBy('e.day', 'DESC')
            ->addOrderBy('e.start', 'DESC');

        $result = $queryBuilder->getQuery()->getResult();

        assert(is_array($result) && array_is_list($result));
        /** @var list<Entry> $result */

        return $result;
    }
}
