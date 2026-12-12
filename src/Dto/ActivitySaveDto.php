<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto;

use App\Entity\Activity;
use App\Validator\Constraints\MinLengthUnlessUnchanged;
use App\Validator\Constraints\UniqueActivityName;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\Validator\Constraints as Assert;

#[Map(target: Activity::class)]
final readonly class ActivitySaveDto
{
    public function __construct(
        public int $id = 0,
        #[Assert\NotBlank(message: 'Please provide a valid activity name with at least 3 letters.')]
        #[MinLengthUnlessUnchanged(entity: Activity::class, message: 'Please provide a valid activity name with at least 3 letters.')]
        #[UniqueActivityName]
        public string $name = '',
        public bool $needsTicket = false,
        #[Assert\GreaterThanOrEqual(value: 0, message: 'Factor must be greater than or equal to 0.')]
        public float $factor = 0.0,
        // The version of the record the admin edited (#1134). A save of a record
        // whose version moved on since is refused with a 409; a save naming no
        // version (an older client) is not checked.
        #[Map(if: false)]
        public ?int $version = null,
    ) {
    }
}
