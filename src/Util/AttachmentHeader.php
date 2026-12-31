<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Util;

use Symfony\Component\HttpFoundation\HeaderUtils;

use function preg_replace;
use function str_replace;

/**
 * The Content-Disposition header of a download whose file name holds a user name.
 */
final class AttachmentHeader
{
    /**
     * A name outside ASCII goes into filename*, with a plain name for clients that do not read it.
     */
    public static function for(string $filename): string
    {
        $filename = str_replace(['/', '\\'], '-', $filename);
        $fallback = str_replace('%', '_', preg_replace('/[^\x20-\x7E]/u', '_', $filename) ?? 'export');

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, $fallback);
    }
}
