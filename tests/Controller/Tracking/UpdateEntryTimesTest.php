<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Controller\Tracking\SaveEntryAction;
use App\Mcp\Tool\UpdateEntryTool;
use App\Service\EntryUpdateService;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\AbstractWebTestCase;
use Tests\Traits\BooksAgentWork;
use Tests\Traits\MintsApiTokens;

use function sprintf;

/**
 * A partial update keeps the start, end and duration that it does not name, on each way a client
 * can send it. A worklog of the ticket system gives an entry times with seconds.
 *
 * @internal
 */
#[CoversClass(EntryUpdateService::class)]
#[CoversClass(SaveEntryAction::class)]
final class UpdateEntryTimesTest extends AbstractWebTestCase
{
    use BooksAgentWork;
    use MintsApiTokens;

    protected function tearDown(): void
    {
        $this->forgetAgentWork();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array{string, string, int}, array{description?: string, date?: string, durationMinutes?: int, start?: string, end?: string}, array{string, string, int}}>
     */
    public static function updateProvider(): iterable
    {
        $stored = ['10:05:59', '10:16:00', 10];

        yield 'a text' => [$stored, ['description' => 'new'], $stored];
        yield 'another day' => [$stored, ['date' => '2023-10-23'], $stored];
        // A bulk entry counts its minutes without the seconds of its times.
        yield 'a text, and the duration is not the time between' => [['08:00:30', '09:00:00', 60], ['description' => 'new'], ['08:00:30', '09:00:00', 60]];

        yield 'the start' => [['10:05:20', '10:16:20', 11], ['start' => '10:01'], ['10:01:00', '10:16:20', 15]];
        yield 'the end' => [$stored, ['end' => '10:30'], ['10:05:59', '10:30:00', 24]];
        yield 'both times' => [$stored, ['start' => '10:05', 'end' => '10:16'], ['10:05:00', '10:16:00', 11]];
        yield 'the duration' => [$stored, ['durationMinutes' => 30], ['10:05:59', '10:35:59', 30]];
        yield 'the duration that the stored times have' => [['08:00:30', '09:00:30', 45], ['durationMinutes' => 60], ['08:00:30', '09:00:30', 60]];
        yield 'the start and the duration' => [$stored, ['start' => '11:00', 'durationMinutes' => 30], ['11:00:00', '11:30:00', 30]];
        yield 'an end one minute after the start' => [['10:05:00', '10:16:00', 11], ['end' => '10:06'], ['10:05:00', '10:06:00', 1]];
        yield 'an end one hour after the start' => [['10:05:00', '10:16:00', 11], ['end' => '11:05'], ['10:05:00', '11:05:00', 60]];

        // A client reads hours and minutes only, so one time that it sends back is no change.
        $sameSeconds = ['10:05:20', '10:16:20', 11];
        yield 'the shown end' => [$sameSeconds, ['description' => 'new', 'end' => '10:16'], $sameSeconds];
        yield 'the shown start' => [$stored, ['description' => 'new', 'start' => '10:05'], $stored];
        yield 'the shown end, and the duration is not the time between' => [['08:00:30', '09:00:00', 60], ['end' => '09:00'], ['08:00:30', '09:00:00', 60]];
        yield 'the shown start and a duration' => [$sameSeconds, ['start' => '10:05', 'durationMinutes' => 30], ['10:05:20', '10:35:20', 30]];
        yield 'the shown end with one digit for the hour' => [['09:05:20', '09:16:20', 11], ['description' => 'new', 'end' => '9:16'], ['09:05:20', '09:16:20', 11]];
        yield 'the shown end with other seconds' => [$sameSeconds, ['end' => '10:16:00'], ['10:05:20', '10:16:00', 10]];
    }

