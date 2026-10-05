<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;
use Throwable;

final class Migrator
{
    public function __construct(private PDO $pdo, private string $directory) {}

    /** @return list<string> Applied migration filenames. */
    public function migrate(): array
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $files = glob($this->directory . '/*.sql');
        if ($files === false) {
            throw new RuntimeException('Cannot read migrations.');
        }
        sort($files, SORT_STRING);
        $applied = [];
        foreach ($files as $file) {
            // Serialize migrators before checking whether a version has already run.
            $this->pdo->exec('BEGIN IMMEDIATE');
            try {
                $version = basename($file);
                $query = $this->pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ?');
                $query->execute([$version]);
                if (!$query->fetchColumn()) {
                    $sql = file_get_contents($file);
                    if ($sql === false) {
                        throw new RuntimeException('Cannot read migration: ' . $version);
                    }
                    $this->pdo->exec($sql);
                    $this->pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$version]);
                    $applied[] = $version;
                }
                $this->pdo->exec('COMMIT');
            } catch (Throwable $error) {
                $this->pdo->exec('ROLLBACK');
                throw $error;
            }
        }
        return $applied;
    }
}
