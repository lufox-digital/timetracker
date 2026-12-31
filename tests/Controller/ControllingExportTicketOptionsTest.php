<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use App\Controller\Controlling\ExportAction;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\TicketSystemType;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Exception\Integration\Jira\JiraRequestDeadlineException;
use App\Service\ClockInterface;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Integration\Jira\JiraRequestDeadline;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Service\TestClock;
use Tests\Traits\ExportedWorkbookTrait;
use Throwable;

use function array_filter;
use function array_map;
use function array_values;
use function explode;
use function in_array;
use function is_string;
use function json_decode;
use function sprintf;
use function substr;

use const JSON_THROW_ON_ERROR;

/**
 * The billable column, the billable filter and the ticket titles of the billing
 * export, from the request to the finished file. Only Jira is a double.
 *
 * @internal
 *
 * @coversNothing
 */
final class ControllingExportTicketOptionsTest extends AbstractWebTestCase
{
    use ExportedWorkbookTrait;

    private const string SETTING = 'APP_SHOW_BILLABLE_FIELD_IN_EXPORT';

    private const string CONNECT_URL = 'https://timetracker.example.test/jira/connect/1';

    /** Tickets Jira knows, with their labels. It does not return TT-9. */
    private const array JIRA_LABELS = ['TT-1' => ['urgent', 'billable'], 'TT-2' => ['urgent']];

    private mixed $previousSetting = null;

