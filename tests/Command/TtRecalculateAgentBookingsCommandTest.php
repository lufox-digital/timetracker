<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Command;

use App\Command\TtRecalculateAgentBookingsCommand;
use App\Entity\Entry;
use App\Enum\EntryClass;
use App\Event\EntryEvent;
use App\Service\AgentBooking\DayRecalculation;
use App\Service\AgentBooking\OldValuesFile;
use App\Service\AgentBooking\SentWorklogs;
use Error;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Tests\AbstractWebTestCase;
use Tests\Fixtures\Jira\FileJira;
use Tests\Traits\BooksAgentWork;

use function array_column;
use function array_count_values;
use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_map;
use function array_replace;
use function chmod;
use function date;
use function explode;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function is_writable;
use function json_decode;
use function mb_strlen;
use function mkdir;
use function preg_replace;
use function rmdir;
use function sort;
use function sprintf;
use function str_repeat;
use function strtotime;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const JSON_THROW_ON_ERROR;

/**
 * The recalculation of one day by the booking rule (ADR-031), with entries as log_time stores them
 * while the rule is off.
 *
 * @phpstan-type EntryDocument array{id: int, start: string, end: string, minutes: int, worklog_id: int|null, text: string, agent_entries: list<int>}
 * @phpstan-type BeforeAndAfter array{before: int, after: int}
 * @phpstan-type Document array{
 *     user: string,
 *     date: string,
 *     rule: string,
 *     rule_is_on: bool,
 *     applied: bool,
 *     old_values: string|null,
 *     units: list<array{customer: string, project: string, ticket: string, window: string, changed: bool, worklog_unsent: bool, old: non-empty-list<EntryDocument>, new: array{id: int, start: string, end: string, minutes: int, worklog_id: int|null, text: string, agent_entries: list<int>, text_shortened: bool}}>,
 *     skipped: list<array{reason: string, message: string, entry: EntryDocument}>,
 *     summary: array{agent_entries: int, human_entries: BeforeAndAfter, human_minutes: BeforeAndAfter, units: int, skipped: array<string, int>}
 * }
 *
 * @internal
 */
#[CoversClass(TtRecalculateAgentBookingsCommand::class)]
#[CoversClass(DayRecalculation::class)]
#[CoversClass(OldValuesFile::class)]
#[CoversClass(SentWorklogs::class)]
final class TtRecalculateAgentBookingsCommandTest extends AbstractWebTestCase
{
    use BooksAgentWork;

    /** A day long before yesterday, without entries in the test data. */
    private const string DAY = '2023-10-17';

    private const string RULE = '10 percent, at least 5 minutes, per ticket and 60 minutes';

    private string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setBookingRule();
        $this->directory = sys_get_temp_dir() . '/' . uniqid('recalculate', true);
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        chmod($this->directory, 0o700);
        if (file_exists($this->oldValuesFile())) {
            unlink($this->oldValuesFile());
        }

        rmdir($this->directory);
        $this->forgetAgentWork();

