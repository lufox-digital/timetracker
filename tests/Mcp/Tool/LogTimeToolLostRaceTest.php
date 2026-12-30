<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Mcp\Tool;

use App\Entity\Entry;
use App\Enum\EntrySource;
use App\Event\EntryEvent;
use App\Mcp\Tool\LogTimeTool;
use App\Mcp\Tool\UpdateEntryTool;
use App\Service\AgentBooking\BookingTransaction;
use App\Service\AgentBooking\HumanShareCalculator;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\OptimisticLockException;
use Exception;
use Mcp\Exception\ToolCallException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Process\Process;
use Tests\AbstractWebTestCase;
use Tests\Traits\BooksAgentWork;

use function array_column;
use function count;
use function dirname;
use function spl_object_id;
use function str_contains;
use function trim;

use const PHP_BINARY;

/**
 * A booking under the rule meets another writer of its human entry (ADR-031) and runs its whole
 * transaction again. The other writer has its own connection, so the test cleans up itself.
 *
 * @internal
 */
#[CoversClass(BookingTransaction::class)]
#[CoversClass(HumanShareCalculator::class)]
#[CoversClass(LogTimeTool::class)]
final class LogTimeToolLostRaceTest extends AbstractWebTestCase
{
    use BooksAgentWork;

    /** A fixture user without entries. */
    private const int USER = 5;

    private const string USERNAME = 'noContract';

    /**
     * The other writer locks the human entry and, once the booking waits for it, the person. It has
     * changed more rows than the booking, so MariaDB ends the booking and not this transaction.
     */
    private const string OTHER_WRITER = <<<'PHP'
        require $argv[1];
        $connection = Doctrine\DBAL\DriverManager::getConnection(new Doctrine\DBAL\Tools\DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql'])->parse($argv[2]));
        $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 20');
        $connection->beginTransaction();
        for ($row = 0; $row < 300; ++$row) {
            $connection->insert('presets', ['name' => 'other writer', 'description' => '']);
        }
        $connection->fetchOne('SELECT id FROM entries WHERE id = ? FOR UPDATE', [(int) $argv[3]]);
        echo "locked\n";
        $waited = 0;
        while (0 === (int) $connection->fetchOne("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ? AND INFO LIKE '%FROM entries%FOR UPDATE%'", [(int) $argv[4]])) {
            if (++$waited > 1000) {
                echo "the booking never waited for the entry\n";
                break;
            }
            usleep(10000);
        }
        $connection->fetchOne('SELECT id FROM users WHERE id = ? FOR UPDATE', [(int) $argv[5]]);
        $connection->rollBack();
        echo 'done';
        PHP;

    #[Override]
    protected bool $useTransactions = false;

    private int $attempts = 0;

    private int $events = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setBookingRule();
        $this->entityManager()->getEventManager()->addEventListener(Events::prePersist, new readonly class(function (): void {
            ++$this->attempts;
        }) {
            public function __construct(private Closure $count)
            {
            }

            public function prePersist(PrePersistEventArgs $event): void
            {
                $entry = $event->getObject();
                if ($entry instanceof Entry && EntrySource::AGENT === $entry->getSource()) {
                    ($this->count)();
                }
            }
        });
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        foreach ([EntryEvent::CREATED, EntryEvent::UPDATED] as $name) {
            $dispatcher->addListener($name, function (): void {
                ++$this->events;
            });
        }
    }

    protected function tearDown(): void
    {
        $this->forgetAgentWork();
        $this->database()->executeStatement('DELETE FROM entries WHERE user_id = ?', [self::USER]);

        parent::tearDown();
    }

    /** A person changes the entry between the read and the write of the booking. */
    public function testAnEntryChangedDuringTheBookingStaysAndTheBookingIsWrittenOnce(): void
    {
        $first = $this->bookNow('10:05', 'one');
        $this->changeWhenRead($first['human'], "UPDATE entries SET description = 'written by a person', version = version + 1 WHERE id = ?", 1);

        $second = $this->bookNow('10:15', 'two');

        self::assertSame(2, $this->attempts, 'the transaction ran twice');
        self::assertSame(2, $this->events, 'only the entries of the second run are announced');
        self::assertNotSame($first['human'], $second['human']);
        self::assertSame([
            ['id' => $first['agent'], 'source' => 'agent', 'description' => 'one', 'paired_entry_id' => $first['human']],
            ['id' => $first['human'], 'source' => 'human', 'description' => 'written by a person', 'paired_entry_id' => $first['agent']],
            ['id' => $second['agent'], 'source' => 'agent', 'description' => 'two', 'paired_entry_id' => $second['human']],
            ['id' => $second['human'], 'source' => 'human', 'description' => 'two', 'paired_entry_id' => $second['agent']],
        ], $this->storedEntries());
    }

