<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Database;

/**
 * Users of the admin panel. Credentials live only here (Argon2id hashes).
 *
 * @phpstan-type UserRow array{id:int,username:string,password_hash:string,totp_secret:?string,totp_enabled:int,created_at:int,updated_at:int,last_login_at:?int,disabled:int}
 */
final readonly class UserRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    public function countEnabled(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM users WHERE disabled = 0')->fetchColumn();
    }

    /**
     * @return array<string,mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function findByUsername(string $username): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function all(): array
    {
        return $this->pdo->query('SELECT * FROM users ORDER BY username')->fetchAll();
    }

    public function create(string $username, #[\SensitiveParameter] string $password): int
    {
        $now = time();
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (username, password_hash, created_at, updated_at)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$username, password_hash($password, PASSWORD_ARGON2ID), $now, $now]);

        return (int)$this->pdo->lastInsertId();
    }

    public function updatePassword(int $id, #[\SensitiveParameter] string $password): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?'
        );
        $stmt->execute([password_hash($password, PASSWORD_ARGON2ID), time(), $id]);
    }

    /**
     * Generate a new TOTP secret. It stays unconfirmed until the user proves
     * possession with a valid code (see confirmTotp()).
     *
     * @return array{secret:string}
     */
    public function enableTotp(int $id): array
    {
        $totp = new \S3Gateway\Admin\Security\Totp();
        $secret = $totp->generateSecret();

        $stmt = $this->pdo->prepare(
            'UPDATE users SET totp_secret = ?, totp_enabled = 0, updated_at = ? WHERE id = ?'
        );
        $stmt->execute([$secret, time(), $id]);

        return ['secret' => $secret];
    }

    public function confirmTotp(int $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE users SET totp_enabled = 1, updated_at = ? WHERE id = ?'
        );
        $stmt->execute([time(), $id]);
    }

    public function disableTotp(int $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE users SET totp_enabled = 0, totp_secret = NULL, updated_at = ? WHERE id = ?'
        );
        $stmt->execute([time(), $id]);
    }

    public function touchLogin(int $id): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET last_login_at = ? WHERE id = ?');
        $stmt->execute([time(), $id]);
    }

    public function setDisabled(int $id, bool $disabled): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET disabled = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$disabled ? 1 : 0, time(), $id]);
    }
}
