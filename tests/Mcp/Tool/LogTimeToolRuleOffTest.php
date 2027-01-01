<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Mcp\Tool;

use App\Mcp\Tool\LogTimeTool;
use Doctrine\DBAL\Connection;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AbstractWebTestCase;
use Tests\Traits\ActsAsApiTokenUser;
use Tests\Traits\SetsTheBookingRule;

use function array_column;
use function array_keys;
use function array_map;
use function array_replace;
use function is_int;

/**
 * log_time while the booking rule is off (ADR-031): each call writes a pair of its own with the
 * minutes the agent sent. The complete rows and the answer are pinned.
 *
 * @internal
 */
#[CoversClass(LogTimeTool::class)]
final class LogTimeToolRuleOffTest extends AbstractWebTestCase
{
    use ActsAsApiTokenUser;
    use SetsTheBookingRule;

    protected function tearDown(): void
    {
        $this->restoreEnvironmentVariables();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function settingsProvider(): iterable
    {
        yield 'no variable is set' => [[]];
        yield 'switched off, with other settings that are wrong' => [['AGENT_BOOKING_RULE' => 'off', 'AGENT_BOOKING_PERCENT' => 'much', 'AGENT_BOOKING_WINDOW' => '0']];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('settingsProvider')]
    public function testEachCallWritesItsOwnPair(array $settings): void
    {
        $this->setBookingRule($settings);
        $this->useToken(['entries:write', 'reporting:read']);

        $first = $this->tool()->logTime(project: '1', activity: '1', ticket: 'SA-1', start: '10:05', date: '2023-10-24', description: 'one', agentWalltimeMinutes: 40, humanMinutes: 12, touchpoints: ['prompts' => 3]);
        [$agent, $human] = $this->idsOf($first);

        self::assertSame(['agent', 'human', 'ticket_info', 'day', 'balance'], array_keys($first));
        self::assertSame(['result' => $this->body($agent, '10:45', '00:40', 40, 1)], $first['agent']);
        self::assertSame(['result' => $this->body($human, '10:17', '00:12', 12, 2)], $first['human']);
        self::assertIsArray($first['day']);
        self::assertSame([37, 40], [$first['day']['human_minutes'], $first['day']['agent_minutes']]);
        self::assertIsArray($first['day']['entries']);
        self::assertSame([
            'id' => $human, 'date' => '24/10/2023', 'start' => '10:05', 'end' => '10:17', 'user' => 1, 'customer' => 1, 'project' => 1, 'activity' => 1,
            'description' => 'one', 'ticket' => 'SA-1', 'duration' => '00:12', 'durationMinutes' => 12, 'class' => 2, 'worklog' => null, 'extTicket' => null,
            'source' => 'human', 'estimated' => true, 'pairedEntry' => $agent, 'version' => 1, 'ruleOwned' => null,
        ], $first['day']['entries'][0]);
        self::assertSame([
            $this->row($agent, ['end' => '10:45:00', 'duration' => 40, 'class' => 1, 'source' => 'agent', 'estimated' => 0, 'touchpoints' => null, 'paired_entry_id' => $human]),
            $this->row($human, ['end' => '10:17:00', 'duration' => 12, 'class' => 2, 'source' => 'human', 'estimated' => 1, 'touchpoints' => '{"prompts":3}', 'paired_entry_id' => $agent]),
        ], $this->storedRows([$agent, $human]));

        $second = $this->tool()->logTime(project: '1', activity: '1', ticket: 'SA-1', start: '10:05', date: '2023-10-24', description: 'one', agentWalltimeMinutes: 40, humanMinutes: 12, touchpoints: ['prompts' => 3]);
        [$secondAgent, $secondHuman] = $this->idsOf($second);
        self::assertNotContains($secondHuman, [$agent, $human]);
        self::assertSame([$secondHuman, $secondAgent], array_column($this->storedRows([$secondAgent, $secondHuman]), 'paired_entry_id'));
    }

    public function testTheStartOfBothEntriesIsCalculatedFromTheEnd(): void
    {
        $this->setBookingRule([]);
        $this->useToken(['entries:write', 'reporting:read']);

        $ids = $this->idsOf($this->tool()->logTime(project: '1', activity: '1', end: '10:45', date: '2023-10-24', agentWalltimeMinutes: 40, humanMinutes: 12));

        self::assertSame([['10:05:00', '10:45:00'], ['10:05:00', '10:17:00']], array_map(static fn (array $row): array => [$row['start'], $row['end']], $this->storedRows($ids)));
    }

    /** As before: 09:00 for a booking without any time. */
    public function testWithoutAnyTimeTheStartStaysTheDefault(): void
    {
        $this->setBookingRule([]);
        $this->useToken(['entries:write', 'reporting:read']);

        $ids = $this->idsOf($this->tool()->logTime(project: '1', activity: '1', date: '2023-10-24', agentWalltimeMinutes: 40, humanMinutes: 12));

        self::assertSame(['09:00:00', '09:00:00'], array_column($this->storedRows($ids), 'start'));
    }

    public function testHumanMinutesStayRequired(): void
    {
        $this->setBookingRule([]);
        $this->useToken(['entries:write', 'reporting:read']);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessageIsOrContains('Provide humanMinutes (a positive delegated human-effort estimate) together with agentWalltimeMinutes.');

        $this->tool()->logTime(project: '1', activity: '1', start: '10:05', date: '2023-10-24', agentWalltimeMinutes: 40);
    }

    /**
     * @return array<string, int|string>
     */
    private function body(int $id, string $end, string $duration, int $minutes, int $class): array
    {
        return [
            'id' => $id, 'date' => '24/10/2023', 'start' => '10:05', 'end' => $end, 'user' => 1, 'customer' => 1, 'project' => 1, 'activity' => 1,
            'duration' => $duration, 'durationMinutes' => $minutes, 'class' => $class, 'version' => 1, 'description' => 'one', 'ticket' => 'SA-1',
        ];
    }

    /**
     * @param array<string, int|string|null> $own the values in which the two rows of a pair differ
     *
     * @return array<string, int|string|null> the row in the order of the table's columns
     */
    private function row(int $id, array $own): array
    {
        return array_replace([
            'id' => $id, 'day' => '2023-10-24', 'start' => '10:05:00', 'end' => '', 'customer_id' => 1, 'project_id' => 1, 'activity_id' => 1,
            'ticket' => 'SA-1', 'worklog_id' => null, 'description' => 'one', 'duration' => 0, 'user_id' => 1, 'class' => 0, 'synced_to_ticketsystem' => 0,
            'internal_jira_ticket_original_key' => null, 'source' => '', 'logged_by_id' => 1, 'estimated' => 0, 'responsible_user_id' => 1,
            'touchpoints' => null, 'paired_entry_id' => null, 'version' => 1, 'rule_version' => null,
        ], $own);
    }

    /**
     * @param array<mixed> $answer
     *
     * @return array{int, int} the ids of the agent and the human entry
     */
    private function idsOf(array $answer): array
    {
        $ids = [];
        foreach (['agent', 'human'] as $half) {
            self::assertIsArray($answer[$half]);
            self::assertIsArray($answer[$half]['result']);
            $id = $answer[$half]['result']['id'];
            self::assertTrue(is_int($id));
            $ids[] = $id;
        }

        return [$ids[0], $ids[1]];
    }

    /**
     * @param array{int, int} $ids
     *
     * @return list<array<string, mixed>>
     */
    private function storedRows(array $ids): array
    {
        self::assertInstanceOf(Connection::class, $this->connection);

        return $this->connection->fetchAllAssociative('SELECT * FROM entries WHERE id IN (?, ?) ORDER BY id', $ids);
    }

    private function tool(): LogTimeTool
    {
        $tool = self::getContainer()->get(LogTimeTool::class);
        self::assertInstanceOf(LogTimeTool::class, $tool);

        return $tool;
    }
}
