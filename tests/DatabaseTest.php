<?php

declare(strict_types=1);

namespace Tests;

use App\Database\Connection;
use App\Database\Migrator;
use PDOException;
use PHPUnit\Framework\TestCase;

final class DatabaseTest extends TestCase
{
    public function testFileConnectionEnablesForeignKeysAndWalAndMigrationsAreIdempotent(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'planner-');
        try {
            $pdo = Connection::open($path);
            self::assertSame(1, (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn());
            self::assertSame('wal', $pdo->query('PRAGMA journal_mode')->fetchColumn());
            $migrator = new Migrator($pdo, dirname(__DIR__) . '/database/migrations');
            self::assertSame(['001_catalogue.sql', '002_recipe_imports.sql', '003_manual_calendar.sql', '004_automatic_planning.sql', '005_freezer.sql', '006_household_servings.sql', '007_shopping_and_optimisation.sql', '008_preference_refinement.sql'], $migrator->migrate());
            self::assertSame([], $migrator->migrate());
            self::assertSame(8, (int) $pdo->query('SELECT count(*) FROM schema_migrations')->fetchColumn());
            $pdo->exec("INSERT INTO ingredients (name) VALUES ('Salt')");
            $migrator->migrate();
            self::assertSame('Salt', $pdo->query('SELECT name FROM ingredients')->fetchColumn());
        } finally {
            unset($migrator, $pdo);
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function testFailedMigrationRollsBackSchemaAndVersion(): void
    {
        $directory = sys_get_temp_dir() . '/planner-migration-' . bin2hex(random_bytes(8));
        mkdir($directory);
        file_put_contents($directory . '/001_bad.sql', 'CREATE TABLE temporary_table (id INTEGER); INVALID SQL;');
        $pdo = Connection::open(':memory:');
        try {
            try {
                (new Migrator($pdo, $directory))->migrate();
                self::fail('Expected migration failure.');
            } catch (PDOException) {
                self::assertSame(0, (int) $pdo->query('SELECT count(*) FROM schema_migrations')->fetchColumn());
                self::assertFalse($pdo->query("SELECT name FROM sqlite_master WHERE name='temporary_table'")->fetchColumn());
            }
        } finally {
            unlink($directory . '/001_bad.sql');
            rmdir($directory);
        }
    }
}