    /** A person takes the human entry over while the save of an agent entry calculates it again. */
    public function testAChangeOfTheHumanEntryDuringTheSaveOfAnAgentEntryStays(): void
    {
        $booking = $this->bookNow('10:05', 'one');
        $this->entityManager()->clear();
        $other = $this->otherConnection();
        $reads = 0;
        $this->onRead($booking['human'], function () use ($other, $booking, &$reads): void {
            if ($this->database()->isTransactionActive() && 1 === ++$reads) {
                $other->executeStatement("UPDATE entries SET description = 'written by a person', version = version + 1 WHERE id = ?", [$booking['human']]);
            }
        });
        $tool = self::getContainer()->get(UpdateEntryTool::class);
        self::assertInstanceOf(UpdateEntryTool::class, $tool);

        $tool->updateEntry($booking['agent'], description: 'two');

        self::assertGreaterThan(1, $reads, 'the transaction ran twice');
        self::assertSame([
            ['id' => $booking['agent'], 'source' => 'agent', 'description' => 'two', 'paired_entry_id' => $booking['human']],
            ['id' => $booking['human'], 'source' => 'human', 'description' => 'written by a person', 'paired_entry_id' => $booking['agent']],
        ], $this->storedEntries());
    }

    /** Another writer is faster each time: the booking ends, and nothing of it is stored. */
    public function testABookingGivesUpAfterThreeRunsAndStoresNothing(): void
    {
        $first = $this->bookNow('10:05', 'one');
        $this->changeWhenRead($first['human'], 'UPDATE entries SET version = version + 1, rule_version = rule_version + 1 WHERE id = ?', 5);

        try {
            $this->bookNow('10:15', 'two');
            self::fail('expected a ToolCallException');
        } catch (ToolCallException $toolCallException) {
            self::assertStringStartsWith('Nothing was booked', $toolCallException->getMessage());
        }

        self::assertSame(3, $this->attempts);
        self::assertSame(0, $this->events);
        self::assertCount(2, $this->storedEntries());
    }

    /** READ COMMITTED: after its wait for the person a booking must not read an older state. */
    public function testEachReadOfABookingSeesWhatIsStoredByThen(): void
    {
        $human = $this->bookNow('10:05', 'one')['human'];
        $other = $this->otherConnection();

        $texts = $this->transaction()->run(self::USER, function () use ($human, $other): array {
            $before = $this->database()->fetchOne('SELECT description FROM entries WHERE id = ?', [$human]);
            $other->executeStatement("UPDATE entries SET description = 'two' WHERE id = ?", [$human]);

            return [$before, $this->database()->fetchOne('SELECT description FROM entries WHERE id = ?', [$human])];
        });

        self::assertSame(['one', 'two'], $texts);
    }

    /** What the request loaded before it waited for the lock is not what a booking works with. */
    public function testABookingLoadsTheEntriesAnew(): void
    {
        $human = $this->bookNow('10:05', 'one')['human'];
        self::assertSame('one', $this->entityManager()->find(Entry::class, $human)?->getDescription());
        $this->otherConnection()->executeStatement("UPDATE entries SET description = 'two' WHERE id = ?", [$human]);

        $text = $this->transaction()->run(self::USER, function () use ($human): string {
            $entry = $this->entityManager()->find(Entry::class, $human);
            self::assertInstanceOf(Entry::class, $entry);

            return $entry->getDescription();
        });

        self::assertSame('two', $text);
    }

    /** Only the bookings of a person wait for each other: a write that names the person does not. */
    public function testAnotherWriteForThePersonDoesNotWaitForABooking(): void
    {
        $other = $this->otherConnection();
        $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        $written = $this->transaction()->run(self::USER, static fn (): int|string => $other->insert('entries', [
            'user_id' => self::USER, 'customer_id' => 1, 'project_id' => 1, 'activity_id' => 1, 'day' => '2023-10-24',
            'start' => '08:00:00', 'end' => '08:30:00', 'duration' => 30, 'ticket' => '', 'description' => 'plain', 'class' => 1,
        ]));

        self::assertSame(1, $written);
    }

    public function testABookingThatWaitsTooLongForTheOneBeforeStoresNothing(): void
    {
        $this->whileAnotherBookingRuns(self::USER, function (): void {
            try {
                $this->bookNow('10:15', 'two');
                self::fail('expected a ToolCallException');
            } catch (ToolCallException $toolCallException) {
                self::assertStringStartsWith('Nothing was booked', $toolCallException->getMessage());
            }
        });

        self::assertSame([], $this->storedEntries());
        $this->bookNow('10:15', 'two');
        self::assertCount(2, $this->storedEntries(), 'the person is free again after the booking before');
    }

    /** A change between the search for the entry and its fresh read takes the entry from the rule. */
    public function testAnEntryChangedAfterItWasFoundIsNotJoined(): void
    {
        $first = $this->bookNow('10:05', 'one');
        $manager = $this->entityManager();
        $manager->clear();
        $agentEntry = $manager->find(Entry::class, $first['agent']);
        self::assertInstanceOf(Entry::class, $agentEntry);
        $calculator = self::getContainer()->get(HumanShareCalculator::class);
        self::assertInstanceOf(HumanShareCalculator::class, $calculator);
        self::assertSame($first['human'], $calculator->forAgentEntry($agentEntry, null)->joinedWith);
        $manager->clear();
        $this->changeWhenRead($first['human'], "UPDATE entries SET description = 'written by a person', version = version + 1 WHERE id = ?", 1, 1);

        self::assertNull($calculator->forAgentEntry($agentEntry, null)->joinedWith);
        self::assertSame('written by a person', $this->storedEntries()[1]['description']);
    }

