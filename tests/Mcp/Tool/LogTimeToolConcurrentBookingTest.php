<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Mcp\Tool;

use App\Mcp\Tool\LogTimeTool;
use Doctrine\DBAL\Connection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\AbstractWebTestCase;
use Tests\Fixtures\Jira\FileJira;

use function array_column;
use function array_filter;
use function array_key_first;
use function array_values;
use function bin2hex;
use function count;
use function dirname;
use function explode;
use function glob;
use function json_decode;
use function json_encode;
use function max;
use function min;
use function mkdir;
use function random_bytes;
use function rmdir;
use function str_contains;
use function sys_get_temp_dir;
use function touch;
use function trim;
use function unlink;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Two bookings of one person on one ticket at the same moment (ADR-031), each in its own PHP
 * process. The rows have to be committed for that, so the test cleans up itself.
 *
 * @internal
 */
#[CoversClass(LogTimeTool::class)]
final class LogTimeToolConcurrentBookingTest extends AbstractWebTestCase
{
    /** A fixture user without entries. */
    private const int USER = 5;

    private const string USERNAME = 'noContract';

    #[Override]
    protected bool $useTransactions = false;

    private string $directory = '';

    /** @var array<string, mixed> */
    private array $project = [];

    /** @var array<string, mixed> */
    private array $ticketSystem = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/agent-booking-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->project = $this->row('SELECT * FROM projects WHERE id = 1');
        $this->ticketSystem = $this->row('SELECT * FROM ticket_systems WHERE id = 1');
        $this->database()->executeStatement("UPDATE ticket_systems SET type = 'JIRA', book_time = 1 WHERE id = 1");
        $this->database()->executeStatement('UPDATE projects SET ticket_system = 1 WHERE id = 1');
    }

    protected function tearDown(): void
    {
        $connection = $this->database();
        $connection->executeStatement('DELETE FROM worklog_create_attempts WHERE entry_ref IN (SELECT id FROM entries WHERE user_id = ?)', [self::USER]);
        $connection->executeStatement('DELETE FROM entries WHERE user_id = ?', [self::USER]);
        $connection->update('projects', $this->project, ['id' => 1]);
        $connection->update('ticket_systems', $this->ticketSystem, ['id' => 1]);
        foreach ((array) glob($this->directory . '/*') as $file) {
            unlink((string) $file);
        }

        rmdir($this->directory);

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function jiraDelayProvider(): iterable
    {
        yield 'the second request gives up waiting for the one that sends' => [3000];
        yield 'the second request sends after the first one' => [300];
    }

    #[DataProvider('jiraDelayProvider')]
    public function testTwoBookingsAtTheSameMomentGiveOneHumanEntryAndOneWorklog(int $createDelay): void
    {
        $answers = $this->bookTogether($createDelay, [
            'first' => ['09:05', 40],
            'second' => ['09:20', 50],
        ]);

        $entries = $this->database()->fetchAllAssociative('SELECT id, source, start, duration, estimated, paired_entry_id, worklog_id FROM entries WHERE user_id = ? ORDER BY id', [self::USER]);
        $seen = json_encode(['entries' => $entries, 'answers' => $answers, 'jira' => $this->jira()->requests()], JSON_THROW_ON_ERROR);
        $humans = array_values(array_filter($entries, static fn (array $entry): bool => 'human' === $entry['source']));
        $agents = array_values(array_filter($entries, static fn (array $entry): bool => 'agent' === $entry['source']));
        self::assertCount(1, $humans, 'one human entry: ' . $seen);
        self::assertCount(2, $agents, 'two agent entries: ' . $seen);
        self::assertSame([$humans[0]['id'], $humans[0]['id']], array_column($agents, 'paired_entry_id'), 'both agent entries point to the human one');
        self::assertSame($agents[0]['id'], $humans[0]['paired_entry_id'], 'the human entry points to its first agent entry');
        // 10 percent of 40 + 50 minutes; each booking alone gives the minimum of 5.
        self::assertSame(9, $humans[0]['duration'], $seen);
        self::assertSame('09:05:00', $humans[0]['start']);

        $worklogs = $this->jira()->worklogs();
        self::assertCount(1, $worklogs, 'one worklog: ' . $seen);
        self::assertSame($humans[0]['worklog_id'], array_key_first($worklogs));
        self::assertSame(9 * 60, $worklogs[array_key_first($worklogs)]['timeSpentSeconds'], 'the worklog has the final minutes: ' . $seen);
        self::assertStringContainsString('work of first', $worklogs[array_key_first($worklogs)]['comment']);
        self::assertStringContainsString('work of second', $worklogs[array_key_first($worklogs)]['comment']);
        self::assertSame(['in_sync'], $this->database()->fetchFirstColumn('SELECT status FROM worklog_sync_state WHERE entry_id = ?', [$humans[0]['id']]), 'no parked conflict');
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM worklog_create_attempts WHERE entry_ref = ?', [$humans[0]['id']]));

        // Without an overlap the two requests would prove nothing.
        self::assertLessThan(
            min($answers['first']['ended'], $answers['second']['ended']),
            max($answers['first']['began'], $answers['second']['began']),
            'both requests ran at the same time',
        );
    }

    /**
     * Starts one process per booking and lets all of them book at once.
     *
     * @param array{first: array{string, int}, second: array{string, int}} $bookings start and agent minutes
     *
     * @return array<string, array{began: float, ended: float, rule: mixed}> when each ran and what the rule answered
     */
    private function bookTogether(int $createDelay, array $bookings): array
    {
        $processes = [];
        foreach ($bookings as $name => [$start, $minutes]) {
            $processes[$name] = new Process(
                [PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/AgentBooking/log_time_request.php', $this->directory, $name, 'first' === $name ? 'second' : 'first', self::USERNAME, (string) $createDelay, $start, (string) $minutes],
                env: ['AGENT_BOOKING_RULE' => 'on', 'AGENT_BOOKING_PERCENT' => '10', 'AGENT_BOOKING_MINIMUM' => '5', 'AGENT_BOOKING_WINDOW' => '60'],
                timeout: 120,
            );
            $processes[$name]->start();
        }

        try {
            foreach ($processes as $process) {
                $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'ready'));
            }

            touch($this->directory . '/go');

            $answers = [];
            foreach ($processes as $name => $process) {
                $process->wait();
                $lines = explode("\n", trim($process->getOutput()));
                $answer = json_decode($lines[count($lines) - 1], true);
                self::assertIsArray($answer, $process->getOutput() . $process->getErrorOutput());
                self::assertIsFloat($answer['began'] ?? null);
                self::assertIsFloat($answer['ended'] ?? null);
                $answers[$name] = ['began' => $answer['began'], 'ended' => $answer['ended'], 'rule' => $answer['rule'] ?? null];
            }

            return $answers;
        } finally {
            foreach ($processes as $process) {
                $process->stop(0);
            }
        }
    }

    private function jira(): FileJira
    {
        return new FileJira($this->directory . '/jira.json');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $sql): array
    {
        $row = $this->database()->fetchAssociative($sql);
        self::assertIsArray($row);

        return $row;
    }

    private function database(): Connection
    {
        self::assertInstanceOf(Connection::class, $this->connection);

        return $this->connection;
    }
}
