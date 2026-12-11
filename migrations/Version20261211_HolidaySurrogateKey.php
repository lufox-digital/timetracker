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
 * Give `holidays` a surrogate integer key (#1128).
 *
 * The table was keyed by its `day` DATE column, and the ORM cannot use a
 * DateTime as identifier, so loading a Holiday entity threw. `day` stays
 * unique, so every query keyed by day behaves as before. Existing rows keep
 * their day and name and are numbered in primary-key order.
 */
final class Version20261211_HolidaySurrogateKey extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Key holidays by an AUTO_INCREMENT id and keep day unique';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('holidays') && !$schema->getTable('holidays')->hasColumn('id')) {
            $this->addSql('ALTER TABLE holidays DROP PRIMARY KEY, ADD COLUMN id INT(11) NOT NULL AUTO_INCREMENT FIRST, ADD PRIMARY KEY (id), ADD UNIQUE KEY uniq_holidays_day (day)');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('holidays') && $schema->getTable('holidays')->hasColumn('id')) {
            $this->addSql('ALTER TABLE holidays DROP COLUMN id, DROP KEY uniq_holidays_day, ADD PRIMARY KEY (day)');
        }
    }
}
