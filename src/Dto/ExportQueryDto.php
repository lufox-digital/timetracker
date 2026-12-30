<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto;

use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use UnexpectedValueException;

use function ctype_digit;
use function in_array;
use function is_bool;
use function is_scalar;
use function trim;

final readonly class ExportQueryDto
{
    /** A year or month that is no number. It lies outside every accepted range. */
    private const int NOT_A_NUMBER = -1;

    public function __construct(
        public int $userid = 0,
        /** 0 = all years, null = the request names no year. */
        public ?int $year = null,
        /** 0 = all months. */
        public int $month = 0,
        public ?int $project = null,
        public ?int $customer = null,
        public bool $billable = false,
        public bool $tickettitles = false,
    ) {
    }

    /**
     * @throws BadRequestException      When request parameters are malformed
     * @throws InvalidArgumentException When query parameters are invalid types
     * @throws UnexpectedValueException When parameter conversion fails
     */
    public static function fromRequest(Request $request): self
    {
        return new self(
            userid: self::toInt($request->query->get('userid')),
            year: self::toPeriodPart($request->query->get('year')),
            month: self::toPeriodPart($request->query->get('month')) ?? 0,
            project: self::toNullableId($request->query->get('project')),
            customer: self::toNullableId($request->query->get('customer')),
            billable: self::toBool($request->query->get('billable')),
            tickettitles: self::toBool($request->query->get('tickettitles')),
        );
    }

    public function isAllYears(): bool
    {
        return 0 === $this->year;
    }

    /**
     * Whether the export may hold more than one month of entries.
     */
    public function isLongPeriod(): bool
    {
        return $this->isAllYears() || 0 === $this->month;
    }

    /**
     * Reads a year or month, null when it is absent. 0 selects everything, so a
     * text that is no number must not become 0: a typing error would export all.
     */
    private static function toPeriodPart(mixed $value): ?int
    {
        $text = is_scalar($value) ? trim((string) $value) : '';
        if ('' === $text) {
            return null;
        }

        return ctype_digit($text) ? (int) $text : self::NOT_A_NUMBER;
    }

    /**
     * Convert to nullable ID - returns null for empty/0 values (meaning "no filter").
     */
    private static function toNullableId(mixed $value): ?int
    {
        if (null === $value || '' === $value) {
            return null;
        }

        if (is_numeric($value)) {
            $intValue = (int) $value;

            return 0 === $intValue ? null : $intValue;
        }

        return null;
    }

    private static function toInt(mixed $value): int
    {
        if (null === $value || '' === $value) {
            return 0;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        return 0;
    }

    private static function toBool(mixed $value): bool
    {
        return match (true) {
            is_bool($value) => $value,
            is_scalar($value) => in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true),
            default => false,
        };
    }
}
