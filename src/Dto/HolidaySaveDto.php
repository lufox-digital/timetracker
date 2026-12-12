<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto;

use App\Dto\Attribute\NotAnEntityField;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Save payload for a holiday. An `id` updates the holiday stored under it (its
 * name and, optionally, its day); without one a set `originalDay` updates the
 * holiday stored on that day, and an empty one creates a holiday. No #[Map]
 * auto-mapping: the Holiday entity is constructor-only and persisted via DBAL.
 */
final readonly class HolidaySaveDto
{
    private const string INVALID_DATE = 'Please provide a valid date.';

    public function __construct(
        // The holiday's own id, as the list answers it (#1134): an edit names
        // the stored record, so one deleted and stored again on its day is
        // another record. 0 for a new holiday or a client that sends none.
        public int $id = 0,
        // Assert\Date rejects impossible calendar dates (e.g. 2026-02-31) that
        // `new DateTime()` would silently roll over instead of throwing on.
        #[Assert\NotBlank(message: self::INVALID_DATE)]
        #[Assert\Date(message: self::INVALID_DATE)]
        public string $day = '',
        #[Assert\NotBlank(message: 'Please provide a holiday name.')]
        public string $name = '',
        // The day of the holiday being edited, for a client that sends no id;
        // '' for a new holiday. Not read when an id is sent.
        #[Assert\Date(message: self::INVALID_DATE)]
        #[NotAnEntityField]
        public string $originalDay = '',
        // The version of the record the admin edited (#1134). A save of a record
        // whose version moved on since is refused with a 409; a save naming no
        // version (an older client) is not checked.
        public ?int $version = null,
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        return new self(
            id: (int) ($request->request->get('id') ?? 0),
            day: (string) ($request->request->get('day') ?? ''),
            name: (string) ($request->request->get('name') ?? ''),
            originalDay: (string) ($request->request->get('originalDay') ?? ''),
        );
    }
}
