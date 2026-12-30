<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230_AgentBookingRule extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ADR-031: let several agent entries point to one human entry and mark what the booking rule wrote';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE entries ADD COLUMN IF NOT EXISTS rule_version INT UNSIGNED DEFAULT NULL');
        // The foreign key needs an index at every moment, so the plain one comes first.
        $this->addSql('CREATE INDEX IF NOT EXISTS IDX_entries_paired_entry ON entries (paired_entry_id)');
        $this->addSql('DROP INDEX IF EXISTS UNIQ_entries_paired_entry ON entries');
    }

    public function down(Schema $schema): void
    {
        // The unique index allows one agent entry per human entry: the one that entry points to.
        $this->addSql(<<<'SQL'
            UPDATE entries a
            JOIN entries h ON h.id = a.paired_entry_id
            SET a.paired_entry_id = NULL
            WHERE a.source = 'agent'
              AND NOT (h.paired_entry_id <=> a.id)
            SQL);
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS UNIQ_entries_paired_entry ON entries (paired_entry_id)');
        $this->addSql('DROP INDEX IF EXISTS IDX_entries_paired_entry ON entries');
        $this->addSql('ALTER TABLE entries DROP COLUMN IF EXISTS rule_version');
    }
}
