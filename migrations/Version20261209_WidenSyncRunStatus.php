<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Widen `sync_runs.status` to hold `completed_with_errors` (#1095).
 *
 * The new status is 21 characters long; the column held 16. Existing rows keep
 * their status: a run stored as `completed` before stays `completed`.
 */
final class Version20261209_WidenSyncRunStatus extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Widen sync_runs.status to VARCHAR(32) for the completed_with_errors status';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sync_runs MODIFY status VARCHAR(32) NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // The narrow column cannot hold the new value; such a run reads as completed,
        // as it did before #1095.
        $this->addSql("UPDATE sync_runs SET status = 'completed' WHERE status = 'completed_with_errors'");
        $this->addSql('ALTER TABLE sync_runs MODIFY status VARCHAR(16) NOT NULL');
    }
}
