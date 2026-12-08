<?php

declare(strict_types=1);

namespace LunvexMail\Database;

use PDO;
use RuntimeException;

/**
 * Idempotent SQL schema migration runner backed by schema_migrations.
 */
final class Migrator
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $migrationsDir,
    ) {
    }

    /**
     * Applies all pending *.sql migrations in filename order and returns newly applied versions.
     *
     * @return list<string>
     */
    public function migrate(): array
    {
        if (!is_dir($this->migrationsDir)) {
            throw new RuntimeException(sprintf('Migrations directory "%s" does not exist.', $this->migrationsDir));
        }

        $this->ensureMigrationsTable();
        $applied = $this->getAppliedVersions();

        $files = glob($this->migrationsDir . '/*.sql');
        if ($files === false) {
            throw new RuntimeException('Failed to list migration files.');
        }
        sort($files, SORT_STRING);

        $newlyApplied = [];
        foreach ($files as $filePath) {
            $version = basename($filePath, '.sql');
            if (in_array($version, $applied, true)) {
                continue;
            }

            $sql = file_get_contents($filePath);
            if ($sql === false) {
                throw new RuntimeException(sprintf('Failed to read migration "%s".', $filePath));
            }

            foreach (self::splitStatements($sql) as $statement) {
                $this->pdo->exec($statement);
            }

            $stmt = $this->pdo->prepare(
                'INSERT INTO schema_migrations (version, applied_at) VALUES (:version, UTC_TIMESTAMP())'
            );
            $stmt->execute(['version' => $version]);
            $newlyApplied[] = $version;
        }

        return $newlyApplied;
    }

    /**
     * Ensures the primary mail domain exists in mail_domains (idempotent).
     */
    public function ensurePrimaryDomain(string $domain): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM mail_domains WHERE domain = :domain LIMIT 1');
        $stmt->execute(['domain' => $domain]);
        $existingId = $stmt->fetchColumn();
        if ($existingId !== false) {
            return (int) $existingId;
        }

        try {
            $insert = $this->pdo->prepare(
                'INSERT INTO mail_domains (domain, status, is_active, is_primary, is_default, created_at, updated_at)
                 VALUES (:domain, \'active\', 1, 1, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            );
            $insert->execute(['domain' => $domain]);
        } catch (\Throwable) {
            $insert = $this->pdo->prepare(
                'INSERT INTO mail_domains (domain, is_active, is_primary, created_at) VALUES (:domain, 1, 1, UTC_TIMESTAMP())'
            );
            $insert->execute(['domain' => $domain]);
        }

        return (int) $this->pdo->lastInsertId();
    }

    private function ensureMigrationsTable(): void
    {
        try {
            $this->pdo->query('SELECT 1 FROM schema_migrations LIMIT 1');
            return;
        } catch (\Throwable) {
            // Table absent on fresh installation; create when DDL privileges are present
        }

        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(64) NOT NULL PRIMARY KEY,
                applied_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /**
     * @return list<string>
     */
    private function getAppliedVersions(): array
    {
        $rows = $this->pdo->query('SELECT version FROM schema_migrations ORDER BY version ASC')->fetchAll(PDO::FETCH_COLUMN);

        return array_map(static fn (mixed $v): string => (string) $v, $rows);
    }

    /**
     * Splits SQL script on semicolon line endings while stripping single-line comments.
     *
     * @return list<string>
     */
    public static function splitStatements(string $sql): array
    {
        $lines = preg_split('/\r?\n/', $sql) ?: [];
        $cleanLines = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if (str_starts_with($trimmed, '--')) {
                continue;
            }
            $cleanLines[] = $line;
        }

        $buffer = implode("\n", $cleanLines);
        $parts = preg_split('/;\s*(?:\n|$)/', $buffer) ?: [];

        $statements = [];
        foreach ($parts as $part) {
            $stmt = trim($part);
            if ($stmt !== '') {
                $statements[] = $stmt;
            }
        }

        return $statements;
    }
}
