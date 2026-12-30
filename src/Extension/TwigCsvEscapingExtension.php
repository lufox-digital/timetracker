<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

/**
 * Copyright (c) 2018. Netresearch GmbH & Co. KG | Lufox Digital GmbH.
 */

namespace App\Extension;

use Twig\Attribute\AsTwigFilter;

use function preg_match;

/**
 * Class TwigCsvEscapingExtension.
 */
class TwigCsvEscapingExtension
{
    public function getName(): string
    {
        return 'csv_escaper';
    }

    /**
     * A text that spreadsheet applications can read as a formula (OWASP CSV
     * injection): one of =, +, -, @ at its start, also behind white space (with
     * the no-break space and the byte order mark), or a tab or line break there.
     */
    private const string FORMULA_START = '/^(?:(?:\s|\xC2\xA0|\xEF\xBB\xBF)*[=+\-@]|[\t\r\n])/';

    #[AsTwigFilter(name: 'csv_escape')]
    public function csvEscape(string $string): string
    {
        $escaped = str_replace('"', '""', $string);

        // Neutralize formula injection: prefix such a text with a single quote
        // so Excel/LibreOffice treat the cell as text.
        // See https://owasp.org/www-community/attacks/CSV_Injection
        if (1 === preg_match(self::FORMULA_START, $escaped)) {
            return "'" . $escaped;
        }

        return $escaped;
    }
}
