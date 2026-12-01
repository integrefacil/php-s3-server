<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Security;

/**
 * Small session abstraction so controllers never touch $_SESSION directly and
 * tests can run without native PHP sessions (which need a clean output buffer).
 */
interface SessionStore
{
    public function start(): void;

    public function get(string $key, mixed $default = null): mixed;

    public function set(string $key, mixed $value): void;

    public function remove(string $key): void;

    public function regenerate(): void;

    public function destroy(): void;

    public function id(): string;
}
