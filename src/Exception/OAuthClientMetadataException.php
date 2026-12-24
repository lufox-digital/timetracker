<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * A Client ID Metadata Document could not be read or does not describe a client
 * the OAuth server can work with (ADR-030).
 */
final class OAuthClientMetadataException extends RuntimeException
{
}
