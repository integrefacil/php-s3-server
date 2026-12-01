<?php
declare(strict_types=1);

namespace S3Gateway\Tests\Storage;

use PHPUnit\Framework\TestCase;
use S3Gateway\Exception\S3Exception;
use S3Gateway\Storage\DiskGuard;

class DiskGuardTest extends TestCase
{
    public function testDisabledGuardDoesNothing(): void
    {
        $guard = new DiskGuard('/tmp', 0, static fn(string $path): int => 0);

        $this->assertFalse($guard->isEnabled());
        $this->assertNull($guard->freeBytes());
        $guard->assertCanWrite(1024);
        $guard->tick(8 * 1024 * 1024);
        $this->assertTrue(true);
    }

    public function testFreeSpaceAboveReservePasses(): void
    {
        $guard = new DiskGuard('/tmp', 1024, static fn(string $path): int => 4096);

        $this->assertSame(4096, $guard->freeBytes());
        $guard->assertCanWrite(1024);
        $this->assertTrue(true);
    }

    public function testIncomingWriteWouldCrossReserve(): void
    {
        $guard = new DiskGuard('/tmp', 1024, static fn(string $path): int => 2048);

        $this->expectException(S3Exception::class);
        $guard->assertCanWrite(1500);
    }

    public function testTimestampedErrorUses507Code(): void
    {
        $guard = new DiskGuard('/tmp', 1024, static fn(string $path): int => 100);

        try {
            $guard->assertCanWrite();
            $this->fail('Expected InsufficientStorage');
        } catch (S3Exception $e) {
            $this->assertSame('InsufficientStorage', $e->getS3Code());
            $this->assertSame(507, $e->getHttpStatus());
        }
    }

    public function testTicksRecheckOnlyAfterInterval(): void
    {
        $free = 4096;
        $guard = new DiskGuard('/tmp', 1024, static function (string $path) use (&$free): int {
            return $free;
        });

        // Below the 4 MiB interval: no check, so the drop is not noticed.
        $free = 0;
        $guard->tick(1024 * 1024);
        $this->assertTrue(true);

        $this->expectException(S3Exception::class);
        $guard->tick(4 * 1024 * 1024);
    }

    public function testUnreadableFreeSpaceIsIgnored(): void
    {
        $guard = new DiskGuard('/tmp', 1024, static fn(string $path): false => false);

        $this->assertNull($guard->freeBytes());
        $guard->assertCanWrite(1024);
        $this->assertTrue(true);
    }
}
