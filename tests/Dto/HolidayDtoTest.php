<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Dto;

use App\Dto\HolidayDeleteDto;
use App\Dto\HolidaySaveDto;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Unit tests for the holiday save/delete payloads (day-keyed; an update names
 * the edited holiday by its stored day).
 *
 * @internal
 *
 * @coversNothing
 */
final class HolidayDtoTest extends TestCase
{
    public function testSaveDtoDefaultsAreEmpty(): void
    {
        $dto = new HolidaySaveDto();

        self::assertSame('', $dto->day);
        self::assertSame('', $dto->name);
        self::assertSame('', $dto->originalDay);
    }

    public function testSaveDtoFromRequestReadsDayAndName(): void
    {
        $request = new Request();
        $request->request->set('day', '2026-12-24');
        $request->request->set('name', 'Christmas Eve');
        $request->request->set('originalDay', '2026-12-23');

        $dto = HolidaySaveDto::fromRequest($request);

        self::assertSame('2026-12-24', $dto->day);
        self::assertSame('Christmas Eve', $dto->name);
        self::assertSame('2026-12-23', $dto->originalDay);
    }

    public function testDeleteDtoFromRequestReadsDay(): void
    {
        $request = new Request();
        $request->request->set('day', '2026-12-24');

        $dto = HolidayDeleteDto::fromRequest($request);

        self::assertSame('2026-12-24', $dto->day);
    }

    public function testDeleteDtoDefaultsToEmptyDay(): void
    {
        self::assertSame('', new HolidayDeleteDto()->day);
    }
}
