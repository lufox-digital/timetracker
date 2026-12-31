<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Controller\Tracking\SaveEntryAction;
use App\Dto\EntrySaveDto;
use App\Entity\Entry;
use App\Entity\User;
use App\Enum\EntryClass;
use App\Enum\EntrySource;
use App\Event\EntryEvent;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Mcp\Tool\DeleteEntryTool;
use App\Mcp\Tool\UpdateEntryTool;
use App\Repository\UserRepository;
use App\Service\AgentBooking\AgentUnits;
use App\Service\AgentBooking\HumanShareCalculator;
use App\Service\EntryUpdateService;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Tests\AbstractWebTestCase;
use Tests\Traits\BooksAgentWork;
use Tests\Traits\SavesTrackingEntries;

use function array_column;
use function array_combine;
use function array_map;
use function array_values;
use function is_numeric;
use function json_decode;
use function sprintf;

/**
 * Changing an entry of a unit (ADR-031): what the other entries of the unit hold after it.
 *
 * @internal
 */
#[CoversClass(SaveEntryAction::class)]
#[CoversClass(AgentUnits::class)]
#[CoversClass(HumanShareCalculator::class)]
final class SaveEntryOfAUnitTest extends AbstractWebTestCase
{
    use BooksAgentWork;
    use SavesTrackingEntries;

    /** The first agent entry of storeUnit() as the grid sends it. */
    private const array FIRST = ['version' => 1, 'date' => self::TODAY, 'start' => '10:05:00', 'end' => '10:45:00', 'ticket' => 'SA-1', 'description' => 'one'];

    /** The second one. */
    private const array SECOND = ['version' => 1, 'date' => self::TODAY, 'start' => '10:30:00', 'end' => '11:40:00', 'activity_id' => 2, 'ticket' => 'SA-1', 'description' => 'two'];

    /** The human entry. */
    private const array HUMAN = ['version' => 2, 'date' => self::TODAY, 'start' => '10:05:00', 'end' => '10:16:00', 'activity_id' => 2, 'ticket' => 'SA-1', 'description' => 'one; two'];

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

    public function testNewAgentMinutesCalculateTheHumanEntryAgain(): void
    {
        $unit = $this->storeUnit();

        $this->saveInTheGrid($unit['first'], ['start' => '10:02:00', 'end' => '12:02:00'] + self::FIRST);

        self::assertSame(
            ['start' => '10:02:00', 'end' => '10:21:00', 'activity_id' => 1, 'description' => 'one; two', 'duration' => 19, 'source' => 'human', 'estimated' => 1, 'touchpoints' => '{"prompts":5}', 'paired_entry_id' => $unit['first'], 'version' => 3, 'rule_version' => 3],
            $this->valuesOf($unit['human'], ['start', 'end', 'activity_id', 'description', 'duration', 'source', 'estimated', 'touchpoints', 'paired_entry_id', 'version', 'rule_version']),
        );
        self::assertSame($unit['human'], $this->storedRow($unit['first'])['paired_entry_id']);
    }

    public function testTheDayIsDrawnWithTheNewTimes(): void
    {
        $unit = $this->storeUnit();
        $between = $this->insertEntry(['day' => self::TODAY, 'user_id' => 1, 'customer_id' => 1, 'project_id' => 1, 'activity_id' => 1, 'ticket' => '', 'description' => 'plain', 'class' => 1, 'start' => '10:10:00', 'end' => '10:20:00', 'duration' => 10]);

        $this->saveInTheGrid($unit['first'], ['start' => '10:40:00', 'end' => '11:00:00'] + self::FIRST);

        self::assertSame([EntryClass::DAYBREAK->value, EntryClass::PAUSE->value], [$this->storedRow($between)['class'], $this->storedRow($unit['human'])['class']]);
    }

    public function testAnUnchangedShareIsNotSent(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $booking = $this->book(['start' => '10:05', 'agentWalltimeMinutes' => 40, 'description' => 'one']);
        $requests = $jira->requests();
        self::assertCount(1, $requests);

        $this->saveInTheGrid($booking['agent'], ['end' => '10:46:00'] + self::FIRST);

        self::assertSame($requests, $jira->requests());
    }

