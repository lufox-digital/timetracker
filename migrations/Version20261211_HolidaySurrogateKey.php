<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

use function array_map;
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
 *
 * Installs seeded from sql/full.sql up to v6.3.4 (and from the v4 dump) carry
 * `name` as varchar(31) NULL: Version20260612_FixHolidaysSchema only adds the
 * column where it is missing. The entity maps a non-null string of up to 255
 * characters, so a NULL name would break hydration and a longer name would
 * not fit. A NULL name becomes '' (the column default every newer schema
 * declares) and the column is widened to VARCHAR(255) NOT NULL DEFAULT ''.
 * A column that is already wider (a longer VARCHAR, a TEXT) keeps its type;
 * only NOT NULL and the default are set on it.
 */
final class Version20261211_HolidaySurrogateKey extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Key holidays by an AUTO_INCREMENT id and keep day unique';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('holidays')) {
            return;
        }

        $this->alignName($schema);
        if (!$schema->getTable('holidays')->hasColumn('id')) {
            $this->addSurrogateKey($schema);
        }
    }

    private function alignName(Schema $schema): void
    {
        $table = $schema->getTable('holidays');
        if (!$table->hasColumn('name')) {
            return;
        }

        $name = $table->getColumn('name');
        $tooNarrow = Types::STRING === $name->getTypeName() && ($name->getLength() ?? 0) < 255;
        if (!$tooNarrow && $name->getNotnull() && '' === $name->getDefault()) {
            return;
        }

        // MODIFY rebuilds the whole column definition, so the live type, character
        // set, collation and comment are carried over rather than reset.
        /** @var array{COLUMN_TYPE: string, CHARACTER_SET_NAME: string, COLLATION_NAME: string, COLUMN_COMMENT: string} $live */
        $live = $this->connection->fetchAssociative("SELECT COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME, COLUMN_COMMENT FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'holidays' AND column_name = 'name'");
        $columnType = $tooNarrow ? 'VARCHAR(255)' : $live['COLUMN_TYPE'];
        $comment = '' === $live['COLUMN_COMMENT'] ? '' : ' COMMENT ' . $this->connection->quote($live['COLUMN_COMMENT']);

        $this->addSql("UPDATE holidays SET name = '' WHERE name IS NULL");
        $this->addSql(sprintf("ALTER TABLE holidays MODIFY name %s CHARACTER SET %s COLLATE %s NOT NULL DEFAULT ''%s", $columnType, $live['CHARACTER_SET_NAME'], $live['COLLATION_NAME'], $comment));
    }

    private function addSurrogateKey(Schema $schema): void
    {
        /** @var list<string> $duplicateDays a DATE column reads back as Y-m-d strings */
        $duplicateDays = $this->connection->fetchFirstColumn('SELECT day FROM holidays GROUP BY day HAVING COUNT(*) > 1 ORDER BY day');
        $this->abortIf(
            [] !== $duplicateDays,
            sprintf('holidays holds more than one row for %s; keep one row per day, then run the migrations again.', implode(', ', $duplicateDays)),
        );

        $dropPrimaryKey = null === $schema->getTable('holidays')->getPrimaryKeyConstraint() ? '' : 'DROP PRIMARY KEY, ';
        $this->addSql('ALTER TABLE holidays ' . $dropPrimaryKey . 'ADD COLUMN id INT(11) NOT NULL AUTO_INCREMENT FIRST, ADD PRIMARY KEY (id), ADD UNIQUE KEY uniq_holidays_day (day)');
    }

    // The widened name column stays: narrowing it again could cut names off.
    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('holidays')) {
            return;
        }

        $table = $schema->getTable('holidays');
        $primaryKey = $table->getPrimaryKeyConstraint();
        $keyedById = null !== $primaryKey
            && ['id'] === array_map(static fn (UnqualifiedName $column): string => $column->getIdentifier()->getValue(), $primaryKey->getColumnNames());
        $this->skipIf(
            !$keyedById || !$table->hasIndex('uniq_holidays_day'),
            'holidays is not keyed by id with uniq_holidays_day, so there is no surrogate key to reverse.',
        );

        $this->addSql('ALTER TABLE holidays DROP COLUMN id, DROP KEY uniq_holidays_day, ADD PRIMARY KEY (day)');
    }
}
