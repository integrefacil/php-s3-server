<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Database;

/**
 * Minimal sequential migrator backed by `PRAGMA user_version`.
 *
 * Files are named `NNN_description.sql`; the number is the schema version.
 * Each pending file runs inside a transaction so a failed migration leaves the
 * database at the previous version.
 */
final readonly class Migrator
{
    public function __construct(private string $directory)
    {
    }

    public function migrate(\PDO $pdo): int
    {
        $current = (int)$pdo->query('PRAGMA user_version')->fetchColumn();

        foreach ($this->pendingFiles($current) as $version => $file) {
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new \RuntimeException("Cannot read migration: {$file}");
            }

            $pdo->beginTransaction();
            try {
                $pdo->exec($sql);
                $pdo->exec('PRAGMA user_version = ' . $version);
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw new \RuntimeException("Migration {$version} failed: {$e->getMessage()}", 0, $e);
            }

            $current = $version;
        }

        return $current;
    }

    /**
     * @return array<int,string> version => absolute file path, sorted ascending
     */
    private function pendingFiles(int $current): array
    {
        $files = glob($this->directory . '/*.sql');
        if ($files === false) {
            return [];
        }

        $pending = [];
        foreach ($files as $file) {
            if (!preg_match('/^(\d+)_/', basename($file), $m)) {
                continue;
            }

            $version = (int)$m[1];
            if ($version > $current) {
                $pending[$version] = $file;
            }
        }

        ksort($pending, SORT_NUMERIC);

        return $pending;
    }
}
