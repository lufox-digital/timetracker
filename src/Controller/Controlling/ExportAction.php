<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Controlling;

use App\Controller\BaseController;
use App\Dto\ExportQueryDto;
use App\Dto\ExportTicketOptions;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Exception\ExportTicketDataException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Model\Response;
use App\Response\Error;
use App\Security\ApiToken\RequireScope;
use App\Service\ExportCapacity;
use App\Service\ExportService as Export;
use App\Service\Integration\Jira\JiraRequestDeadline;
use App\Util\AttachmentHeader;
use App\Util\PhpSpreadsheet\LOReadFilter;
use DateTimeInterface;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Calculation\Calculation;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Service\Attribute\Required;

use function array_sum;
use function is_scalar;
use function max;
use function mb_strtolower;
use function preg_match;

use const STR_PAD_LEFT;

final class ExportAction extends BaseController
{
    /** Seconds an export waits for all its requests to Jira; PHP ends it after 30, and the file is built after them. */
    public const int JIRA_SECONDS = 15;

    /** Number of tickets that have no title in the file because Jira did not answer in time or could not be reached. Missing when there is none. */
    public const string HEADER_TICKETS_WITHOUT_TITLE = 'X-Tickets-Without-Title';

    private const int FIRST_ENTRY_LINE = 3;

    private const int MIN_LAST_TOTALLED_LINE = 5000;

    /** An abbreviation SUMIF compares letter by letter: no number, no wildcard. The library calculates the others. */
    private const string PLAIN_CRITERION = '/^\p{L}[^*?~]*$/u';

    private Export $export;

    private ExportCapacity $exportCapacity;

    private JiraRequestDeadline $jiraRequestDeadline;

    #[Required]
    public function setExportService(Export $export): void
    {
        $this->export = $export;
    }

    #[Required]
    public function setJiraRequestDeadline(JiraRequestDeadline $jiraRequestDeadline): void
    {
        $this->jiraRequestDeadline = $jiraRequestDeadline;
    }

    #[Required]
    public function setExportCapacity(ExportCapacity $exportCapacity): void
    {
        $this->exportCapacity = $exportCapacity;
    }

