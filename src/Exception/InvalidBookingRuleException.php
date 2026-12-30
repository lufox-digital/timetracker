<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Exception;

use Exception;

/**
 * Thrown when a setting of the booking rule for agent work holds a value it cannot have.
 */
final class InvalidBookingRuleException extends Exception
{
}
