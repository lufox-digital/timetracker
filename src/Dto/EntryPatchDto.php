<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Request body of PATCH /api/v2/entries/{id} (ADR-022 Phase 4): a partial
 * update — every property is nullable and null means "keep the current value".
 * The merge + time resolution happens in EntryUpdateService.
 *
 * duration_minutes is the name that GET /api/v2/entries/{id} answers with,
 * durationMinutes the older one. Both set the duration. Beside start and end the
 * older name has no effect, and duration_minutes must fit the two times
 * (EntryUpdateService::mergedDto()).
 */
final readonly class EntryPatchDto
{
    public function __construct(
        #[Assert\Positive]
        public ?int $project_id = null,
        #[Assert\Positive]
        public ?int $activity_id = null,
        public ?string $ticket = null,
        public ?string $description = null,
        public ?string $date = null,
        #[Assert\Positive]
        public ?int $durationMinutes = null,
        public ?string $start = null,
        public ?string $end = null,
        // GET answers 0 for an entry of less than a minute; EntryUpdateService refuses it as a new value.
        #[Assert\PositiveOrZero]
        public ?int $duration_minutes = null,
    ) {
    }

    #[Assert\Callback]
    public function validateDurationNames(ExecutionContextInterface $executionContext): void
    {
        if (null !== $this->duration_minutes && null !== $this->durationMinutes && $this->duration_minutes !== $this->durationMinutes) {
            $executionContext->buildViolation('duration_minutes and durationMinutes are two names of one value. Send one of them.')
                ->atPath('duration_minutes')
                ->addViolation();
        }
    }
}
