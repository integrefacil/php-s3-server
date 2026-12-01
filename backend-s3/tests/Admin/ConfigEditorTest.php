<?php
declare(strict_types=1);

namespace S3Gateway\Tests\Admin;

use PHPUnit\Framework\TestCase;
use S3Gateway\Admin\Support\ConfigEditor;
use S3Gateway\Tests\ResetsConfig;

final class ConfigEditorTest extends TestCase
{
    use ResetsConfig;

    private string $dir;
    private string $file;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s3gw-config-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        $this->file = $this->dir . '/config.ini';

        $this->resetConfig($this->dir . '/data');

        file_put_contents($this->file, <<<'INI'
; original comment
[general]
APP_DEBUG="false"
MAX_UPLOAD_SIZE=8192
CUSTOM_UNKNOWN=keep-me

[keys.alpha]
secret_key="super-secret-key-with-enough-length"
allowed_buckets=bucket-a
file_max_size=1024
INI);
    }

    protected function tearDown(): void
    {
        $this->cleanupDir($this->dir);
    }

    public function testReadPreservesUnknownKeys(): void
    {
        $model = new ConfigEditor($this->file)->read();

        $this->assertSame('keep-me', $model['general']['CUSTOM_UNKNOWN']);
        $this->assertSame('bucket-a', $model['keys']['alpha']['allowed_buckets']);
    }

    public function testSetGeneralValuesWritesQuotedBooleans(): void
    {
        $changes = new ConfigEditor($this->file)->setGeneralValues([
            'MAX_OBJECT_SIZE' => '2048',
            'APP_DEBUG' => 'true',
        ]);

        $this->assertArrayHasKey('MAX_OBJECT_SIZE', $changes);
        $this->assertSame('false', $changes['APP_DEBUG']['old']);
        $this->assertSame('true', $changes['APP_DEBUG']['new']);

        $parsed = parse_ini_file($this->file, true);
        $this->assertIsArray($parsed);
        $this->assertSame('true', $parsed['general']['APP_DEBUG']);
        $this->assertSame('2048', $parsed['general']['MAX_OBJECT_SIZE']);
        $this->assertSame('keep-me', $parsed['general']['CUSTOM_UNKNOWN']);
    }

    public function testSaveKeyCreatesAndUpdates(): void
    {
        $editor = new ConfigEditor($this->file);

        $editor->saveKey('beta', [
            'secret_key' => str_repeat('b', 32),
            'allowed_buckets' => 'bucket-a, bucket-b',
            'storage_quota' => 4096,
            'max_objects' => 100,
        ]);

        $model = $editor->read();
        $this->assertSame('bucket-a, bucket-b', $model['keys']['beta']['allowed_buckets']);
        $this->assertSame('4096', $model['keys']['beta']['storage_quota']);
        $this->assertSame('100', $model['keys']['beta']['max_objects']);

        $editor->saveKey('beta', [
            'allowed_buckets' => 'bucket-a',
            'storage_quota' => null,
            'max_objects' => null,
        ]);

        $model = $editor->read();
        $this->assertSame('bucket-a', $model['keys']['beta']['allowed_buckets']);
        $this->assertArrayNotHasKey('storage_quota', $model['keys']['beta']);
        $this->assertArrayNotHasKey('max_objects', $model['keys']['beta']);
    }

    public function testDeleteKey(): void
    {
        $editor = new ConfigEditor($this->file);
        $editor->deleteKey('alpha');

        $this->assertArrayNotHasKey('alpha', $editor->read()['keys']);
    }

    public function testRejectsInvalidInteger(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ConfigEditor($this->file)->setGeneralValues(['MAX_UPLOAD_SIZE' => 'abc']);
    }

    public function testRejectsUnknownGeneralKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ConfigEditor($this->file)->setGeneralValues(['NOT_A_KEY' => '1']);
    }

    public function testRejectsSchemeInAdminHost(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ConfigEditor($this->file)->setGeneralValues([
            'ADMIN_HOST' => 'https://admin.example.com',
        ]);
    }

    public function testRejectsInvalidBucketName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ConfigEditor($this->file)->saveKey('gamma', [
            'secret_key' => str_repeat('c', 32),
            'allowed_buckets' => 'Bad_Bucket',
        ]);
    }

    public function testCreatesBackupBeforeWriting(): void
    {
        new ConfigEditor($this->file)->setGeneralValues(['APP_DEBUG' => 'true']);

        $backups = glob($this->file . '.bak-*');
        $this->assertIsArray($backups);
        $this->assertNotEmpty($backups);
        $this->assertStringContainsString('super-secret-key', (string)file_get_contents($backups[0]));
    }
}
