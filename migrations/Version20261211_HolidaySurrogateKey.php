<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

use function implode;
use function sprintf;

/**
 * Give `holidays` a surrogate integer key (#1128).
 *
 * The table was keyed by its `day` DATE column, and the ORM cannot use a
 * DateTime as identifier, so loading a Holiday entity threw. `day` stays
 * unique, so every query keyed by day behaves as before. Existing rows keep
 * their day and name and are numbered in primary-key order.
 *
 * Every shipped schema keys holidays by day, but a hand-altered table may have
 * no primary key or repeated days. The old primary key is dropped only where
 * one exists, and repeated days abort the migration with the days named: the
 * unique index cannot be built over them, and which row to keep is the
 * operator's call, not this migration's.
 */
final class Version20261211_HolidaySurrogateKey extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Key holidays by an AUTO_INCREMENT id and keep day unique';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('holidays') || $schema->getTable('holidays')->hasColumn('id')) {
            return;
        }

        /** @var list<string> $duplicateDays a DATE column reads back as Y-m-d strings */
        $duplicateDays = $this->connection->fetchFirstColumn('SELECT day FROM holidays GROUP BY day HAVING COUNT(*) > 1 ORDER BY day');
        $this->abortIf(
            [] !== $duplicateDays,
            sprintf('holidays holds more than one row for %s; keep one row per day, then run the migrations again.', implode(', ', $duplicateDays)),
        );

        $dropPrimaryKey = null === $schema->getTable('holidays')->getPrimaryKeyConstraint() ? '' : 'DROP PRIMARY KEY, ';
        $this->addSql('ALTER TABLE holidays ' . $dropPrimaryKey . 'ADD COLUMN id INT(11) NOT NULL AUTO_INCREMENT FIRST, ADD PRIMARY KEY (id), ADD UNIQUE KEY uniq_holidays_day (day)');
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('holidays') && $schema->getTable('holidays')->hasColumn('id')) {
            $this->addSql('ALTER TABLE holidays DROP COLUMN id, DROP KEY uniq_holidays_day, ADD PRIMARY KEY (day)');
        }
    }
}
