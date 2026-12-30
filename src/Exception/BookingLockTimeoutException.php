<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Exception;

use Doctrine\DBAL\Exception\RetryableException;
use RuntimeException;

/**
 * Thrown when another booking of the same person did not end in time (ADR-031). Nothing was written.
 */
final class BookingLockTimeoutException extends RuntimeException implements RetryableException
{
}
