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
 * Let `sync_runs.ticket_system_id` be empty: a Personio run has no ticket system.
 */
final class Version20261215_SyncRunWithoutTicketSystem extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow sync_runs without a ticket system, for the Personio export and import';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sync_runs MODIFY ticket_system_id INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // The old column cannot hold a Personio run.
        $this->addSql('DELETE FROM sync_runs WHERE ticket_system_id IS NULL');
        $this->addSql('ALTER TABLE sync_runs MODIFY ticket_system_id INT NOT NULL');
    }
}
