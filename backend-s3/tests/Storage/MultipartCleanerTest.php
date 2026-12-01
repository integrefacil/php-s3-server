<?php
declare(strict_types=1);

namespace S3Gateway\Tests\Storage;

use PHPUnit\Framework\TestCase;
use S3Gateway\Storage\FileStorage;
use S3Gateway\Storage\MultipartCleaner;
use S3Gateway\Tests\ResetsConfig;

final class MultipartCleanerTest extends TestCase
{
    use ResetsConfig;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s3gw-multipart-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        $this->resetConfig($this->dir);
    }

    protected function tearDown(): void
    {
        $this->cleanupDir($this->dir);
    }

    public function testRemovesExpiredUploadsAndSkipsInvalidIds(): void
    {
        $bucket = $this->dir . '/bucket';
        $valid = $bucket . '/.multipart/' . str_repeat('a', 32);
        $invalid = $bucket . '/.multipart/not-an-upload-id';
        mkdir($valid, 0755, true);
        mkdir($invalid, 0755, true);

        $old = time() - 7200;
        file_put_contents($valid . '/1', 'part');
        file_put_contents($invalid . '/1', 'stray');
        touch($valid . '/1', $old);
        touch($invalid . '/1', $old);
        touch($valid, $old);
        touch($invalid, $old);

        $result = new MultipartCleaner(new FileStorage(), $this->dir)->cleanup(3600);

        $this->assertSame(1, $result['removed']);
        $this->assertDirectoryDoesNotExist($valid);
        // A malformed directory must not abort the whole cleanup.
        $this->assertDirectoryExists($invalid);
    }

    public function testKeepsActiveUploads(): void
    {
        $active = $this->dir . '/bucket/.multipart/' . str_repeat('b', 32);
        mkdir($active, 0755, true);
        file_put_contents($active . '/1', 'part');

        $result = new MultipartCleaner(new FileStorage(), $this->dir)->cleanup(3600);

        $this->assertSame(0, $result['removed']);
        $this->assertDirectoryExists($active);
    }
}
