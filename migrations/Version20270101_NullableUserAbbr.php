<?php

/*
 * Copyright (c) 2027 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

use function is_array;
use function sprintf;

/**
 * A database that an old version created has users.abbr as NOT NULL without a default, so it
 * refuses an account without a short name. The column keeps its type and its collation.
 */
final class Version20270101_NullableUserAbbr extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow a missing user abbreviation on installations with a NOT NULL column';
    }

    public function up(Schema $schema): void
    {
        /** @var array{COLUMN_TYPE: string, CHARACTER_SET_NAME: string, COLLATION_NAME: string}|false $column */
        $column = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME
                  FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'users'
                   AND COLUMN_NAME = 'abbr'
                   AND IS_NULLABLE = 'NO'
                SQL,
        );

        if (is_array($column)) {
            $this->addSql(sprintf(
                'ALTER TABLE users MODIFY abbr %s CHARACTER SET %s COLLATE %s DEFAULT NULL',
                $column['COLUMN_TYPE'],
                $column['CHARACTER_SET_NAME'],
                $column['COLLATION_NAME'],
            ));
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('New installations already allowed a missing user abbreviation.');
    }
}