    /** A save that leaves minutes and text of the human entry as they are does not write it. */
    public function testAnUnchangedShareIsNotWritten(): void
    {
        $unit = $this->storeUnit();
        $before = $this->contentOf($unit['human']);

        $this->saveInTheGrid($unit['first'], ['end' => '10:46:00'] + self::FIRST);

        self::assertSame($before, $this->contentOf($unit['human']));
        self::assertSame(41, $this->storedRow($unit['first'])['duration']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textProvider(): iterable
    {
        yield 'the text the rule joined' => ['one; two', 'ONE; two'];
        yield 'a text somebody wrote' => ['all of it', 'all of it'];
    }

    #[DataProvider('textProvider')]
    public function testTheTextFollowsWhileItIsTheOneOfTheRule(string $present, string $expected): void
    {
        $unit = $this->storeUnit(['description' => $present]);

        $this->update($unit['first'], ['description' => 'ONE']);

        self::assertSame('ONE', $this->storedRow($unit['first'])['description']);
        self::assertSame([$expected, 11], array_values($this->valuesOf($unit['human'], ['description', 'duration'])));
        self::assertTrue($this->isOwnedByRule($unit['human']));
    }

    /** Two agent entries with the same text: the human entry still names the one that did not change. */
    public function testATextOfTwoAgentEntriesStaysWhileOneOfThemHasIt(): void
    {
        $unit = $this->storeUnit(['description' => 'one']);
        $this->database()->executeStatement("UPDATE entries SET description = 'one' WHERE id = ?", [$unit['second']]);

        $this->update($unit['first'], ['description' => 'new']);
        self::assertSame('one; new', $this->storedRow($unit['human'])['description']);

        $this->update($unit['first'], ['description' => 'one']);
        self::assertSame('one', $this->storedRow($unit['human'])['description']);
    }

    /**
     * @return iterable<string, array{array<string, string|int>, string}>
     */
    public static function placeProvider(): iterable
    {
        yield 'another window' => [['start' => '11:00:00', 'end' => '12:10:00'], '11:00:00'];
        yield 'another day' => [['date' => '2023-10-23'], '10:30:00'];
        yield 'another ticket' => [['ticket' => 'SA-2'], '10:30:00'];
        yield 'no ticket' => [['ticket' => ''], '10:30:00'];
        yield 'another project' => [['project_id' => 2], '10:30:00'];
        yield 'another customer' => [['customer_id' => 3], '10:30:00'];
    }

    /**
     * @param array<string, string|int> $change
     */
    #[DataProvider('placeProvider')]
    public function testAnAgentEntryThatDoesNotFitAnyMoreGetsAHumanEntryOfItsOwn(array $change, string $start): void
    {
        $this->database()->executeStatement("UPDATE projects SET active = 1, global = 1, jira_id = '' WHERE id IN (1, 2)");
        $unit = $this->storeUnit();

        $this->saveInTheGrid($unit['second'], $change + self::SECOND);

        self::assertSame(
            ['start' => '10:05:00', 'end' => '10:10:00', 'activity_id' => 1, 'ticket' => 'SA-1', 'description' => 'one', 'duration' => 5, 'touchpoints' => '{"prompts":5}', 'paired_entry_id' => $unit['first'], 'version' => 3, 'rule_version' => 3],
            $this->valuesOf($unit['human'], ['start', 'end', 'activity_id', 'ticket', 'description', 'duration', 'touchpoints', 'paired_entry_id', 'version', 'rule_version']),
        );

        $moved = $this->storedRow($unit['second']);
        $own = $moved['paired_entry_id'];
        self::assertIsInt($own);
        self::assertNotSame($unit['human'], $own);
        $human = $this->storedRow($own);
        foreach (['day', 'customer_id', 'project_id', 'ticket', 'user_id', 'activity_id', 'description', 'logged_by_id', 'responsible_user_id'] as $column) {
            self::assertSame($moved[$column], $human[$column], $column);
        }
        self::assertSame([$start, 7, 'human', 1, $unit['second'], null], [$human['start'], $human['duration'], $human['source'], $human['estimated'], $human['paired_entry_id'], $human['touchpoints']]);
        self::assertTrue($this->isOwnedByRule($own));
    }

    /** The window of the unit is the one of the agent entries that stay. */
    public function testTheFirstAgentEntryCanStartLaterInTheWindow(): void
    {
        $unit = $this->storeUnit();

        $this->saveInTheGrid($unit['first'], ['start' => '10:50:00', 'end' => '11:30:00'] + self::FIRST);

        self::assertSame($unit['human'], $this->storedRow($unit['first'])['paired_entry_id']);
        self::assertSame(['10:30:00', 11], array_values($this->valuesOf($unit['human'], ['start', 'duration'])));
    }

    public function testAnAgentEntryThatMovesToAnotherUnitJoinsIt(): void
    {
        $other = $this->book(['ticket' => 'SA-2', 'start' => '10:20', 'agentWalltimeMinutes' => 80, 'description' => 'three', 'touchpoints' => ['reviews' => 1]]);
        $unit = $this->storeUnit();

        $this->saveInTheGrid($unit['second'], ['ticket' => 'SA-2'] + self::SECOND);

        self::assertSame($other['human'], $this->storedRow($unit['second'])['paired_entry_id']);
        self::assertSame(['10:20:00', 15, 'three; two', '{"reviews":1}', $other['agent']], array_values($this->valuesOf($other['human'], ['start', 'duration', 'description', 'touchpoints', 'paired_entry_id'])));
        self::assertTrue($this->isOwnedByRule($other['human']));
        self::assertSame([5, 'one'], array_values($this->valuesOf($unit['human'], ['duration', 'description'])));
    }

    /** Its human entry has no other agent entry: it moves along and keeps its id, text and worklog. */
    public function testAUnitOfOneAgentEntryMovesAsAWhole(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $booking = $this->book(['start' => '10:05', 'touchpoints' => ['prompts' => 2]]);
        $this->update($booking['human'], ['description' => 'written with care']);

        $this->saveInTheGrid($booking['agent'], ['version' => 1, 'date' => '2023-10-23', 'start' => '14:00:00', 'end' => '15:20:00', 'ticket' => 'SA-2', 'description' => 'work']);

        self::assertSame($booking['human'], $this->storedRow($booking['agent'])['paired_entry_id']);
        self::assertSame(
            ['day' => '2023-10-23', 'start' => '14:00:00', 'end' => '14:08:00', 'ticket' => 'SA-2', 'description' => 'written with care', 'touchpoints' => '{"prompts":2}', 'paired_entry_id' => $booking['agent']],
            $this->valuesOf($booking['human'], ['day', 'start', 'end', 'ticket', 'description', 'touchpoints', 'paired_entry_id']),
        );
        self::assertTrue($this->isOwnedByRule($booking['human']));
        $worklogs = array_values($jira->worklogs());
        self::assertSame([['SA-2', 480]], [[$worklogs[0]['issue'], $worklogs[0]['timeSpentSeconds']]]);
        self::assertCount(1, $worklogs);
    }

    public function testTheHumanEntryOfTheLastAgentEntryGoesWhenItJoinsAnotherUnit(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $alone = $this->book(['start' => '10:05', 'agentWalltimeMinutes' => 60, 'description' => 'one']);
        $other = $this->book(['start' => '11:05', 'agentWalltimeMinutes' => 60, 'description' => 'two']);
        self::assertCount(2, $jira->worklogs());

        $this->saveInTheGrid($alone['agent'], ['version' => 1, 'date' => self::TODAY, 'start' => '11:10:00', 'end' => '12:10:00', 'ticket' => 'SA-1', 'description' => 'one']);

        self::assertFalse($this->database()->fetchOne('SELECT id FROM entries WHERE id = ?', [$alone['human']]));
        self::assertSame($other['human'], $this->storedRow($alone['agent'])['paired_entry_id']);
        self::assertSame([12, 'two; one'], array_values($this->valuesOf($other['human'], ['duration', 'description'])));
        self::assertSame([12 * 60], array_values(array_column($jira->worklogs(), 'timeSpentSeconds')));
        self::assertSame(EntryClass::DAYBREAK->value, $this->storedRow($other['human'])['class'], 'it is the first of the day now');
    }

    /** Without this the worklog stays in the ticket system, and nobody sees the entry it belongs to. */
    public function testAHumanEntryWithoutAgentEntriesStaysWhenItsWorklogCannotBeDeleted(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $alone = $this->book(['start' => '10:05', 'ticket' => 'SA-1', 'description' => 'one']);
        $other = $this->book(['start' => '10:10', 'ticket' => 'SA-2', 'description' => 'two']);
        $worklogId = $this->storedRow($alone['human'])['worklog_id'];
        self::assertIsInt($worklogId);
        $jira->refuse(sprintf('DELETE issue/SA-1/worklog/%d', $worklogId));

        $this->update($alone['agent'], ['ticket' => 'SA-2']);

        self::assertSame($other['human'], $this->storedRow($alone['agent'])['paired_entry_id']);
        self::assertSame([$worklogId, null], array_values($this->valuesOf($alone['human'], ['worklog_id', 'paired_entry_id'])));
        self::assertCount(2, $jira->worklogs());
    }

    public function testAHumanEntryThatSomebodySavesDuringItsRemovalStays(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $alone = $this->book(['start' => '10:05', 'ticket' => 'SA-1', 'description' => 'one']);
        $this->book(['start' => '10:10', 'ticket' => 'SA-2', 'description' => 'two']);
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(EntryEvent::DELETED, function () use ($alone): void {
            $this->database()->executeStatement("UPDATE entries SET description = 'by a person', version = version + 1 WHERE id = ?", [$alone['human']]);
        }, -100);

        $this->update($alone['agent'], ['ticket' => 'SA-2']);

        $human = $this->storedRow($alone['human']);
        self::assertSame('by a person', $human['description']);
        self::assertIsInt($human['worklog_id'], 'the deleted worklog is booked again');
        self::assertEqualsCanonicalizing(['SA-1', 'SA-2'], array_column($jira->worklogs(), 'issue'));
    }

    /** #1251: the worklog of the entry that stays is sent once more, and the answer names that it was not booked. */
    public function testAHumanEntryThatStaysOnAMissingTicketIsNamed(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $alone = $this->book(['start' => '10:05', 'ticket' => 'SA-1', 'description' => 'one']);
        $this->book(['start' => '10:10', 'ticket' => 'SA-2', 'description' => 'two']);
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(EntryEvent::DELETED, function () use ($alone, $jira): void {
            $this->database()->executeStatement("UPDATE entries SET description = 'by a person', version = version + 1 WHERE id = ?", [$alone['human']]);
            $jira->lacks('SA-1');
        }, -100);

        $answer = $this->update($alone['agent'], ['ticket' => 'SA-2']);

        self::assertSame([['entryId' => $alone['human'], 'reason' => 'ticket_not_found', 'ticket' => 'SA-1', 'ticketSystemId' => 1, 'ticketSystemName' => 'testSystem']], $answer['worklogNotBooked'] ?? null);
    }

    /** The client did not get the answer of its first save, and the ticket system refused the worklog. */
    public function testAResentAgentEntrySendsTheWorklogOfItsHumanEntryAgain(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $booking = $this->book(['start' => '10:05', 'agentWalltimeMinutes' => 40, 'description' => 'one']);
        $save = ['version' => 1, 'date' => self::TODAY, 'start' => '10:05:00', 'end' => '11:25:00', 'ticket' => 'SA-1', 'description' => 'one'];
        $worklogId = $this->storedRow($booking['human'])['worklog_id'];
        self::assertIsInt($worklogId);
        $jira->refuse(sprintf('PUT issue/SA-1/worklog/%d', $worklogId));
        $this->saveInTheGrid($booking['agent'], $save);
        self::assertSame([5 * 60], array_values(array_column($jira->worklogs(), 'timeSpentSeconds')));

        $jira->refuse();
        $this->saveInTheGrid($booking['agent'], $save);

        self::assertSame([8 * 60], array_values(array_column($jira->worklogs(), 'timeSpentSeconds')));
        self::assertSame([8, 2], array_values($this->valuesOf($booking['human'], ['duration', 'version'])));
    }

    /** The text of one session can be a part of the text of another one. */
    public function testATextThatAnotherSessionHoldsStays(): void
    {
        $first = $this->book(['start' => '10:05', 'description' => 'alpha; beta']);
        $second = $this->book(['start' => '10:10', 'description' => 'beta']);
        self::assertSame($first['human'], $second['human']);

        $this->update($second['agent'], ['description' => 'gamma']);

        self::assertSame('alpha; beta; gamma', $this->storedRow($first['human'])['description']);
    }

    /** It can also be the texts of two others with the separator between them. */
    #[TestWith(['gamma', 'alpha; beta; gamma'])]
    #[TestWith([null, 'alpha; beta'])]
    public function testATextThatSpansTwoOtherSessionsTakesNoneOfThemAway(?string $new, string $expected): void
    {
        $first = $this->book(['start' => '10:05', 'description' => 'alpha']);
        $this->book(['start' => '10:10', 'description' => 'beta']);
        $third = $this->book(['start' => '10:15', 'description' => 'alpha; beta']);
        self::assertSame('alpha; beta', $this->storedRow($first['human'])['description']);

        if (null !== $new) {
            $this->update($third['agent'], ['description' => $new]);
        } else {
            $this->entityManager()->clear();
            $tool = self::getContainer()->get(DeleteEntryTool::class);
            self::assertInstanceOf(DeleteEntryTool::class, $tool);
            self::assertSame([$third['agent']], $tool->deleteEntry($third['agent'])['deleted']);
        }

        self::assertSame($expected, $this->storedRow($first['human'])['description']);
    }

    public function testTheTouchpointsMoveWithTheLastAgentEntry(): void
    {
        $alone = $this->book(['start' => '10:05', 'ticket' => 'SA-1', 'touchpoints' => ['prompts' => 3]]);
        $other = $this->book(['start' => '10:10', 'ticket' => 'SA-2', 'touchpoints' => ['prompts' => 4]]);

        $this->update($alone['agent'], ['ticket' => 'SA-2']);

        self::assertFalse($this->database()->fetchOne('SELECT id FROM entries WHERE id = ?', [$alone['human']]));
        self::assertSame('{"prompts":7}', $this->storedRow($other['human'])['touchpoints']);
    }

    /** The rule refuses such a change by a token while it is on. */
    public function testAnEntryWithAnotherSourceLeavesItsUnitWhileTheRuleIsOff(): void
    {
        $unit = $this->storeUnit();
        $this->setBookingRule([]);

        $this->saveByToken($unit['second'], EntrySource::HUMAN);
        self::assertSame([$unit['human'], null, $unit['first']], $this->linksOf($unit['first'], $unit['second'], $unit['human']));

        $this->saveByToken($unit['human'], EntrySource::AGENT);
        self::assertSame([null, null, null], $this->linksOf($unit['first'], $unit['second'], $unit['human']));
    }

    /**
     * @return iterable<string, array{array<string, int|string|null>}>
     */
    public static function foreignHumanEntryProvider(): iterable
    {
        yield 'somebody changed it' => [['version' => 3]];
        yield 'an ordinary pair' => [['rule_version' => null]];
        yield 'an old day' => [['day' => '2023-10-20']];
    }

    /**
     * @param array<string, int|string|null> $human
     */
    #[DataProvider('foreignHumanEntryProvider')]
    public function testAHumanEntryTheRuleMayNotChangeStays(array $human): void
    {
        $unit = $this->storeUnit($human);
        $before = $this->contentOf($unit['human']);
        $day = ['date' => $human['day'] ?? self::TODAY];

        $this->saveInTheGrid($unit['first'], ['end' => '14:45:00', 'description' => 'ONE'] + $day + self::FIRST);
        $this->saveInTheGrid($unit['second'], ['ticket' => 'SA-2'] + $day + self::SECOND);

        self::assertSame($before, $this->contentOf($unit['human']));
        self::assertSame([$unit['human'], $unit['human']], [$this->storedRow($unit['first'])['paired_entry_id'], $this->storedRow($unit['second'])['paired_entry_id']]);
    }

    /**
     * A save while the rule is off moves an agent entry to another ticket and leaves the links.
     */
    public function testABookingJoinsNoUnitWithAnAgentEntryOfAnotherTicket(): void
    {
        $unit = $this->storeUnit();
        $this->moveToAnotherTicket($unit['second']);
        $before = $this->contentOf($unit['human']);

        $new = $this->book(['start' => '10:50', 'agentWalltimeMinutes' => 60, 'description' => 'three']);
        $next = $this->book(['start' => '10:55', 'agentWalltimeMinutes' => 60, 'description' => 'four']);

        self::assertSame($before, $this->contentOf($unit['human']));
        self::assertNotSame($unit['human'], $new['human']);
        self::assertSame($new['human'], $next['human'], 'the next booking finds the new entry');
        self::assertSame([12, 'SA-1', 'three; four'], array_values($this->valuesOf($new['human'], ['duration', 'ticket', 'description'])));
    }

    public function testAnAgentEntryCountsNoOtherOneOfAnotherTicket(): void
    {
        $unit = $this->storeUnit();
        $this->moveToAnotherTicket($unit['second']);
        $before = $this->contentOf($unit['human']);

        $this->saveInTheGrid($unit['first'], ['end' => '14:45:00', 'description' => 'ONE'] + self::FIRST);

        self::assertSame($before, $this->contentOf($unit['human']));
    }

    /** The next change of the moved entry brings both units in line, whatever it changes. */
    public function testAnAgentEntryOfAnotherTicketLeavesTheUnitWithItsNextChange(): void
    {
        $unit = $this->storeUnit();
        $this->moveToAnotherTicket($unit['second']);

        $this->saveInTheGrid($unit['second'], ['version' => 2, 'ticket' => 'SA-2', 'description' => 'TWO'] + self::SECOND);

        self::assertSame([5, 'SA-1', 'one'], array_values($this->valuesOf($unit['human'], ['duration', 'ticket', 'description'])));
        $human = $this->storedRow($unit['second'])['paired_entry_id'];
        self::assertIsInt($human);
        self::assertNotSame($unit['human'], $human);
        self::assertSame([7, 'SA-2', 'TWO'], array_values($this->valuesOf($human, ['duration', 'ticket', 'description'])));
    }

    /** The entry that stays has another ticket than the human entry, so its minutes do not belong there. */
    public function testADeletionCountsNoAgentEntryOfAnotherTicket(): void
    {
        $unit = $this->storeUnit();
        $this->moveToAnotherTicket($unit['second']);
        $this->useToken(['entries:write', 'reporting:read']);
        $tool = self::getContainer()->get(DeleteEntryTool::class);
        self::assertInstanceOf(DeleteEntryTool::class, $tool);

        self::assertSame([$unit['first']], $tool->deleteEntry($unit['first'])['deleted']);

        self::assertSame([11, 'SA-1', 'one; two', 2], array_values($this->valuesOf($unit['human'], ['duration', 'ticket', 'description', 'version'])));
    }

    public function testNothingFollowsWhileTheRuleIsOff(): void
    {
        $this->setBookingRule([]);
        $unit = $this->storeUnit();
        $before = $this->contentOf($unit['human']);

        $this->saveInTheGrid($unit['first'], ['end' => '14:45:00', 'ticket' => 'SA-2'] + self::FIRST);
        self::assertSame($before, $this->contentOf($unit['human']));

        $this->update($unit['human'], ['description' => 'by a token', 'ticket' => 'SA-3', 'durationMinutes' => 30]);
        self::assertSame(['SA-2', 'SA-1'], [$this->storedRow($unit['first'])['ticket'], $this->storedRow($unit['second'])['ticket']]);
        self::assertSame(['by a token', 30, 3, 2], array_values($this->valuesOf($unit['human'], ['description', 'duration', 'version', 'rule_version'])));
    }

    public function testAgentEntriesTakeTheTicketProjectAndCustomerOfTheirHumanEntry(): void
    {
        $this->database()->executeStatement("UPDATE projects SET active = 1, global = 1, jira_id = '' WHERE id = 2");
        $other = $this->book(['ticket' => 'SA-2', 'start' => '10:20']);
        $unit = $this->storeUnit();

        $this->saveInTheGrid($unit['human'], ['ticket' => 'SA-2'] + self::HUMAN);
        foreach (['first', 'second'] as $agent) {
            self::assertSame(['SA-2', 1, 1, $unit['human']], array_values($this->valuesOf($unit[$agent], ['ticket', 'project_id', 'customer_id', 'paired_entry_id'])));
        }
        self::assertSame([11, 0], [$this->storedRow($unit['human'])['duration'], $this->storedRow($unit['human'])['estimated']]);
        self::assertFalse($this->isOwnedByRule($unit['human']), 'the entry belongs to the person now');
        self::assertSame($other['human'], $this->storedRow($other['agent'])['paired_entry_id'], 'it is not joined with the unit of that ticket');

        $this->saveInTheGrid($unit['human'], ['version' => 3, 'ticket' => 'XY-9', 'project_id' => 2, 'customer_id' => 3] + self::HUMAN);
        foreach (['first', 'second'] as $agent) {
            self::assertSame(['XY-9', 2, 3], array_values($this->valuesOf($unit[$agent], ['ticket', 'project_id', 'customer_id'])));
        }
    }

    /** The worklog page reads from the list whether the rule still changes a human entry. */
    public function testTheListOfEntriesNamesTheOwnerOfAHumanEntry(): void
    {
        $unit = $this->storeUnit();
        self::assertSame([$unit['human'] => true, $unit['first'] => null, $unit['second'] => null], $this->listedOwners($unit));

        $this->saveInTheGrid($unit['human'], ['description' => 'by a person'] + self::HUMAN);
        self::assertSame([$unit['human'] => false, $unit['first'] => null, $unit['second'] => null], $this->listedOwners($unit));
    }

    /** The human entry of a mirrored ticket names the internal one; the agent entries keep theirs. */
    public function testAgentEntriesKeepATicketThatDidNotChange(): void
    {
        $this->useFileJira();
        $this->mirrorProjectOne();
        $booking = $this->book(['ticket' => 'EXT-1', 'start' => '10:05']);

        $answer = $this->saveInTheGrid($booking['human'], ['version' => 2, 'date' => self::TODAY, 'start' => '10:05:00', 'end' => '10:30:00', 'ticket' => 'INT-7', 'extTicket' => 'EXT-1', 'description' => 'work']);

        self::assertSame('EXT-1', $this->storedRow($booking['agent'])['ticket']);
        self::assertSame(['INT-7', 'EXT-1', 25], array_values($this->valuesOf($booking['human'], ['ticket', 'internal_jira_ticket_original_key', 'duration'])));
        self::assertIsArray($answer['result']);
        $version = $answer['result']['version'];
        self::assertIsInt($version);
        self::assertSame($this->storedRow($booking['human'])['version'], $version, 'the next save names the stored version');

        $this->database()->executeStatement('UPDATE projects SET global = 1 WHERE id = 1');
        $this->saveInTheGrid($booking['human'], ['version' => $version, 'date' => self::TODAY, 'start' => '10:05:00', 'end' => '10:30:00', 'customer_id' => 3, 'ticket' => 'INT-7', 'extTicket' => 'EXT-1', 'description' => 'work']);
        self::assertSame(['EXT-1', 3], array_values($this->valuesOf($booking['agent'], ['ticket', 'customer_id'])));
    }

    public function testATokenMovesTheTicketOfAHumanEntryWithItsAgentEntries(): void
    {
        $unit = $this->storeUnit();

        $this->update($unit['human'], ['ticket' => 'SA-2']);

        self::assertSame(['SA-2', 'SA-2', 'SA-2'], [$this->storedRow($unit['human'])['ticket'], $this->storedRow($unit['first'])['ticket'], $this->storedRow($unit['second'])['ticket']]);
        self::assertFalse($this->isOwnedByRule($unit['human']));
    }

    public function testATokenWritesTheTextOfAHumanEntryAndTheRuleKeepsIt(): void
    {
        $unit = $this->storeUnit();

        $this->update($unit['human'], ['description' => 'one text for both']);
        self::assertSame(['one text for both', 11, 1, 3, 3], array_values($this->valuesOf($unit['human'], ['description', 'duration', 'estimated', 'version', 'rule_version'])));

        $this->update($unit['human'], ['description' => 'one text for both']);
        self::assertTrue($this->isOwnedByRule($unit['human']), 'also when it is sent again');

        $next = $this->book(['start' => '10:50', 'agentWalltimeMinutes' => 90, 'description' => 'three']);
        self::assertSame($unit['human'], $next['human']);
        self::assertSame(['one text for both; three', 20], array_values($this->valuesOf($unit['human'], ['description', 'duration'])));
    }

    public function testATextByTokenDoesNotGiveAnEntryBackToTheRule(): void
    {
        $unit = $this->storeUnit(['version' => 3]);

        $this->update($unit['human'], ['description' => 'by a token']);

        self::assertSame(['by a token', 4, 2], array_values($this->valuesOf($unit['human'], ['description', 'version', 'rule_version'])));
    }

    /** The refusal comes after the change of the entity, which must not reach the database. */
    public function testARefusedSaveChangesNothing(): void
    {
        $this->database()->executeStatement('UPDATE projects SET global = 1 WHERE id = 2');
        $unit = $this->storeUnit();
        $before = [$this->storedRow($unit['human']), $this->storedRow($unit['first'])];

        $this->logInSession('unittest');
        $this->save(['id' => $unit['first'], 'project_id' => 2, 'ticket' => '', 'description' => 'not stored'] + self::FIRST);
        $this->assertStatusCode(400);

        self::assertSame($before, [$this->storedRow($unit['human']), $this->storedRow($unit['first'])]);
    }

    public function testASaveOfAnOlderVersionIsAConflictAndChangesNothing(): void
    {
        $unit = $this->storeUnit();
        $this->database()->executeStatement("UPDATE entries SET version = 2, description = 'newer' WHERE id = ?", [$unit['first']]);
        $before = [$this->storedRow($unit['human']), $this->storedRow($unit['first'])];

        $this->logInSession('unittest');
        $this->save(['id' => $unit['first'], 'end' => '14:00:00'] + self::FIRST);
        $this->assertStatusCode(409);

        self::assertSame($before, [$this->storedRow($unit['human']), $this->storedRow($unit['first'])]);
    }

    /** A client without versions sends old values after a booking changed the entry: no overwrite. */
    public function testAnUpdateBuiltFromAnOlderStateIsAConflict(): void
    {
        $unit = $this->storeUnit();
        $this->useToken(['entries:write']);
        $updates = self::getContainer()->get(EntryUpdateService::class);
        self::assertInstanceOf(EntryUpdateService::class, $updates);
        $dto = $updates->mergedDto(entryId: $unit['human'], userId: 1, description: 'by a token');
        self::assertInstanceOf(EntrySaveDto::class, $dto);
        $this->database()->executeStatement("UPDATE entries SET end = '10:25:00', duration = 20, version = 3, rule_version = 3 WHERE id = ?", [$unit['human']]);
        $before = $this->storedRow($unit['human']);

        $response = self::getContainer()->get(SaveEntryAction::class)($dto, $this->tokenUser());

        self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame($before, $this->storedRow($unit['human']));
    }

    public function testASaveWaitsForARunningBookingOfThePersonAndGivesUp(): void
    {
        $unit = $this->storeUnit();

        $this->whileAnotherBookingRuns(1, function () use ($unit): void {
            $this->logInSession('unittest');
            $this->save(['id' => $unit['first'], 'end' => '14:00:00'] + self::FIRST);
            $this->assertStatusCode(500);
        });

        self::assertSame(40, $this->storedRow($unit['first'])['duration']);
        $this->saveInTheGrid($unit['first'], ['end' => '14:00:00'] + self::FIRST);
    }

    /** The human entry is sent after the commit; the answer still names the Jira to connect. */
    public function testTheAnswerAsksForTheReconnectWhenJiraRefusesTheHumanEntry(): void
    {
        $api = self::createStub(JiraOAuthApiService::class);
        $refusal = new JiraApiUnauthorizedException('401 - Unauthorized', 401, 'https://jira.example.com/authorize');
        $api->method('updateEntryJiraWorkLog')->willThrowException($refusal);
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
        $this->bookProjectOneOnJira();
        $unit = $this->storeUnit();

        $answer = $this->saveInTheGrid($unit['first'], ['end' => '14:05:00'] + self::FIRST);

        self::assertSame([['ticketSystemId' => 1, 'ticketSystemName' => 'testSystem', 'url' => '/jira/connect/1']], $answer['jiraAuthorization'] ?? null);
        self::assertSame(31, $this->storedRow($unit['human'])['duration']);
    }

    /** #1251: the notice names the human entry, whose worklog it is, not the agent entry that was saved. */
    public function testTheAnswerNamesTheHumanEntryWhoseWorklogWasNotBooked(): void
    {
        $this->useFileJira()->lacks('SA-1');
        $this->bookProjectOneOnJira();
        $unit = $this->storeUnit();

        $answer = $this->saveInTheGrid($unit['first'], ['end' => '14:05:00'] + self::FIRST);

        self::assertSame([['entryId' => $unit['human'], 'reason' => 'ticket_not_found', 'ticket' => 'SA-1', 'ticketSystemId' => 1, 'ticketSystemName' => 'testSystem']], $answer['worklogNotBooked'] ?? null);
        self::assertSame(31, $this->storedRow($unit['human'])['duration']);
    }

    /** A setting that is wrong stops the saves that need the rule, and no other one. */
    public function testAWrongSettingRefusesOnlyTheSaveOfAUnit(): void
    {
        $this->setBookingRule(['AGENT_BOOKING_RULE' => 'on', 'AGENT_BOOKING_WINDOW' => '0']);
        $unit = $this->storeUnit();

        $this->logInSession('unittest');
        $answer = $this->save(['id' => $unit['first'], 'end' => '14:00:00'] + self::FIRST);
        $this->assertStatusCode(422);
        self::assertIsString($answer['message']);
        self::assertStringContainsString('AGENT_BOOKING_WINDOW', $answer['message']);
        self::assertSame(40, $this->storedRow($unit['first'])['duration']);

        $this->saved(['ticket' => 'SA-1']);
    }

    /**
     * Saves as a person in the web UI.
     *
     * @param array<string, string|int> $values
     *
     * @return array<mixed> the answer
     */
    private function saveInTheGrid(int $id, array $values): array
    {
        $this->entityManager()->clear();
        $this->logInSession('unittest');
        $answer = $this->save(['id' => $id] + $values);
        $this->assertStatusCode(200);

        return $answer;
    }

    private function moveToAnotherTicket(int $agentEntryId): void
    {
        $this->database()->executeStatement("UPDATE entries SET ticket = 'SA-2', version = version + 1 WHERE id = ?", [$agentEntryId]);
        $this->entityManager()->clear();
    }

    /**
     * Changes an entry with update_entry.
     *
     * @param array{description?: string, ticket?: string, durationMinutes?: int} $changes
     *
     * @return array<array-key, mixed> the answer
     */
    private function update(int $id, array $changes): array
    {
        $this->entityManager()->clear();
        $this->useToken(['entries:write', 'reporting:read']);
        $tool = self::getContainer()->get(UpdateEntryTool::class);
        self::assertInstanceOf(UpdateEntryTool::class, $tool);

        return $tool->updateEntry($id, ...$changes);
    }

    /** Saves the stored values of an entry with another source, as a client with a token can. */
    private function saveByToken(int $id, EntrySource $source): void
    {
        $this->entityManager()->clear();
        $this->useToken(['entries:write']);
        $action = self::getContainer()->get(SaveEntryAction::class);
        self::assertInstanceOf(SaveEntryAction::class, $action);
        $entry = $this->entityManager()->find(Entry::class, $id);
        self::assertInstanceOf(Entry::class, $entry);
        $response = $action(new EntrySaveDto(
            id: $id,
            date: $entry->getDay()->format('Y-m-d'),
            start: $entry->getStart()->format('H:i'),
            end: $entry->getEnd()->format('H:i'),
            ticket: $entry->getTicket(),
            description: $entry->getDescription(),
            project_id: $entry->getProjectId(),
            customer_id: $entry->getCustomerId(),
            activity_id: $entry->getActivityId(),
            source: $source->value,
            estimated: false,
        ), $this->tokenUser());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @return list<mixed> the entry that each of these points to
     */
    private function linksOf(int ...$ids): array
    {
        return array_map(fn (int $id): mixed => $this->storedRow($id)['paired_entry_id'], array_values($ids));
    }

    /**
     * @param array<string, int> $unit
     *
     * @return array<int, mixed> "ruleOwned" of each entry of the unit in the list of the worklog page
     */
    private function listedOwners(array $unit): array
    {
        $this->entityManager()->clear();
        $this->logInSession('unittest');
        $this->client->request('GET', '/getData/days/3');
        $this->assertStatusCode(200);
        /** @var list<array{entry: array{id: int, ruleOwned: mixed}}> $rows */
        $rows = json_decode((string) $this->client->getResponse()->getContent(), true);
        $owners = array_column(array_column($rows, 'entry'), 'ruleOwned', 'id');

        return array_combine($unit, array_map(static fn (int $id): mixed => $owners[$id], $unit));
    }

    private function tokenUser(): User
    {
        $user = self::getContainer()->get(UserRepository::class)->find(1);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function isOwnedByRule(int $id): bool
    {
        $row = $this->storedRow($id);

        return is_numeric($row['rule_version']) && $row['rule_version'] === $row['version'];
    }

    /**
     * @param list<string> $columns
     *
     * @return array<string, mixed>
     */
    private function valuesOf(int $id, array $columns): array
    {
        $values = [];
        foreach ($columns as $column) {
            $values[$column] = $this->storedRow($id)[$column];
        }

        return $values;
    }
}
