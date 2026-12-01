<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Security;

/**
 * Per-session synchronizer token.
 */
final readonly class Csrf
{
    private const string SESSION_KEY = 'admin_csrf';

    public function __construct(private SessionStore $session)
    {
    }

    public function token(): string
    {
        $token = $this->session->get(self::SESSION_KEY);
        if (!is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(32));
            $this->session->set(self::SESSION_KEY, $token);
        }

        return $token;
    }

    public function validate(?string $submitted): bool
    {
        $expected = $this->session->get(self::SESSION_KEY);
        if (!is_string($expected) || $expected === '' || $submitted === null) {
            return false;
        }

        return hash_equals($expected, $submitted);
    }

    public function rotate(): void
    {
        $this->session->set(self::SESSION_KEY, bin2hex(random_bytes(32)));
    }
}
