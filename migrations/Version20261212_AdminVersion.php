<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212_AdminVersion extends AbstractMigration
{
    /** The tables of the records the admin pages save as a whole row. */
    private const array TABLES = ['activities', 'contracts', 'customers', 'holidays', 'personio_configs', 'presets', 'projects', 'teams', 'ticket_systems', 'users'];

    public function getDescription(): string
    {
        return 'Count the admin-form edits of each admin-managed record for optimistic locking (#1134)';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            // A fresh install already has the column (sql/full.sql).
            if (!$schema->getTable($table)->hasColumn('version')) {
                $this->addSql('ALTER TABLE ' . $table . ' ADD version INT UNSIGNED DEFAULT 1 NOT NULL');
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql('ALTER TABLE ' . $table . ' DROP version');
        }
    }
}
