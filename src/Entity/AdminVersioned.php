<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Entity;

/**
 * A record the admin pages edit as a whole row (#1134). Its version counts the
 * changes of the fields its admin form edits; an admin save names the version it
 * was edited from and is refused once the record changed since.
 */
interface AdminVersioned
{
    public function getVersion(): int;

    public function bumpVersion(): void;
}
