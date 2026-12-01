<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Database;

/**
 * Session handler backed by the admin SQLite database.
 *
 * Keeping sessions in the database gives the panel central revocation
 * ("sign out everywhere"), a session list with IP/user agent, and no reliance
 * on a writable session directory.
 */
final readonly class SqliteSessionHandler implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface
{
    /** Default absolute session lifetime (12 hours). */
    public const int DEFAULT_LIFETIME = 43200;

    public function __construct(
        private \PDO $pdo,
        private int $lifetime = self::DEFAULT_LIFETIME
    ) {
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        $stmt = $this->pdo->prepare(
            'SELECT data FROM sessions WHERE id = ? AND expires_at > ?'
        );
        $stmt->execute([$id, time()]);

        $data = $stmt->fetchColumn();

        return $data === false ? '' : (string)$data;
    }

    public function write(string $id, string $data): bool
    {
        $now = time();
        $stmt = $this->pdo->prepare(
            'INSERT INTO sessions (id, created_at, last_seen_at, expires_at, data)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(id) DO UPDATE SET
                 last_seen_at = excluded.last_seen_at,
                 expires_at = excluded.expires_at,
                 data = excluded.data'
        );

        return $stmt->execute([$id, $now, $now, $now + $this->lifetime, $data]);
    }

    public function destroy(string $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE id = ?');

        return $stmt->execute([$id]);
    }

    public function gc(int $max_lifetime): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE expires_at <= ?');
        $stmt->execute([time()]);

        return $stmt->rowCount();
    }

    /**
     * PHP 9 will require this method. Generating ids here also keeps the
     * format inside what validateId() accepts.
     */
    public function create_sid(): string
    {
        return 'sess-' . bin2hex(random_bytes(32));
    }

    public function validateId(string $id): bool
    {
        if (!preg_match('/^[A-Za-z0-9,-]{32,128}$/', $id)) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM sessions WHERE id = ? AND expires_at > ?'
        );
        $stmt->execute([$id, time()]);

        return $stmt->fetchColumn() !== false;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        $now = time();
        $stmt = $this->pdo->prepare(
            'UPDATE sessions SET last_seen_at = ?, expires_at = ? WHERE id = ?'
        );

        return $stmt->execute([$now, $now + $this->lifetime, $id]);
    }

    /**
     * Attach the authenticated user (and request metadata) to a session row.
     */
    public function attachUser(string $id, int $userId, string $ip, string $userAgent): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE sessions SET user_id = ?, ip = ?, user_agent = ? WHERE id = ?'
        );
        $stmt->execute([$userId, $ip, substr($userAgent, 0, 255), $id]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listForUser(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, ip, user_agent, created_at, last_seen_at, expires_at
             FROM sessions
             WHERE user_id = ? AND expires_at > ?
             ORDER BY last_seen_at DESC'
        );
        $stmt->execute([$userId, time()]);

        return $stmt->fetchAll();
    }

    public function deleteForUser(int $userId): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE user_id = ?');
        $stmt->execute([$userId]);

        return $stmt->rowCount();
    }

    public function deleteById(string $id): void
    {
        $this->destroy($id);
    }
}