    /**
     * @throws InvalidArgumentException When export parameters are invalid or file operations fail
     */
    // Controlling exports any user's entries via ?userid=, so the route must be
    // restricted to the roles that may see other people's data. Both PL and
    // ADMIN carry ROLE_ADMIN (DEV/USER do not), which is exactly the frontend's
    // canBill() gate (ROLE_PL || ROLE_ADMIN); enforcing it here closes the IDOR
    // a plain IS_AUTHENTICATED_FULLY left open.
    #[IsGranted('ROLE_ADMIN')]
    #[RequireScope('reporting:read')]
    #[Route(path: '/controlling/export', name: '_controllingExport_attr_invokable', methods: ['GET'])]
    #[Route(path: '/controlling/export/{userid}/{year}/{month}/{project}/{customer}/{billable}', name: '_controllingExport_bc', requirements: ['year' => '\d+', 'userid' => '\d+'], defaults: ['userid' => 0, 'year' => 0, 'month' => 0, 'project' => 0, 'customer' => 0, 'billable' => 0], methods: ['GET'])]
    public function __invoke(Request $request): Response|JsonResponse
    {
        // Map legacy path parameters to query parameters for backward compatibility
        // This must happen BEFORE creating the DTO (hence we can't use #[MapQueryString])
        $this->mapLegacyPathParameters($request);

        // Create DTO from query params (which now includes mapped path params)
        $exportQueryDto = ExportQueryDto::fromRequest($request);

        $invalidPeriod = $this->refuseInvalidPeriod($exportQueryDto);
        if ($invalidPeriod instanceof Response) {
            return $invalidPeriod;
        }

        $showBillableField = $this->params->has('app_show_billable_field_in_export')
            && (bool) $this->params->get('app_show_billable_field_in_export');

        // The file of an instance without the billable column would not show that
        // the filter had no effect.
        if ($exportQueryDto->billable && !$showBillableField) {
            return new Error($this->translate('This instance does not read the billable label of tickets (APP_SHOW_BILLABLE_FIELD_IN_EXPORT is off), so the export cannot be limited to billable entries.'), \Symfony\Component\HttpFoundation\Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // All years: a month has no effect, so that the file is what its name says.
        $year = $exportQueryDto->isAllYears() ? null : $exportQueryDto->year;
        $month = null === $year ? 0 : $exportQueryDto->month;

        $service = $this->export;
        $tooLarge = $this->refuseTooManyEntries($exportQueryDto, $year, $month);
        if ($tooLarge instanceof Error) {
            return $tooLarge;
        }

        /** @var array<int, Entry> $entries */
        $entries = $service->exportEntries(
            $exportQueryDto->userid,
            $year,
            $month,
            $exportQueryDto->project,
            $exportQueryDto->customer,
            [
                'user.username' => 'ASC',
                'entry.day' => 'DESC',
                'entry.start' => 'DESC',
            ],
        );

        $ticketOptions = new ExportTicketOptions(
            billableColumn: $showBillableField,
            onlyBillable: $exportQueryDto->billable,
            ticketTitles: $exportQueryDto->tickettitles,
        );

        $this->jiraRequestDeadline->start(self::JIRA_SECONDS);

        // Answered here, not by the ExceptionSubscriber: that one leaves a request
        // that does not ask for JSON (a script, a link in a new tab) an error 500.
        try {
            $ticketResult = $service->enrichEntriesWithTicketInformation($this->getUserId($request), $entries, $ticketOptions);
        } catch (JiraApiUnauthorizedException $jiraApiUnauthorizedException) {
            return new JsonResponse([
                'error' => 'Jira authentication required',
                'message' => $jiraApiUnauthorizedException->getMessage(),
                'redirect_url' => $jiraApiUnauthorizedException->getRedirectUrl(),
            ], \Symfony\Component\HttpFoundation\Response::HTTP_UNAUTHORIZED);
        } catch (ExportTicketDataException $exportTicketDataException) {
            return new Error(
                $this->translate('The billable labels could not be read from "%ticketSystem%", so billable entries could be missing in the export. Please try again later, limit the export to one user, project or customer, or export without the billable filter.', ['%ticketSystem%' => $exportTicketDataException->ticketSystem]),
                \Symfony\Component\HttpFoundation\Response::HTTP_BAD_GATEWAY,
            );
        }

        $filename = $this->buildFilename($year, $month, $exportQueryDto->userid);

        $reader = IOFactory::createReader('Xlsx');
        // Apply LibreOffice column limit filter (prevents >1024 column errors)
        $reader->setReadFilter(new LOReadFilter());

        $spreadsheet = $reader->load(
            $this->kernel->getProjectDir() . '/public/template.xlsx',
        );

        $sheet = $spreadsheet->getSheet(0);

        $this->writeHeadings($sheet, $showBillableField, $exportQueryDto->tickettitles);

        $lineNumber = self::FIRST_ENTRY_LINE;
        $stats = [];
        $hours = [];
        foreach ($ticketResult->entries as $entry) {
            $abbr = null !== $entry->getUser() ? (string) $entry->getUser()->getAbbr() : '';
            $activityName = $this->collectEntryStats($stats, $abbr, $entry->getActivity());

            $entryHours = $this->writeEntryRow($sheet, $lineNumber, $entry, $abbr, $activityName, $showBillableField, $exportQueryDto->tickettitles);
            // SUMIF compares without regard to case.
            $hoursKey = mb_strtolower($abbr);
            $hours[$hoursKey] = ($hours[$hoursKey] ?? 0.0) + $entryHours;

            ++$lineNumber;
        }

        $lastEntryLine = max(self::FIRST_ENTRY_LINE, $lineNumber - 1);
        $this->formatEntryColumns($sheet, $lastEntryLine);

        // The totals go beyond the last entry, for lines somebody adds by hand.
        $lastTotalledLine = max(self::MIN_LAST_TOTALLED_LINE, $lastEntryLine);
        $this->setFormula($sheet, 'I1', '=SUBTOTAL(9,I' . self::FIRST_ENTRY_LINE . ':I' . $lastTotalledLine . ')', array_sum($hours));
        $this->writeStatsSheet($spreadsheet->getSheet(2), $stats, $hours, $month, $lastTotalledLine);

        $response = $this->buildXlsxResponse($spreadsheet, $filename);
        if ($ticketOptions->ticketTitles && $ticketResult->unansweredTickets > 0) {
            $response->headers->set(self::HEADER_TICKETS_WITHOUT_TITLE, (string) $ticketResult->unansweredTickets);
        }

        return $response;
    }

    private function refuseInvalidPeriod(ExportQueryDto $exportQueryDto): ?Response
    {
        // Validate month parameter
        if ($exportQueryDto->month < 0 || $exportQueryDto->month > 12) {
            return new Response('Month must be between 0 and 12 (0 means all months)', \Symfony\Component\HttpFoundation\Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Validate year parameter (reasonable range). A missing year is refused as
        // well: a misspelt parameter name must not export everything.
        if (null === $exportQueryDto->year || (!$exportQueryDto->isAllYears() && ($exportQueryDto->year < 1900 || $exportQueryDto->year > 2100))) {
            return new Response('Year must be 0 (all years) or between 1900 and 2100', \Symfony\Component\HttpFoundation\Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return null;
    }

    /**
     * Raises the memory limit for the export, and refuses a long period that still does not fit.
     */
    private function refuseTooManyEntries(ExportQueryDto $exportQueryDto, ?int $year, int $month): ?Error
    {
        $maxEntries = $this->exportCapacity->reserve();
        if (null !== $maxEntries && $exportQueryDto->isLongPeriod()) {
            $entryCount = $this->export->countEntries($exportQueryDto->userid, $year, $month, $exportQueryDto->project, $exportQueryDto->customer);
            if ($entryCount > $maxEntries) {
                return new Error(
                    $this->translate('The export has %entries% entries, at most %limit% are possible. Please choose a shorter period, a project, a customer or a user.', ['%entries%' => $entryCount, '%limit%' => $maxEntries]),
                    \Symfony\Component\HttpFoundation\Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }
        }

        return null;
    }

    private function mapLegacyPathParameters(Request $request): void
    {
        $attributeKeysToMap = ['project', 'userid', 'year', 'month', 'customer', 'billable'];
        foreach ($attributeKeysToMap as $attributeKeyToMap) {
            if ($request->attributes->has($attributeKeyToMap) && !$request->query->has($attributeKeyToMap)) {
                $attributeValue = $request->attributes->get($attributeKeyToMap);
                $stringValue = is_scalar($attributeValue) ? (string) $attributeValue : '';
                $request->query->set($attributeKeyToMap, $stringValue);
            }
        }
    }

    /**
     * Period and user of the file, "all-years" and "all" where they are not limited.
     */
    private function buildFilename(?int $year, int $month, int $userId): string
    {
        $period = null === $year ? 'all-years' : $year . '_' . str_pad((string) $month, 2, '0', STR_PAD_LEFT);
        $username = 0 === $userId ? 'all' : ($this->export->getUsername($userId) ?? 'user-' . $userId);

        return strtolower($period . '_' . str_replace(' ', '-', $username));
    }

    private function writeHeadings(Worksheet $worksheet, bool $showBillableField, bool $showTicketTitles): void
    {
        $headingStyle = [
            'font' => [
                'bold' => true,
            ],
        ];
        if ($showBillableField) {
            $worksheet->setCellValue('N2', 'billable');
            $worksheet->getStyle('N2')->applyFromArray($headingStyle);
        }

        if ($showTicketTitles) {
            $worksheet->setCellValue('O2', 'Tickettitel');
            $worksheet->getStyle('O2')->applyFromArray($headingStyle);
        }
    }

    /**
     * Counts holidays/sickdays per user abbreviation and resolves the activity name.
     *
     * @param array<string, array{holidays: int, sickdays: int}> $stats
     */
    private function collectEntryStats(array &$stats, string $abbr, ?Activity $activity): string
    {
        $stats[$abbr] ??= [
            'holidays' => 0,
            'sickdays' => 0,
        ];

        if (!$activity instanceof Activity) {
            return ' ';
        }

        if ($activity->isHoliday()) {
            ++$stats[$abbr]['holidays'];
        }

        if ($activity->isSick()) {
            ++$stats[$abbr]['sickdays'];
        }

        return $activity->getName();
    }

    /**
     * @return float the time of the entry as the spreadsheet counts it, in days
     */
    private function writeEntryRow(
        Worksheet $worksheet,
        int $lineNumber,
        Entry $entry,
        string $abbr,
        string $activityName,
        bool $showBillableField,
        bool $showTicketTitles,
    ): float {
        $start = self::excelTime($entry->getStart());
        $end = self::excelTime($entry->getEnd());
        $worksheet->setCellValue('A' . $lineNumber, Date::PHPToExcel($entry->getDay()));
        $worksheet->setCellValue('B' . $lineNumber, $start);
        $worksheet->setCellValue('C' . $lineNumber, $end);

        self::setCellText($worksheet, 'D', $lineNumber, $this->resolveCustomerName($entry));
        self::setCellText($worksheet, 'E', $lineNumber, $this->resolveProjectName($entry));
        self::setCellText($worksheet, 'F', $lineNumber, $activityName);
        self::setCellText($worksheet, 'G', $lineNumber, $entry->getDescription());
        self::setCellText($worksheet, 'H', $lineNumber, $entry->getTicket());
        $this->setFormula($worksheet, 'I' . $lineNumber, '=C' . $lineNumber . '-B' . $lineNumber, $end - $start);
        self::setCellText($worksheet, 'J', $lineNumber, $abbr);
        self::setCellText($worksheet, 'K', $lineNumber, $entry->getExternalReporter());
        self::setCellText($worksheet, 'L', $lineNumber, $entry->getExternalSummary());
        self::setCellText($worksheet, 'M', $lineNumber, implode(', ', $entry->getExternalLabels()));
        // An empty cell: Jira did not say whether the ticket is billable.
        if ($showBillableField && null !== $entry->getBillable()) {
            $worksheet->setCellValue('N' . $lineNumber, (int) $entry->getBillable());
        }

        if ($showTicketTitles) {
            self::setCellText($worksheet, 'O', $lineNumber, $entry->getTicketTitle() ?? '');
        }

        return $end - $start;
    }

    /**
     * Sets the number formats once per column: a call per cell takes most of the
     * time of a large export.
     */
    private function formatEntryColumns(Worksheet $worksheet, int $lastLine): void
    {
        $worksheet->getStyle('A' . self::FIRST_ENTRY_LINE . ':A' . $lastLine)
            ->getNumberFormat()
            ->setFormatCode(NumberFormat::FORMAT_DATE_YYYYMMDD);
        $worksheet->getStyle('B' . self::FIRST_ENTRY_LINE . ':C' . $lastLine)
            ->getNumberFormat()
            ->setFormatCode('HH:MM');
    }

    /**
     * Writes a formula together with its result. The library would calculate the
     * result on saving, which for the overview takes users x lines steps.
     */
    private function setFormula(Worksheet $worksheet, string $coordinate, string $formula, float $result): void
    {
        $worksheet->setCellValue($coordinate, $formula);
        Calculation::getInstance($worksheet->getParentOrThrow())
            ->saveValueToCache($worksheet->getTitle() . '!' . $coordinate, $result);
    }

    private function resolveCustomerName(Entry $entry): string
    {
        $customerEntity = $entry->getCustomer();
        if ($customerEntity instanceof Customer) {
            return (string) $customerEntity->getName();
        }

        $projectEntity = $entry->getProject();
        if ($projectEntity instanceof Project && $projectEntity->getCustomer() instanceof Customer) {
            return (string) $projectEntity->getCustomer()->getName();
        }

        return '';
    }

    private function resolveProjectName(Entry $entry): string
    {
        $projectEntity = $entry->getProject();

        return $projectEntity instanceof Project ? $projectEntity->getName() : '';
    }

    /**
     * @param array<string, array{holidays: int, sickdays: int}> $stats
     * @param array<string, float>                               $hours time per lower-case abbreviation, in days
     */
    private function writeStatsSheet(Worksheet $worksheet, array $stats, array $hours, int $month, int $lastTotalledLine): void
    {
        $lineNumber = 2;
        ksort($stats);
        foreach ($stats as $user => $userStats) {
            self::setCellText($worksheet, 'A', $lineNumber, (string) $user);
            $worksheet->setCellValue('B' . $lineNumber, $month);
            // With "=" in front, an abbreviation such as >1 is compared as it is.
            $formula = '=SUMIF(ZE!$J$' . self::FIRST_ENTRY_LINE . ':$J$' . $lastTotalledLine . ',"="&A' . $lineNumber . ',ZE!$I$' . self::FIRST_ENTRY_LINE . ':$I$' . $lastTotalledLine . ')';
            $abbr = (string) $user;
            $userHours = $hours[mb_strtolower($abbr)] ?? 0.0;
            if ('' === $abbr) {
                // SUMIF finds no empty text.
                $worksheet->setCellValue('D' . $lineNumber, $userHours);
            } elseif (1 === preg_match(self::PLAIN_CRITERION, $abbr)) {
                $this->setFormula($worksheet, 'D' . $lineNumber, $formula, $userHours);
            } else {
                $worksheet->setCellValue('D' . $lineNumber, $formula);
            }

            $worksheet->getStyle('D' . $lineNumber)
                ->getNumberFormat()
                ->setFormatCode('[HH]:MM');
            if ($userStats['holidays'] > 0) {
                $worksheet->setCellValue('E' . $lineNumber, $userStats['holidays']);
            }

            if ($userStats['sickdays'] > 0) {
                $worksheet->setCellValue('F' . $lineNumber, $userStats['sickdays']);
            }

            ++$lineNumber;
        }
    }

    private function buildXlsxResponse(Spreadsheet $spreadsheet, string $filename): Response
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ttt-export-');
        $filePath = false !== $tmp
            ? $tmp
            : $this->kernel->getProjectDir() . '/var/tmp/' . uniqid('ttt-export-', true) . '.xlsx';

        $xlsx = new Xlsx($spreadsheet);
        $xlsx->save($filePath);

        $response = new Response();
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', AttachmentHeader::for($filename . '.xlsx'));

        $fileContents = file_get_contents($filePath);
        $response->setContent(false !== $fileContents ? $fileContents : '');
        unlink($filePath);

        return $response;
    }

    /**
     * Writes a text as a text, whatever it looks like: setCellValue() chooses the
     * type of the cell by the content.
     */
    private static function setCellText(Worksheet $worksheet, string $column, int $row, string $text): void
    {
        $worksheet->setCellValueExplicit($column . $row, $text, DataType::TYPE_STRING);
    }

    /**
     * The time of day as a fraction of a day.
     */
    private static function excelTime(DateTimeInterface $time): float
    {
        return ((int) $time->format('G') * 3600 + (int) $time->format('i') * 60 + (int) $time->format('s')) / 86400;
    }
}
