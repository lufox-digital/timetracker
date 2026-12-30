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
use App\Service\AgentBooking\BookingTransaction;
use App\Service\AgentBooking\HumanShareCalculator;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Process\Process;
use Tests\AbstractWebTestCase;
use Tests\Traits\ActsAsApiTokenUser;
use Tests\Traits\SetsTheBookingRule;

use function array_column;
use function count;
use function dirname;
use function is_int;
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
    use ActsAsApiTokenUser;
    use SetsTheBookingRule;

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
        $this->restoreEnvironmentVariables();
        $this->database()->executeStatement('DELETE FROM entries WHERE user_id = ?', [self::USER]);

        parent::tearDown();
    }

    /** A person changes the entry between the read and the write of the booking. */
    public function testAnEntryChangedDuringTheBookingStaysAndTheBookingIsWrittenOnce(): void
    {
        $first = $this->book('10:05', 'one');
        $this->changeWhenRead($first['human'], "UPDATE entries SET description = 'written by a person', version = version + 1 WHERE id = ?", 1);

        $second = $this->book('10:15', 'two');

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

    /** Another writer is faster each time: the booking ends, and nothing of it is stored. */
    public function testABookingGivesUpAfterThreeRunsAndStoresNothing(): void
    {
        $first = $this->book('10:05', 'one');
        $this->changeWhenRead($first['human'], 'UPDATE entries SET version = version + 1, rule_version = rule_version + 1 WHERE id = ?', 5);

        try {
            $this->book('10:15', 'two');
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
        $human = $this->book('10:05', 'one')['human'];
        $transaction = self::getContainer()->get(BookingTransaction::class);
        self::assertInstanceOf(BookingTransaction::class, $transaction);
        $other = $this->otherConnection();

        $texts = $transaction->run(self::USER, function () use ($human, $other): array {
            $before = $this->database()->fetchOne('SELECT description FROM entries WHERE id = ?', [$human]);
            $other->executeStatement("UPDATE entries SET description = 'two' WHERE id = ?", [$human]);

            return [$before, $this->database()->fetchOne('SELECT description FROM entries WHERE id = ?', [$human])];
        });

        self::assertSame(['one', 'two'], $texts);
    }

    /** A change between the search for the entry and its fresh read takes the entry from the rule. */
    public function testAnEntryChangedAfterItWasFoundIsNotJoined(): void
    {
        $first = $this->book('10:05', 'one');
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

    public function testABookingEndedAsADeadlockRunsAgain(): void
    {
        $first = $this->book('10:05', 'one');
        $thread = $this->database()->fetchOne('SELECT CONNECTION_ID()');
        self::assertIsInt($thread);
        $other = new Process([PHP_BINARY, '-r', self::OTHER_WRITER, '--', dirname(__DIR__, 3) . '/vendor/autoload.php', $this->url(), (string) $first['human'], (string) $thread, (string) self::USER], timeout: 60);

        try {
            $other->start();
            $other->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'locked'));
            $second = $this->book('10:15', 'two');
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
        $this->entityManager()->getEventManager()->addEventListener(Events::postLoad, new readonly class(static function (Entry $entry) use ($other, $id, $sql, $times, $afterRead, &$reads): void {
            if ($entry->getId() !== $id) {
                return;
            }

            $run = spl_object_id($entry);
            $reads[$run] = ($reads[$run] ?? 0) + 1;
            if ($afterRead === $reads[$run] && count($reads) <= $times) {
                $other->executeStatement($sql, [$id]);
            }
        }) {
            public function __construct(private Closure $read)
            {
            }

            public function postLoad(PostLoadEventArgs $event): void
            {
                $entry = $event->getObject();
                if ($entry instanceof Entry) {
                    ($this->read)($entry);
                }
            }
        });
    }

    /**
     * @return array{agent: int, human: int}
     */
    private function book(string $start, string $description): array
    {
        $this->entityManager()->clear();
        $this->useToken(['entries:write', 'reporting:read'], self::USERNAME);
        $this->attempts = 0;
        $this->events = 0;
        $tool = self::getContainer()->get(LogTimeTool::class);
        self::assertInstanceOf(LogTimeTool::class, $tool);
        $answer = $tool->logTime(project: '1', activity: '1', ticket: 'SA-1', start: $start, date: '2023-10-24', description: $description, agentWalltimeMinutes: 30);

        return ['agent' => $this->idIn($answer['agent']), 'human' => $this->idIn($answer['human'])];
    }

    private function idIn(mixed $body): int
    {
        self::assertIsArray($body);
        self::assertIsArray($body['result']);
        self::assertTrue(is_int($body['result']['id']));

        return $body['result']['id'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function storedEntries(): array
    {
        return $this->database()->fetchAllAssociative('SELECT id, source, description, paired_entry_id FROM entries WHERE user_id = ? ORDER BY id', [self::USER]);
    }

    /** The connection of another writer: its own session, its own transactions. */
    private function otherConnection(): Connection
    {
        return DriverManager::getConnection(new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql'])->parse($this->url()));
    }

    private function url(): string
    {
        $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
        self::assertIsString($url);

        return $url;
    }

    private function database(): Connection
    {
        self::assertInstanceOf(Connection::class, $this->connection);

        return $this->connection;
    }

    private function entityManager(): EntityManagerInterface
    {
        $manager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }
}
