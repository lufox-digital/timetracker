<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto\Attribute;

use Attribute;

/**
 * Marks a field of an admin save DTO whose change does not move the record's
 * version (#1134): the user's password, which the user changes on their own
 * and which an admin save leaves alone unless it sets a new one. AdminContent
 * leaves it out of the fields the version covers.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class NotVersioned
{
}
