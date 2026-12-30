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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
