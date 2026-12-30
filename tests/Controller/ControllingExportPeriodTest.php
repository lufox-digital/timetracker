<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use App\Dto\ExportTicketResult;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\User;
use App\Service\ExportCapacity;
use App\Service\ExportService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Traits\ExportedWorkbookTrait;

use function array_map;
use function count;
use function range;
use function sprintf;

/**
 * The period of the billing export: one month, one year, all years; its size
 * limit and the totals of a long file.
 *
 * @internal
 *
 * @coversNothing
 */
final class ControllingExportPeriodTest extends AbstractWebTestCase
{
    use ExportedWorkbookTrait;

    /**
     * @param list<string> $days
     */
    #[DataProvider('periods')]
    public function testPeriod(string $year, string $month, string $filename, array $days): void
    {
        $userId = $this->createEntriesOfTwoYears();

        $this->requestExport(['userid' => $userId, 'year' => $year, 'month' => $month]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('attachment; filename=' . $filename, $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertSame($days, $this->days());
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: list<string>}> */
    public static function periods(): iterable
    {
        yield 'one month' => ['2021', '7', '2021_07_export.period.xlsx', ['2021-07-03']];
        yield 'one year' => ['2021', '0', '2021_00_export.period.xlsx', ['2021-07-03', '2021-03-01']];
        yield 'all years' => ['0', '0', 'all-years_export.period.xlsx', ['2021-07-03', '2021-03-01', '2019-07-02']];
        yield 'all years, a month has no effect' => ['0', '7', 'all-years_export.period.xlsx', ['2021-07-03', '2021-03-01', '2019-07-02']];
    }

    public function testPositionalRouteExportsAllYears(): void
    {
        $userId = $this->createEntriesOfTwoYears();

        $this->client->request(Request::METHOD_GET, sprintf('/controlling/export/%d/0/12/0/0/0', $userId));

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(['2021-07-03', '2021-03-01', '2019-07-02'], $this->days());
        self::assertSame(0, $this->exportedWorkbook()->getSheet(2)->getCell('B2')->getValue(), 'the overview names no month either');
    }

    /** @param array<string, string> $period */
    #[DataProvider('refusedPeriods')]
    public function testPeriodThatIsNoneIsRefused(array $period): void
    {
        $this->requestExport($period);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
    }

    /** @return iterable<string, array{0: array<string, string>}> */
    public static function refusedPeriods(): iterable
    {
        yield 'no year' => [['month' => '7']];
        yield 'misspelt year' => [['yaer' => '2021', 'month' => '7']];
        yield 'empty year' => [['year' => '', 'month' => '7']];
        yield 'year with a typing error' => [['year' => '2O21', 'month' => '7']];
        yield 'year out of range' => [['year' => '1', 'month' => '7']];
        yield 'month with a typing error' => [['year' => '2021', 'month' => 'July']];
        yield 'month out of range, all years' => [['year' => '0', 'month' => '13']];
    }

    #[DataProvider('fileUsers')]
    public function testFilenameNamesTheUser(int $userId, string $filename): void
    {
        $this->requestExport(['userid' => $userId, 'year' => '2019', 'month' => '1']);

        self::assertSame('attachment; filename=' . $filename, $this->client->getResponse()->headers->get('Content-Disposition'));
    }

    /** @return iterable<string, array{0: int, 1: string}> */
    public static function fileUsers(): iterable
    {
        yield 'all users' => [0, '2019_01_all.xlsx'];
        yield 'one user' => [2, '2019_01_developer.xlsx'];
        yield 'an id nobody has' => [999999, '2019_01_user-999999.xlsx'];
    }

    #[DataProvider('longPeriods')]
    public function testLongPeriodWithTooManyEntriesIsRefused(string $year): void
    {
        $userId = $this->createEntriesOfTwoYears();
        $this->useCapacity(1);

        $this->requestExport(['userid' => $userId, 'year' => $year, 'month' => '0']);

        $response = $this->client->getResponse();
        self::assertSame(422, $response->getStatusCode());
        // The seeded user reads German.
        $message = $this->getJsonResponse($response)['message'] ?? null;
        self::assertIsString($message);
        self::assertStringContainsString('möglich sind höchstens 1.', $message);
    }

    /** @return iterable<string, array{0: string}> */
    public static function longPeriods(): iterable
    {
        yield 'all years' => ['0'];
        yield 'all months of a year' => ['2021'];
    }

    public function testLongPeriodThatFitsIsExported(): void
    {
        $userId = $this->createEntriesOfTwoYears();
        $this->useCapacity(3);

        $this->requestExport(['userid' => $userId, 'year' => '0']);

        self::assertCount(3, $this->days());
    }

    /**
     * The message tells the user to choose a shorter period, a project or a customer.
     *
     * @param array<string, string> $filter
     * @param list<string>          $days
     */
    #[DataProvider('narrowedPeriods')]
    public function testSizeCheckAcceptsWhatTheFilterLeaves(array $filter, array $days): void
    {
        $this->requestNarrowedExport($filter, count($days));

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame($days, $this->days());
    }

    /**
     * @param array<string, string> $filter
     * @param list<string>          $days
     */
    #[DataProvider('narrowedPeriods')]
    public function testSizeCheckRefusesOneEntryMore(array $filter, array $days): void
    {
        $this->requestNarrowedExport($filter, count($days) - 1);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
    }

    /** @return iterable<string, array{0: array<string, string>, 1: list<string>}> */
    public static function narrowedPeriods(): iterable
    {
        yield 'one year' => [['year' => '2021', 'month' => '0'], ['2021-07-03', '2021-03-01']];
        yield 'one project' => [['year' => '0', 'project' => 'side project'], ['2018-02-01']];
        yield 'one customer' => [['year' => '0', 'customer' => 'other customer'], ['2018-05-01', '2018-04-01']];
    }

    public function testOneMonthIsNeverRefused(): void
    {
        $userId = $this->createEntriesOfTwoYears();
        $this->useCapacity(0);

        $this->requestExport(['userid' => $userId, 'year' => '2021', 'month' => '7']);

        self::assertSame(['2021-07-03'], $this->days());
    }

    public function testLongPeriodIsExportedWhereTheOperatorAllowsMoreMemory(): void
    {
        $userId = $this->createEntriesOfTwoYears();
        $this->useCapacity(null);

        $this->requestExport(['userid' => $userId, 'year' => '0']);

        self::assertCount(3, $this->days());
    }

    /** The totals of the template end at line 4960, the overview's own at 5000. */
    public function testTotalsReachTheLastEntry(): void
    {
        $first = $this->user('abc');
        $second = $this->user('XYZ');
        $this->useEntries(array_map(
            fn (int $i): Entry => $this->entry($i <= 5040 ? $first : $second, '2021-07-03'),
            range(1, 5100),
        ));

        $this->requestExport(['year' => '2021']);

        $workbook = $this->exportedWorkbook();
        $total = $workbook->getSheet(0)->getCell('I1');
        self::assertSame('=SUBTOTAL(9,I3:I5102)', $total->getValue());
        self::assertEqualsWithDelta(5100 / 24, $total->getOldCalculatedValue(), 1e-6);

        $overview = $workbook->getSheet(2);
        self::assertSame(['XYZ', 'abc'], [$overview->getCell('A2')->getValue(), $overview->getCell('A3')->getValue()]);
        self::assertSame('=SUMIF(ZE!$J$3:$J$5102,"="&A2,ZE!$I$3:$I$5102)', $overview->getCell('D2')->getValue());
        self::assertEqualsWithDelta(60 / 24, $overview->getCell('D2')->getOldCalculatedValue(), 1e-6);
        self::assertEqualsWithDelta(5040 / 24, $overview->getCell('D3')->getOldCalculatedValue(), 1e-6);
    }

    /** Somebody who adds a line below the last entry finds it in the totals. */
    public function testTotalsOfAShortFileGoBeyondTheLastEntry(): void
    {
        $this->useEntries([$this->entry($this->user('abc'), '2021-07-03')]);

        $this->requestExport(['year' => '2021', 'month' => '7']);

        $workbook = $this->exportedWorkbook();
        self::assertSame('=SUBTOTAL(9,I3:I5000)', $workbook->getSheet(0)->getCell('I1')->getValue());
        self::assertSame('=SUMIF(ZE!$J$3:$J$5000,"="&A2,ZE!$I$3:$I$5000)', $workbook->getSheet(2)->getCell('D2')->getValue());
    }

    /**
     * A result stored in the file must be the one the formula gives, or the value
     * changes as soon as somebody edits the file.
     */
    public function testStoredResultsAreTheResultsOfTheFormulas(): void
    {
        $entries = [];
        foreach (['abc', 'ABC', 'äb', 'ÄB', 'a*', 'a?c', '<5', '12'] as $abbreviation) {
            $user = $this->user($abbreviation);
            $entries[] = $this->entry($user, '2021-07-03', '08:15', '09:05');
            $entries[] = $this->entry($user, '2021-07-04', '22:00', '23:59');
        }

        $this->useEntries($entries);

        $this->requestExport(['year' => '2021', 'month' => '7']);

        $workbook = $this->exportedWorkbook();
        $formulas = 0;
        foreach ($workbook->getAllSheets() as $sheet) {
            foreach ($sheet->getCoordinates() as $coordinate) {
                $cell = $sheet->getCell($coordinate);
                if ($cell->isFormula()) {
                    ++$formulas;
                    self::assertEqualsWithDelta($cell->getCalculatedValue(), $cell->getOldCalculatedValue(), 1e-9, $sheet->getTitle() . '!' . $coordinate . ' ' . $cell->getValueString());
                }
            }
        }

        // One per entry, two totals, one per abbreviation.
        self::assertSame(16 + 2 + 8, $formulas);
    }

    /** SUMIF finds no empty text: the line without an abbreviation holds the number itself. */
    public function testOverviewCountsAUserWithoutAnAbbreviation(): void
    {
        $this->useEntries([$this->entry($this->user(''), '2021-07-03'), $this->entry($this->user('abc'), '2021-07-03')]);

        $this->requestExport(['year' => '2021', 'month' => '7']);

        $overview = $this->exportedWorkbook()->getSheet(2);
        self::assertNull($overview->getCell('A2')->getValue());
        self::assertEqualsWithDelta(1 / 24, $overview->getCell('D2')->getValue(), 1e-9);
    }

    public function testDatesAndTimesKeepTheirFormat(): void
    {
        $this->useEntries([$this->entry($this->user('abc'), '2021-07-03'), $this->entry($this->user('abc'), '2021-07-02')]);

        $this->requestExport(['year' => '2021', 'month' => '7']);

        $sheet = $this->exportedWorkbook()->getSheet(0);
        foreach (['3' => '2021-07-03', '4' => '2021-07-02'] as $line => $day) {
            self::assertSame([$day, '09:00', '10:00'], [
                $sheet->getCell('A' . $line)->getFormattedValue(),
                $sheet->getCell('B' . $line)->getFormattedValue(),
                $sheet->getCell('C' . $line)->getFormattedValue(),
            ]);
        }
    }

    /** The fraction of a date with time is a little below the time: a program then shows 07:59:59 for 08:00. */
    public function testTimesAreExact(): void
    {
        $this->useEntries([$this->entry($this->user('abc'), '2021-07-03', '08:00', '16:00')]);

        $this->requestExport(['year' => '2021', 'month' => '7']);

        $sheet = $this->exportedWorkbook()->getSheet(0);
        self::assertEqualsWithDelta(1 / 3, $sheet->getCell('B3')->getValue(), 1e-14);
        self::assertEqualsWithDelta(8.0, $sheet->getCell('J1')->getOldCalculatedValue(), 1e-12);
    }

    public function testExportWithoutEntries(): void
    {
        $this->useEntries([]);

        $this->requestExport(['year' => '0']);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertEqualsWithDelta(0.0, $this->exportedWorkbook()->getSheet(0)->getCell('I1')->getOldCalculatedValue(), 1e-9);
    }

    private function useCapacity(?int $maxEntries): void
    {
        $capacity = self::createStub(ExportCapacity::class);
        $capacity->method('reserve')->willReturn($maxEntries);
        self::getContainer()->set(ExportCapacity::class, $capacity);
    }

    /** @param list<Entry> $entries */
    private function useEntries(array $entries): void
    {
        $export = self::createStub(ExportService::class);
        $export->method('exportEntries')->willReturn($entries);
        $export->method('enrichEntriesWithTicketInformation')->willReturn(new ExportTicketResult($entries));
        self::getContainer()->set(ExportService::class, $export);
    }

    private function user(string $abbreviation): User
    {
        return new User()->setUsername('export.period')->setAbbr($abbreviation);
    }

    private function entry(User $user, string $day, string $start = '09:00', string $end = '10:00'): Entry
    {
        return new Entry()
            ->setUser($user)
            ->setDay(new DateTime($day))
            ->setStart(new DateTime($day . ' ' . $start))
            ->setEnd(new DateTime($day . ' ' . $end))
            ->setDuration(60)
            ->setTicket('')
            ->setDescription('Work');
    }

    private function createEntriesOfTwoYears(): int
    {
        $entityManager = self::getContainer()->get('doctrine')->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $user = $this->user('EXP');
        $customer = new Customer()->setName('Export Period Customer');
        $project = new Project()->setName('Export Period Project')->setCustomer($customer);
        $activity = new Activity()->setName('Export Period Activity');
        foreach ([$user, $customer, $project, $activity] as $entity) {
            $entityManager->persist($entity);
        }

        foreach (['2019-07-02', '2021-03-01', '2021-07-03'] as $day) {
            $entityManager->persist($this->entry($user, $day)->setCustomer($customer)->setProject($project)->setActivity($activity));
        }

        $entityManager->flush();

        return (int) $user->getId();
    }

    /**
     * Exports the six entries of a user on three projects of two customers.
     *
     * @param array<string, string> $filter a project or customer by its key in $ids
     */
    private function requestNarrowedExport(array $filter, int $maxEntries): void
    {
        $userId = $this->createEntriesOfTwoYears();
        $entityManager = self::getContainer()->get('doctrine')->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $user = $entityManager->find(User::class, $userId);
        self::assertInstanceOf(User::class, $user);

        $customer = $entityManager->getRepository(Customer::class)->findOneBy(['name' => 'Export Period Customer']);
        self::assertInstanceOf(Customer::class, $customer);

        $sideProject = new Project()->setName('Export Period Side Project')->setCustomer($customer);
        $otherCustomer = new Customer()->setName('Export Period Other Customer');
        $otherProject = new Project()->setName('Export Period Other Project')->setCustomer($otherCustomer);
        foreach ([$sideProject, $otherCustomer, $otherProject] as $entity) {
            $entityManager->persist($entity);
        }

        foreach ([['2018-02-01', $customer, $sideProject], ['2018-04-01', $otherCustomer, $otherProject], ['2018-05-01', $otherCustomer, $otherProject]] as [$day, $entryCustomer, $project]) {
            $entityManager->persist($this->entry($user, $day)->setCustomer($entryCustomer)->setProject($project));
        }

        $entityManager->flush();
        $ids = ['side project' => (int) $sideProject->getId(), 'other customer' => (int) $otherCustomer->getId()];
        $this->useCapacity($maxEntries);

        $this->requestExport(['userid' => $userId, ...array_map(static fn (string $value): int|string => $ids[$value] ?? $value, $filter)]);
    }

    /** @param array<string, int|string> $query */
    private function requestExport(array $query): void
    {
        $this->client->request(Request::METHOD_GET, '/controlling/export', $query);
    }

    /** @return list<string> the day of each entry line */
    private function days(): array
    {
        $sheet = $this->exportedWorkbook()->getSheet(0);
        $days = [];
        for ($line = 3; null !== $sheet->getCell('A' . $line)->getValue(); ++$line) {
            $days[] = $this->day($sheet, $line);
        }

        return $days;
    }

    private function day(Worksheet $sheet, int $line): string
    {
        return Date::excelToDateTimeObject((float) $sheet->getCell('A' . $line)->getValueString())->format('Y-m-d');
    }
}
