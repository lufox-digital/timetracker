<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Controller\Tracking\DeleteEntryAction;
use App\Entity\Entry;
use App\Enum\EntryClass;
use App\Event\EntryEvent;
use App\Mcp\Tool\DeleteEntryTool;
use App\Service\AgentBooking\AgentUnits;
use App\Service\AgentBooking\BookingTransaction;
use App\Service\Tracking\DayClassService;
use App\Service\Tracking\DeferredEntryEvents;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Traits\BooksAgentWork;
use Tests\Traits\SavesTrackingEntries;

use function array_column;
use function array_replace;
use function array_values;
use function json_decode;

/**
 * Deleting an entry of a unit (ADR-031): what goes with it, and what the human entry holds after it.
 *
 * @internal
 */
#[CoversClass(DeleteEntryAction::class)]
#[CoversClass(DeleteEntryTool::class)]
#[CoversClass(AgentUnits::class)]
final class DeleteEntryOfAUnitTest extends AbstractWebTestCase
{
    use BooksAgentWork;
    use SavesTrackingEntries;

    private int $lastFixtureId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setBookingRule();
        $lastId = $this->database()->fetchOne('SELECT MAX(id) FROM entries');
        self::assertIsInt($lastId);
        $this->lastFixtureId = $lastId;
    }

    protected function tearDown(): void
    {
        $this->forgetAgentWork();

        parent::tearDown();
    }

    public function testDeletingTheHumanEntryDeletesEveryAgentEntryAndTheWorklog(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->book(['start' => '10:05']);
        $second = $this->book(['start' => '10:15']);
        $third = $this->book(['start' => '10:25']);
        $other = $this->book(['start' => '10:35', 'ticket' => 'SA-2']);
        self::assertCount(2, $jira->worklogs());

        $answer = $this->delete($first['human']);

        self::assertSame(['success' => true, 'deleted' => [$first['human'], $first['agent'], $second['agent'], $third['agent']]], $answer);
        self::assertSame([$other['agent'], $other['human']], $this->storedIds());
        self::assertSame(['SA-2'], array_column($jira->worklogs(), 'issue'));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function switchProvider(): iterable
    {
        yield 'the rule is on' => [['AGENT_BOOKING_RULE' => 'on']];
        yield 'the rule is off' => [[]];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('switchProvider')]
    public function testDeletingAnAgentEntryCalculatesTheHumanEntryAgain(array $settings): void
    {
        $this->setBookingRule($settings);
        $unit = $this->storeUnit();

        $answer = $this->delete($unit['first']);

        self::assertSame(['success' => true, 'deleted' => [$unit['first']], 'recalculated' => ['id' => $unit['human'], 'human_minutes' => 7]], $answer);
        self::assertSame([$unit['human'], $unit['second']], $this->storedIds());
        $human = $this->storedRow($unit['human']);
        self::assertSame(['10:30:00', '10:37:00', 7, 'two', 2], [$human['start'], $human['end'], $human['duration'], $human['description'], $human['activity_id']]);
        self::assertSame([$unit['second'], '{"prompts":5}', 1], [$human['paired_entry_id'], $human['touchpoints'], $human['estimated']]);
        self::assertSame([3, 3], [$human['version'], $human['rule_version']], 'the rule still owns it');
        self::assertSame($unit['human'], $this->storedRow($unit['second'])['paired_entry_id']);
    }

    public function testTheDayIsDrawnWithTheNewTimes(): void
    {
        $unit = $this->storeUnit();
        $between = $this->insertEntry(['day' => self::TODAY, 'user_id' => 1, 'customer_id' => 1, 'project_id' => 1, 'activity_id' => 1, 'ticket' => '', 'description' => 'plain', 'class' => 1, 'start' => '10:10:00', 'end' => '10:20:00', 'duration' => 10]);

        $this->delete($unit['first']);

        self::assertSame([EntryClass::DAYBREAK->value, EntryClass::PAUSE->value], [$this->storedRow($between)['class'], $this->storedRow($unit['human'])['class']]);
    }

    public function testAnEntryThatGoesWhileTheRequestWaitsIsNotFound(): void
    {
        $unit = $this->storeUnit();
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        self::getContainer()->set(BookingTransaction::class, new class($doctrine, $this->database(), $unit['first']) extends BookingTransaction {
            public function __construct(ManagerRegistry $managerRegistry, private readonly Connection $connection, private readonly int $id)
            {
                parent::__construct($managerRegistry, new DeferredEntryEvents(), 0);
            }

            public function run(int $userId, callable $book): mixed
            {
                $this->connection->delete('entries', ['id' => $this->id]);

                return parent::run($userId, $book);
            }
        });

        $this->delete($unit['first'], 404);

        self::assertSame([$unit['human'], $unit['second']], $this->storedIds());
    }

    public function testTheWorklogFollowsTheHumanEntry(): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $first = $this->book(['start' => '10:05', 'agentWalltimeMinutes' => 100, 'description' => 'one']);
        $second = $this->book(['start' => '10:15', 'agentWalltimeMinutes' => 80, 'description' => 'two']);
        self::assertSame([18 * 60], array_column($jira->worklogs(), 'timeSpentSeconds'));

        $this->delete($first['agent']);
        $worklogs = array_values($jira->worklogs());
        self::assertCount(1, $worklogs);
        self::assertSame(8 * 60, $worklogs[0]['timeSpentSeconds']);
        self::assertStringEndsWith('two', $worklogs[0]['comment']);
        self::assertStringNotContainsString('one', $worklogs[0]['comment']);

        $this->delete($second['agent']);
        self::assertSame([], $jira->worklogs());
        self::assertSame([], $this->storedIds());
    }

    public function testAnAgentEntryThatIsNotTheFirstLeavesTheLinkAlone(): void
    {
        $unit = $this->storeUnit();

        $this->delete($unit['second']);

        $human = $this->storedRow($unit['human']);
        self::assertSame([$unit['first'], 5, 'one', 1], [$human['paired_entry_id'], $human['duration'], $human['description'], $human['activity_id']]);
    }

    public function testTheLastAgentEntryTakesAHumanEntryOfTheRuleAlong(): void
    {
        $booking = $this->book([]);

        $answer = $this->delete($booking['agent']);

        self::assertSame(['success' => true, 'deleted' => [$booking['agent'], $booking['human']]], $answer);
        self::assertSame([], $this->storedIds());
    }

    public function testAHumanEntryAPersonChangedStaysAsItIs(): void
    {
        $unit = $this->storeUnit(['version' => 3]);
        $before = $this->contentOf($unit['human']);

        self::assertSame(['success' => true, 'deleted' => [$unit['first']]], $this->delete($unit['first']));
        self::assertSame(array_replace($before, ['paired_entry_id' => $unit['second']]), $this->contentOf($unit['human']), 'only its link moved to the agent entry that is left');

        self::assertSame(['success' => true, 'deleted' => [$unit['second']]], $this->delete($unit['second']));
        self::assertSame([$unit['human']], $this->storedIds());
        self::assertSame(array_replace($before, ['paired_entry_id' => null]), $this->contentOf($unit['human']), 'it lost its link');
    }

    /** The rule changes no entry of a day before yesterday; the last agent entry still takes it along. */
    public function testAHumanEntryOfAnOldDayKeepsItsMinutes(): void
    {
        $unit = $this->storeUnit(['day' => '2023-10-22']);

        self::assertSame(['success' => true, 'deleted' => [$unit['first']]], $this->delete($unit['first']));
        self::assertSame([11, 'one; two', $unit['second']], [$this->storedRow($unit['human'])['duration'], $this->storedRow($unit['human'])['description'], $this->storedRow($unit['human'])['paired_entry_id']]);

        self::assertSame(['success' => true, 'deleted' => [$unit['second'], $unit['human']]], $this->delete($unit['second']));
    }

    public function testAHumanEntryWithAParkedWorklogKeepsItsMinutes(): void
    {
        $unit = $this->storeUnit();
        $this->database()->insert('worklog_sync_state', [
            'entry_id' => $unit['human'], 'ticket_system_id' => 1, 'status' => 'conflict',
            'base_payload' => '{}', 'base_updated_at' => '', 'last_synced_at' => '2023-10-24 12:00:00',
        ]);

        self::assertSame(['success' => true, 'deleted' => [$unit['first']]], $this->delete($unit['first']));
        self::assertSame(11, $this->storedRow($unit['human'])['duration']);
    }

    /**
     * @return iterable<string, array{'human'|'first'}>
     */
    public static function halfProvider(): iterable
    {
        yield 'the human entry' => ['human'];
        yield 'the agent entry' => ['first'];
    }

    /**
     * @param 'human'|'first' $half
     */
    #[DataProvider('halfProvider')]
    public function testAnOrdinaryPairGoesTogether(string $half): void
    {
        $unit = $this->storeUnit(['rule_version' => null]);
        $this->database()->delete('entries', ['id' => $unit['second']]);

        $answer = $this->delete($unit[$half]);

        self::assertSame(['success' => true, 'deleted' => [$unit[$half], $unit['human' === $half ? 'first' : 'human']]], $answer);
        self::assertSame([], $this->storedIds());
    }

    /** The minutes cannot be calculated, so nothing is deleted. */
    public function testAWrongSettingRefusesTheDeletionThatNeedsIt(): void
    {
        $this->setBookingRule(['AGENT_BOOKING_PERCENT' => '0']);
        $unit = $this->storeUnit();

        $answer = $this->delete($unit['first'], 422);

        self::assertIsString($answer['message'] ?? null);
        self::assertStringContainsString('AGENT_BOOKING_PERCENT', $answer['message']);
        self::assertSame([$unit['human'], $unit['first'], $unit['second']], $this->storedIds());
        self::assertSame([11, $unit['first']], [$this->storedRow($unit['human'])['duration'], $this->storedRow($unit['human'])['paired_entry_id']]);
        self::assertSame($unit['human'], $this->storedRow($unit['first'])['paired_entry_id']);

        self::assertSame(['success' => true, 'deleted' => [$unit['human'], $unit['first'], $unit['second']]], $this->delete($unit['human']), 'this one needs no minutes');
    }

    public function testNobodyDeletesTheUnitOfAnotherPerson(): void
    {
        $unit = $this->storeUnit();

        foreach ($unit as $id) {
            $this->delete($id, 403, 'developer');
        }

        self::assertSame([$unit['human'], $unit['first'], $unit['second']], $this->storedIds());
    }

    /** One entry of the unit belongs to somebody else: the whole deletion is refused. */
    public function testEveryEntryThatGoesIsChecked(): void
    {
        $unit = $this->storeUnit(['user_id' => 2]);
        $this->database()->executeStatement('UPDATE entries SET user_id = 1 WHERE id = ?', [$unit['second']]);

        $this->delete($unit['human'], 403, 'developer');

        self::assertSame([$unit['human'], $unit['first'], $unit['second']], $this->storedIds());
        self::assertSame(2, $this->storedRow($unit['human'])['rule_version'], 'nothing of the unit changed');
    }

    public function testAnAdministratorDeletesForTheOwner(): void
    {
        $unit = $this->storeUnit(['user_id' => 2]);

        $answer = $this->delete($unit['first']);

        self::assertSame(['id' => $unit['human'], 'human_minutes' => 7], $answer['recalculated'] ?? null);
        self::assertSame(2, $this->storedRow($unit['human'])['user_id']);
    }

    public function testTheToolNamesTheHumanEntryAndItsNewMinutes(): void
    {
        $unit = $this->storeUnit();
        $this->useToken(['entries:write']);
        $tool = self::getContainer()->get(DeleteEntryTool::class);
        self::assertInstanceOf(DeleteEntryTool::class, $tool);

        self::assertSame(['success' => true, 'deleted' => [$unit['first']], 'recalculated' => ['id' => $unit['human'], 'human_minutes' => 7]], $tool->deleteEntry($unit['first']));
        self::assertSame(['success' => true, 'deleted' => [$unit['second'], $unit['human']]], $tool->deleteEntry($unit['second']));
    }

    /** The worklog is deleted outside the lock, and no booking joins the entry meanwhile. */
    public function testNoBookingJoinsAnEntryThatIsBeingDeleted(): void
    {
        $unit = $this->storeUnit();
        $joinable = [];
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(EntryEvent::DELETED, function () use ($unit, &$joinable): void {
            $joinable[] = $this->database()->fetchOne('SELECT COUNT(*) FROM entries WHERE id = ? AND rule_version = version', [$unit['human']]);
        });

        $this->delete($unit['human']);

        self::assertSame([0, 0, 0], $joinable);
    }

    public function testADeletionWaitsForARunningBookingOfThePersonAndGivesUp(): void
    {
        $unit = $this->storeUnit();

        $this->whileAnotherBookingRuns(1, function () use ($unit): void {
            $answer = $this->delete($unit['first'], 409);
            self::assertIsString($answer['message'] ?? null);
        });

        self::assertSame([$unit['human'], $unit['first'], $unit['second']], $this->storedIds());
        self::assertSame(11, $this->storedRow($unit['human'])['duration']);
        $this->delete($unit['first']);
    }

    /** A sync removes the human entry alone, because its worklog is gone. */
    public function testAgentEntriesWithoutAHumanEntryCountForNoLaterBooking(): void
    {
        $unit = $this->storeUnit();
        $manager = $this->entityManager();
        $human = $manager->find(Entry::class, $unit['human']);
        self::assertInstanceOf(Entry::class, $human);

        $manager->remove($human);
        $manager->flush();
        self::getContainer()->get(DayClassService::class)->recalculate(1, self::TODAY);

        self::assertSame([$unit['first'], $unit['second']], $this->storedIds());
        self::assertSame([null, null], [$this->storedRow($unit['first'])['paired_entry_id'], $this->storedRow($unit['second'])['paired_entry_id']]);
        $next = $this->book(['start' => '10:40', 'agentWalltimeMinutes' => 60]);
        self::assertNull($next['rule']['joined_with']);
        self::assertSame(6, $next['rule']['human_minutes']);
        self::assertSame(['success' => true, 'deleted' => [$unit['first']]], $this->delete($unit['first']));
    }

    /**
     * @return array<mixed> the answer
     */
    private function delete(int $id, int $status = 200, string $username = 'unittest'): array
    {
        $this->entityManager()->clear();
        $this->logInSession($username);
        $this->client->request(Request::METHOD_POST, '/tracking/delete', ['id' => $id], [], ['HTTP_ACCEPT' => 'application/json']);
        $this->assertStatusCode($status);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($answer);

        return $answer;
    }

    /**
     * @return list<mixed> the ids of the entries the test wrote
     */
    private function storedIds(): array
    {
        return $this->database()->fetchFirstColumn('SELECT id FROM entries WHERE id > ? ORDER BY id', [$this->lastFixtureId]);
    }
}
