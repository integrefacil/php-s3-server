<?php
declare(strict_types=1);

namespace S3Gateway\Tests\Admin;

use PHPUnit\Framework\TestCase;
use S3Gateway\Admin\Database\Migrator;

final class MigratorTest extends TestCase
{
    public function testMigratesFreshDatabaseToLatestVersion(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $migrator = new Migrator(dirname(__DIR__, 2) . '/src/Admin/migrations');
        $version = $migrator->migrate($pdo);

        $this->assertSame(1, $version);
        $this->assertSame(1, (int)$pdo->query('PRAGMA user_version')->fetchColumn());

        $tables = $pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name"
        )->fetchAll(\PDO::FETCH_COLUMN);

        foreach (['users', 'sessions', 'audit', 'login_attempts', 'settings_history'] as $table) {
            $this->assertContains($table, $tables);
        }
    }

    public function testSecondRunIsIdempotent(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $migrator = new Migrator(dirname(__DIR__, 2) . '/src/Admin/migrations');
        $migrator->migrate($pdo);

        $this->assertSame(1, $migrator->migrate($pdo));
        $this->assertSame(1, (int)$pdo->query('PRAGMA user_version')->fetchColumn());
    }
}
