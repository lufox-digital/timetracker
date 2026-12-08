<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Validator\Constraints;

use Attribute;
use Symfony\Component\Validator\Constraint;

/**
 * A name needs at least `min` characters, but only on creation or when it
 * changes: a stored record whose name is shorter (v4 had no length rule for
 * activities and teams; the Jira/Tempo sync creates customers and shadow users
 * without one) must stay editable while the name is unchanged. The save DTO's
 * `id` names the record; `field` is the entity field the DTO property maps to.
 * ValidProjectName does the same for projects.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class MinLengthUnlessUnchanged extends Constraint
{
    /**
     * @param class-string       $entity
     * @param array<string>|null $groups
     */
    public function __construct(
        public string $entity,
        public string $message,
        public string $field = 'name',
        public int $min = 3,
        ?array $groups = null,
        mixed $payload = null,
    ) {
        parent::__construct([], $groups, $payload);
    }
}
