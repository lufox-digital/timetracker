<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Holiday;
use DateTime;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

use function assert;
use function is_array;
use function sprintf;

/**
 * @extends ServiceEntityRepository<Holiday>
 */
class HolidayRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $managerRegistry)
    {
        parent::__construct($managerRegistry, Holiday::class);
    }

    /**
     * get all holidays in a given year and month.
     *
     * @return list<Holiday>
     */
    public function findByMonth(int $year, int $month): array
    {
        $from = new DateTime(sprintf('%04d-%02d-01', $year, $month));

        return $this->findFromUntil($from, (clone $from)->modify('first day of next month'));
    }

    /**
     * All holidays from the first day of one year to the last day of another.
     *
     * @return list<Holiday>
     */
    public function findByYears(int $firstYear, int $lastYear): array
    {
        return $this->findFromUntil(new DateTime(sprintf('%04d-01-01', $firstYear)), new DateTime(sprintf('%04d-01-01', $lastYear + 1)));
    }

    /**
     * @return list<Holiday> the holidays from the first day up to, but not including, the second
     */
    private function findFromUntil(DateTime $from, DateTime $to): array
    {
        $result = $this->createQueryBuilder('h')
            ->where('h.day >= :from')
            ->andWhere('h.day < :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('h.day', 'ASC')
            ->getQuery()
            ->getResult();

        assert(is_array($result) && array_is_list($result));
        /** @var list<Holiday> $result */

        return $result;
    }
}
