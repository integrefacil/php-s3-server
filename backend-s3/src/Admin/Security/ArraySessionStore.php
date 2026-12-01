<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Security;

/**
 * In-memory session store used by tests.
 */
final class ArraySessionStore implements SessionStore
{
    private string $id = 'test-session-id-000000000000000000000000';

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(private array $data = [])
    {
    }

    public function start(): void
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($this->data[$key]);
    }

    public function regenerate(): void
    {
        $this->id = 'test-session-id-' . bin2hex(random_bytes(16));
    }

    public function destroy(): void
    {
        $this->data = [];
        $this->id = '';
    }

    public function id(): string
    {
        return $this->id;
    }

    /**
     * @return array<string,mixed>
     */
    public function all(): array
    {
        return $this->data;
    }
}
