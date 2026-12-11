<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Entity;

use App\Entity\Holiday;
use App\Repository\HolidayRepository;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Tests\AbstractWebTestCase;

use function array_combine;
use function array_map;
use function assert;
use function is_array;

/**
 * @internal
 *
 * @coversNothing
 */
final class HolidayDatabaseTest extends AbstractWebTestCase
{
    public function testPersistAndFind(): void
    {
        if (null === $this->serviceContainer) {
            throw new RuntimeException('Service container not initialized');
        }
        $conn = $this->serviceContainer->get('doctrine.dbal.default_connection');
        assert($conn instanceof \Doctrine\DBAL\Connection);
        $day = '2023-12-25';
        $conn->insert('holidays', ['day' => $day, 'name' => 'Christmas']);

        $row = $conn->fetchAssociative('SELECT * FROM holidays WHERE day = ?', [$day]);
        self::assertIsArray($row);
        self::assertNotCount(0, $row);
        self::assertSame('Christmas', $row['name']);

        // Clean up
        $conn->delete('holidays', ['day' => $day]);
    }

    public function testUpdate(): void
    {
        if (null === $this->serviceContainer) {
            throw new RuntimeException('Service container not initialized');
        }
        $conn = $this->serviceContainer->get('doctrine.dbal.default_connection');
        assert($conn instanceof \Doctrine\DBAL\Connection);
        $day = '2023-01-01';
        $conn->insert('holidays', ['day' => $day, 'name' => 'New Year']);
        $conn->update('holidays', ['name' => 'Updated Holiday'], ['day' => $day]);

        $row = $conn->fetchAssociative('SELECT * FROM holidays WHERE day = ?', [$day]);
        assert(is_array($row));
        self::assertSame('Updated Holiday', $row['name']);
        $conn->delete('holidays', ['day' => $day]);
    }

    public function testDelete(): void
    {
        if (null === $this->serviceContainer) {
            throw new RuntimeException('Service container not initialized');
        }
        $conn = $this->serviceContainer->get('doctrine.dbal.default_connection');
        assert($conn instanceof \Doctrine\DBAL\Connection);
        $day = '2023-05-01';
        $conn->insert('holidays', ['day' => $day, 'name' => 'Labor Day']);
        $conn->delete('holidays', ['day' => $day]);

        $row = $conn->fetchAssociative('SELECT * FROM holidays WHERE day = ?', [$day]);
        self::assertFalse((bool) $row, 'Holiday should be deleted from database');
    }

    public function testFindByYear(): void
    {
        if (null === $this->serviceContainer) {
            throw new RuntimeException('Service container not initialized');
        }
        $conn = $this->serviceContainer->get('doctrine.dbal.default_connection');
        assert($conn instanceof \Doctrine\DBAL\Connection);
        $rows = [
            ['day' => '2022-12-25', 'name' => 'Christmas 2022'],
            ['day' => '2023-01-01', 'name' => 'New Year 2023'],
            ['day' => '2023-12-25', 'name' => 'Christmas 2023'],
        ];
        foreach ($rows as $r) {
            $conn->insert('holidays', $r);
        }

        $result = $conn->fetchAllAssociative(
            'SELECT * FROM holidays WHERE day BETWEEN ? AND ? ORDER BY day ASC',
            ['2023-01-01', '2023-12-31'],
        );
        self::assertCount(2, $result);

        foreach ($rows as $row) {
            $conn->delete('holidays', ['day' => $row['day']]);
        }
    }

    /**
     * The ORM must hydrate holidays (#1128): the DateTime primary key made
     * UnitOfWork::getIdHashByIdentifier() fail to stringify the identifier.
     */
    public function testOrmFindAllHydratesHolidays(): void
    {
        $conn = $this->connection();
        $conn->insert('holidays', ['day' => '2023-12-25', 'name' => 'Christmas']);

        $this->entityManager()->clear();
        $holidays = $this->entityManager()->getRepository(Holiday::class)->findAll();

        $byDay = [];
        foreach ($holidays as $holiday) {
            $byDay[$holiday->getDay()->format('Y-m-d')] = $holiday->getName();
        }
        self::assertSame('Christmas', $byDay['2023-12-25'] ?? null);

        $conn->delete('holidays', ['day' => '2023-12-25']);
    }

    public function testFindByMonthReturnsTheHolidaysOfThatMonthInOrder(): void
    {
        $conn = $this->connection();
        $rows = [
            ['day' => '2023-11-30', 'name' => 'Last of November'],
            ['day' => '2023-12-31', 'name' => 'New Year\'s Eve'],
            ['day' => '2023-12-01', 'name' => 'First of December'],
            ['day' => '2024-01-01', 'name' => 'New Year 2024'],
        ];
        foreach ($rows as $row) {
            $conn->insert('holidays', $row);
        }

        $this->entityManager()->clear();
        $repository = $this->entityManager()->getRepository(Holiday::class);
        assert($repository instanceof HolidayRepository);
        $december = $repository->findByMonth(2023, 12);

        self::assertSame(
            ['2023-12-01' => 'First of December', '2023-12-31' => 'New Year\'s Eve'],
            array_combine(
                array_map(static fn (Holiday $holiday): string => $holiday->getDay()->format('Y-m-d'), $december),
                array_map(static fn (Holiday $holiday): string => $holiday->getName(), $december),
            ),
        );

        foreach ($rows as $row) {
            $conn->delete('holidays', ['day' => $row['day']]);
        }
    }

    public function testOrmPersistsAHolidayReadableThroughDbal(): void
    {
        $entityManager = $this->entityManager();
        $entityManager->persist(new Holiday('2023-10-03', 'Unity Day'));
        $entityManager->flush();

        $name = $this->connection()->fetchOne('SELECT name FROM holidays WHERE day = ?', ['2023-10-03']);
        self::assertSame('Unity Day', $name);

        $this->connection()->delete('holidays', ['day' => '2023-10-03']);
    }

    public function testToArray(): void
    {
        // Create a new Holiday
        $day = new DateTime('2023-12-25');
        $holiday = new Holiday($day, 'Christmas');

        // Test toArray() method
        $array = $holiday->toArray();
        self::assertSame('25/12/2023', $array['day']);
        self::assertSame('Christmas', $array['description']);

        // No need to persist for this test
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        if (null === $this->serviceContainer) {
            throw new RuntimeException('Service container not initialized');
        }
        $conn = $this->serviceContainer->get('doctrine.dbal.default_connection');
        assert($conn instanceof \Doctrine\DBAL\Connection);

        return $conn;
    }

    private function entityManager(): EntityManagerInterface
    {
        if (null === $this->serviceContainer) {
            throw new RuntimeException('Service container not initialized');
        }
        $entityManager = $this->serviceContainer->get('doctrine.orm.entity_manager');
        assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
