<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Controller\Tracking\SaveEntryAction;
use App\Mcp\Tool\UpdateEntryTool;
use App\Service\AgentBooking\TokenLimits;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AbstractWebTestCase;
use Tests\Traits\BooksAgentWork;
use Tests\Traits\MintsApiTokens;
use Tests\Traits\SavesTrackingEntries;

use function array_map;
use function json_decode;
use function sprintf;

/**
 * What a token may not change while the booking rule is on (ADR-031), on each way it can send it.
 *
 * @internal
 */
#[CoversClass(SaveEntryAction::class)]
#[CoversClass(TokenLimits::class)]
final class SaveEntryTokenLimitsTest extends AbstractWebTestCase
{
    use BooksAgentWork;
    use MintsApiTokens;
    use SavesTrackingEntries;

    private const string UNIT_REFUSAL = 'Die Buchungsregel dieses Servers erlaubt einem Token nicht, Quelle, Schätzung, Tag oder Zeiten dieses Eintrags zu ändern; eine Person kann ihn in der Weboberfläche korrigieren.';

    private const string ESTIMATE_REFUSAL = 'Die Buchungsregel dieses Servers erlaubt nur log_time, einen geschätzten Eintrag einer Person zu schreiben; eine Person kann einen Eintrag in der Weboberfläche korrigieren.';

    /** The entries of storeUnit() as they are stored. */
    private const array STORED = [
        'human' => ['date' => self::TODAY, 'start' => '10:05', 'end' => '10:16', 'project_id' => 1, 'customer_id' => 1, 'activity_id' => 2, 'ticket' => 'SA-1', 'description' => 'one; two'],
        'first' => ['date' => self::TODAY, 'start' => '10:05', 'end' => '10:45', 'project_id' => 1, 'customer_id' => 1, 'activity_id' => 1, 'ticket' => 'SA-1', 'description' => 'one'],
        'second' => ['date' => self::TODAY, 'start' => '10:30', 'end' => '11:40', 'project_id' => 1, 'customer_id' => 1, 'activity_id' => 2, 'ticket' => 'SA-1', 'description' => 'two'],
    ];

    /** What a pull from the ticket system made of the human entry. */
    private const array WITH_SECONDS = ['start' => '10:05:59', 'end' => '10:16:00', 'duration' => 10, 'version' => 3];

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

    /**
     * @return iterable<string, array{'human'|'first'|'second', array<string, bool|string>}>
     */
    public static function limitedValueProvider(): iterable
    {
        foreach (['human' => 'agent', 'first' => 'human', 'second' => 'human'] as $entry => $source) {
            yield $entry . ': source' => [$entry, ['source' => $source]];
            yield $entry . ': estimated' => [$entry, ['estimated' => 'human' !== $entry]];
            yield $entry . ': day' => [$entry, ['date' => '2023-10-23']];
            yield $entry . ': start' => [$entry, ['start' => '10:01']];
            yield $entry . ': end' => [$entry, ['end' => '12:00']];
        }

        // The hours and minutes are the stored ones, the time between them is not.
        yield 'human: an offset' => ['human', ['start' => '10:05:00+01:00', 'end' => '10:16:00+00:00']];
        yield 'human: seconds' => ['human', ['start' => '10:05:59']];
    }

    /**
     * @param 'human'|'first'|'second'   $entry
     * @param array<string, bool|string> $change
     */
    #[DataProvider('limitedValueProvider')]
    public function testATokenCannotChangeWhatTheRuleSets(string $entry, array $change): void
    {
        $unit = $this->storeUnit();
        $before = array_map($this->storedRow(...), $unit);

        $this->saveWithToken(['id' => $unit[$entry]] + $change + self::STORED[$entry]);

        $this->assertRefused(self::UNIT_REFUSAL);
        self::assertSame($before, array_map($this->storedRow(...), $unit));
    }