    /**
     * @param array{string, string, int}                                                                      $stored
     * @param array{description?: string, date?: string, durationMinutes?: int, start?: string, end?: string} $changes
     * @param array{string, string, int}                                                                      $expected
     */
    #[DataProvider('updateProvider')]
    public function testUpdateEntryKeepsTheTimesItDoesNotName(array $stored, array $changes, array $expected): void
    {
        $id = $this->storeEntry(...$stored);
        $this->useToken(['entries:write']);
        $tool = self::getContainer()->get(UpdateEntryTool::class);
        self::assertInstanceOf(UpdateEntryTool::class, $tool);

        $tool->updateEntry($id, ...$changes);

        self::assertSame($expected, $this->storedTimes($id));
    }

    /**
     * @param array{string, string, int}                                                                      $stored
     * @param array{description?: string, date?: string, durationMinutes?: int, start?: string, end?: string} $changes
     * @param array{string, string, int}                                                                      $expected
     */
    #[DataProvider('updateProvider')]
    public function testPatchKeepsTheTimesItDoesNotName(array $stored, array $changes, array $expected): void
    {
        $id = $this->storeEntry(...$stored);

        $this->patchJsonWithToken(sprintf('/api/v2/entries/%d', $id), $this->mintToken(['entries:write']), $changes);

        $this->assertStatusCode(200);
        self::assertSame($expected, $this->storedTimes($id));
    }

    /**
     * GET shows the times without their seconds and the duration that was counted
     * with them. The object can go back as it is, and only the text changes.
     */
    #[TestWith(['10:05:59', '10:16:00', 10])]
    #[TestWith(['10:05:59', '10:16:59', 11])]
    #[TestWith(['08:00:30', '09:00:00', 60])]
    #[TestWith(['09:00:00', '09:00:30', 0])]
    public function testAnObjectOfGetGoesBackWithAnotherText(string $start, string $end, int $duration): void
    {
        $id = $this->storeEntry($start, $end, $duration);
        $path = sprintf('/api/v2/entries/%d', $id);
        self::assertSame(200, $this->requestWithToken($path, $this->mintToken(['entries:read'])));
        $entry = $this->getJsonResponse($this->client->getResponse());

        $this->patchJsonWithToken($path, $this->mintToken(['entries:write']), ['description' => 'new'] + $entry);

        $this->assertStatusCode(200);
        self::assertSame([$start, $end, $duration], $this->storedTimes($id));
        self::assertSame('new', $this->storedRow($id)['description']);
    }

    /**
     * One time beside a duration: an end must fit the stored start 10:05:59, and a
     * start drops nothing, because the duration sets the end.
     *
     * @param array{start?: string, end?: string, duration_minutes: int} $changes
     * @param array{string, string, int}                                 $expected
     */
    #[TestWith([['end' => '10:30', 'duration_minutes' => 24], ['10:05:59', '10:30:00', 24]])]
    #[TestWith([['end' => '10:16', 'duration_minutes' => 10], ['10:05:59', '10:16:00', 10]])]
    #[TestWith([['start' => '10:01', 'duration_minutes' => 30], ['10:01:00', '10:31:00', 30]])]
    #[TestWith([['start' => '10:05', 'duration_minutes' => 30], ['10:05:59', '10:35:59', 30]])]
    public function testOneTimeBesideADurationThatFits(array $changes, array $expected): void
    {
        $id = $this->storeEntry('10:05:59', '10:16:00', 10);

        $this->patchJsonWithToken(sprintf('/api/v2/entries/%d', $id), $this->mintToken(['entries:write']), $changes);

        $this->assertStatusCode(200);
        self::assertSame($expected, $this->storedTimes($id));
    }

