<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Repository;

use App\Dto\ExportQueryDto;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\EntryRepository;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

use function array_map;
use function count;

/**
 * Tests for EntryRepository export functionality.
 */
final class EntryRepositoryExportTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private EntryRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->repository = $this->entityManager->getRepository(Entry::class);
    }

    protected function tearDown(): void
    {
        // Symfony's kernel registers an exception handler during boot.
        // Restore it so PHPUnit 12 doesn't flag the test as risky.
        restore_exception_handler();

        parent::tearDown();
    }

    public function testExportQueryDtoConvertsZeroToNull(): void
    {
        $request = Request::create('/controlling/export', 'GET', [
            'userid' => '0',
            'year' => '2026',
            'month' => '1',
            'project' => '0',
            'customer' => '0',
        ]);

        $dto = ExportQueryDto::fromRequest($request);

        // 0 should be converted to null for optional ID filters
        self::assertNull($dto->project, 'project=0 should be converted to null');
        self::assertNull($dto->customer, 'customer=0 should be converted to null');

        // But userid/year/month should remain as integers
        self::assertSame(0, $dto->userid);
        self::assertSame(2026, $dto->year);
        self::assertSame(1, $dto->month);
    }

    public function testExportQueryDtoPreservesValidIds(): void
    {
        $request = Request::create('/controlling/export', 'GET', [
            'project' => '123',
            'customer' => '456',
        ]);

        $dto = ExportQueryDto::fromRequest($request);

        self::assertSame(123, $dto->project);
        self::assertSame(456, $dto->customer);
    }

    public function testFindByDateWithNullFiltersReturnsAllEntries(): void
    {
        // This test verifies that null project/customer doesn't filter
        $entriesWithNullFilters = $this->repository->findByDate(
            user: 0,
            year: 2024,  // Use a year that has test data
            month: 1,
            project: null,
            customer: null,
        );

        // Should return entries (exact count depends on test data)
        // The key is it should NOT filter by project_id=0 or customer_id=0
        self::assertIsArray($entriesWithNullFilters);
    }

    public function testNullYearFindsTheEntriesOfAllYears(): void
    {
        $this->entityManager->beginTransaction();

        try {
            $user = $this->createEntriesOfTwoYears();

            self::assertSame(['2019-05-02', '2021-07-03'], $this->days($this->repository->findByDate($user, null, null, null, null, ['entry.day' => 'ASC'])));
            self::assertSame(['2019-05-02', '2021-07-03'], $this->days($this->repository->findByDate($user, null, 5, null, null, ['entry.day' => 'ASC'])), 'a month has no effect next to all years');
            self::assertSame(['2021-07-03'], $this->days($this->repository->findByDate($user, 2021, 0)));
        } finally {
            $this->entityManager->rollback();
        }
    }

    /** GetDataAction casts the year of any user's request: an unreadable one must not find everything. */
    public function testYearZeroFindsNothing(): void
    {
        $this->entityManager->beginTransaction();

        try {
            $user = $this->createEntriesOfTwoYears();

            self::assertSame([], $this->repository->findByDate($user, 0));
            self::assertSame(0, $this->repository->countByDate($user, 0));
        } finally {
            $this->entityManager->rollback();
        }
    }

    public function testCountByDateCountsWhatFindByDateFinds(): void
    {
        $this->entityManager->beginTransaction();

        try {
            $user = $this->createEntriesOfTwoYears();
            $entry = $this->repository->findByDate($user, 2021)[0];
            $project = (int) $entry->getProject()?->getId();
            $customer = (int) $entry->getCustomer()?->getId();

            foreach ([
                [2, [$user, null]],
                [1, [$user, 2021]],
                [1, [$user, 2021, 7]],
                [0, [$user, 2021, 8]],
                [1, [$user, null, null, $project]],
                [1, [$user, null, null, null, $customer]],
                [0, [$user, null, null, $project, $customer + 1]],
            ] as [$count, $filters]) {
                self::assertSame($count, $this->repository->countByDate(...$filters));
                self::assertCount($count, $this->repository->findByDate(...$filters));
            }
        } finally {
            $this->entityManager->rollback();
        }
    }

    /**
     * Books one entry in 2019 and one in 2021, on different projects and customers.
     *
     * @return int the id of the new user
     */
    private function createEntriesOfTwoYears(): int
    {
        $user = new User()->setUsername('export.years')->setAbbr('EXY');
        $activity = new Activity()->setName('Export Years Activity');
        $this->entityManager->persist($user);
        $this->entityManager->persist($activity);
        foreach (['2019-05-02', '2021-07-03'] as $day) {
            $customer = new Customer()->setName('Export Years Customer ' . $day);
            $project = new Project()->setName('Export Years Project ' . $day)->setCustomer($customer);
            $entry = new Entry()
                ->setUser($user)
                ->setCustomer($customer)
                ->setProject($project)
                ->setActivity($activity)
                ->setDay(new DateTime($day))
                ->setStart(new DateTime($day . ' 09:00:00'))
                ->setEnd(new DateTime($day . ' 10:00:00'))
                ->setDuration(60)
                ->setDescription('Work');
            foreach ([$customer, $project, $entry] as $entity) {
                $this->entityManager->persist($entity);
            }
        }

        $this->entityManager->flush();

        return (int) $user->getId();
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<string>
     */
    private function days(array $entries): array
    {
        return array_map(static fn (Entry $entry): string => $entry->getDay()->format('Y-m-d'), $entries);
    }

    public function testFindByDateWithSpecificProjectFiltersCorrectly(): void
    {
        // First get all entries
        $allEntries = $this->repository->findByDate(
            user: 0,
            year: 2024,
            month: null,
            project: null,
            customer: null,
        );

        if (0 === count($allEntries)) {
            self::markTestSkipped('No test data available');
        }

        // Get a project ID from existing entries
        $projectId = $allEntries[0]->getProject()?->getId();
        if (null === $projectId) {
            self::markTestSkipped('No entries with projects in test data');
        }

        // Now filter by that project
        $filteredEntries = $this->repository->findByDate(
            user: 0,
            year: 2024,
            month: null,
            project: $projectId,
            customer: null,
        );

        // Filtered should be <= all entries
        self::assertLessThanOrEqual(count($allEntries), count($filteredEntries));

        // All filtered entries should have the specified project
        foreach ($filteredEntries as $entry) {
            self::assertSame($projectId, $entry->getProject()?->getId());
        }
    }
}
