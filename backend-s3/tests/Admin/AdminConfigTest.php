<?php
declare(strict_types=1);

namespace S3Gateway\Tests\Admin;

use PHPUnit\Framework\TestCase;
use S3Gateway\Config;
use S3Gateway\Tests\ResetsConfig;

final class AdminConfigTest extends TestCase
{
    use ResetsConfig;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s3gw-admin-config-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        $this->resetConfig($this->dir . '/data');
    }

    protected function tearDown(): void
    {
        $this->cleanupDir($this->dir);
    }

    public function testDisabledByDefault(): void
    {
        $this->assertFalse(Config::adminEnabled());
        $this->assertSame('/admin', Config::adminPath());
        $this->assertSame('', Config::adminHost());
        $this->assertSame('', Config::adminUploadKey());
    }

    public function testAcceptsIniBooleanForms(): void
    {
        $this->setConfigValue('ADMIN_ENABLED', 'true');
        $this->assertTrue(Config::adminEnabled());

        $this->setConfigValue('ADMIN_ENABLED', 'TRUE');
        $this->assertTrue(Config::adminEnabled());

        // PHP's default INI scanner turns an unquoted `true` into "1".
        $this->setConfigValue('ADMIN_ENABLED', '1');
        $this->assertTrue(Config::adminEnabled());

        $this->setConfigValue('ADMIN_ENABLED', '');
        $this->assertFalse(Config::adminEnabled());
    }

    public function testPathNormalization(): void
    {
        $this->setConfigValue('ADMIN_PATH', 'console/');
        $this->assertSame('/console', Config::adminPath());

        $this->setConfigValue('ADMIN_PATH', '/');
        $this->assertSame('/admin', Config::adminPath());
    }

    public function testHostNormalization(): void
    {
        $this->setConfigValue('ADMIN_HOST', 'Admin.Example.COM:8443');
        $this->assertSame('admin.example.com', Config::adminHost());

        $this->setConfigValue('ADMIN_HOST', 'admin.example.com.');
        $this->assertSame('admin.example.com', Config::adminHost());
    }

    public function testDatabaseFileHonoursEnvOverride(): void
    {
        $override = $this->dir . '/custom.sqlite';
        s3gw_test_env('S3_ADMIN_DB', $override);

        try {
            $this->assertSame($override, Config::adminDatabaseFile());
        } finally {
            s3gw_test_unset_env('S3_ADMIN_DB');
        }
    }
}
