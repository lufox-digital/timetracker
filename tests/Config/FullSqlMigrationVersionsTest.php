<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Config;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

use function array_diff;
use function array_values;
use function count;
use function file_get_contents;
use function glob;
use function preg_match;
use function preg_match_all;
use function sort;
use function str_replace;

/**
 * sql/full.sql seeds doctrine_migration_versions with every migration it already
 * contains, so a database built from it runs none of them. A migration missing
 * from that list is applied by the entrypoint's migrate step on a fresh install,
 * but never on a database built from the dump alone (the unit-test database), and
 * scripts/schema-drift-check.sh cannot see it: it migrates the seeded side too,
 * so both sides end up equal (#1127). With the row present, the drift check
 * compares the dump's schema against that migration, which covers the other half.
 *
 * Adding a migration therefore means adding its schema to sql/full.sql and its
 * row to the doctrine_migration_versions insert there.
 *
 * @internal
 */
#[CoversNothing]
final class FullSqlMigrationVersionsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    public function testEveryMigrationIsRecordedInFullSql(): void
    {
        $missing = array_values(array_diff($this->migrationClasses(), $this->seededVersions()));

        self::assertSame([], $missing, 'Migrations without a row in the doctrine_migration_versions insert of sql/full.sql; add the row and the schema change to the dump.');
    }

    public function testEveryRecordedVersionIsAMigration(): void
    {
        $unknown = array_values(array_diff($this->seededVersions(), $this->migrationClasses()));

        self::assertSame([], $unknown, 'Rows in the doctrine_migration_versions insert of sql/full.sql that name no migration under migrations/.');
    }

    /**
     * @return list<string> fully qualified class names, sorted
     */
    private function migrationClasses(): array
    {
        $config = Yaml::parseFile(self::ROOT . '/config/packages/doctrine_migrations.yaml');
        self::assertIsArray($config);
        self::assertIsArray($config['doctrine_migrations'] ?? null);
        $paths = $config['doctrine_migrations']['migrations_paths'] ?? null;
        self::assertIsArray($paths);

        $classes = [];
        foreach ($paths as $namespace => $directory) {
            self::assertIsString($namespace);
            self::assertIsString($directory);
            $classes = [...$classes, ...$this->classesIn($namespace, str_replace('%kernel.project_dir%', self::ROOT, $directory))];
        }

        // A glob or pattern that finds nothing would make the reverse check pass
        // vacuously; there were 30 migrations when this test was written.
        self::assertGreaterThanOrEqual(30, count($classes));
        sort($classes);

        return $classes;
    }

    /**
     * @return list<string>
     */
    private function classesIn(string $namespace, string $directory): array
    {
        $files = glob($directory . '/*.php');
        self::assertIsArray($files);

        $classes = [];
        foreach ($files as $file) {
            $source = file_get_contents($file);
            self::assertIsString($source);
            self::assertSame(1, preg_match('/^\s*(?:final\s+)?class\s+(\w+)\s+extends\s+AbstractMigration\b/m', $source, $match), $file . ' declares no migration class');
            $classes[] = $namespace . '\\' . $match[1];
        }

        return $classes;
    }

    /**
     * @return list<string> fully qualified class names as Doctrine stores them, sorted
     */
    private function seededVersions(): array
    {
        $dump = file_get_contents(self::ROOT . '/sql/full.sql');
        self::assertIsString($dump);
        self::assertSame(1, preg_match('/^INSERT INTO `doctrine_migration_versions`[^;]*;/m', $dump, $insert), 'sql/full.sql has no doctrine_migration_versions insert');

        // The dump escapes the namespace separator for MariaDB: 'DoctrineMigrations\\Version…'.
        preg_match_all("/^\('([\w\\\\]+)',/m", $insert[0], $rows);
        $versions = str_replace('\\\\', '\\', $rows[1]);
        self::assertGreaterThanOrEqual(29, count($versions));
        sort($versions);

        return $versions;
    }
}
