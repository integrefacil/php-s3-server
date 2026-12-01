<?php
declare(strict_types=1);

namespace S3Gateway\Tests\Admin;

use PHPUnit\Framework\TestCase;
use S3Gateway\Admin\Database\Migrator;
use S3Gateway\Admin\Security\RateLimiter;

final class RateLimiterTest extends TestCase
{
    private RateLimiter $limiter;

    protected function setUp(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        new Migrator(dirname(__DIR__, 2) . '/src/Admin/migrations')->migrate($pdo);

        $this->limiter = new RateLimiter($pdo);
    }

    public function testNotLockedBeforeThreshold(): void
    {
        for ($i = 0; $i < RateLimiter::MAX_ATTEMPTS - 1; $i++) {
            $this->limiter->record('10.0.0.1', 'admin', false);
        }

        $this->assertSame(0, $this->limiter->retryAfter('10.0.0.1', 'admin'));
    }

    public function testLocksAfterThreshold(): void
    {
        for ($i = 0; $i < RateLimiter::MAX_ATTEMPTS; $i++) {
            $this->limiter->record('10.0.0.2', 'admin', false);
        }

        $wait = $this->limiter->retryAfter('10.0.0.2', 'admin');
        $this->assertGreaterThan(0, $wait);
        $this->assertLessThanOrEqual(RateLimiter::LOCK, $wait);
    }

    public function testLockIsScopedToIpOrUsername(): void
    {
        for ($i = 0; $i < RateLimiter::MAX_ATTEMPTS; $i++) {
            $this->limiter->record('10.0.0.3', 'admin', false);
        }

        $this->assertGreaterThan(0, $this->limiter->retryAfter('10.0.0.3', 'other'));
        $this->assertGreaterThan(0, $this->limiter->retryAfter('10.9.9.9', 'admin'));
        $this->assertSame(0, $this->limiter->retryAfter('10.9.9.9', 'other'));
    }

    public function testSuccessfulLoginClearsFailures(): void
    {
        for ($i = 0; $i < RateLimiter::MAX_ATTEMPTS; $i++) {
            $this->limiter->record('10.0.0.4', 'admin', false);
        }

        $this->limiter->clear('10.0.0.4', 'admin');
        $this->assertSame(0, $this->limiter->retryAfter('10.0.0.4', 'admin'));
    }
}