    /**
     * One changed value of the three ends the exception: the times are new, and all must fit.
     *
     * @param array<string, int|string> $changes
     */
    #[TestWith([['start' => '10:05', 'end' => '10:16', 'duration_minutes' => 30]])]
    #[TestWith([['start' => '10:05', 'end' => '10:16', 'duration_minutes' => 0]])]
    #[TestWith([['start' => '10:05:00', 'end' => '10:05:30', 'duration_minutes' => 0]])]
    #[TestWith([['duration_minutes' => 0]])]
    #[TestWith([['start' => '0', 'end' => '11:00', 'duration_minutes' => 30]])]
    #[TestWith([['start' => '10:05', 'end' => '', 'duration_minutes' => 30]])]
    #[TestWith([['end' => '10:30', 'duration_minutes' => 5]])]
    #[TestWith([['end' => '10:16', 'duration_minutes' => 30]])]
    #[TestWith([['end' => '', 'duration_minutes' => 30]])]
    #[TestWith([['end' => '10:06', 'duration_minutes' => 0]])]
    public function testADurationThatDoesNotFitChangesNothing(array $changes): void
    {
        $id = $this->storeEntry('10:05:59', '10:16:00', 10);

        $this->patchJsonWithToken(sprintf('/api/v2/entries/%d', $id), $this->mintToken(['entries:write']), $changes);

        $this->assertStatusCode(422);
        self::assertSame(['10:05:59', '10:16:00', 10], $this->storedTimes($id));
    }

    /**
     * @return iterable<string, array{array{string, string, int}, array{start?: string, end?: string}, string}>
     */
    public static function tooShortProvider(): iterable
    {
        yield 'the end' => [['10:05:59', '10:16:00', 10], ['end' => '10:06'], '10:05:59'];
        yield 'the start' => [['10:05:20', '10:16:20', 11], ['start' => '10:16'], '10:16:20'];
    }

    /**
     * An entry of 0 minutes has no worklog, so storing one would delete the worklog of the entry.
     *
     * @param array{string, string, int}          $stored
     * @param array{start?: string, end?: string} $changes
     */
    #[DataProvider('tooShortProvider')]
    public function testATimeLessThanAMinuteFromTheKeptOneIsRefused(array $stored, array $changes, string $kept): void
    {
        $jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $id = $this->storeEntry(...$stored);
        $this->useToken(['entries:write']);
        $tool = self::getContainer()->get(UpdateEntryTool::class);
        self::assertInstanceOf(UpdateEntryTool::class, $tool);
        $tool->updateEntry($id, description: 'new');
        $before = $this->storedRow($id);
        self::assertNotNull($before['worklog_id']);

        try {
            $tool->updateEntry($id, ...$changes);
            self::fail('expected a ToolCallException');
        } catch (ToolCallException $toolCallException) {
            self::assertStringContainsString('shorter than one minute', $toolCallException->getMessage());
            self::assertStringContainsString($kept, $toolCallException->getMessage());
        }

        $this->patchJsonWithToken(sprintf('/api/v2/entries/%d', $id), $this->mintToken(['entries:write']), $changes);
        $this->assertStatusCode(422);

        self::assertSame($before, $this->storedRow($id));
        self::assertSame(['POST issue/SA-1/worklog'], $jira->requests());
    }

    /** Only EntryUpdateService knows that an update names no time; a request cannot claim it. */
    public function testARequestCannotKeepTheDurationOfOtherTimes(): void
    {
        $id = $this->storeEntry('10:05:59', '10:16:00', 10);

        $this->postJsonWithToken('/tracking/save', $this->mintToken(['entries:write']), [
            'id' => $id,
            'date' => self::TODAY,
            'start' => '10:00',
            'end' => '12:00',
            'project_id' => 1,
            'customer_id' => 1,
            'activity_id' => 1,
            'keepsDuration' => true,
        ]);

        $this->assertStatusCode(200);
        self::assertSame(['10:00:00', '12:00:00', 120], $this->storedTimes($id));
    }

    private function storeEntry(string $start, string $end, int $duration): int
    {
        return $this->insertEntry(['day' => self::TODAY, 'user_id' => 1, 'customer_id' => 1, 'project_id' => 1, 'activity_id' => 1, 'ticket' => 'SA-1', 'description' => 'old', 'class' => 1, 'start' => $start, 'end' => $end, 'duration' => $duration]);
    }

    /**
     * @return list<mixed> start, end and duration
     */
    private function storedTimes(int $id): array
    {
        $row = $this->storedRow($id);

        return [$row['start'], $row['end'], $row['duration']];
    }
}
