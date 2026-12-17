<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Entity\Entry;
use App\Entity\Holiday;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Traits\ProjectCustomerPairingTestTrait;

use function array_map;

/**
 * "Skip holidays" of the bulk entry skips the holidays maintained in the
 * administration, the same ones the time balance counts (#1207).
 *
 * Fixtures: preset 1; the holidays table holds days of 2020 only.
 *
 * @internal
 *
 * @coversNothing
 */
final class BulkEntryHolidayTest extends AbstractWebTestCase
{
    use ProjectCustomerPairingTestTrait;

    public function testAMaintainedHolidayIsSkipped(): void
    {
        $this->maintain('2024-03-29', 'Karfreitag');

        $message = $this->bulkEntry('2024-03-28', '2024-03-30');

        self::assertSame(['2024-03-28', '2024-03-30'], $this->bookedDays('2024-03-28', '2024-03-30'));
        self::assertSame('2 Einträge wurden angelegt.', $message);
    }

    public function testADayThatIsNotMaintainedIsNoHoliday(): void
    {
        $this->maintain('2024-03-29', 'Karfreitag');

        // 31 October is a public holiday in some German states only.
        $this->bulkEntry('2024-10-31', '2024-10-31');

        self::assertSame(['2024-10-31'], $this->bookedDays('2024-10-31', '2024-10-31'));
    }

    public function testHolidaysAreBookedWhenTheyAreNotToBeSkipped(): void
    {
        $this->maintain('2024-03-29', 'Karfreitag');

        $this->bulkEntry('2024-03-29', '2024-03-29', skipHolidays: false);

        self::assertSame(['2024-03-29'], $this->bookedDays('2024-03-29', '2024-03-29'));
    }

    public function testAYearWithoutMaintainedHolidaysIsNamed(): void
    {
        $this->maintain('2024-12-25', '1. Weihnachtstag');

        $message = $this->bulkEntry('2024-12-31', '2025-01-01');

        self::assertSame(['2024-12-31', '2025-01-01'], $this->bookedDays('2024-12-31', '2025-01-01'));
        self::assertSame('2 Einträge wurden angelegt. Für 2025 sind keine Feiertage gepflegt; es wurde keiner ausgelassen.', $message);
    }

    /** One run covers 100 days, however long the range is. */
    #[TestWith(['2025-09-23', ''], 'day 100 is 2025-12-31')]
    #[TestWith(['2025-09-24', ' Für 2026 sind keine Feiertage gepflegt; es wurde keiner ausgelassen.'], 'day 100 is 2026-01-01')]
    public function testOnlyAYearTheRunReachesIsNamed(string $from, string $note): void
    {
        $this->maintain('2025-01-01', 'Neujahr');

        $message = $this->bulkEntry($from, '2027-12-31');

        self::assertSame('100 Einträge wurden angelegt.' . $note, $message);
    }

    private function maintain(string $day, string $name): void
    {
        $this->logInSession('unittest');
        $this->entityManager()->persist(new Holiday($day, $name));
        $this->entityManager()->flush();
    }

    private function bulkEntry(string $from, string $to, bool $skipHolidays = true): string
    {
        $this->client->request(Request::METHOD_POST, '/tracking/bulkentry', [
            'preset' => 1,
            'startdate' => $from,
            'enddate' => $to,
            'starttime' => '09:00:00',
            'endtime' => '10:00:00',
            'usecontract' => 0,
            'skipweekend' => 0,
            'skipholidays' => $skipHolidays ? 1 : 0,
        ]);
        $this->assertStatusCode(200);

        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * @return list<string>
     */
    private function bookedDays(string $from, string $to): array
    {
        /** @var list<Entry> $entries */
        $entries = $this->entityManager()->getRepository(Entry::class)->createQueryBuilder('e')
            ->where('e.day BETWEEN :from AND :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('e.day', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(static fn (Entry $entry): string => $entry->getDay()->format('Y-m-d'), $entries);
    }
}
