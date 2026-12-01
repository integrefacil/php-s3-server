<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Security;

/**
 * Native PHP session wrapper with hardened cookie defaults.
 */
final class NativeSessionStore implements SessionStore
{
    private bool $started = false;

    public function __construct(
        private readonly \SessionHandlerInterface $handler,
        private readonly bool $secure = false
    ) {
    }

    public function start(): void
    {
        if ($this->started || session_status() === PHP_SESSION_ACTIVE) {
            $this->started = true;
            return;
        }

        if (headers_sent()) {
            throw new \RuntimeException('Cannot start the admin session: headers already sent');
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Strict');
        ini_set('session.cookie_secure', $this->secure ? '1' : '0');
        // session.sid_length / session.sid_bits_per_character are deprecated in
        // PHP 8.5; the custom handler generates ids through create_sid().
        ini_set('session.gc_maxlifetime', (string)\S3Gateway\Admin\Database\SqliteSessionHandler::DEFAULT_LIFETIME);

        // `__Host-` requires Secure + Path=/ + no Domain. Over plain HTTP (local
        // development) browsers reject it, so fall back to a plain name.
        session_name($this->secure ? '__Host-s3admin' : 's3admin');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $this->secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);

        session_set_save_handler($this->handler, true);
        session_start();
        $this->started = true;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public function destroy(): void
    {
        $_SESSION = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public function id(): string
    {
        return session_id();
    }
}
