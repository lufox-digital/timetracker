<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211_EntryVersion extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Count the content edits of a work-log entry for optimistic locking (#1118)';
    }

    public function up(Schema $schema): void
    {
        // A fresh install already has the column (sql/full.sql).
        if (!$schema->getTable('entries')->hasColumn('version')) {
            $this->addSql('ALTER TABLE entries ADD version INT UNSIGNED DEFAULT 1 NOT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE entries DROP version');
    }
}
