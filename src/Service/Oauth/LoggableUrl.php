<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth;

use function is_string;
use function mb_substr;
use function parse_url;

/**
 * A URL from a request, in a form that may go into the log. Credentials, query string
 * and fragment can hold a secret; the entry only says that something was left out.
 */
final readonly class LoggableUrl
{
    private const int MAX_LENGTH = 255;

    public static function from(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $parts = parse_url($value);
        if (!isset($parts['scheme'], $parts['host'])) {
            return '(not an absolute URL)';
        }

        $url = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
        $logged = mb_substr($url, 0, self::MAX_LENGTH);

        return $logged . ($logged === $value ? '' : ' (shortened)');
    }
}
