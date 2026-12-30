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
use App\Service\ExportService;
use DateTime;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Traits\ExportedWorkbookTrait;

/**
 * The words of a person or of another system stay words in the billing export.
 *
 * @internal
 *
 * @coversNothing
 */
final class ControllingExportTextCellsTest extends AbstractWebTestCase
{
    use ExportedWorkbookTrait;

    #[DataProvider('texts')]
    public function testTextColumnsHoldTheTextAsItIs(string $text): void
    {
        $user = new User()->setUsername('export.text')->setAbbr($text);
        $customer = new Customer()->setName($text);
        $entry = new Entry()
            ->setUser($user)
            ->setCustomer($customer)
            ->setProject(new Project()->setName($text)->setCustomer($customer))
            ->setActivity(new Activity()->setName($text))
            ->setDay(new DateTime('2021-07-03'))
            ->setStart(new DateTime('2021-07-03 09:00'))
            ->setEnd(new DateTime('2021-07-03 10:00'))
            ->setTicket($text)
            ->setDescription($text)
            ->setTicketTitle($text);
        $entry->setExternalReporter($text);
        $entry->setExternalSummary($text);
        $entry->setExternalLabels([$text]);

        $workbook = $this->export([$entry]);

        $sheet = $workbook->getSheet(0);
        foreach (['D', 'E', 'F', 'G', 'H', 'J', 'K', 'L', 'M', 'O'] as $column) {
            $cell = $sheet->getCell($column . '3');
            // An entry keeps its ticket without spaces.
            self::assertSame([DataType::TYPE_STRING, 'H' === $column ? $entry->getTicket() : $text], [$cell->getDataType(), $cell->getValue()], 'column ' . $column);
        }

        $abbreviation = $workbook->getSheet(2)->getCell('A2');
        self::assertSame([DataType::TYPE_STRING, $text], [$abbreviation->getDataType(), $abbreviation->getValue()], 'overview');

        foreach ([[0, 'I1', '=SUBTOTAL(9,I3:I5000)'], [0, 'I3', '=C3-B3'], [2, 'D2', '=SUMIF(ZE!$J$3:$J$5000,"="&A2,ZE!$I$3:$I$5000)']] as [$index, $coordinate, $formula]) {
            $cell = $workbook->getSheet($index)->getCell($coordinate);
            self::assertSame([DataType::TYPE_FORMULA, $formula], [$cell->getDataType(), $cell->getValue()], $coordinate);
        }
    }

    /** @return iterable<string, array{0: string}> */
    public static function texts(): iterable
    {
        yield 'an arrow' => ['=> done'];
        yield 'a calculation' => ['=1+2'];
        yield 'a number' => ['00123'];
        yield 'a large number' => ['12345678901234567890'];
        yield 'an exponent' => ['1E5'];
    }

    /** SUMIF takes such a criterion as a number or a comparison, while the cells it searches hold a text. */
    #[DataProvider('numbers')]
    public function testOverviewFindsAnAbbreviationThatLooksLikeANumber(string $number): void
    {
        $workbook = $this->export([
            $this->entry($number, '09:00', '11:00'),
            $this->entry('abc', '11:00', '12:00'),
            $this->entry($number, '12:00', '12:30'),
        ]);

        self::assertSame(DataType::TYPE_STRING, $workbook->getSheet(0)->getCell('J3')->getDataType());
        $overview = $workbook->getSheet(2);
        foreach ([2 => [$number, 2.5], 3 => ['abc', 1.0]] as $line => [$abbreviation, $hours]) {
            $user = $overview->getCell('A' . $line);
            self::assertSame([DataType::TYPE_STRING, $abbreviation], [$user->getDataType(), $user->getValue()]);
            $total = $overview->getCell('D' . $line);
            self::assertSame(DataType::TYPE_FORMULA, $total->getDataType());
            self::assertEqualsWithDelta($hours / 24, $total->getOldCalculatedValue(), 1e-9, 'stored result');
            self::assertEqualsWithDelta($hours / 24, $total->getCalculatedValue(), 1e-9, 'calculated again');
        }
    }

    /** @return iterable<string, array{0: string}> */
    public static function numbers(): iterable
    {
        yield 'an integer' => ['12'];
        yield 'leading zeros' => ['007'];
        yield 'an exponent' => ['1E5'];
        yield 'a negative number' => ['-5'];
        yield 'an equals sign' => ['=1'];
        yield 'a comparison' => ['>1'];
    }

    private function entry(string $abbreviation, string $start, string $end): Entry
    {
        return new Entry()
            ->setUser(new User()->setUsername('export.text')->setAbbr($abbreviation))
            ->setDay(new DateTime('2021-07-03'))
            ->setStart(new DateTime('2021-07-03 ' . $start))
            ->setEnd(new DateTime('2021-07-03 ' . $end))
            ->setTicket('')
            ->setDescription('Work');
    }

    /** @param list<Entry> $entries */
    private function export(array $entries): Spreadsheet
    {
        $export = self::createStub(ExportService::class);
        $export->method('exportEntries')->willReturn($entries);
        $export->method('enrichEntriesWithTicketInformation')->willReturn(new ExportTicketResult($entries));
        self::getContainer()->set(ExportService::class, $export);

        $this->client->request(Request::METHOD_GET, '/controlling/export', ['year' => '2021', 'month' => '7', 'tickettitles' => '1']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return $this->exportedWorkbook();
    }
}