    public function testTheOtherWaysOfATokenAreLimitedToo(): void
    {
        $unit = $this->storeUnit();
        $before = array_map($this->storedRow(...), $unit);

        $this->patchJsonWithToken(sprintf('/api/v2/entries/%d', $unit['human']), $this->mintToken(['entries:write']), ['durationMinutes' => 30]);
        $this->assertRefused(self::UNIT_REFUSAL);

        $this->entityManager()->clear();
        $this->useToken(['entries:write', 'reporting:read']);
        try {
            $this->updateEntryTool()->updateEntry($unit['first'], durationMinutes: 90);
            self::fail('expected a ToolCallException');
        } catch (ToolCallException $toolCallException) {
            self::assertStringContainsString('Buchungsregel', $toolCallException->getMessage());
        }

        self::assertSame($before, array_map($this->storedRow(...), $unit));
    }

    /** Seconds come from a worklog of the ticket system; a new text keeps them. */
    public function testATextForAnEntryWithSecondsIsNoChangeOfItsTimes(): void
    {
        $unit = $this->storeUnit(self::WITH_SECONDS);
        $this->useToken(['entries:write', 'reporting:read']);

        $this->updateEntryTool()->updateEntry($unit['human'], description: 'new');

        self::assertSame(['new', '10:05:59', '10:16:00', 10], $this->textAndTimesOf($unit['human']));
    }

    /** The minutes rounded down would differ from the stored ones, though the client changed no time. */
    public function testTheShownEndIsNoChangeOfTheTimes(): void
    {
        $unit = $this->storeUnit(['start' => '10:05:20', 'end' => '10:16:20', 'version' => 3]);
        $this->useToken(['entries:write', 'reporting:read']);

        $this->updateEntryTool()->updateEntry($unit['human'], description: 'new', end: '10:16');

        self::assertSame(['new', '10:05:20', '10:16:20', 11], $this->textAndTimesOf($unit['human']));
    }

    /** A save names both times, and a client that sends the hours and minutes it read sends no seconds. */
    public function testASaveWithoutTheStoredSecondsIsNoChangeOfTheTimes(): void
    {
        $unit = $this->storeUnit(self::WITH_SECONDS);

        $this->saveWithToken(['id' => $unit['human'], 'description' => 'new'] + self::STORED['human']);
        $this->assertStatusCode(200);

        self::assertSame(['new', '10:05:00', '10:16:00', 11], $this->textAndTimesOf($unit['human']));
    }

    public function testATokenCanChangeWhatTheRuleDoesNotSet(): void
    {
        $unit = $this->storeUnit();

        $this->saveWithToken(['id' => $unit['second'], 'ticket' => 'SA-2', 'activity_id' => 1, 'description' => 'new'] + self::STORED['second']);
        $this->assertStatusCode(200);

        self::assertNotSame($unit['human'], $this->storedRow($unit['second'])['paired_entry_id'], 'the ticket decides about the unit');
        self::assertSame(['one', 5], [$this->storedRow($unit['human'])['description'], $this->storedRow($unit['human'])['duration']]);
    }

    public function testAPersonChangesEverythingInTheWebUi(): void
    {
        $unit = $this->storeUnit();

        $this->logInSession('unittest');
        $this->saved(['id' => $unit['human'], 'version' => 2, 'date' => '2023-10-23', 'start' => '08:00', 'end' => '09:00'] + self::STORED['human']);

        $human = $this->storedRow($unit['human']);
        self::assertSame(['2023-10-23', 60, 0, 3, 2], [$human['day'], $human['duration'], $human['estimated'], $human['version'], $human['rule_version']]);
    }

    /**
     * @return iterable<string, array{array<string, bool|string>, bool}>
     */
    public static function newEntryProvider(): iterable
    {
        yield 'an estimated human entry' => [['source' => 'human', 'estimated' => true], true];
        yield 'an estimated entry without a source' => [['estimated' => true], true];
        yield 'a plain human entry' => [['source' => 'human'], false];
        yield 'an agent entry' => [['source' => 'agent', 'estimated' => true], false];
    }

