<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto\Sync;

/**
 * What merging a shadow user into a real user moves (#1132), or why it is refused.
 */
final readonly class ShadowUserMergePlan
{
    /**
     * @param list<string>                                         $refusals   why the merge is refused; empty when it can run
     * @param int                                                  $entries    entries the shadow user owns, reassigned by the merge
     * @param list<array{ticketSystem: string, accountId: string}> $accountIds the Jira account ids moving to the real user
     */
    public function __construct(
        public array $refusals,
        public int $entries,
        public array $accountIds,
    ) {
    }
}
