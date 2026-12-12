<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Api\Functional;

use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;

use function array_map;
use function is_array;
use function is_string;

/**
 * API Functional Tests - Holiday CRUD Operations (real database).
 *
 * Holidays are keyed by day. A save without `originalDay` creates one; a save
 * with `originalDay` updates that holiday (name and, optionally, its day).
 *
 * @internal
 *
 * @coversNothing
 */
final class HolidayCrudTest extends AbstractWebTestCase
{
    public function testCreateListDeleteHoliday(): void
    {
        $this->logInSession('unittest');
        $day = '2099-01-02';

        // Best-effort cleanup so the date-keyed create starts clean (idempotent re-runs).
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $day]);

        // Create
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['day' => $day, 'name' => 'Synthetic Holiday']);
        $this->assertStatusCode(200);
        $created = $this->getJsonResponse($this->client->getResponse());
        self::assertSame($day, $created['day']);
        self::assertSame('Synthetic Holiday', $created['name']);

        // List — row-wrapped {holiday:{id, day, name}} with the id the save answered.
        $this->createJsonRequest(Request::METHOD_GET, '/getAllHolidays');
        $this->assertStatusCode(200);
        $list = $this->getJsonResponse($this->client->getResponse());
        $match = null;
        foreach ($list as $item) {
            /** @var array<string, mixed> $item */
            $holiday = isset($item['holiday']) && is_array($item['holiday']) ? $item['holiday'] : $item;
            if (($holiday['day'] ?? null) === $day) {
                $match = $holiday;
            }
        }

        self::assertNotNull($match, 'the created holiday appears in the list');
        self::assertIsInt($created['id'] ?? null);
        self::assertSame($created['id'], $match['id']);
        self::assertSame('Synthetic Holiday', $match['name']);

        // Delete by day (the API keys holidays by day).
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $day]);
        $this->assertStatusCode(200);
        self::assertTrue($this->getJsonResponse($this->client->getResponse())['success']);
    }

    public function testDuplicateDayIsRejectedAsConflict(): void
    {
        $this->logInSession('unittest');
        $day = '2099-01-03';
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $day]);

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['day' => $day, 'name' => 'First']);
        $this->assertStatusCode(200);

        // A holiday is keyed by day, so re-saving the same day is a conflict, not an update.
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['day' => $day, 'name' => 'Second']);
        $this->assertStatusCode(409);

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $day]);
    }

    /**
     * #1074: fixing a typo in a holiday's name must not fail the duplicate-day
     * check against the holiday itself.
     */
    public function testUpdateWithoutChangingTheDaySucceeds(): void
    {
        $this->logInSession('unittest');
        $day = '2099-01-04';
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $day]);

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['day' => $day, 'name' => 'Nwe Year']);
        $this->assertStatusCode(200);

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['originalDay' => $day, 'day' => $day, 'name' => 'New Year']);
        $this->assertStatusCode(200);
        $updated = $this->getJsonResponse($this->client->getResponse());
        self::assertSame($day, $updated['day']);
        self::assertSame('New Year', $updated['name']);
        self::assertSame(['New Year'], $this->holidayNamesOn($day));

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $day]);
    }

    /**
     * MariaDB reports changed rows, so a re-save that changes nothing updates
     * zero rows. That must stay a success, not read as a vanished holiday.
     */
    public function testUnchangedReSaveSucceeds(): void
    {
        $this->logInSession('unittest');
        $day = '2099-01-12';
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $day]);
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['day' => $day, 'name' => 'Same']);
        $this->assertStatusCode(200);

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['originalDay' => $day, 'day' => $day, 'name' => 'Same']);
        $this->assertStatusCode(200);
        self::assertSame(['Same'], $this->holidayNamesOn($day));

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $day]);
    }

    public function testUpdateMovesTheHolidayToAnotherDay(): void
    {
        $this->logInSession('unittest');
        $from = '2099-01-05';
        $to = '2099-01-06';
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $from]);
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $to]);

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['day' => $from, 'name' => 'Moved']);
        $this->assertStatusCode(200);

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['originalDay' => $from, 'day' => $to, 'name' => 'Moved']);
        $this->assertStatusCode(200);
        self::assertSame([], $this->holidayNamesOn($from));
        self::assertSame(['Moved'], $this->holidayNamesOn($to));

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $to]);
    }

    public function testUpdateOntoAnotherHolidaysDayIsRejectedAsConflict(): void
    {
        $this->logInSession('unittest');
        $first = '2099-01-07';
        $second = '2099-01-08';
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $first]);
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $second]);
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['day' => $first, 'name' => 'First']);
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['day' => $second, 'name' => 'Second']);

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['originalDay' => $second, 'day' => $first, 'name' => 'Second']);
        $this->assertStatusCode(409);
        self::assertSame(['First'], $this->holidayNamesOn($first));
        self::assertSame(['Second'], $this->holidayNamesOn($second));

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $first]);
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => $second]);
    }

    public function testUpdateOfUnknownHolidayIsNotFound(): void
    {
        $this->logInSession('unittest');
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => '2099-01-09']);

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['originalDay' => '2099-01-09', 'day' => '2099-01-09', 'name' => 'Ghost']);
        $this->assertStatusCode(404);
        self::assertSame([], $this->holidayNamesOn('2099-01-09'));
    }

    public function testSaveRejectsMalformedAndImpossibleDates(): void
    {
        $this->logInSession('unittest');

        // Malformed string.
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['day' => 'not-a-date', 'name' => 'Bad']);
        $this->assertStatusCode(422);

        // Impossible calendar date: Assert\Date rejects it, where new DateTime() would
        // have silently rolled it over to 2099-03-03.
        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['day' => '2099-02-31', 'name' => 'Bad']);
        $this->assertStatusCode(422);
    }

    public function testSaveRejectsMalformedOriginalDay(): void
    {
        $this->logInSession('unittest');

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/save', ['originalDay' => '2099-02-31', 'day' => '2099-01-10', 'name' => 'Bad']);
        $this->assertStatusCode(422);
    }

    public function testDeleteRejectsMalformedDate(): void
    {
        $this->logInSession('unittest');

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => 'not-a-date']);
        $this->assertStatusCode(422);
    }

    public function testDeleteUnknownHolidayReturnsError(): void
    {
        $this->logInSession('unittest');

        $this->createJsonRequest(Request::METHOD_POST, '/holiday/delete', ['day' => '2099-12-31']);
        $this->assertStatusCode(422);
    }

    /**
     * @return list<string>
     */
    private function holidayNamesOn(string $day): array
    {
        self::assertNotNull($this->connection);
        $names = $this->connection->fetchFirstColumn('SELECT name FROM holidays WHERE day = ?', [$day]);

        return array_map(static fn (mixed $name): string => is_string($name) ? $name : '', $names);
    }
}
