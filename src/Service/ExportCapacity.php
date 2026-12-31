<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service;

use function ini_get;
use function ini_parse_quantity;
use function ini_set;
use function intdiv;
use function max;
use function min;

/**
 * How many entries fit into one billing export.
 *
 * The workbook is built in memory, so its size is limited by PHP's memory_limit
 * (128 MB where nothing is configured). An export raises that limit for its own
 * request, and an export over a long period is refused when it still would not fit.
 */
class ExportCapacity
{
    /** Memory an export may use, in bytes. */
    public const int MEMORY = 512 * 1024 * 1024;

    /**
     * Entries that fit into MEMORY and into the 30 seconds PHP gives a request.
     * 20,000 entries of 50 users with all options took 324 MB in the production
     * image, and 7 seconds besides the time for Jira (ExportAction::JIRA_SECONDS).
     * The rest is left for long texts and slower servers.
     */
    public const int MAX_ENTRIES = 20000;

    /** Memory an export takes before its first entry, in bytes. */
    private const int MEMORY_WITHOUT_ENTRIES = 80 * 1024 * 1024;

    /**
     * Raises the memory limit of this request to MEMORY where it is lower, or to
     * max_memory_limit where that is lower than MEMORY.
     *
     * @return int|null the number of entries that fit, null where the operator
     *                  allows more memory than MEMORY: then the operator's limit decides
     */
    public function reserve(): ?int
    {
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        if ($limit < 0 || $limit > self::MEMORY) {
            return null;
        }

        // Above max_memory_limit PHP keeps the old limit in force, although
        // ini_set() does not fail and ini_get() then names another one.
        $ceiling = ini_parse_quantity(ini_get('max_memory_limit'));
        $target = $ceiling < 0 ? self::MEMORY : min(self::MEMORY, $ceiling);

        // A limit set with php_admin_value stays as it is.
        if ($limit < $target && false !== ini_set('memory_limit', (string) $target)) {
            $limit = $target;
        }

        return self::entriesFor($limit);
    }

    /**
     * How many entries fit into a memory limit of at most MEMORY.
     */
    public static function entriesFor(int $limit): int
    {
        return max(0, intdiv(self::MAX_ENTRIES * ($limit - self::MEMORY_WITHOUT_ENTRIES), self::MEMORY - self::MEMORY_WITHOUT_ENTRIES));
    }
}
