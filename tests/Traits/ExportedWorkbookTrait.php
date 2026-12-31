<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Traits;

use App\Util\PhpSpreadsheet\LOReadFilter;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Opens the workbook the billing export answered with.
 */
trait ExportedWorkbookTrait
{
    private function exportedWorkbook(): Spreadsheet
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'export-test-');
        file_put_contents($path, (string) $this->client->getResponse()->getContent());

        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadFilter(new LOReadFilter());

            return $reader->load($path);
        } finally {
            unlink($path);
        }
    }
}
