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
 * The outbox of worklog creates (#1110): a row is committed right before TimeTracker sends a
 * worklog create to Jira and deleted once the create's outcome is known. A row that stays names
 * a create whose answer may have been lost, so Jira may hold a worklog no entry is linked to.
 * entry_ref is the entry id the worklog's comment marker "#<entry id>: " carries; it has no
 * foreign key because the row outlives a deleted entry until its worklog is removed. own_write
 * is the fingerprint of the values a decision last wrote to the worklog, so a later decision
 * does not take that write for an edit in Jira.
 */
final class Version20261211_WorklogCreateAttempts extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add worklog_create_attempts, the worklog creates whose outcome is not known yet (#1110)';
    }

    public function up(Schema $schema): void
    {
        // A fresh install already has the table (sql/full.sql).
        if ($schema->hasTable('worklog_create_attempts')) {
            return;
        }

        $this->addSql(<<<'SQL'
            CREATE TABLE worklog_create_attempts (
                id INT AUTO_INCREMENT NOT NULL,
                entry_ref INT NOT NULL,
                ticket_system_id INT NOT NULL,
                issue_key VARCHAR(50) NOT NULL,
                issue_id VARCHAR(32) DEFAULT NULL,
                sent_by_user_id INT DEFAULT NULL,
                author_user_id INT DEFAULT NULL,
                state VARCHAR(16) NOT NULL,
                answered_worklog_id INT DEFAULT NULL,
                link_before INT DEFAULT NULL,
                reason VARCHAR(32) DEFAULT NULL,
                decided_for VARCHAR(40) DEFAULT NULL,
                own_write VARCHAR(40) DEFAULT NULL,
                last_tried_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                lease_token VARCHAR(32) DEFAULT NULL,
                lease_until DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                INDEX idx_wca_ticket_system_entry (ticket_system_id, entry_ref),
                INDEX idx_wca_entry (entry_ref),
                INDEX idx_wca_sent_by (sent_by_user_id),
                INDEX idx_wca_author (author_user_id),
                PRIMARY KEY (id),
                CONSTRAINT fk_wca_ticket_system FOREIGN KEY (ticket_system_id) REFERENCES ticket_systems (id) ON DELETE CASCADE,
                CONSTRAINT fk_wca_sent_by FOREIGN KEY (sent_by_user_id) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT fk_wca_author FOREIGN KEY (author_user_id) REFERENCES users (id) ON DELETE SET NULL
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE worklog_create_attempts');
    }
}
