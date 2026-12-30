<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Dto;

use App\Dto\ExportTicketOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ExportTicketOptions::class)]
final class ExportTicketOptionsTest extends TestCase
{
    /** @param list<string> $fields */
    #[DataProvider('options')]
    public function testJiraFieldsHoldOnlyWhatTheOptionsNeed(ExportTicketOptions $options, array $fields): void
    {
        self::assertSame($fields, $options->jiraFields());
    }

    /** @return iterable<string, array{0: ExportTicketOptions, 1: list<string>}> */
    public static function options(): iterable
    {
        yield 'nothing' => [new ExportTicketOptions(), []];
        yield 'column' => [new ExportTicketOptions(billableColumn: true), ['labels']];
        yield 'filter' => [new ExportTicketOptions(onlyBillable: true), ['labels']];
        yield 'column and filter' => [new ExportTicketOptions(billableColumn: true, onlyBillable: true), ['labels']];
        yield 'titles' => [new ExportTicketOptions(ticketTitles: true), ['summary']];
        yield 'column and titles' => [new ExportTicketOptions(billableColumn: true, ticketTitles: true), ['labels', 'summary']];
        yield 'filter and titles' => [new ExportTicketOptions(onlyBillable: true, ticketTitles: true), ['labels', 'summary']];
        yield 'everything' => [new ExportTicketOptions(billableColumn: true, onlyBillable: true, ticketTitles: true), ['labels', 'summary']];
    }
}
