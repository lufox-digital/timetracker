<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Delete payload for a holiday. An `id` names the holiday the list showed, with
 * the `version` it showed (#1159): a holiday changed since is refused with a
 * 409, one that is gone (also one deleted and stored again on its day, which
 * has another id) with a 404. Without an id, `day` names the holiday stored on
 * that day, unchecked, as before.
 */
final readonly class HolidayDeleteDto
{
    public function __construct(
        // Assert\Date rejects impossible calendar dates (e.g. 2026-02-31) that
        // `new DateTime()` would silently roll over instead of throwing on.
        #[Assert\Date(message: 'Please provide a valid date.')]
        public string $day = '',
        public int $id = 0,
        public ?int $version = null,
    ) {
    }

    /** A delete naming no id needs the day. */
    #[Assert\Callback]
    public function validateDay(ExecutionContextInterface $executionContext): void
    {
        if (0 === $this->id && '' === $this->day) {
            $executionContext->buildViolation('Please provide a valid date.')->atPath('day')->addViolation();
        }
    }

    public static function fromRequest(Request $request): self
    {
        return new self(
            day: (string) ($request->request->get('day') ?? ''),
            id: (int) ($request->request->get('id') ?? 0),
        );
    }
}
