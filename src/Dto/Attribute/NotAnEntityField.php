<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto\Attribute;

use Attribute;

/**
 * Marks a property of an admin save DTO that steers how the save writes other
 * fields (an authentication source, secrets to clear, the key of the record
 * edited) and is no field of the entity itself. AdminContent leaves it out of
 * the fields an admin save edits (#1134).
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class NotAnEntityField
{
}