    /**
     * @param array<string, bool|string> $attribution
     */
    #[DataProvider('newEntryProvider')]
    public function testOnlyLogTimeWritesAnEstimatedHumanEntry(array $attribution, bool $refused): void
    {
        $before = $this->database()->fetchOne('SELECT COUNT(*) FROM entries');

        $this->saveWithToken($attribution + self::STORED['first']);

        if ($refused) {
            $this->assertRefused(self::ESTIMATE_REFUSAL);
            self::assertSame($before, $this->database()->fetchOne('SELECT COUNT(*) FROM entries'));
        } else {
            $this->assertStatusCode(200);
        }
    }

    public function testATokenCannotMarkAnEntryAsAnEstimateOfAPerson(): void
    {
        $plain = $this->insertEntry(['day' => self::TODAY, 'user_id' => 1, 'customer_id' => 1, 'project_id' => 1, 'activity_id' => 1, 'ticket' => 'SA-1', 'description' => 'one', 'class' => 1, 'start' => '10:05:00', 'end' => '10:45:00', 'duration' => 40]);
        $before = $this->storedRow($plain);

        $this->saveWithToken(['id' => $plain, 'estimated' => true] + self::STORED['first']);
        $this->assertRefused(self::ESTIMATE_REFUSAL);
        self::assertSame($before, $this->storedRow($plain));

        $this->database()->executeStatement("UPDATE entries SET source = 'agent', estimated = 1 WHERE id = ?", [$plain]);
        $this->saveWithToken(['id' => $plain, 'source' => 'human'] + self::STORED['first']);
        $this->assertRefused(self::ESTIMATE_REFUSAL);
    }

    /** An ordinary pair is no unit: a token changes its estimate as before. */
    public function testAnEstimateOutsideAUnitStaysOpenToATokenThatWroteIt(): void
    {
        $unit = $this->storeUnit(['rule_version' => null]);

        $this->saveWithToken(['id' => $unit['human'], 'end' => '10:35'] + self::STORED['human']);
        $this->assertStatusCode(200);

        self::assertSame([30, 1], [$this->storedRow($unit['human'])['duration'], $this->storedRow($unit['human'])['estimated']]);
    }

    public function testATokenIsNotLimitedWhileTheRuleIsOff(): void
    {
        $this->setBookingRule([]);
        $unit = $this->storeUnit();

        $this->saveWithToken(['id' => $unit['human'], 'date' => '2023-10-23', 'start' => '08:00', 'end' => '09:00', 'source' => 'agent', 'estimated' => false] + self::STORED['human']);
        $this->assertStatusCode(200);
        self::assertSame(['2023-10-23', 60, 'agent', 0], [$this->storedRow($unit['human'])['day'], $this->storedRow($unit['human'])['duration'], $this->storedRow($unit['human'])['source'], $this->storedRow($unit['human'])['estimated']]);

        $this->saveWithToken(['source' => 'human', 'estimated' => true] + self::STORED['human']);
        $this->assertStatusCode(200);
    }

    /** A wrong setting stops the entries that need the rule, by its name. */
    public function testAWrongSettingRefusesOnlyWhatNeedsTheRule(): void
    {
        $this->setBookingRule(['AGENT_BOOKING_RULE' => 'yes']);

        $this->saveWithToken(self::STORED['first']);
        $this->assertStatusCode(200);

        $this->saveWithToken(['estimated' => true] + self::STORED['first']);
        $this->assertRefused('AGENT_BOOKING_RULE must be "on" or "off", not "yes". The administrator of this server has to correct it.');
    }

    /**
     * @param array<string, bool|int|string> $values
     */
    private function saveWithToken(array $values): void
    {
        $this->entityManager()->clear();
        $this->postJsonWithToken('/tracking/save', $this->mintToken(['entries:write']), $values);
    }

    /**
     * @return list<mixed>
     */
    private function textAndTimesOf(int $id): array
    {
        $row = $this->storedRow($id);

        return [$row['description'], $row['start'], $row['end'], $row['duration']];
    }

    private function assertRefused(string $message): void
    {
        $this->assertStatusCode(422);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($answer);
        self::assertSame($message, $answer['message'] ?? null);
    }

    private function updateEntryTool(): UpdateEntryTool
    {
        $tool = self::getContainer()->get(UpdateEntryTool::class);
        self::assertInstanceOf(UpdateEntryTool::class, $tool);

        return $tool;
    }
}
