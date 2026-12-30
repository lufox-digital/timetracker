<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\Migrations\AbstractMigration;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

use function array_column;
use function basename;
use function preg_replace;

/**
 * The migration up and down on a table with one pair and one unit of two agent entries. It changes
 * the schema, so it runs on a copy of the table `entries`.
 *
 * @internal
 */
#[CoversNothing]
final class AgentBookingRuleMigrationTest extends TestCase
{
    private const string FILE = __DIR__ . '/../../migrations/Version20261230_AgentBookingRule.php';

    private const string TABLE = 'entries_migration_test';

    private Connection $connection;

    protected function setUp(): void
    {
        $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
        self::assertIsString($url);
        $this->connection = DriverManager::getConnection(new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql'])->parse($url));
        $this->connection->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE);
        $this->connection->executeStatement('CREATE TABLE ' . self::TABLE . ' LIKE entries');
        $this->connection->executeStatement($this->onTheCopy('ALTER TABLE entries ADD CONSTRAINT FK_migration_test_paired_entry FOREIGN KEY (paired_entry_id) REFERENCES entries (id) ON DELETE SET NULL'));
        $this->migrate('down');
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE);
        $this->connection->close();
    }

    public function testUpAllowsAUnitAndDownKeepsThePairs(): void
    {
        self::assertSame(['UNIQ_entries_paired_entry' => 0], $this->pairIndexes());
        self::assertFalse($this->hasRuleVersion());
        $this->storeEntry(1, 'agent');
        $this->storeEntry(2, 'human');
        $this->link(1, 2);
        $this->link(2, 1);

        $this->migrate('up');

        self::assertSame(['IDX_entries_paired_entry' => 1], $this->pairIndexes());
        self::assertTrue($this->hasRuleVersion());
        self::assertSame([1 => 2, 2 => 1], $this->links());
        self::assertSame([null, null], array_column($this->connection->fetchAllAssociative($this->onTheCopy('SELECT rule_version FROM entries')), 'rule_version'));

        // The human entry 5 points to its first agent entry 3; 4 is the second one.
        $this->storeEntry(3, 'agent');
        $this->storeEntry(4, 'agent');
        $this->storeEntry(5, 'human');
        $this->link(3, 5);
        $this->link(4, 5);
        $this->link(5, 3);

        $this->migrate('down');

        self::assertSame(['UNIQ_entries_paired_entry' => 0], $this->pairIndexes());
        self::assertFalse($this->hasRuleVersion());
        self::assertSame([1 => 2, 2 => 1, 3 => 5, 4 => null, 5 => 3], $this->links());
    }

    /** A token can give an agent entry another source while the rule is off. */
    public function testDownUnlinksAlsoASecondEntryThatIsNoAgentEntry(): void
    {
        $this->migrate('up');
        $this->storeEntry(3, 'agent');
        $this->storeEntry(4, 'human');
        $this->storeEntry(5, 'human');
        $this->link(3, 5);
        $this->link(4, 5);
        $this->link(5, 3);

        $this->migrate('down');

        self::assertSame(['UNIQ_entries_paired_entry' => 0], $this->pairIndexes());
        self::assertSame([3 => 5, 4 => null, 5 => 3], $this->links());
    }

    /** A run that stopped half-way can be repeated in both directions. */
    public function testBothDirectionsCanRunTwice(): void
    {
        $this->migrate('up');
        $this->migrate('up');
        self::assertSame(['IDX_entries_paired_entry' => 1], $this->pairIndexes());

        $this->migrate('down');
        $this->migrate('down');
        self::assertSame(['UNIQ_entries_paired_entry' => 0], $this->pairIndexes());
    }

    private function migrate(string $direction): void
    {
        require_once self::FILE;
        $class = 'DoctrineMigrations\\' . basename(self::FILE, '.php');
        $migration = new $class($this->connection, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);
        $schema = $this->connection->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($this->onTheCopy($query->getStatement()));
        }
    }

    /** The statement for the copy; index names keep the word "entries" inside. */
    private function onTheCopy(string $sql): string
    {
        return (string) preg_replace('/\bentries\b/', self::TABLE, $sql);
    }

    private function storeEntry(int $id, string $source): void
    {
        $this->connection->insert(self::TABLE, ['id' => $id, 'day' => '2023-10-24', 'start' => '10:00', 'end' => '10:05', 'ticket' => '', 'description' => '', 'duration' => 5, 'source' => $source]);
    }

    private function link(int $id, int $partner): void
    {
        $this->connection->update(self::TABLE, ['paired_entry_id' => $partner], ['id' => $id]);
    }

    /**
     * @return array<int|string, mixed> the partner of each entry
     */
    private function links(): array
    {
        return $this->connection->fetchAllKeyValue($this->onTheCopy('SELECT id, paired_entry_id FROM entries ORDER BY id'));
    }

    /**
     * @return array<int|string, mixed> name and Non_unique of each index on the link
     */
    private function pairIndexes(): array
    {
        return $this->connection->fetchAllKeyValue("SELECT INDEX_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'paired_entry_id' ORDER BY INDEX_NAME", [self::TABLE]);
    }

    private function hasRuleVersion(): bool
    {
        return false !== $this->connection->fetchOne("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'rule_version'", [self::TABLE]);
    }
}
