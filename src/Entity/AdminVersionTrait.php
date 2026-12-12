<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * The version of an {@see AdminVersioned} record (#1134). Bumped by
 * AdminVersionListener when a field of the record's admin form changes, by
 * whoever writes it; logins, settings other than the locale and sync
 * bookkeeping leave it alone.
 */
trait AdminVersionTrait
{
    #[ORM\Column(name: 'version', type: 'integer', options: ['unsigned' => true, 'default' => 1])]
    protected int $version = 1;

    public function getVersion(): int
    {
        return $this->version;
    }

    public function bumpVersion(): void
    {
        ++$this->version;
    }
}
