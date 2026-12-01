<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Security;

use S3Gateway\Admin\Database\SqliteSessionHandler;
use S3Gateway\Admin\Database\UserRepository;

/**
 * Password + optional TOTP authentication for the admin panel.
 */
final class AdminAuth
{
    public const int IDLE_TIMEOUT = 1800;
    public const int ABSOLUTE_TIMEOUT = 43200;
    private const int PENDING_TTL = 300;

    private const string SESSION_UID = 'admin_uid';
    private const string SESSION_LOGIN_AT = 'admin_login_at';
    private const string SESSION_LAST_SEEN = 'admin_last_seen';
    private const string SESSION_PENDING = 'admin_pending_uid';
    private const string SESSION_PENDING_AT = 'admin_pending_at';

    /** Valid Argon2id hash of a random value; used to equalize failed-login timing. */
    private const string DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$bFFid1lpTFlPZFp1R25Ieg$RSoV7y0nsX7M/leKQGHHohs5r/QYAohrvdLSf4yOMF8';

    /** @var array<string,mixed>|null */
    private ?array $user = null;
    private bool $resolved = false;

    public function __construct(
        private readonly UserRepository $users,
        private readonly SessionStore $session,
        private readonly SqliteSessionHandler $handler
    ) {
    }

    /**
     * @return 'ok'|'totp'|'invalid'
     */
    public function attempt(string $username, #[\SensitiveParameter] string $password): string
    {
        $user = $this->users->findByUsername($username);

        if ($user === null || (int)$user['disabled'] === 1) {
            // Equalize timing so unknown usernames are not distinguishable.
            password_verify($password, self::DUMMY_HASH);
            return 'invalid';
        }

        if (!password_verify($password, (string)$user['password_hash'])) {
            return 'invalid';
        }

        if (password_needs_rehash((string)$user['password_hash'], PASSWORD_ARGON2ID)) {
            $this->users->updatePassword((int)$user['id'], $password);
        }

        if ((int)$user['totp_enabled'] === 1 && is_string($user['totp_secret']) && $user['totp_secret'] !== '') {
            $this->session->set(self::SESSION_PENDING, (int)$user['id']);
            $this->session->set(self::SESSION_PENDING_AT, time());
            $this->session->remove(self::SESSION_UID);

            return 'totp';
        }

        $this->login($user);

        return 'ok';
    }

    public function completeTotp(string $code): bool
    {
        $uid = $this->session->get(self::SESSION_PENDING);
        $at = $this->session->get(self::SESSION_PENDING_AT);

        if (!is_int($uid) || !is_int($at) || (time() - $at) > self::PENDING_TTL) {
            $this->clearPending();
            return false;
        }

        $user = $this->users->findById($uid);
        if ($user === null || (int)$user['disabled'] === 1) {
            $this->clearPending();
            return false;
        }

        $secret = $user['totp_secret'];
        if (!is_string($secret) || !new Totp()->verify($secret, $code)) {
            return false;
        }

        $this->clearPending();
        $this->login($user);

        return true;
    }

    /**
     * @param array<string,mixed> $user
     */
    public function login(array $user): void
    {
        $this->session->regenerate();
        $this->session->set(self::SESSION_UID, (int)$user['id']);
        $this->session->set(self::SESSION_LOGIN_AT, time());
        $this->session->set(self::SESSION_LAST_SEEN, time());
        $this->session->remove(self::SESSION_PENDING);
        $this->session->remove(self::SESSION_PENDING_AT);

        $this->handler->attachUser(
            $this->session->id(),
            (int)$user['id'],
            $this->clientIp(),
            $this->userAgent()
        );
        $this->users->touchLogin((int)$user['id']);

        $this->user = $this->users->findById((int)$user['id']);
        $this->resolved = true;
    }

    public function logout(): void
    {
        $id = $this->session->id();
        if ($id !== '') {
            $this->handler->deleteById($id);
        }
        $this->session->destroy();
        $this->user = null;
        $this->resolved = true;
    }

    public function check(): bool
    {
        $uid = $this->session->get(self::SESSION_UID);
        if (!is_int($uid)) {
            return false;
        }

        $loginAt = $this->session->get(self::SESSION_LOGIN_AT);
        $lastSeen = $this->session->get(self::SESSION_LAST_SEEN);
        $now = time();

        if (!is_int($loginAt) || ($now - $loginAt) > self::ABSOLUTE_TIMEOUT) {
            $this->logout();
            return false;
        }

        if (!is_int($lastSeen) || ($now - $lastSeen) > self::IDLE_TIMEOUT) {
            $this->logout();
            return false;
        }

        $user = $this->users->findById($uid);
        if ($user === null || (int)$user['disabled'] === 1) {
            $this->logout();
            return false;
        }

        $this->session->set(self::SESSION_LAST_SEEN, $now);
        $this->user = $user;
        $this->resolved = true;

        return true;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function user(): ?array
    {
        if (!$this->resolved) {
            $this->check();
        }

        return $this->user;
    }

    public function username(): ?string
    {
        $user = $this->user();

        return $user === null ? null : (string)$user['username'];
    }

    public function verifyPassword(#[\SensitiveParameter] string $password): bool
    {
        $user = $this->user();

        return $user !== null && password_verify($password, (string)$user['password_hash']);
    }

    public function pendingTotp(): bool
    {
        $uid = $this->session->get(self::SESSION_PENDING);
        $at = $this->session->get(self::SESSION_PENDING_AT);

        return is_int($uid) && is_int($at) && (time() - $at) <= self::PENDING_TTL;
    }

    public function clearPending(): void
    {
        $this->session->remove(self::SESSION_PENDING);
        $this->session->remove(self::SESSION_PENDING_AT);
    }

    public function clientIp(): string
    {
        return (string)($_SERVER['REMOTE_ADDR'] ?? '');
    }

    public function userAgent(): string
    {
        return (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    }
}
