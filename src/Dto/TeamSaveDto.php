<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto;

use App\Entity\Team;
use App\Validator\Constraints\MinLengthUnlessUnchanged;
use App\Validator\Constraints\UniqueTeamName;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\Validator\Constraints as Assert;

#[Map(target: Team::class)]
final readonly class TeamSaveDto
{
    public function __construct(
        public int $id = 0,
        #[Assert\NotBlank(message: 'Please provide a valid team name with at least 3 letters.')]
        #[MinLengthUnlessUnchanged(entity: Team::class, message: 'Please provide a valid team name with at least 3 letters.')]
        #[UniqueTeamName]
        public string $name = '',
        #[Assert\NotBlank(message: 'Please provide a lead user for the team.')]
        #[Assert\Positive(message: 'Lead user ID must be valid.')]
        public int $lead_user_id = 0,
        // The version of the record the admin edited (#1134). A save of a record
        // whose version moved on since is refused with a 409; a save naming no
        // version (an older client) is not checked.
        #[Map(if: false)]
        public ?int $version = null,
    ) {
    }

    /**
     * @throws BadRequestException
     */
    public static function fromRequest(Request $request): self
    {
        return new self(
            id: (int) ($request->request->get('id') ?? 0),
            name: (string) ($request->request->get('name') ?? ''),
            lead_user_id: (int) ($request->request->get('lead_user_id') ?? 0),
        );
    }
}
