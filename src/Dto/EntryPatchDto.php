<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto;

use DateTimeInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

use function trim;

/**
 * Request body of PATCH /api/v2/entries/{id} (ADR-022 Phase 4): a partial
 * update — every property is nullable and null means "keep the current value".
 * The merge + time resolution happens in EntryUpdateService.
 *
 * duration_minutes is the name that GET /api/v2/entries/{id} answers with,
 * durationMinutes the older one. Both set the duration. Beside start and end the
 * older name has no effect, and duration_minutes must fit the two times.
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
        #[Assert\Positive]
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

    #[Assert\Callback]
    public function validateDurationFitsTimes(ExecutionContextInterface $executionContext): void
    {
        if (null === $this->duration_minutes || null === $this->start || null === $this->end) {
            return;
        }

        $times = new EntrySaveDto(start: trim($this->start), end: trim($this->end));
        $start = $times->getStartAsDateTime();
        $end = $times->getEndAsDateTime();
        // The save reports times that are no times or in the wrong order.
        if (!$start instanceof DateTimeInterface || !$end instanceof DateTimeInterface || $start >= $end) {
            return;
        }

        if ($this->minuteOfDay($end) - $this->minuteOfDay($start) !== $this->duration_minutes) {
            $executionContext->buildViolation('duration_minutes does not fit start and end. Leave out duration_minutes to set the times, or leave out end to set the duration.')
                ->atPath('duration_minutes')
                ->addViolation();
        }
    }

    /** Entry::calcDuration() counts without the seconds as well. */
    private function minuteOfDay(DateTimeInterface $time): int
    {
        return (int) $time->format('G') * 60 + (int) $time->format('i');
    }
}