        parent::tearDown();
    }

    public function testADayBecomesOneHumanEntryForEachTicketAndWindow(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $one = $this->storePair('10:05', 40, ['description' => 'one'], ['touchpoints' => '{"prompts":3}']);
        $five = $this->storePair('10:10', 60, ['description' => 'five', 'ticket' => 'SA-2']);
        $six = $this->storePair('10:15', 45, ['description' => 'six', 'ticket' => 'SA-2']);
        $two = $this->storePair('10:20', 30, ['description' => 'two'], ['touchpoints' => '{"prompts":2,"reviews":1}']);
        $again = $this->storePair('10:50', 50, ['description' => 'one']);
        $three = $this->storePair('11:10', 20, ['description' => 'three']);
        $four = $this->storePair('11:30', 10, ['description' => 'four']);
        $this->sendWorklogsOf($one, $five, $six, $two, $again, $three, $four);
        $agentIds = array_column([$one, $five, $six, $two, $again, $three, $four], 'agent');
        $agentsBefore = array_map($this->storedRow(...), $agentIds);
        $kept = array_map($this->worklogIdOf(...), [$one, $five, $three]);

        $answer = $this->apply();

        self::assertSame(['before' => 7, 'after' => 3], $answer['summary']['human_entries']);
        self::assertSame(['before' => 35, 'after' => 27], $answer['summary']['human_minutes']);
        self::assertSame([7, 3, []], [$answer['summary']['agent_entries'], $answer['summary']['units'], $answer['summary']['skipped']]);
        self::assertSame([$one['human'], $five['human'], $three['human']], $this->humanIds());
        self::assertSame(['10:05:00', '10:17:00', 12, 'one; two'], $this->valuesOf($one['human']));
        self::assertSame(['10:10:00', '10:20:00', 10, 'five; six'], $this->valuesOf($five['human']));
        self::assertSame(['11:10:00', '11:15:00', 5, 'three; four'], $this->valuesOf($three['human']));

        $human = $this->storedRow($one['human']);
        self::assertSame([$one['agent'], 1, 'human'], [$human['paired_entry_id'], $human['estimated'], $human['source']]);
        self::assertSame($human['version'], $human['rule_version'], 'the rule owns it');
        self::assertIsString($human['touchpoints']);
        self::assertSame(['prompts' => 5, 'reviews' => 1], json_decode($human['touchpoints'], true));

        $links = [$one['human'], $five['human'], $five['human'], $one['human'], $one['human'], $three['human'], $three['human']];
        foreach ($agentIds as $index => $id) {
            self::assertSame(array_replace($agentsBefore[$index], ['paired_entry_id' => $links[$index]]), $this->storedRow($id), 'only the link of an agent entry changes');
        }

        self::assertSame($kept, array_map($this->worklogIdOf(...), [$one, $five, $three]), 'each entry that stays keeps its worklog');
        $worklogs = $jira->worklogs();
        self::assertSame($kept, array_keys($worklogs));
        self::assertSame([12 * 60, 10 * 60, 5 * 60], array_column($worklogs, 'timeSpentSeconds'));
        self::assertStringEndsWith('one; two', array_column($worklogs, 'comment')[0]);
        self::assertSame(['POST' => 7, 'DELETE' => 4, 'PUT' => 3], array_count_values(array_map(static fn (string $request): string => explode(' ', $request)[0], $jira->requests())), 'one send for each entry that stays');
    }

    /** The classes of the day follow the entries that are left. */
    public function testTheDayClassesAreCalculatedAgain(): void
    {
        $first = $this->storePair('10:00', 30);
        $this->storePair('10:03', 30);
        $later = $this->storePair('12:00', 30);

        $this->apply();

        self::assertSame([EntryClass::DAYBREAK->value, EntryClass::PAUSE->value], [$this->storedRow($first['human'])['class'], $this->storedRow($later['human'])['class']]);
    }

    public function testEntriesWithoutATicketAreJoinedWithEachOtherAndNeedNoTicketSystem(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 40, ['ticket' => '', 'description' => 'one']);
        $this->storePair('10:15', 40, ['ticket' => '', 'description' => 'two']);
        $withTicket = $this->storePair('10:25', 40, ['description' => 'three']);

        $this->apply();

        self::assertSame([$first['human'], $withTicket['human']], $this->humanIds());
        self::assertSame(['10:05:00', '10:13:00', 8, 'one; two'], $this->valuesOf($first['human']));
        self::assertSame(0, $jira->calls());
        self::assertFalse($this->apply()['units'][0]['changed']);
    }

    public function testTheProjectSeparatesEntriesWithoutATicket(): void
    {
        $first = $this->storePair('10:05', 40, ['ticket' => '']);
        $second = $this->storePair('10:15', 40, ['ticket' => '', 'project_id' => 2]);

        $this->apply();

        self::assertSame([$first['human'], $second['human']], $this->humanIds());
    }

    public function testTheActivityWithTheMostAgentMinutesWins(): void
    {
        $first = $this->storePair('10:05', 30, ['activity_id' => 1]);
        $this->storePair('10:15', 40, ['activity_id' => 2]);

        $this->apply();

        self::assertSame(2, $this->storedRow($first['human'])['activity_id']);
    }

    /**
     * @return iterable<string, array{array<string, int|string|null>}>
     */
    public static function changedEntryProvider(): iterable
    {
        yield 'a person changed an entry from before the rule' => [['version' => 2]];
        yield 'a person says that the time is measured' => [['estimated' => 0]];
        yield 'a person changed an entry of the rule' => [['version' => 3, 'rule_version' => 2]];
    }

    /**
     * @param array<string, int|string|null> $human
     */
    #[DataProvider('changedEntryProvider')]
    public function testAnEntryThatSomebodyChangedStaysWithItsAgentEntry(array $human): void
    {
        $first = $this->storePair('10:05', 60, ['description' => 'one']);
        $changed = $this->storePair('10:10', 200, ['description' => 'changed'], $human);
        $this->storePair('10:15', 70, ['description' => 'two']);
        $before = [$this->contentOf($changed['human']), $this->storedRow($changed['agent'])];

        $answer = $this->apply();

        self::assertSame([$first['human'], $changed['human']], $this->humanIds());
        self::assertSame($before, [$this->contentOf($changed['human']), $this->storedRow($changed['agent'])]);
        self::assertSame(['10:05:00', '10:18:00', 13, 'one; two'], $this->valuesOf($first['human']), 'its agent minutes do not count');
        self::assertSame(['changed_by_somebody' => 1], $answer['summary']['skipped']);
        self::assertSame(['before' => 3, 'after' => 2], $answer['summary']['human_entries']);
        self::assertSame(['before' => 15, 'after' => 18], $answer['summary']['human_minutes']);
        self::assertSame(['changed_by_somebody', $changed['human'], [$changed['agent']]], [$answer['skipped'][0]['reason'], $answer['skipped'][0]['entry']['id'], $answer['skipped'][0]['entry']['agent_entries']]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function parkedStatusProvider(): iterable
    {
        yield 'changed on both sides' => ['conflict'];
        yield 'deleted in the ticket system' => ['orphaned'];
    }

    #[DataProvider('parkedStatusProvider')]
    public function testAnEntryWithAParkedWorklogStaysWithItsAgentEntry(string $status): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $parked = $this->storePair('10:05', 200, ['description' => 'parked']);
        $first = $this->storePair('10:10', 60, ['description' => 'one']);
        $this->storePair('10:15', 70, ['description' => 'two']);
        $this->sendWorklogsOf($parked);
        $this->database()->executeStatement('UPDATE worklog_sync_state SET status = ? WHERE entry_id = ?', [$status, $parked['human']]);
        $before = [$this->contentOf($parked['human']), $this->storedRow($parked['agent'])];

        $answer = $this->apply();

        self::assertSame([$parked['human'], $first['human']], $this->humanIds());
        self::assertSame($before, [$this->contentOf($parked['human']), $this->storedRow($parked['agent'])]);
        self::assertSame(['10:10:00', '10:23:00', 13, 'one; two'], $this->valuesOf($first['human']));
        self::assertSame(['worklog_parked' => 1], $answer['summary']['skipped']);
        self::assertCount(2, $jira->worklogs());
    }

    public function testAnEntryStaysWhenTheTicketSystemRefusesToDeleteItsWorklog(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60, ['description' => 'one']);
        $refused = $this->storePair('10:10', 200, ['description' => 'refused']);
        $third = $this->storePair('10:15', 70, ['description' => 'three']);
        $this->sendWorklogsOf($first, $refused, $third);
        $before = [$this->contentOf($refused['human']), $this->storedRow($refused['agent'])];
        $request = sprintf('DELETE issue/SA-1/worklog/%d', $this->worklogIdOf($refused));
        $jira->refuse($request);

        $answer = $this->apply(1);

        self::assertSame([$first['human'], $refused['human']], $this->humanIds());
        self::assertSame($before, [$this->contentOf($refused['human']), $this->storedRow($refused['agent'])], 'linked as before');
        self::assertSame(['10:05:00', '10:18:00', 13, 'one; three'], $this->valuesOf($first['human']), 'the run goes on');
        self::assertSame(['worklog_refused' => 1], $answer['summary']['skipped']);
        self::assertStringContainsString($request . ' is refused', $answer['skipped'][0]['message']);
        self::assertSame([['before' => 3, 'after' => 2], ['before' => 15, 'after' => 18]], [$answer['summary']['human_entries'], $answer['summary']['human_minutes']]);
        self::assertSame([5 * 60, 13 * 60], $this->sortedSeconds($jira));

        $jira->refuse();
        $this->apply();

        self::assertSame([$first['human']], $this->humanIds());
        self::assertSame(['10:05:00', '10:38:00', 33, 'one; three; refused'], $this->valuesOf($first['human']), 'a second run finishes');
        self::assertSame([33 * 60], $this->sortedSeconds($jira));
    }

    /** With nothing joined, an entry that holds the right values is not the rule's and is not sent. */
    public function testAnEntryThatNothingIsJoinedWithIsNotSent(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 40);
        $refused = $this->storePair('10:10', 40);
        $this->sendWorklogsOf($first, $refused);
        $request = sprintf('DELETE issue/SA-1/worklog/%d', $this->worklogIdOf($refused));
        $jira->refuse($request);
        $before = [$this->contentOf($first['human']), $jira->requests()];

        $answer = $this->apply(1);

        self::assertSame($before, [$this->contentOf($first['human']), $jira->requests()]);
        self::assertFalse($answer['units'][0]['changed']);
    }

    /** The joined entry can hold the same values as before; it has several agent entries now. */
    public function testAJoinedEntryBelongsToTheRuleAlsoWithTheSameValues(): void
    {
        $first = $this->storePair('10:05', 10);
        $this->storePair('10:10', 10);

        $this->apply();

        self::assertSame(['10:05:00', '10:10:00', 5, 'work'], $this->valuesOf($first['human']));
        self::assertSame([1, 1], [$this->storedRow($first['human'])['version'], $this->storedRow($first['human'])['rule_version']]);
    }

    /** The project books on no ticket system any more, so nobody can confirm that the worklog is gone. */
    public function testAWorklogThatNobodyCanDeleteKeepsItsEntry(): void
    {
        $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 60);
        $this->sendWorklogsOf($second);
        $this->database()->executeStatement('UPDATE projects SET ticket_system = NULL WHERE id = 1');

        $answer = $this->apply(1);

        self::assertSame([$first['human'], $second['human']], $this->humanIds());
        self::assertSame(['worklog_refused' => 1], $answer['summary']['skipped']);
    }

    /** A worklog id without the mark of a finished send: the web UI deletes such an entry only. */
    public function testAWorklogThatIsNotMarkedAsSentKeepsItsEntry(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 60);
        $this->sendWorklogsOf($first, $second);
        $this->database()->executeStatement('UPDATE entries SET synced_to_ticketsystem = 0 WHERE id = ?', [$second['human']]);

        $answer = $this->apply(1);

        self::assertSame([$first['human'], $second['human']], $this->humanIds());
        self::assertSame(['worklog_refused' => 1], $answer['summary']['skipped']);
        self::assertCount(2, $jira->worklogs());
    }

    public function testAWorklogThatIsGoneAlreadyCountsAsDeleted(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 60);
        $this->sendWorklogsOf($first, $second);
        $jira->request('DELETE', sprintf('issue/SA-1/worklog/%d', $this->worklogIdOf($second)), []);

        $this->apply();

        self::assertSame([$first['human']], $this->humanIds());
        self::assertSame([12 * 60], $this->sortedSeconds($jira));
    }

    public function testASecondRunFinishesAfterACrashBehindTheDeletionOfAWorklog(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60, ['description' => 'one'], ['touchpoints' => '{"prompts":1}']);
        $second = $this->storePair('10:10', 70, ['description' => 'two'], ['touchpoints' => '{"prompts":2}']);
        $third = $this->storePair('10:15', 80, ['description' => 'three'], ['touchpoints' => '{"prompts":4}']);
        $this->sendWorklogsOf($first, $second, $third);

        $this->crashAt(EntryEvent::DELETED, -100, 2);

        self::assertCount(1, $jira->worklogs(), 'those of the second and the third entry are deleted');
        self::assertSame([$first['human'], $third['human']], $this->humanIds(), 'the third entry is still there');
        self::assertSame([$third['human'], null], [$this->storedRow($third['agent'])['paired_entry_id'], $this->storedRow($third['human'])['worklog_id']]);
        self::assertSame(['10:05:00', '10:18:00', 13, 'one; two'], $this->valuesOf($first['human']), 'what is joined is complete');

        $this->apply();

        self::assertSame([$first['human']], $this->humanIds());
        self::assertSame(['10:05:00', '10:26:00', 21, 'one; two; three'], $this->valuesOf($first['human']));
        self::assertSame('{"prompts":7}', $this->storedRow($first['human'])['touchpoints']);
        self::assertSame([21 * 60], $this->sortedSeconds($jira));
    }

    public function testASecondRunSendsTheWorklogAfterACrashBeforeTheSend(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 60);
        $this->sendWorklogsOf($first, $second);

        $this->crashAt(EntryEvent::UPDATED, 100, 1);
        self::assertSame([$first['human']], $this->humanIds());
        self::assertSame([5 * 60], $this->sortedSeconds($jira), 'the worklog has the old minutes');

        $before = $this->storedRow($first['human']);
        $unit = $this->apply()['units'][0];

        self::assertSame([false, true], [$unit['changed'], $unit['worklog_unsent']]);
        self::assertSame([12 * 60], $this->sortedSeconds($jira));
        self::assertSame($before, $this->storedRow($first['human']));
        $this->assertNothingIsLeftToDo($jira);
    }

    /** The entry that stays had no worklog, and those of the others are deleted: nothing is booked there now. */
    public function testASecondRunBooksAMissingWorklogAfterACrashBeforeTheSend(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 60);
        $this->sendWorklogsOf($second);
        $this->crashAt(EntryEvent::UPDATED, 100, 1);
        self::assertSame([], $jira->worklogs());

        $this->apply();

        self::assertSame([12 * 60], $this->sortedSeconds($jira));
        $this->assertNothingIsLeftToDo($jira);
    }

    /** An earlier run deleted the worklog of an entry that then had to stay; what was sent last is still known. */
    public function testAnEntryOfTheRuleThatLostItsWorklogIsBookedAgain(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $pair = $this->storePair('10:05', 40, [], ['rule_version' => 1]);
        $this->sendWorklogsOf($pair);
        $jira->request('DELETE', sprintf('issue/SA-1/worklog/%d', $this->worklogIdOf($pair)), []);
        $this->database()->executeStatement('UPDATE entries SET worklog_id = NULL WHERE id = ?', [$pair['human']]);

        $this->apply();

        self::assertSame([5 * 60], $this->sortedSeconds($jira));
        $this->assertNothingIsLeftToDo($jira);
    }

    public function testARefusedSendIsListedAndRepeatedByASecondRun(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 60);
        $this->sendWorklogsOf($first, $second);
        $request = sprintf('PUT issue/SA-1/worklog/%d', $this->worklogIdOf($first));
        $jira->refuse($request);

        $answer = $this->apply(1);

        self::assertSame(['worklog_refused' => 1], $answer['summary']['skipped']);
        self::assertStringContainsString($request . ' is refused', $answer['skipped'][0]['message']);
        self::assertSame([$first['human']], $this->humanIds());
        self::assertSame(12, $this->storedRow($first['human'])['duration']);

        $jira->refuse();
        $this->apply();
        self::assertSame([12 * 60], $this->sortedSeconds($jira));
        $this->assertNothingIsLeftToDo($jira);
    }

    /** Somebody changed the worklog in the ticket system, and no sync run has seen it yet. */
    public function testAWorklogThatIsParkedByTheSendIsListed(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 60);
        $this->sendWorklogsOf($first, $second);
        $jira->editWorklog($this->worklogIdOf($first), 'changed in the ticket system', 600);

        self::assertSame(['worklog_refused' => 1], $this->apply(1)['summary']['skipped']);
        self::assertSame([600], $this->sortedSeconds($jira));

        self::assertSame(['worklog_parked' => 1], $this->apply()['summary']['skipped']);
    }

    public function testASecondRunChangesNothingAndAsksNoTicketSystem(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $pairs = [$this->storePair('10:05', 60, ['description' => 'one']), $this->storePair('10:10', 70, ['description' => 'two']), $this->storePair('10:10', 70, ['ticket' => 'SA-2']), $this->storePair('10:20', 10, ['ticket' => 'SA-3'])];
        $this->sendWorklogsOf(...$pairs);
        $this->apply();

        $this->assertNothingIsLeftToDo($jira);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function commentProvider(): iterable
    {
        yield 'no text' => ['', 'Entwicklung'];
        yield 'an activity with a colon' => ['one', 'Dev: Backend'];
    }

    /** The comment of a worklog does not give back every text and activity as they are. */
    #[DataProvider('commentProvider')]
    public function testAWorklogWithTheseValuesCountsAsSent(string $text, string $activity): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $this->database()->executeStatement('UPDATE activities SET name = ? WHERE id = 1', [$activity]);
        $this->sendWorklogsOf($this->storePair('10:05', 60, ['description' => $text]), $this->storePair('10:10', 60, ['description' => $text]));

        $this->apply();

        $this->assertNothingIsLeftToDo($jira);
    }

    /** A pair from before the rule that has the right values stays as it is, without the mark of the rule. */
    public function testAUnitWithTheRightValuesIsNotWritten(): void
    {
        $pair = $this->storePair('10:05', 40);
        $before = $this->dump();

        $answer = $this->apply();

        self::assertSame($before, $this->dump());
        self::assertFalse($answer['units'][0]['changed']);
        self::assertNull($this->storedRow($pair['human'])['rule_version']);
        self::assertFileDoesNotExist($this->oldValuesFile(), 'there is no old value to keep');
        self::assertNull($answer['old_values']);
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function switchProvider(): iterable
    {
        yield 'the rule is on' => [['AGENT_BOOKING_RULE' => 'on'], true];
        yield 'the rule is off' => [[], false];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('switchProvider')]
    public function testAPreviewWritesNothing(array $settings, bool $isOn): void
    {
        $this->setBookingRule($settings);
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60, ['description' => 'one']);
        $second = $this->storePair('10:10', 70, ['description' => 'two']);
        $this->sendWorklogsOf($first, $second);
        $before = [$this->dump(), $jira->calls(), $jira->worklogs()];

        $answer = $this->decoded($this->recalculate(['--format' => 'json', '--old-values' => $this->oldValuesFile()]));

        self::assertSame($before, [$this->dump(), $jira->calls(), $jira->worklogs()]);
        self::assertFileDoesNotExist($this->oldValuesFile());
        self::assertSame([$isOn, false, null], [$answer['rule_is_on'], $answer['applied'], $answer['old_values']]);
        self::assertSame(['before' => 2, 'after' => 1], $answer['summary']['human_entries']);
    }

    /** What the preview shows is what --apply writes. */
    public function testThePreviewShowsWhatIsWritten(): void
    {
        $this->storePair('10:05', 60, ['description' => 'one']);
        $this->storePair('10:10', 70, ['description' => 'two', 'activity_id' => 2]);
        $this->storePair('23:40', 200);

        $preview = $this->decoded($this->recalculate(['--format' => 'json']));
        $applied = $this->apply();

        self::assertSame(array_diff_key($preview, ['applied' => true, 'old_values' => true]), array_diff_key($applied, ['applied' => true, 'old_values' => true]));
        self::assertSame(['23:39', '23:59', 20], [$applied['units'][1]['new']['start'], $applied['units'][1]['new']['end'], $applied['units'][1]['new']['minutes']]);
    }

    public function testTheOldValuesAreStoredBeforeTheFirstChange(): void
    {
        $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 70);
        $this->sendWorklogsOf($first, $second);
        $rows = $this->database()->fetchAllAssociative('SELECT * FROM entries WHERE user_id = 1 AND day = ? ORDER BY id', [self::DAY]);
        self::assertCount(4, $rows);

        $this->crashAt(EntryEvent::DELETED, 100, 1);

        $stored = json_decode((string) file_get_contents($this->oldValuesFile()), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['user' => 'unittest', 'date' => self::DAY, 'entries' => $rows], $stored);
        self::assertSame(0o600, fileperms($this->oldValuesFile()) & 0o777);
    }

    /**
     * @return iterable<string, array{array<string, bool|string|null>, string}>
     */
    public static function wrongArgumentProvider(): iterable
    {
        yield 'no person' => [['--user' => null], '--user'];
        yield 'an unknown person' => [['--user' => 'nobody'], 'nobody'];
        yield 'no day' => [['--date' => null], '--date'];
        yield 'a day that does not exist' => [['--date' => '2023-02-30'], '2023-02-30'];
        yield 'a day in another form' => [['--date' => '17.10.2023'], '17.10.2023'];
        yield 'an unknown format' => [['--format' => 'xml'], 'xml'];
        yield 'no file for the old values' => [['--apply' => true], '--old-values'];
        yield 'a directory that does not exist' => [['--apply' => true, '--old-values' => '/does/not/exist/old.json'], 'does not exist'];
    }

    /**
     * @param array<string, bool|string|null> $options
     */
    #[DataProvider('wrongArgumentProvider')]
    public function testWrongArgumentsChangeNothing(array $options, string $named): void
    {
        $this->storePair('10:05', 60);
        $before = $this->dump();

        $tester = $this->recalculate($options, 2);

        self::assertStringContainsString($named, $tester->getErrorOutput());
        self::assertSame('', $tester->getDisplay());
        self::assertSame($before, $this->dump());
    }

    public function testAFileThatExistsIsNotOverwritten(): void
    {
        $this->storePair('10:05', 60);
        file_put_contents($this->oldValuesFile(), 'kept');
        $before = $this->dump();

        $tester = $this->recalculate(['--apply' => true, '--old-values' => $this->oldValuesFile()], 2);

        self::assertStringContainsString('exists', $tester->getErrorOutput());
        self::assertSame('kept', file_get_contents($this->oldValuesFile()));
        self::assertSame($before, $this->dump());
    }

    public function testADirectoryThatIsNotWritableIsRefused(): void
    {
        $this->storePair('10:05', 60);
        chmod($this->directory, 0o500);
        if (is_writable($this->directory)) {
            self::markTestSkipped('This account may write everywhere.');
        }

        $before = $this->dump();

        $this->recalculate(['--apply' => true, '--old-values' => $this->oldValuesFile()], 2);

        self::assertSame($before, $this->dump());
    }

    public function testApplyIsRefusedWhileTheRuleIsOff(): void
    {
        $this->setBookingRule([]);
        $this->storePair('10:05', 60);
        $before = $this->dump();

        $tester = $this->recalculate(['--apply' => true, '--old-values' => $this->oldValuesFile()], 2);

        self::assertStringContainsString('AGENT_BOOKING_RULE', $tester->getErrorOutput());
        self::assertSame($before, $this->dump());
        self::assertFileDoesNotExist($this->oldValuesFile());
    }

    /**
     * @return iterable<string, array{array<string, string>, string, bool}>
     */
    public static function wrongSettingProvider(): iterable
    {
        foreach ([false, true] as $apply) {
            $run = $apply ? 'apply' : 'preview';
            yield $run . ', the switch' => [['AGENT_BOOKING_RULE' => 'yes'], 'AGENT_BOOKING_RULE', $apply];
            yield $run . ', a value of the rule' => [['AGENT_BOOKING_RULE' => 'on', 'AGENT_BOOKING_WINDOW' => '0'], 'AGENT_BOOKING_WINDOW', $apply];
            yield $run . ', a value while the rule is off' => [['AGENT_BOOKING_PERCENT' => '200'], 'AGENT_BOOKING_PERCENT', $apply];
        }
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('wrongSettingProvider')]
    public function testAWrongSettingIsNamed(array $settings, string $variable, bool $apply): void
    {
        $this->setBookingRule($settings);

        $tester = $this->recalculate($apply ? ['--apply' => true, '--old-values' => $this->oldValuesFile()] : [], 2);

        self::assertStringContainsString($variable, $tester->getErrorOutput());
        self::assertSame('', $tester->getDisplay());
    }

    public function testTheJsonDocument(): void
    {
        $first = $this->storePair('10:05', 60, ['description' => 'one']);
        $second = $this->storePair('10:10', 70, ['description' => 'two'], ['worklog_id' => 77]);
        $alone = $this->insertEntry(['source' => 'agent', 'description' => 'alone', 'start' => '12:00:00', 'end' => '12:30:00', 'duration' => 30] + $this->common());

        $answer = $this->decoded($this->recalculate(['--format' => 'json']));

        self::assertSame([
            'user' => 'unittest',
            'date' => self::DAY,
            'rule' => self::RULE,
            'rule_is_on' => true,
            'applied' => false,
            'old_values' => null,
            'units' => [[
                'customer' => 'Der Bäcker von nebenan',
                'project' => $this->database()->fetchOne('SELECT name FROM projects WHERE id = 1'),
                'ticket' => 'SA-1',
                'window' => '10:00',
                'changed' => true,
                'worklog_unsent' => false,
                'old' => [
                    ['id' => $first['human'], 'start' => '10:05', 'end' => '10:10', 'minutes' => 5, 'worklog_id' => null, 'text' => 'one', 'agent_entries' => [$first['agent']]],
                    ['id' => $second['human'], 'start' => '10:10', 'end' => '10:15', 'minutes' => 5, 'worklog_id' => 77, 'text' => 'two', 'agent_entries' => [$second['agent']]],
                ],
                'new' => ['id' => $first['human'], 'start' => '10:05', 'end' => '10:18', 'minutes' => 13, 'worklog_id' => null, 'text' => 'one; two', 'agent_entries' => [$first['agent'], $second['agent']], 'text_shortened' => false],
            ]],
            'skipped' => [[
                'reason' => 'no_human_entry',
                'message' => 'agent entry without a human entry',
                'entry' => ['id' => $alone, 'start' => '12:00', 'end' => '12:30', 'minutes' => 30, 'worklog_id' => null, 'text' => 'alone', 'agent_entries' => []],
            ]],
            'summary' => [
                'agent_entries' => 3,
                'human_entries' => ['before' => 2, 'after' => 1],
                'human_minutes' => ['before' => 10, 'after' => 13],
                'units' => 1,
                'skipped' => ['no_human_entry' => 1],
            ],
        ], $answer);
    }

    public function testADayWithoutAgentEntriesIsEmpty(): void
    {
        $answer = $this->apply();

        self::assertSame([[], [], []], [$answer['units'], $answer['skipped'], $answer['summary']['skipped']]);
        self::assertStringContainsString('"skipped": {}', $this->recalculate(['--format' => 'json'])->getDisplay());
    }

    public function testThePageForAPersonNamesTheOldAndTheNewEntries(): void
    {
        $long = 'a <info>long</info> text ' . str_repeat('word ', 30) . 'end';
        $first = $this->storePair('10:05', 60, ['description' => $long], ['worklog_id' => 71]);
        $second = $this->storePair('10:10', 70, ['description' => 'another ' . $long]);
        $changed = $this->storePair('10:20', 70, ['description' => 'by hand'], ['version' => 2]);

        $page = (string) preg_replace('/\s+/', ' ', $this->recalculate([])->getDisplay());

        self::assertStringContainsString(sprintf('old %d 10:05 10:10 5 71 %d a <info>long</info> text', $first['human'], $first['agent']), $page);
        self::assertStringContainsString(sprintf('old %d 10:10 10:15 5 none %d another a', $second['human'], $second['agent']), $page);
        self::assertStringContainsString(sprintf('new %d 10:05 10:18 13 71 %d, %d a <info>long</info> text', $first['human'], $first['agent'], $second['agent']), $page);
        self::assertStringContainsString('The text is shortened', $page);
        self::assertStringContainsString(sprintf('changed by somebody %d 10:20', $changed['human']), $page);
        self::assertStringContainsString('Agent entries: 3', $page);
        self::assertStringContainsString('Human entries: 3 before, 2 after', $page);
        self::assertStringContainsString('Human minutes: 15 before, 18 after', $page);
        self::assertStringContainsString('Units: 1', $page);
        self::assertStringContainsString('Skipped: 1 (changed by somebody: 1)', $page);
        self::assertStringContainsString('--apply', $page);
    }

    public function testAShortenedTextIsNamed(): void
    {
        $first = $this->storePair('10:05', 60, ['description' => str_repeat('alpha ', 40)]);
        $this->storePair('10:10', 60, ['description' => str_repeat('beta ', 40)]);
        $this->storePair('10:15', 60, ['description' => str_repeat('alpha ', 40)]);

        $answer = $this->apply();

        self::assertTrue($answer['units'][0]['new']['text_shortened']);
        $text = $this->storedRow($first['human'])['description'];
        self::assertIsString($text);
        self::assertLessThanOrEqual(255, mb_strlen($text));
        self::assertMatchesRegularExpression('/^(alpha ?)+…; (beta ?)+…?$/u', $text, 'a text that is in it already, though shortened, is not added again');
    }

    /** Somebody wrote one text for an entry of the rule with update_entry; it is no text of an agent entry. */
    public function testATextWrittenForAnEntryOfTheRuleIsKept(): void
    {
        $first = $this->storePair('10:05', 60, ['description' => 'one']);
        $written = $this->storePair('10:10', 60, ['description' => 'two'], ['description' => 'written for it', 'version' => 4, 'rule_version' => 4]);

        $this->apply();

        self::assertSame([$first['human']], $this->humanIds());
        self::assertSame('one; written for it', $this->storedRow($first['human'])['description']);
        self::assertSame($first['human'], $this->storedRow($written['agent'])['paired_entry_id']);
    }

    /** The two entries that the rule itself wrote on an old day become one. */
    public function testEntriesOfTheRuleAreJoinedToo(): void
    {
        $first = $this->book(['date' => self::DAY, 'start' => '10:05', 'agentWalltimeMinutes' => 60, 'description' => 'one']);
        $second = $this->book(['date' => self::DAY, 'start' => '10:10', 'agentWalltimeMinutes' => 60, 'description' => 'two']);
        self::assertNotSame($first['human'], $second['human']);

        $this->apply();

        self::assertSame([$first['human']], $this->humanIds());
        self::assertSame(['10:05:00', '10:17:00', 12, 'one; two'], $this->valuesOf($first['human']));
    }

    /** The human entry carries the ticket of the mirror issue, its agent entry the own one. */
    public function testAMirroredTicketAndItsOwnOneAreOneUnit(): void
    {
        $jira = $this->useFileJira();
        $this->mirrorProjectOne();
        $first = $this->storePair('10:05', 60, ['ticket' => 'EXT-1', 'description' => 'one'], ['ticket' => 'INT-7', 'internal_jira_ticket_original_key' => 'EXT-1', 'version' => 2, 'rule_version' => 2]);
        $jira->request('POST', 'issue/', ['fields' => ['project' => ['key' => 'INT'], 'summary' => 'EXT-1']]);
        $second = $this->storePair('10:10', 60, ['ticket' => 'EXT-1', 'description' => 'two']);
        $this->sendWorklogsOf($first);

        $this->apply();

        self::assertSame([$first['human']], $this->humanIds());
        $human = $this->storedRow($first['human']);
        self::assertSame(['INT-7', 'EXT-1', 12], [$human['ticket'], $human['internal_jira_ticket_original_key'], $human['duration']]);
        self::assertSame($first['human'], $this->storedRow($second['agent'])['paired_entry_id']);
        self::assertSame([['INT-7'], [12 * 60]], [array_column($jira->worklogs(), 'issue'), $this->sortedSeconds($jira)]);
    }

    /** Somebody moved the agent entry to another ticket while the rule was off. */
    public function testTheHumanEntryFollowsAnAgentEntryThatMoved(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $moved = $this->storePair('10:05', 60, ['description' => 'one']);
        $there = $this->storePair('10:10', 60, ['ticket' => 'SA-2', 'description' => 'two']);
        $this->sendWorklogsOf($moved, $there);
        $this->database()->executeStatement("UPDATE entries SET ticket = 'SA-2', version = 2 WHERE id = ?", [$moved['agent']]);

        $this->apply();

        self::assertSame([$moved['human']], $this->humanIds());
        self::assertSame('SA-2', $this->storedRow($moved['human'])['ticket']);
        self::assertSame([['SA-2'], [12 * 60]], [array_column($jira->worklogs(), 'issue'), $this->sortedSeconds($jira)]);
        $this->assertNothingIsLeftToDo($jira);
    }

    /** The human entry of a unit with several agent entries keeps them all, and stays in its window. */
    public function testAUnitWithSeveralAgentEntriesIsJoinedAsAWhole(): void
    {
        $first = $this->storePair('10:50', 60, ['description' => 'one']);
        $unit = $this->storeUnit(['day' => self::DAY, 'user_id' => 1]);

        $this->apply();

        self::assertSame([$first['human']], $this->humanIds());
        self::assertSame(['10:05:00', '10:22:00', 17, 'one; two'], $this->valuesOf($first['human']));
        self::assertSame([$first['human'], $first['human']], [$this->storedRow($unit['first'])['paired_entry_id'], $this->storedRow($unit['second'])['paired_entry_id']]);
    }

    /**
     * @return iterable<string, array{string, int|string}>
     */
    public static function elsewhereProvider(): iterable
    {
        yield 'another day' => ['day', '2023-10-16'];
        yield 'another person' => ['user_id', 2];
    }

    #[DataProvider('elsewhereProvider')]
    public function testAHumanEntryOfAnotherDayOrPersonIsLeftAlone(string $column, int|string $value): void
    {
        $this->storePair('10:05', 60, [], [$column => $value]);
        $before = $this->dump();

        $answer = $this->apply();

        self::assertSame(['other_day_or_person' => 1], $answer['summary']['skipped']);
        self::assertSame($before, $this->dump());
    }

    public function testEntriesOfAnotherPersonAndPlainEntriesStayAsTheyAre(): void
    {
        $this->storePair('10:05', 60);
        $this->storePair('10:10', 60);
        $other = $this->storePair('10:15', 60, ['user_id' => 2]);
        $plain = $this->insertEntry(['description' => 'plain', 'start' => '10:00:00', 'end' => '10:30:00', 'duration' => 30] + $this->common());
        $alone = $this->insertEntry(['source' => 'agent', 'description' => 'alone', 'start' => '10:00:00', 'end' => '10:30:00', 'duration' => 30] + $this->common());
        $rows = fn (): array => [$this->storedRow($other['human']), $this->storedRow($other['agent']), $this->contentOf($plain), $this->storedRow($alone)];
        $before = $rows();

        $answer = $this->apply();

        self::assertSame($before, $rows());
        self::assertSame(['no_human_entry' => 1], $answer['summary']['skipped']);
        self::assertSame(3, $answer['summary']['agent_entries']);
    }

    /** Somebody changes the entry while the ticket system deletes its worklog. */
    public function testAnEntryThatChangesDuringTheRunStays(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 60);
        $this->sendWorklogsOf($first, $second);
        $this->dispatcher()->addListener(EntryEvent::DELETED, function () use ($second): void {
            $this->database()->executeStatement("UPDATE entries SET description = 'by hand', version = version + 1 WHERE id = ?", [$second['human']]);
        }, -100);

        $answer = $this->apply(1);

        self::assertSame(['failed' => 1], $answer['summary']['skipped']);
        self::assertStringContainsString('worklog is deleted already', $answer['skipped'][0]['message']);
        self::assertSame([$first['human'], $second['human']], $this->humanIds());
        self::assertSame([$second['human'], 'by hand'], [$this->storedRow($second['agent'])['paired_entry_id'], $this->storedRow($second['human'])['description']]);
        self::assertSame([6 * 60], $this->sortedSeconds($jira), 'the entry that stays has its own share');
    }

    /** A save while the rule is off moves an agent entry to another ticket and leaves the links. */
    public function testAUnitWithAgentEntriesOfTwoTicketsStays(): void
    {
        $human = $this->storePair('10:05', 60, ['description' => 'one'])['human'];
        $second = $this->storePair('10:10', 70, ['description' => 'two']);
        $this->apply();
        self::assertSame([$human], $this->humanIds());
        $this->database()->executeStatement("UPDATE entries SET ticket = 'SA-2', version = version + 1 WHERE id = ?", [$second['agent']]);
        $third = $this->storePair('10:15', 60, ['description' => 'three']);
        $before = $this->contentOf($human);

        $answer = $this->apply();

        self::assertSame(['several_tickets' => 1], $answer['summary']['skipped']);
        self::assertSame($human, $answer['skipped'][0]['entry']['id']);
        self::assertSame($before, $this->contentOf($human));
        self::assertSame([$human, $third['human']], $this->humanIds());
        self::assertSame(6, $this->storedRow($third['human'])['duration']);
    }

    public function testAUnitWithAgentEntriesOfTwoTicketsByNowIsNotCalculated(): void
    {
        $first = $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 70);
        $this->apply();
        $human = $first['human'];
        $this->database()->executeStatement('UPDATE entries SET duration = 200 WHERE id = ?', [$first['agent']]);
        $this->entityManager()->clear();
        $recalculation = self::getContainer()->get(DayRecalculation::class);
        self::assertInstanceOf(DayRecalculation::class, $recalculation);
        $plan = $recalculation->plan(1, self::DAY);
        self::assertTrue($plan->units[0]->needsWork());
        $this->database()->executeStatement("UPDATE entries SET ticket = 'SA-2', version = version + 1 WHERE id = ?", [$second['agent']]);
        $before = $this->contentOf($human);

        $day = $recalculation->apply(1, $plan);

        self::assertCount(1, $day->failures);
        self::assertSame($before, $this->contentOf($human));
    }

    /** The entries change between the plan and the run, before a worklog is deleted. */
    public function testEntriesThatBelongToAnotherUnitByNowAreNotJoined(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 60);
        $this->sendWorklogsOf($first, $second);
        $recalculation = self::getContainer()->get(DayRecalculation::class);
        self::assertInstanceOf(DayRecalculation::class, $recalculation);
        $plan = $recalculation->plan(1, self::DAY);
        $this->database()->executeStatement("UPDATE entries SET ticket = 'SA-2', version = version + 1 WHERE id = ?", [$second['agent']]);
        $worklogId = $this->worklogIdOf($second);

        $day = $recalculation->apply(1, $plan);

        self::assertCount(1, $day->failures);
        self::assertSame([$first['human'], $second['human']], $this->humanIds());
        self::assertSame([$second['human'], $worklogId], [$this->storedRow($second['agent'])['paired_entry_id'], $this->worklogIdOf($second)]);
        self::assertSame(6, $this->storedRow($first['human'])['duration']);
        self::assertCount(2, $jira->worklogs());
    }

    /** Its content is right, so only the missing worklog can tell the second run that something is left. */
    public function testASecondRunBooksTheWorklogOfAnEntryThatCouldNotBeJoined(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 40);
        $second = $this->storePair('10:10', 40);
        $this->sendWorklogsOf($first, $second);
        $this->dispatcher()->addListener(EntryEvent::DELETED, function () use ($first): void {
            $this->database()->executeStatement("UPDATE entries SET description = 'by hand', version = version + 1 WHERE id = ?", [$first['human']]);
        }, -100);
        $this->apply(1);
        self::assertCount(1, $jira->worklogs());

        $this->apply();

        self::assertCount(2, $jira->worklogs());
        $this->worklogIdOf($second);
    }

    /** Another request booked the worklog anew after this run deleted it. */
    public function testAnEntryThatGetsAnotherWorklogDuringTheRunStays(): void
    {
        $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 60);
        $this->sendWorklogsOf($first, $second);
        $this->dispatcher()->addListener(EntryEvent::DELETED, function () use ($second): void {
            $this->database()->executeStatement('UPDATE entries SET worklog_id = 4711 WHERE id = ?', [$second['human']]);
        }, -100);

        self::assertSame(['failed' => 1], $this->apply(1)['summary']['skipped']);
        self::assertSame([$first['human'], $second['human']], $this->humanIds());
    }

    /** Nobody deletes a worklog when the entry that has to take over the time is not free any more. */
    public function testNoWorklogIsDeletedForAnEntryThatCannotStay(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 60);
        $third = $this->storePair('10:15', 60);
        $this->sendWorklogsOf($first, $second, $third);
        $this->dispatcher()->addListener(EntryEvent::DELETED, function () use ($first): void {
            $this->database()->executeStatement('UPDATE entries SET version = version + 1 WHERE id = ?', [$first['human']]);
        }, 100);

        self::assertSame(['failed' => 3], $this->apply(1)['summary']['skipped']);
        self::assertCount(2, $jira->worklogs());
        self::assertSame([$first['human'], $second['human'], $third['human']], $this->humanIds());
    }

    public function testAFailureInOneUnitLeavesTheOthersToTheRun(): void
    {
        $this->storePair('10:05', 60, ['description' => 'one']);
        $failing = $this->storePair('10:10', 60, ['description' => 'two']);
        $first = $this->storePair('11:05', 60, ['description' => 'three']);
        $this->storePair('11:10', 60, ['description' => 'four']);
        $this->dispatcher()->addListener(EntryEvent::DELETED, function (EntryEvent $event) use ($failing): void {
            if ($event->getEntry()->getId() === $failing['human']) {
                $this->entityManager()->close();

                throw new RuntimeException('the database is gone');
            }
        });

        $answer = $this->apply(1);

        self::assertStringContainsString('the database is gone', $answer['skipped'][0]['message']);
        self::assertSame(['failed' => 1], $answer['summary']['skipped']);
        self::assertSame(['11:05:00', '11:17:00', 12, 'three; four'], $this->valuesOf($first['human']));
    }

    public function testARunThatWaitsForAnotherBookingOfThePersonGivesUp(): void
    {
        $first = $this->storePair('10:05', 60);
        $second = $this->storePair('10:10', 60);

        $this->whileAnotherBookingRuns(1, function (): void {
            self::assertSame(['failed' => 2], $this->apply(1)['summary']['skipped']);
        });

        self::assertSame([$first['human'], $second['human']], $this->humanIds());
    }

    /**
     * Stores an agent entry and its human entry as log_time does while the rule is off. The human
     * entry has five minutes.
     *
     * @param array<string, int|string|null> $both  other values of both entries
     * @param array<string, int|string|null> $human other values of the human entry
     *
     * @return array{human: int, agent: int}
     */
    private function storePair(string $start, int $agentMinutes, array $both = [], array $human = []): array
    {
        $times = static fn (int $minutes): array => ['start' => $start . ':00', 'end' => date('H:i:s', (int) strtotime(sprintf('%s +%d minutes', $start, $minutes))), 'duration' => $minutes];
        $common = $both + $this->common();
        $agentId = $this->insertEntry(['source' => 'agent'] + $common + $times($agentMinutes));
        $humanId = $this->insertEntry($human + ['source' => 'human', 'estimated' => 1, 'paired_entry_id' => $agentId] + $common + $times(5));
        $this->database()->executeStatement('UPDATE entries SET paired_entry_id = ? WHERE id = ?', [$humanId, $agentId]);

        return ['human' => $humanId, 'agent' => $agentId];
    }

    /**
     * @return array<string, int|string>
     */
    private function common(): array
    {
        return ['day' => self::DAY, 'user_id' => 1, 'customer_id' => 1, 'project_id' => 1, 'activity_id' => 1, 'ticket' => 'SA-1', 'description' => 'work', 'class' => 1, 'logged_by_id' => 1, 'responsible_user_id' => 1];
    }

    /**
     * Books the worklogs of the human entries, as the save of an entry does.
     *
     * @param array{human: int, agent: int} ...$pairs
     */
    private function sendWorklogsOf(array ...$pairs): void
    {
        foreach ($pairs as $pair) {
            $entry = $this->entityManager()->find(Entry::class, $pair['human']);
            self::assertInstanceOf(Entry::class, $entry);
            $this->dispatcher()->dispatch(new EntryEvent($entry), EntryEvent::CREATED);
            $this->worklogIdOf($pair);
        }
    }

    /**
     * @param array{human: int, agent: int} $pair
     */
    private function worklogIdOf(array $pair): int
    {
        $worklogId = $this->storedRow($pair['human'])['worklog_id'];
        self::assertIsInt($worklogId);

        return $worklogId;
    }

    /** Runs with --apply until the given call of a listener at this place ends the process. */
    private function crashAt(string $event, int $priority, int $call): void
    {
        $listener = static function () use (&$call): void {
            if (0 === --$call) {
                throw new Error('crash');
            }
        };
        $this->dispatcher()->addListener($event, $listener, $priority);
        try {
            $this->apply();
            self::fail('expected the crash');
        } catch (Error $error) {
            self::assertSame('crash', $error->getMessage());
        } finally {
            $this->dispatcher()->removeListener($event, $listener);
        }
    }

    private function assertNothingIsLeftToDo(FileJira $jira): void
    {
        $before = [$this->dump(), $jira->calls()];

        $answer = $this->apply();

        self::assertSame($before, [$this->dump(), $jira->calls()]);
        self::assertNotContains(true, array_column($answer['units'], 'changed'));
        self::assertNotContains(true, array_column($answer['units'], 'worklog_unsent'));
        self::assertSame($answer['summary']['human_entries']['before'], $answer['summary']['human_entries']['after']);
        self::assertFileDoesNotExist($this->oldValuesFile());
    }

    /**
     * @return Document of a run with --apply
     */
    private function apply(int $exitCode = 0): array
    {
        if (file_exists($this->oldValuesFile())) {
            unlink($this->oldValuesFile());
        }

        return $this->decoded($this->recalculate(['--apply' => true, '--old-values' => $this->oldValuesFile(), '--format' => 'json'], $exitCode));
    }

    /**
     * @param array<string, bool|string|null> $options null leaves a default option out
     */
    private function recalculate(array $options, int $exitCode = 0): CommandTester
    {
        $this->entityManager()->clear();
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find('tt:recalculate-agent-bookings'));
        $options = array_filter($options + ['--user' => 'unittest', '--date' => self::DAY], static fn (bool|string|null $value): bool => null !== $value);
        $exit = $tester->execute($options, ['capture_stderr_separately' => true]);
        self::assertSame($exitCode, $exit, $tester->getDisplay() . $tester->getErrorOutput());

        return $tester;
    }

    /**
     * @return Document
     */
    private function decoded(CommandTester $tester): array
    {
        /** @var Document $document */
        $document = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

        return $document;
    }

    private function oldValuesFile(): string
    {
        return $this->directory . '/old.json';
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }

    /**
     * @return list<list<array<string, mixed>>> every row the run could write
     */
    private function dump(): array
    {
        return array_map(
            fn (string $table): array => $this->database()->fetchAllAssociative(sprintf('SELECT * FROM %s ORDER BY id', $table)),
            ['entries', 'worklog_sync_state', 'worklog_create_attempts'],
        );
    }

    /**
     * @return list<mixed> the human entries of the day with an agent entry
     */
    private function humanIds(): array
    {
        return $this->database()->fetchFirstColumn("SELECT id FROM entries WHERE day = ? AND user_id = 1 AND source = 'human' AND paired_entry_id IS NOT NULL ORDER BY id", [self::DAY]);
    }

    /**
     * @return list<mixed> start, end, minutes and text
     */
    private function valuesOf(int $id): array
    {
        $row = $this->storedRow($id);

        return [$row['start'], $row['end'], $row['duration'], $row['description']];
    }

    /**
     * @return list<int>
     */
    private function sortedSeconds(FileJira $jira): array
    {
        $seconds = array_column($jira->worklogs(), 'timeSpentSeconds');
        sort($seconds);

        return $seconds;
    }
}
