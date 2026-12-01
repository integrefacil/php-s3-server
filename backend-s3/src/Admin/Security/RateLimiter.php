<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Security;

/**
 * Login throttling backed by the admin SQLite database.
 *
 * Failures are counted per (ip OR username) inside a sliding window. Once the
 * threshold is reached the pair is locked until the newest failure ages out.
 */
final readonly class RateLimiter
{
    public const int MAX_ATTEMPTS = 5;
    public const int WINDOW = 900;
    public const int LOCK = 900;

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * Seconds the caller must wait before trying again (0 = not locked).
     */
    public function retryAfter(string $ip, string $username): int
    {
        $since = time() - self::WINDOW;

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS attempts, MAX(at) AS last
             FROM login_attempts
             WHERE success = 0 AND at >= ? AND (ip = ? OR username = ?)'
        );
        $stmt->execute([$since, $ip, $username]);
        $row = $stmt->fetch();

        if (!is_array($row) || (int)$row['attempts'] < self::MAX_ATTEMPTS) {
            return 0;
        }

        $remaining = ((int)$row['last'] + self::LOCK) - time();

        return max(0, $remaining);
    }

    public function record(string $ip, string $username, bool $success): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO login_attempts (at, ip, username, success) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([time(), $ip, substr($username, 0, 128), $success ? 1 : 0]);
    }

    public function clear(string $ip, string $username): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM login_attempts WHERE success = 0 AND (ip = ? OR username = ?)'
        );
        $stmt->execute([$ip, $username]);
    }

    public function purgeOlderThan(int $seconds): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM login_attempts WHERE at < ?');
        $stmt->execute([time() - $seconds]);

        return $stmt->rowCount();
    }
}
