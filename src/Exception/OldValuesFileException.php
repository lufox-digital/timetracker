<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/** The file for the old values of a recalculation is not complete on the disk (ADR-031). */
final class OldValuesFileException extends RuntimeException
{
}