    /** A sync run parks the worklog for a decision of a person, which leaves the entry as it is. */
    public function testAnEntryParkedAfterItWasFoundIsNotJoined(): void
    {
        $first = $this->bookNow('10:05', 'one');
        $manager = $this->entityManager();
        $manager->clear();
        $agentEntry = $manager->find(Entry::class, $first['agent']);
        self::assertInstanceOf(Entry::class, $agentEntry);
        $manager->clear();
        $calculator = self::getContainer()->get(HumanShareCalculator::class);
        self::assertInstanceOf(HumanShareCalculator::class, $calculator);
        $this->changeWhenRead($first['human'], "INSERT INTO worklog_sync_state (entry_id, ticket_system_id, status, base_payload, base_updated_at, last_synced_at) VALUES (?, 1, 'conflict', '{}', '', NOW())", 1, 1);

        self::assertNull($calculator->forAgentEntry($agentEntry, null)->joinedWith);
    }

    public function testABookingEndedAsADeadlockRunsAgain(): void
    {
        $first = $this->bookNow('10:05', 'one');
        $thread = $this->database()->fetchOne('SELECT CONNECTION_ID()');
        self::assertIsInt($thread);
        $other = new Process([PHP_BINARY, '-r', self::OTHER_WRITER, '--', dirname(__DIR__, 3) . '/vendor/autoload.php', $this->databaseUrl(), (string) $first['human'], (string) $thread, (string) self::USER], timeout: 60);

        try {
            $other->start();
            $other->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'locked'));
            $second = $this->bookNow('10:15', 'two');
            $other->wait();
        } finally {
            $other->stop(0);
        }

        self::assertSame("locked\ndone", trim($other->getOutput() . $other->getErrorOutput()), 'the other writer');
        self::assertSame(2, $this->attempts, 'the transaction ran twice');
        self::assertSame(0, $this->database()->getTransactionNestingLevel());
        self::assertSame($first['human'], $second['human']);
        self::assertSame(['one', 'one; two', 'two'], array_column($this->storedEntries(), 'description'));
    }

    /** The caller can go on with other bookings, so the connection must not count a transaction that is gone. */
    public function testTheLastDeadlockLeavesNoTransactionBehind(): void
    {
        $runs = 0;
        try {
            $this->transaction()->run(self::USER, function () use (&$runs): void {
                ++$runs;
                $this->entityManager()->wrapInTransaction(static function (EntityManagerInterface $entityManager): never {
                    // The server ends the whole transaction of the victim, not only the savepoint.
                    $entityManager->getConnection()->executeStatement('ROLLBACK');

                    throw new OptimisticLockException('Another writer was faster.', null);
                });
            });
        } catch (Exception $exception) {
            self::assertTrue(BookingTransaction::isLostRace($exception), $exception->getMessage());
        }

        self::assertSame(3, $runs);
        self::assertSame(0, $this->database()->getTransactionNestingLevel());
    }

    /**
     * Lets another connection change the entry right after a read of it. A booking reads it twice:
     * for the day classes, and afresh to change it.
     *
     * @param int $times in how many runs of the booking
     */
    private function changeWhenRead(int $id, string $sql, int $times, int $afterRead = 2): void
    {
        $other = $this->otherConnection();
        $reads = [];
        $this->onRead($id, static function (Entry $entry) use ($other, $id, $sql, $times, $afterRead, &$reads): void {
            $run = spl_object_id($entry);
            $reads[$run] = ($reads[$run] ?? 0) + 1;
            if ($afterRead === $reads[$run] && count($reads) <= $times) {
                $other->executeStatement($sql, [$id]);
            }
        });
    }

    /**
     * @param Closure(Entry): void $read called after each read of the entry
     */
    private function onRead(int $id, Closure $read): void
    {
        $this->entityManager()->getEventManager()->addEventListener(Events::postLoad, new readonly class($id, $read) {
            public function __construct(private int $id, private Closure $read)
            {
            }

            public function postLoad(PostLoadEventArgs $event): void
            {
                $entry = $event->getObject();
                if ($entry instanceof Entry && $entry->getId() === $this->id) {
                    ($this->read)($entry);
                }
            }
        });
    }

    /**
     * @return array{agent: int, human: int}
     */
    private function bookNow(string $start, string $description): array
    {
        $this->attempts = 0;
        $this->events = 0;
        $booked = $this->book(['start' => $start, 'description' => $description], self::USERNAME);

        return ['agent' => $booked['agent'], 'human' => $booked['human']];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function storedEntries(): array
    {
        return $this->database()->fetchAllAssociative('SELECT id, source, description, paired_entry_id FROM entries WHERE user_id = ? ORDER BY id', [self::USER]);
    }

    private function transaction(): BookingTransaction
    {
        $transaction = self::getContainer()->get(BookingTransaction::class);
        self::assertInstanceOf(BookingTransaction::class, $transaction);

        return $transaction;
    }
}