    /** @var list<list<string>> the fields of every search Jira received */
    private array $searchedFields = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousSetting = $_ENV[self::SETTING] ?? null;
    }

    protected function tearDown(): void
    {
        if (null === $this->previousSetting) {
            unset($_ENV[self::SETTING]);
        } else {
            $_ENV[self::SETTING] = $this->previousSetting;
        }

        parent::tearDown();
    }

    /**
     * @param array{0: string|null, 1: string|null}                           $headings cells N2 and O2
     * @param list<array{0: string|null, 1: int|string|null, 2: string|null}> $rows     ticket, column N, column O
     * @param list<list<string>>                                              $searches fields asked per Jira search
     */
    #[DataProvider('ticketOptions')]
    public function testFileHoldsWhatTheOptionsAskFor(bool $setting, bool $billable, bool $titles, array $headings, array $rows, array $searches): void
    {
        $this->useSetting($setting);
        $userId = $this->createEntries();
        $this->useJira($this->answeringJira());

        $this->requestExport($userId, $billable, $titles);

        $this->assertStatusCode(200);
        $sheet = $this->exportedWorkbook()->getSheet(0);
        self::assertSame($headings, [$sheet->getCell('N2')->getValue(), $sheet->getCell('O2')->getValue()]);
        self::assertSame($rows, $this->ticketColumns($sheet));
        self::assertSame($searches, $this->searchedFields);
        // Jira does not know TT-9: that is no missing answer.
        self::assertFalse($this->client->getResponse()->headers->has(ExportAction::HEADER_TICKETS_WITHOUT_TITLE));
    }

    /**
     * @return iterable<string, array{0: bool, 1: bool, 2: bool, 3: array{0: string|null, 1: string|null}, 4: list<array{0: string|null, 1: int|string|null, 2: string|null}>, 5: list<list<string>>}>
     */
    public static function ticketOptions(): iterable
    {
        yield 'setting off, no option' => [false, false, false, [null, null], [
            ['TT-1', null, null],
            ['TT-2', null, null],
            [null, null, null],
            ['TT-9', null, null],
        ], []];
        yield 'setting off, titles' => [false, false, true, [null, 'Tickettitel'], [
            ['TT-1', null, 'Title of TT-1'],
            ['TT-2', null, 'Title of TT-2'],
            [null, null, null],
            ['TT-9', null, null],
        ], [['summary']]];
        yield 'setting on, no option' => [true, false, false, ['billable', null], [
            ['TT-1', 1, null],
            ['TT-2', 0, null],
            [null, 0, null],
            ['TT-9', null, null],
        ], [['labels']]];
        yield 'setting on, titles' => [true, false, true, ['billable', 'Tickettitel'], [
            ['TT-1', 1, 'Title of TT-1'],
            ['TT-2', 0, 'Title of TT-2'],
            [null, 0, null],
            ['TT-9', null, null],
        ], [['labels', 'summary']]];
        // TT-9 is not known to be not billable, so it stays, with an empty N.
        yield 'setting on, billable only' => [true, true, false, ['billable', null], [
            ['TT-1', 1, null],
            ['TT-9', null, null],
        ], [['labels']]];
        yield 'setting on, billable only with titles' => [true, true, true, ['billable', 'Tickettitel'], [
            ['TT-1', 1, 'Title of TT-1'],
            ['TT-9', null, null],
        ], [['labels', 'summary']]];
    }

    /**
     * The remaining two of the eight combinations: a file with every entry would
     * not show that the filter had no effect.
     */
    #[DataProvider('titles')]
    public function testBillableFilterIsRefusedWhileTheSettingIsOff(bool $titles): void
    {
        $this->useSetting(false);
        $userId = $this->createEntries();
        $this->useJira($this->answeringJira());

        $this->requestExport($userId, true, $titles);

        $this->assertStatusCode(422);
        self::assertStringContainsString(self::SETTING, $this->jsonAnswer()['message'] ?? '');
        self::assertSame([], $this->searchedFields);
    }

    /** @return iterable<string, array{0: bool}> */
    public static function titles(): iterable
    {
        yield 'without titles' => [false];
        yield 'with titles' => [true];
    }

    public function testBillableFilterOfThePositionalRouteIsRefusedWhileTheSettingIsOff(): void
    {
        $this->useSetting(false);

        $this->client->request(Request::METHOD_GET, '/controlling/export/1/2022/3/0/0/1');

        $this->assertStatusCode(422);
    }

    #[DataProvider('acceptHeaders')]
    public function testFailedSearchGivesNoFilteredFile(?string $accept): void
    {
        $this->useSetting(true);
        $userId = $this->createEntries();
        $this->useJira($this->failingJira(new JiraApiException('Bad gateway', 502)));

        $this->requestExport($userId, true, false, $accept);

        $this->assertStatusCode(502);
        // The seeded user reads German.
        self::assertSame('Die Kennzeichnung „billable“ konnte nicht aus „Export Options Jira“ gelesen werden. Im Export könnten deshalb abrechenbare Einträge fehlen. Bitte versuchen Sie es später erneut, schränken Sie den Export auf einen Mitarbeiter, ein Projekt oder einen Kunden ein oder exportieren Sie ohne die Einschränkung auf abrechenbare Einträge.', $this->jsonAnswer()['message'] ?? null);
    }

    #[DataProvider('acceptHeaders')]
    public function testMissingJiraAuthorizationPointsAtTheConnectUrl(?string $accept): void
    {
        $this->useSetting(true);
        $userId = $this->createEntries();
        $this->useJira($this->failingJira(new JiraApiUnauthorizedException('401 - Unauthorized', 401, self::CONNECT_URL)));

        $this->requestExport($userId, true, false, $accept);

        $this->assertStatusCode(401);
        self::assertSame(self::CONNECT_URL, $this->jsonAnswer()['redirect_url'] ?? null);
    }

    /** @return iterable<string, array{0: string|null}> */
    public static function acceptHeaders(): iterable
    {
        yield 'a script without an Accept header' => [null];
        yield 'a link opened in a new tab' => ['text/html,application/xhtml+xml'];
        yield 'the page' => ['application/json, */*'];
    }

    /** User names have no character rule, and a page that fetches the file reads the header as Latin-1. */
    public function testFilenameKeepsAUserNameOutsideAscii(): void
    {
        $this->useSetting(false);
        $userId = $this->createEntries('max.müller');

        $this->requestExport($userId, false, false);

        $this->assertStatusCode(200);
        self::assertSame("attachment; filename=2022_03_max.m_ller.xlsx; filename*=utf-8''2022_03_max.m%C3%BCller.xlsx", $this->client->getResponse()->headers->get('Content-Disposition'));
    }

    /** PHP ends the request after 30 seconds, so the searches must not take all of them. */
    public function testTheSearchesOfAnExportHaveATimeLimit(): void
    {
        $this->useSetting(true);
        $userId = $this->createEntries();
        $deadline = self::getContainer()->get(JiraRequestDeadline::class);
        self::assertInstanceOf(JiraRequestDeadline::class, $deadline);
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(TestClock::class, $clock);
        $seconds = [];
        $jira = self::createStub(JiraOAuthApiService::class);
        $jira->method('searchAllIssues')->willReturnCallback(static function () use ($clock, $deadline, &$seconds): array {
            $seconds[] = $deadline->requestSeconds();
            $clock->setTestNow($clock->now()->modify('+8 seconds'));
            $seconds[] = $deadline->requestSeconds();

            return [];
        });
        $this->useJira($jira);

        $this->requestExport($userId, false, true);

        $this->assertStatusCode(200);
        // 15 seconds in all, at most 10 for one request.
        self::assertSame([10, 7], $seconds);
    }

    /** A second request of the same login waits for the session until the first one is answered. */
    #[DataProvider('exportsWithoutTime')]
    public function testAnExportThatWaitedTooLongForTheSessionAsksJiraNothing(bool $billable, int $status, ?string $header): void
    {
        $this->useSetting(true);
        $userId = $this->createEntries();
        $deadline = self::getContainer()->get(JiraRequestDeadline::class);
        self::assertInstanceOf(JiraRequestDeadline::class, $deadline);
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(TestClock::class, $clock);
        $jira = self::createStub(JiraOAuthApiService::class);
        $jira->method('searchAllIssues')->willReturnCallback(static function () use ($deadline): array {
            $deadline->requestSeconds();

            return [];
        });
        $this->useJira($jira);
        $this->client->setServerParameters(['REQUEST_TIME_FLOAT' => $clock->now()->getTimestamp() - 24.0]);

        $this->requestExport($userId, $billable, true);

        $this->assertStatusCode($status);
        self::assertSame($header, $this->client->getResponse()->headers->get('X-Tickets-Without-Title'));
    }

    /** @return iterable<string, array{0: bool, 1: int, 2: string|null}> */
    public static function exportsWithoutTime(): iterable
    {
        yield 'the file names the number of tickets without a title' => [false, 200, '3'];
        yield 'no file that could lack billable entries' => [true, 502, null];
    }

    #[DataProvider('missingAnswers')]
    public function testAnswerSaysHowManyTicketsHaveNoTitle(bool $titles, Throwable $failure, ?string $header): void
    {
        $this->useSetting(true);
        $userId = $this->createEntries();
        $this->useJira($this->failingJira($failure));

        $this->requestExport($userId, false, $titles);

        $this->assertStatusCode(200);
        self::assertSame($header, $this->client->getResponse()->headers->get('X-Tickets-Without-Title'));
    }

    /** @return iterable<string, array{0: bool, 1: Throwable, 2: string|null}> */
    public static function missingAnswers(): iterable
    {
        yield 'no answer in time' => [true, new JiraRequestDeadlineException('The request was not sent'), '3'];
        yield 'no answer in time, no titles wanted' => [false, new JiraRequestDeadlineException('The request was not sent'), null];
        yield 'missing authorization' => [true, new JiraApiUnauthorizedException('401 - Unauthorized', 401, self::CONNECT_URL), null];
    }

    /** Without the filter no entry can get lost: the file says what is not known. */
    #[DataProvider('jiraFailures')]
    public function testUnfilteredExportLeavesTheColumnEmptyWhenJiraFails(Throwable $failure): void
    {
        $this->useSetting(true);
        $userId = $this->createEntries();
        $this->useJira($this->failingJira($failure));

        $this->requestExport($userId, false, true);

        $this->assertStatusCode(200);
        self::assertSame([
            ['TT-1', null, null],
            ['TT-2', null, null],
            [null, 0, null],
            ['TT-9', null, null],
        ], $this->ticketColumns($this->exportedWorkbook()->getSheet(0)));
    }

    /** @return iterable<string, array{0: Throwable}> */
    public static function jiraFailures(): iterable
    {
        yield 'failed search' => [new JiraApiException('Bad gateway', 502)];
        yield 'missing authorization' => [new JiraApiUnauthorizedException('401 - Unauthorized', 401, self::CONNECT_URL)];
    }

    private function useSetting(bool $on): void
    {
        $_ENV[self::SETTING] = $on ? 'true' : 'false';
    }

    private function useJira(JiraOAuthApiService $jira): void
    {
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($jira);
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
    }

    private function answeringJira(): JiraOAuthApiService
    {
        $jira = self::createStub(JiraOAuthApiService::class);
        $jira->method('searchAllIssues')->willReturnCallback(function (string $jql, array $fields): array {
            $this->searchedFields[] = array_values(array_filter($fields, is_string(...)));
            $keys = explode(',', substr($jql, 8, -1));

            return array_map(
                static fn (string $key): object => (object) ['key' => $key, 'fields' => (object) array_filter([
                    'labels' => in_array('labels', $fields, true) ? self::JIRA_LABELS[$key] : null,
                    'summary' => in_array('summary', $fields, true) ? 'Title of ' . $key : null,
                ], static fn (mixed $value): bool => null !== $value)],
                array_values(array_filter($keys, static fn (string $key): bool => isset(self::JIRA_LABELS[$key]))),
            );
        });

        return $jira;
    }

    private function failingJira(Throwable $failure): JiraOAuthApiService
    {
        $jira = self::createStub(JiraOAuthApiService::class);
        $jira->method('searchAllIssues')->willThrowException($failure);

        return $jira;
    }

    /**
     * Books TT-1, TT-2, an entry without a ticket and TT-9 for a new user, in the
     * order the export lists them (latest start first).
     */
    private function createEntries(string $username = 'export.options'): int
    {
        $entityManager = self::getContainer()->get('doctrine')->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $user = new User()->setUsername($username)->setAbbr('EXO');
        $customer = new Customer()->setName('Export Options Customer');
        $ticketSystem = new TicketSystem()
            ->setName('Export Options Jira')
            ->setUrl('https://jira.example.test')
            ->setTicketUrl('https://jira.example.test/browse/%s')
            ->setLogin('')
            ->setPassword('')
            ->setBookTime(true)
            ->setType(TicketSystemType::JIRA);
        $project = new Project()->setName('Export Options Project')->setCustomer($customer)->setTicketSystem($ticketSystem);
        $activity = new Activity()->setName('Export Options Activity');
        foreach ([$user, $customer, $ticketSystem, $project, $activity] as $entity) {
            $entityManager->persist($entity);
        }

        foreach (['TT-1', 'TT-2', '', 'TT-9'] as $index => $ticket) {
            $start = sprintf('2022-03-15 %02d:00:00', 15 - $index);
            $entityManager->persist(new Entry()
                ->setUser($user)
                ->setCustomer($customer)
                ->setProject($project)
                ->setActivity($activity)
                ->setDay(new DateTime('2022-03-15'))
                ->setStart(new DateTime($start))
                ->setEnd(new DateTime($start)->modify('+30 minutes'))
                ->setDuration(30)
                ->setTicket($ticket)
                ->setDescription('Work'));
        }

        $entityManager->flush();

        return (int) $user->getId();
    }

    private function requestExport(int $userId, bool $billable, bool $titles, ?string $accept = null): void
    {
        $this->client->request(Request::METHOD_GET, '/controlling/export', [
            'userid' => $userId,
            'year' => 2022,
            'month' => 3,
            'billable' => $billable ? '1' : '0',
            'tickettitles' => $titles ? '1' : '0',
        ], [], null === $accept ? [] : ['HTTP_ACCEPT' => $accept]);
    }

    /**
     * Ticket (H), billable (N) and title (O) of every entry row.
     *
     * @return list<array{0: mixed, 1: mixed, 2: mixed}>
     */
    private function ticketColumns(Worksheet $sheet): array
    {
        $rows = [];
        for ($row = 3; null !== $sheet->getCell('D' . $row)->getValue(); ++$row) {
            $rows[] = [
                $sheet->getCell('H' . $row)->getValue(),
                $sheet->getCell('N' . $row)->getValue(),
                $sheet->getCell('O' . $row)->getValue(),
            ];
        }

        return $rows;
    }

    /** @return array<string, string> */
    private function jsonAnswer(): array
    {
        $response = $this->client->getResponse();
        self::assertNull($response->headers->get('Content-Disposition'));

        /** @var array<string, string> $answer */
        $answer = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $answer;
    }
}
