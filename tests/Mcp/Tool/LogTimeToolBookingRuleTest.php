<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Mcp\Tool;

use App\Entity\Entry;
use App\Entity\TicketSystem;
use App\Enum\WorklogField;
use App\Mcp\Tool\LogTimeTool;
use App\Service\AgentBooking\HumanShareCalculator;
use App\Service\Sync\EntryPullApplier;
use App\ValueObject\Sync\WorklogSnapshot;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AbstractWebTestCase;
use Tests\Traits\BooksAgentWork;
use Tests\Traits\SavesTrackingEntries;

use function array_column;
use function array_values;
use function count;
use function json_decode;
use function mb_strlen;
use function sprintf;
use function str_repeat;
use function strtotime;

/**
 * log_time while the booking rule is on (ADR-031): what the human entry of a unit holds, which
 * bookings join it, and when the rule leaves an entry alone.
 *
 * @internal
 */
#[CoversClass(LogTimeTool::class)]
#[CoversClass(HumanShareCalculator::class)]
final class LogTimeToolBookingRuleTest extends AbstractWebTestCase
{
    use BooksAgentWork;
    use SavesTrackingEntries;

    private const string RULE = '10 percent, at least 5 minutes, per ticket and 60 minutes';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setBookingRule();
    }

    protected function tearDown(): void
    {
        $this->forgetAgentWork();

        parent::tearDown();
    }

    public function testTwoBookingsOfOneUnitShareOneHumanEntry(): void
    {
        $first = $this->book(['start' => '10:05', 'agentWalltimeMinutes' => 40, 'description' => 'one', 'touchpoints' => ['prompts' => 3], 'humanMinutes' => 30]);
        self::assertSame([
            'rule' => self::RULE,
            'human_minutes' => 5,
            'agent_minutes' => 40,
            'joined_with' => null,
            'ignored_human_minutes' => 30,
            'text_shortened' => false,
            'message' => sprintf('new entry %d, human share 5 minutes, rule: %s', $first['human'], self::RULE),
        ], $first['rule']);

        $second = $this->book(['start' => '10:30', 'agentWalltimeMinutes' => 50, 'description' => 'two', 'touchpoints' => ['prompts' => 2, 'reviews' => 1]]);
        self::assertSame([
            'rule' => self::RULE,
            'human_minutes' => 9,
            'agent_minutes' => 90,
            'joined_with' => $first['human'],
            'text_shortened' => false,
            'message' => sprintf('joined with entry %d, human share 9 minutes, rule: %s', $first['human'], self::RULE),
        ], $second['rule']);

        self::assertSame($first['human'], $second['human']);
        $human = $this->storedRow($first['human']);
        self::assertSame(['10:05:00', '10:14:00', 9, 'one; two'], [$human['start'], $human['end'], $human['duration'], $human['description']]);
        self::assertSame(['human', 1, $first['agent']], [$human['source'], $human['estimated'], $human['paired_entry_id']]);
        self::assertSame([2, 2], [$human['version'], $human['rule_version']]);
        self::assertIsString($human['touchpoints']);
        self::assertSame(['prompts' => 5, 'reviews' => 1], json_decode($human['touchpoints'], true));

        foreach ([[$first['agent'], '10:05:00', 40, 'one'], [$second['agent'], '10:30:00', 50, 'two']] as [$id, $start, $minutes, $text]) {
            $agent = $this->storedRow($id);
            self::assertSame([$start, $minutes, $text], [$agent['start'], $agent['duration'], $agent['description']]);
            self::assertSame(['agent', 0, $first['human'], null], [$agent['source'], $agent['estimated'], $agent['paired_entry_id'], $agent['rule_version']]);
        }
    }

    public function testTheHumanEntryStartsWithTheEarliestAgentEntry(): void
    {
        $first = $this->book(['start' => '10:30', 'agentWalltimeMinutes' => 70]);
        $this->book(['start' => '10:05', 'agentWalltimeMinutes' => 10]);

        $human = $this->storedRow($first['human']);
        self::assertSame(['10:05:00', '10:13:00'], [$human['start'], $human['end']]);
        self::assertSame($first['agent'], $human['paired_entry_id'], 'it still points to the agent entry that was booked first');
    }

    public function testABookingBelongsToTheWindowOfItsStart(): void
    {
        $before = $this->book(['start' => '10:59', 'agentWalltimeMinutes' => 30]);
        $after = $this->book(['start' => '11:00', 'agentWalltimeMinutes' => 30]);
        $again = $this->book(['start' => '10:00', 'agentWalltimeMinutes' => 30]);

        self::assertNotSame($before['human'], $after['human']);
        self::assertSame($before['human'], $again['human']);
    }

    /** A session over several windows is one booking of the window it starts in. */
    public function testASessionOverSeveralHoursIsNotDivided(): void
    {
        $long = $this->book(['start' => '09:50', 'agentWalltimeMinutes' => 200]);
        $later = $this->book(['start' => '10:10', 'agentWalltimeMinutes' => 10]);

        self::assertNotSame($long['human'], $later['human']);
        $human = $this->storedRow($long['human']);
        self::assertSame(['09:50:00', '10:10:00', 20], [$human['start'], $human['end'], $human['duration']]);
        self::assertSame(5, $this->storedRow($later['human'])['duration']);
    }

    public function testAnotherTicketInTheWindowGetsItsOwnEntryAndChangesNoOther(): void
    {
        $first = $this->book(['ticket' => 'SA-1', 'start' => '10:05', 'agentWalltimeMinutes' => 40]);
        $before = $this->contentOf($first['human']);
        $second = $this->book(['ticket' => 'SA-2', 'start' => '10:10', 'agentWalltimeMinutes' => 90]);

        self::assertNotSame($first['human'], $second['human']);
        self::assertSame($before, $this->contentOf($first['human']));
        self::assertSame(9, $this->storedRow($second['human'])['duration']);
    }

    /** "No ticket" counts as one ticket; an entry with a ticket does not belong to it. */
    public function testBookingsWithoutATicketAreJoinedWithEachOtherOnly(): void
    {
        $withTicket = $this->book(['ticket' => 'SA-1', 'start' => '10:00']);
        $this->database()->executeStatement("UPDATE entries SET internal_jira_ticket_original_key = '' WHERE id = ?", [$withTicket['human']]);
        $first = $this->book(['ticket' => '', 'start' => '10:05', 'description' => 'one']);
        $second = $this->book(['ticket' => ' ', 'start' => '10:15', 'description' => 'two']);

        self::assertNotSame($withTicket['human'], $first['human']);
        self::assertSame($first['human'], $second['human']);
        self::assertSame('one; two', $this->storedRow($first['human'])['description']);
    }

    public function testTheProjectSeparatesBookingsWithoutATicket(): void
    {
        $this->database()->executeStatement('UPDATE projects SET active = 1 WHERE id = 2');
        $first = $this->book(['ticket' => '', 'project' => '1']);
        $second = $this->book(['ticket' => '', 'project' => '2']);

        self::assertNotSame($first['human'], $second['human']);
    }

    /** Another person's entry on the same ticket is another unit. */
    public function testThePersonSeparatesBookings(): void
    {
        $own = $this->book([]);
        $other = $this->book([], 'i.myself');

        self::assertNotSame($own['human'], $other['human']);
        self::assertSame(3, $this->storedRow($other['human'])['user_id']);
    }

    /**
     * @return iterable<string, array{list<array{string, string, int}>, int}>
     */
    public static function activityProvider(): iterable
    {
        yield 'the one with more minutes, booked second' => [[['1', '10:00', 20], ['2', '10:20', 50]], 2];
        yield 'the one with more minutes in sum' => [[['1', '10:00', 30], ['2', '10:10', 40], ['1', '10:20', 20]], 1];
        yield 'of two equal ones the earlier start' => [[['2', '10:20', 30], ['1', '10:05', 30]], 1];
    }

    /**
     * @param list<array{string, string, int}> $bookings activity, start and agent minutes
     */
    #[DataProvider('activityProvider')]
    public function testTheActivityWithTheMostAgentMinutesWins(array $bookings, int $expected): void
    {
        $human = 0;
        foreach ($bookings as [$activity, $start, $minutes]) {
            $human = $this->book(['activity' => $activity, 'start' => $start, 'agentWalltimeMinutes' => $minutes])['human'];
        }

        self::assertSame($expected, $this->storedRow($human)['activity_id']);
    }

    public function testTextsAboveTheLimitAreShortenedAndStayWholeInTheAgentEntries(): void
    {
        $one = 'one ' . str_repeat('alpha ', 40);
        $two = 'two ' . str_repeat('gamma ', 40);
        $first = $this->book(['start' => '10:00', 'description' => $one]);
        $second = $this->book(['start' => '10:10', 'description' => $two]);
        $third = $this->book(['start' => '10:20', 'description' => $two]);

        self::assertFalse($first['rule']['text_shortened']);
        self::assertTrue($second['rule']['text_shortened']);
        self::assertSame(
            sprintf('joined with entry %1$d, human share 6 minutes, rule: %2$s. The texts did not fit: write one text of at most 255 characters for entry %1$d with update_entry', $first['human'], self::RULE),
            $second['rule']['message'],
        );
        self::assertFalse($third['rule']['text_shortened'], 'a text the entry holds already is not added again');
        self::assertIsString($third['rule']['message']);
        self::assertStringNotContainsString('update_entry', $third['rule']['message']);
        $text = $this->storedRow($first['human'])['description'];
        self::assertIsString($text);
        self::assertLessThanOrEqual(255, mb_strlen($text));
        self::assertMatchesRegularExpression('/^one (alpha ){15,}alpha…; two (gamma ){15,}gamma…$/u', $text);
        self::assertSame($one, $this->storedRow($first['agent'])['description']);
        self::assertSame($two, $this->storedRow($second['agent'])['description']);
    }

    public function testAnIdenticalTextStandsThereOnce(): void
    {
        $this->book(['start' => '10:00', 'description' => 'same']);
        $human = $this->book(['start' => '10:10', 'description' => 'same'])['human'];

        self::assertSame('same', $this->storedRow($human)['description']);
    }

    public function testAnEntryThatWouldReachMidnightEndsAt2359(): void
    {
        $human = $this->book(['start' => '23:57', 'agentWalltimeMinutes' => 2])['human'];

        $row = $this->storedRow($human);
        self::assertSame(['23:54:00', '23:59:00', 5], [$row['start'], $row['end'], $row['duration']]);
    }

    /** The start of the moved entry lies in an earlier window; its unit stays that of the agent. */
    public function testAnEntryMovedBeforeMidnightIsStillFoundByItsWindow(): void
    {
        $this->setBookingRule(['AGENT_BOOKING_RULE' => 'on', 'AGENT_BOOKING_MINIMUM' => '120']);
        $first = $this->book(['start' => '23:10', 'agentWalltimeMinutes' => 10]);
        $second = $this->book(['start' => '23:30', 'agentWalltimeMinutes' => 10]);
        $earlier = $this->book(['start' => '21:59', 'agentWalltimeMinutes' => 10]);

        self::assertSame($first['human'], $second['human']);
        self::assertNotSame($first['human'], $earlier['human']);
        $row = $this->storedRow($first['human']);
        self::assertSame(['21:59:00', '23:59:00', 120], [$row['start'], $row['end'], $row['duration']]);
    }

    public function testAShareLongerThanADayFillsTheDay(): void
    {
        $this->setBookingRule(['AGENT_BOOKING_RULE' => 'on', 'AGENT_BOOKING_MINIMUM' => '1440']);
        $booking = $this->book([]);

        $row = $this->storedRow($booking['human']);
        self::assertSame(['00:00:00', '23:59:00', 1439], [$row['start'], $row['end'], $row['duration']]);
        self::assertSame(1439, $booking['rule']['human_minutes']);
    }

    public function testAnEntryAPersonChangedStaysAndTheNextBookingStartsASecondOne(): void
    {
        $first = $this->book(['start' => '10:05', 'agentWalltimeMinutes' => 90, 'description' => 'one']);
        $this->logInSession('unittest');
        $this->save(['id' => $first['human'], 'version' => 1, 'date' => self::TODAY, 'start' => '10:05:00', 'end' => '10:35:00', 'ticket' => 'SA-1', 'description' => 'written by a person']);
        $this->assertStatusCode(200);
        $changed = $this->contentOf($first['human']);

        $second = $this->book(['start' => '10:30', 'agentWalltimeMinutes' => 70, 'description' => 'two']);
        $third = $this->book(['start' => '10:40', 'agentWalltimeMinutes' => 10, 'description' => 'three']);

        self::assertSame($changed, $this->contentOf($first['human']));
        self::assertSame([30, 'written by a person', 2, 1], [$changed['duration'], $changed['description'], $changed['version'], $changed['rule_version']]);
        self::assertNull($second['rule']['joined_with']);
        self::assertSame($second['human'], $third['human'], 'the second entry is the one of the unit now');
        self::assertSame([8, 'two; three'], [$this->storedRow($second['human'])['duration'], $this->storedRow($second['human'])['description']]);
        self::assertSame($first['human'], $this->storedRow($first['agent'])['paired_entry_id']);
    }

    public function testAnEntryAPullChangedStays(): void
    {
        $first = $this->book(['start' => '10:05', 'description' => 'one']);
        $manager = $this->entityManager();
        $entry = $manager->find(Entry::class, $first['human']);
        $ticketSystem = $manager->find(TicketSystem::class, 1);
        $applier = self::getContainer()->get(EntryPullApplier::class);
        self::assertInstanceOf(Entry::class, $entry);
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);
        self::assertInstanceOf(EntryPullApplier::class, $applier);
        self::assertTrue($applier->apply($entry, new WorklogSnapshot('SA-1', (int) strtotime(self::TODAY . ' 10:05'), 25, 'one'), [WorklogField::DURATION], $ticketSystem)->applied);
        $changed = $this->contentOf($first['human']);
        self::assertSame([25, 1], [$changed['duration'], $changed['estimated']], 'the pull leaves the mark "estimated"');

        $second = $this->book(['start' => '10:30', 'description' => 'two']);

        self::assertNotSame($first['human'], $second['human']);
        self::assertSame($second['human'], $this->book(['start' => '10:40', 'description' => 'three'])['human']);
        self::assertSame($changed, $this->contentOf($first['human']));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function syncStatusProvider(): iterable
    {
        yield 'conflict' => ['conflict', false];
        yield 'orphaned' => ['orphaned', false];
        yield 'in sync' => ['in_sync', true];
    }

    #[DataProvider('syncStatusProvider')]
    public function testAnEntryWithAParkedWorklogStays(string $status, bool $joined): void
    {
        $first = $this->book(['start' => '10:05']);
        $this->database()->insert('worklog_sync_state', [
            'entry_id' => $first['human'], 'ticket_system_id' => 1, 'status' => $status,
            'base_payload' => '{}', 'base_updated_at' => '', 'last_synced_at' => '2023-10-24 12:00:00',
        ]);

        $second = $this->book(['start' => '10:30']);

        self::assertSame($joined, $first['human'] === $second['human']);
    }

    public function testAnEntryBeforeYesterdayStaysAndTheAnswerSaysWhy(): void
    {
        $yesterday = $this->book(['date' => '2023-10-23', 'start' => '10:05']);
        self::assertSame($yesterday['human'], $this->book(['date' => '2023-10-23', 'start' => '10:15'])['human']);
        self::assertNotSame($yesterday['human'], $this->book(['date' => self::TODAY, 'start' => '10:15'])['human']);

        $old = $this->book(['date' => '2023-10-22', 'start' => '10:05']);
        $content = $this->contentOf($old['human']);
        $next = $this->book(['date' => '2023-10-22', 'start' => '10:15']);

        self::assertNotSame($old['human'], $next['human']);
        self::assertSame($content, $this->contentOf($old['human']));
        self::assertSame(
            sprintf('new entry %d, because the entries of a day before yesterday stay as they are, human share 5 minutes, rule: %s', $next['human'], self::RULE),
            $next['rule']['message'],
        );
    }

    /** The remap renames the human entry to the mirror issue; its bookings still name the own ticket. */
    public function testBookingsOnAMirroredTicketShareOneEntryAndOneWorklog(): void
    {
        $jira = $this->useFileJira();
        $this->mirrorProjectOne();

        $first = $this->book(['ticket' => 'EXT-1', 'start' => '10:05', 'agentWalltimeMinutes' => 40, 'description' => 'one']);
        $human = $this->storedRow($first['human']);
        self::assertSame(['INT-7', 'EXT-1', 2, 2], [$human['ticket'], $human['internal_jira_ticket_original_key'], $human['version'], $human['rule_version']]);

        $second = $this->book(['ticket' => 'EXT-1', 'start' => '10:15', 'agentWalltimeMinutes' => 50, 'description' => 'two']);
        $third = $this->book(['ticket' => 'INT-7', 'start' => '10:25', 'agentWalltimeMinutes' => 10, 'description' => 'three']);

        self::assertSame([$first['human'], $first['human']], [$second['human'], $third['human']]);
        $human = $this->storedRow($first['human']);
        self::assertSame(['INT-7', 'EXT-1', 10], [$human['ticket'], $human['internal_jira_ticket_original_key'], $human['duration']]);
        self::assertSame($human['version'], $human['rule_version']);
        $worklogs = array_values($jira->worklogs());
        self::assertSame([['INT-7', 600]], [[$worklogs[0]['issue'], $worklogs[0]['timeSpentSeconds']]]);
        self::assertCount(1, $worklogs);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function ruleProvider(): iterable
    {
        yield 'the booking rule is on' => [true];
        yield 'the booking rule is off' => [false];
    }

    /**
     * #1251: the worklogs are sent after the commit of both entries, so the answer names a ticket the
     * ticket system does not have beside them, for the human entry, which is the one that is booked.
     */
    #[DataProvider('ruleProvider')]
    public function testTheAnswerNamesATicketTheTicketSystemDoesNotHave(bool $isOn): void
    {
        $this->setBookingRule($isOn ? ['AGENT_BOOKING_RULE' => 'on'] : ['AGENT_BOOKING_RULE' => 'off']);
        $this->useFileJira()->lacks('SA-404');
        $this->bookProjectOneOnJira();

        $answer = $this->logAgentTime(['ticket' => 'SA-404', 'humanMinutes' => 5]);

        $human = $this->idIn($answer['human'] ?? null);
        self::assertSame([['entryId' => $human, 'reason' => 'ticket_not_found', 'ticket' => 'SA-404', 'ticketSystemId' => 1, 'ticketSystemName' => 'testSystem']], $answer['worklogNotBooked'] ?? null);
        self::assertSame('SA-404', $this->storedRow($human)['ticket']);

        self::assertArrayNotHasKey('worklogNotBooked', $this->logAgentTime(['ticket' => 'SA-1', 'humanMinutes' => 5]));
    }

    /** A person's change that also brings the remap is still a person's change. */
    public function testARemapAfterAPersonsChangeLeavesTheEntryToThatPerson(): void
    {
        $this->useFileJira();
        $this->database()->executeStatement("UPDATE projects SET jira_id = 'EXT' WHERE id = 1");
        $first = $this->book(['ticket' => 'EXT-1', 'start' => '10:05']);
        $this->mirrorProjectOne();
        $this->logInSession('unittest');
        $this->save(['id' => $first['human'], 'version' => 1, 'date' => self::TODAY, 'start' => '10:05:00', 'end' => '10:35:00', 'ticket' => 'EXT-1', 'description' => 'written by a person']);
        $this->assertStatusCode(200);
        $human = $this->storedRow($first['human']);
        self::assertSame(['INT-7', 3, 1], [$human['ticket'], $human['version'], $human['rule_version']]);

        self::assertNotSame($first['human'], $this->book(['ticket' => 'EXT-1', 'start' => '10:15'])['human']);
    }

    /**
     * @return iterable<string, array{array<string, string|null>}>
     */
    public static function missingTimeProvider(): iterable
    {
        yield 'neither start nor end' => [['start' => null]];
        yield 'empty texts' => [['start' => ' ', 'end' => '']];
    }

    /**
     * @param array<string, string|null> $times
     */
    #[DataProvider('missingTimeProvider')]
    public function testStartOrEndIsRequired(array $times): void
    {
        $before = $this->countEntries();

        try {
            $this->book($times);
            self::fail('expected a ToolCallException for the missing time');
        } catch (ToolCallException $toolCallException) {
            self::assertStringContainsString('Provide start (HH:MM, when the agent began) or end (HH:MM', $toolCallException->getMessage());
        }

        self::assertSame($before, $this->countEntries());
    }

    public function testTheStartIsCalculatedFromTheEnd(): void
    {
        $first = $this->book(['start' => '10:05', 'agentWalltimeMinutes' => 40, 'description' => 'one']);
        $second = $this->book(['start' => null, 'end' => '11:20', 'agentWalltimeMinutes' => 50, 'description' => 'two']);

        $agent = $this->storedRow($second['agent']);
        self::assertSame(['10:30:00', '11:20:00', 50], [$agent['start'], $agent['end'], $agent['duration']]);
        // The rule joins by the calculated start as by a given one.
        self::assertSame($first['human'], $second['human']);
    }

    /** The end was never read beside a start. */
    public function testAGivenStartWorksAsBefore(): void
    {
        $booking = $this->book(['start' => '10:05', 'end' => '18:00', 'agentWalltimeMinutes' => 40]);

        $agent = $this->storedRow($booking['agent']);
        self::assertSame(['10:05:00', '10:45:00', 40], [$agent['start'], $agent['end'], $agent['duration']]);
    }

    public function testACalculatedStartCanBeMidnight(): void
    {
        $agent = $this->storedRow($this->book(['start' => null, 'end' => '00:30', 'agentWalltimeMinutes' => 30])['agent']);

        self::assertSame(['00:00:00', '00:30:00'], [$agent['start'], $agent['end']]);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function refusedEndProvider(): iterable
    {
        yield 'one minute before midnight' => ['00:30', 31, 'The work began before 00:00. Book the two days one by one'];
        yield 'no time' => ['25:00', 30, 'Invalid end time "25:00"; use HH:MM.'];
        yield 'no duration' => ['10:00', 0, 'agentWalltimeMinutes must be a positive number of minutes.'];
    }

    #[DataProvider('refusedEndProvider')]
    public function testAnEndWithoutAUsableStartIsRefused(string $end, int $minutes, string $message): void
    {
        $before = $this->countEntries();

        try {
            $this->book(['start' => null, 'end' => $end, 'agentWalltimeMinutes' => $minutes]);
            self::fail('expected a ToolCallException');
        } catch (ToolCallException $toolCallException) {
            self::assertStringContainsString($message, $toolCallException->getMessage());
        }

        self::assertSame($before, $this->countEntries());
    }

    /** A wrong setting refuses agent bookings only. */
    public function testAWrongSettingRefusesAgentBookingsByItsName(): void
    {
        $this->setBookingRule(['AGENT_BOOKING_RULE' => 'on', 'AGENT_BOOKING_WINDOW' => '0']);
        $before = $this->countEntries();

        try {
            $this->book([]);
            self::fail('expected a ToolCallException for the wrong setting');
        } catch (ToolCallException $toolCallException) {
            self::assertStringContainsString('AGENT_BOOKING_WINDOW', $toolCallException->getMessage());
        }

        self::assertSame($before, $this->countEntries());
        $this->useToken(['entries:write', 'reporting:read']);
        $plain = $this->logTimeTool()->logTime(project: '1', activity: '1', ticket: 'SA-1', durationMinutes: 30, date: self::TODAY);
        self::assertArrayHasKey('result', $plain);
        self::assertArrayNotHasKey('booking_rule', $plain);
    }

    private function countEntries(): int
    {
        $ids = $this->database()->fetchAllAssociative('SELECT id FROM entries');

        return count(array_column($ids, 'id'));
    }
}
