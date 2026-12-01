<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Database;

/**
 * Opens the admin-only SQLite database.
 *
 * This database never holds object data or usage counters: the S3 data plane
 * must keep working without SQLite. It stores users, sessions, audit entries,
 * login attempts and settings history.
 */
final class Connection
{
    public static function open(string $file): \PDO
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create admin database directory: {$dir}");
        }

        $pdo = new \PDO('sqlite:' . $file, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);

        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA foreign_keys = ON');

        // The file is created by the first statement; enforce owner-only mode.
        @chmod($file, 0600);

        return $pdo;
    }
}
