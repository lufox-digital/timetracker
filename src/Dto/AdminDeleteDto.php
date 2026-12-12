<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto;

/**
 * Delete payload of an admin record: its id and the version the list showed
 * (#1159). A delete of a record whose version moved on since is refused with a
 * 409, one of a record that is gone with a 404; a delete naming no version (an
 * older client) is not checked.
 */
final readonly class AdminDeleteDto
{
    public function __construct(
        public int $id = 0,
        public ?int $version = null,
    ) {
    }
}
