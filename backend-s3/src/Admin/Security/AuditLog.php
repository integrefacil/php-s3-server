<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Security;

/**
 * Append-only audit trail stored in the admin database.
 */
final readonly class AuditLog
{
    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * @param array<string,mixed> $meta
     */
    public function record(
        ?string $actor,
        string $action,
        ?string $target = null,
        array $meta = [],
        string $ip = '',
        string $userAgent = ''
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO audit (at, actor, action, target, ip, user_agent, meta)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            time(),
            $actor,
            $action,
            $target,
            $ip,
            substr($userAgent, 0, 255),
            $meta === [] ? null : json_encode(
                $meta,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            ),
        ]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function page(int $limit, int $offset, ?string $action = null, ?string $actor = null): array
    {
        $where = [];
        $params = [];

        if ($action !== null && $action !== '') {
            $where[] = 'action = ?';
            $params[] = $action;
        }

        if ($actor !== null && $actor !== '') {
            $where[] = 'actor = ?';
            $params[] = $actor;
        }

        $sql = 'SELECT id, at, actor, action, target, ip, user_agent, meta FROM audit';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY id DESC LIMIT ? OFFSET ?';

        $params[] = max(1, min(200, $limit));
        $params[] = max(0, $offset);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public function count(?string $action = null, ?string $actor = null): int
    {
        $where = [];
        $params = [];

        if ($action !== null && $action !== '') {
            $where[] = 'action = ?';
            $params[] = $action;
        }

        if ($actor !== null && $actor !== '') {
            $where[] = 'actor = ?';
            $params[] = $actor;
        }

        $sql = 'SELECT COUNT(*) FROM audit';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int)$stmt->fetchColumn();
    }

    public function purgeOlderThan(int $seconds): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM audit WHERE at < ?');
        $stmt->execute([time() - $seconds]);

        return $stmt->rowCount();
    }

    /**
     * @return list<string>
     */
    public function distinctActions(): array
    {
        $stmt = $this->pdo->query('SELECT DISTINCT action FROM audit ORDER BY action');

        return array_map(strval(...), $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }
}
