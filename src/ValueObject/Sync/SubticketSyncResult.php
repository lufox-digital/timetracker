<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\ValueObject\Sync;

use App\Entity\Project;
use App\Exception\SubticketSyncException;

/**
 * What a subticket sync did for one project: the ticket keys it stored, why it failed, or that the
 * time of the web request ended before it was done.
 */
final readonly class SubticketSyncResult
{
    /**
     * @param list<string> $subtickets
     */
    public function __construct(
        public Project $project,
        public array $subtickets = [],
        public ?SubticketSyncException $failure = null,
        public bool $tried = true,
    ) {
    }
}
