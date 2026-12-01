<?php
declare(strict_types=1);

namespace S3Gateway\Tests;

use PHPUnit\Framework\TestCase;
use S3Gateway\Config;

class ConfigTest extends TestCase
{
    use ResetsConfig;

    private string $testDir;

    protected function setUp(): void
    {
        $this->testDir = sys_get_temp_dir() . '/s3gateway_config_test_' . uniqid();
    }

    protected function tearDown(): void
    {
        s3gw_test_unset_env('APP_DEBUG');
        s3gw_test_unset_env('DATA_DIR');
        s3gw_test_unset_env('S3_CONFIG_FILE');
        s3gw_test_unset_env('S3_DATA_DIR');
        s3gw_test_unset_env('S3_TMP_DIR');
        s3gw_test_unset_env('S3_LOG_FILE');
        $this->resetConfigCache();
        $this->cleanupDir($this->testDir);
    }

    private function resetConfigCache(): void
    {
        $ref = new \ReflectionClass(Config::class);
        $ref->getProperty('config')->setValue(null, null);
        $ref->getProperty('accessKeys')->setValue(null, null);
    }

    public function testGetFromConfig(): void
    {
        $this->resetConfig($this->testDir);
        $this->setConfigValue('APP_DEBUG', 'true');
        $this->assertEquals('true', Config::get('APP_DEBUG'));
    }

    public function testGetDefault(): void
    {
        $this->resetConfig($this->testDir);
        $this->assertNull(Config::get('NONEXISTENT_KEY'));
        $this->assertEquals('default', Config::get('NONEXISTENT_KEY', 'default'));
    }

    public function testAppDebugTrue(): void
    {
        $this->resetConfig($this->testDir);
        $this->setConfigValue('APP_DEBUG', 'true');
        $this->assertTrue(Config::appDebug());
    }

    public function testAppDebugFalse(): void
    {
        $this->resetConfig($this->testDir);
        $this->setConfigValue('APP_DEBUG', 'false');
        $this->assertFalse(Config::appDebug());
    }

    public function testMaxKeysDefault(): void
    {
        $this->resetConfig($this->testDir);
        $this->assertEquals(100000, Config::maxKeys());
    }

    public function testMaxKeysConfigured(): void
    {
        $this->resetConfig($this->testDir);
        $this->setConfigValue('MAX_KEYS', '5000');
        $this->assertEquals(5000, Config::maxKeys());
    }

    public function testMaxTimestampSkewDefault(): void
    {
        $this->resetConfig($this->testDir);
        $this->assertEquals(300, Config::maxTimestampSkew());
    }

    public function testMaxUploadSizeDefault(): void
    {
        $this->resetConfig($this->testDir);
        // 8192 KB = 8388608 bytes (8 MB)
        $this->assertEquals(8388608, Config::maxUploadSize());
    }

    public function testMaxUploadSizeZeroMeansNoLimit(): void
    {
        $this->resetConfig($this->testDir);
        $this->setConfigValue('MAX_UPLOAD_SIZE', '0');
        $this->assertEquals(0, Config::maxUploadSize());
    }

    public function testStorageLimitDefaultsAreDisabled(): void
    {
        $this->resetConfig($this->testDir);
        $this->assertSame(0, Config::maxObjectSize());
        $this->assertSame(0, Config::storageQuota());
        $this->assertSame(0, Config::maxObjects());
        $this->assertSame(0, Config::minFreeSpace());
    }

    public function testStorageLimitConfigIsReadInBytes(): void
    {
        $this->resetConfig($this->testDir);
        $this->setConfigValue('MAX_OBJECT_SIZE', '100');
        $this->setConfigValue('STORAGE_QUOTA', '200');
        $this->setConfigValue('MAX_OBJECTS', '30');
        $this->setConfigValue('MIN_FREE_SPACE', '400');

        $this->assertSame(102400, Config::maxObjectSize());
        $this->assertSame(204800, Config::storageQuota());
        $this->assertSame(30, Config::maxObjects());
        $this->assertSame(409600, Config::minFreeSpace());
    }

    public function testPerKeyLimitsAreParsedFromIni(): void
    {
        $this->useConfigFile(<<<'INI'
            [general]
            STORAGE_QUOTA=2048
            MAX_OBJECTS=50

            [keys.client-a]
            secret_key=secret-a
            allowed_buckets=client-a,shared
            storage_quota=1024
            max_objects=10

            [keys.client-b]
            secret_key=secret-b
            allowed_buckets=client-b
            storage_quota=0
            max_objects=0
            INI);

        $this->assertSame(2048 * 1024, Config::storageQuota());
        $this->assertSame(50, Config::maxObjects());
        $this->assertSame(1024 * 1024, Config::getStorageQuota('client-a'));
        $this->assertSame(10, Config::getMaxObjects('client-a'));
        $this->assertSame(['client-a', 'shared'], Config::getAllowedBuckets('client-a'));

        // A key with no limits inherits the globals.
        $this->assertSame(2048 * 1024, Config::getStorageQuota('client-c'));
        $this->assertSame(50, Config::getMaxObjects('client-c'));

        // An explicit 0 on the key means unlimited, not "inherit".
        $this->assertSame(0, Config::getStorageQuota('client-b'));
        $this->assertSame(0, Config::getMaxObjects('client-b'));
    }

    private function useConfigFile(string $contents): void
    {
        if (!is_dir($this->testDir)) {
            mkdir($this->testDir, 0755, true);
        }

        $path = $this->testDir . '/config.ini';
        file_put_contents($path, $contents);
        s3gw_test_env('S3_CONFIG_FILE', $path);
        $this->resetConfigCache();
    }

    public function testMultipartUploadTtlDefault(): void
    {
        $this->resetConfig($this->testDir);
        $this->assertEquals(86400, Config::multipartUploadTtl());
    }

    public function testListBucketsCacheTimeoutDefault(): void
    {
        $this->resetConfig($this->testDir);
        $this->assertEquals(60, Config::listBucketsCacheTimeout());
    }

    public function testGetSecretKeyNotConfigured(): void
    {
        $this->resetConfig($this->testDir);
        $this->assertNull(Config::getSecretKey('unknown-key'));
    }

    public function testDataDir(): void
    {
        $this->resetConfig($this->testDir);
        $dataDir = Config::dataDir();
        $this->assertNotEmpty($dataDir);
    }

    public function testDataDirFallsBackWhenEmpty(): void
    {
        $this->resetConfig($this->testDir);
        $this->setConfigValue('DATA_DIR', '');
        $dataDir = Config::dataDir();
        $this->assertNotEmpty($dataDir);
        // Empty DATA_DIR must fall back to the default data dir (ends with '/data'),
        // never collapse to the project root (which would end with the project name).
        $this->assertStringEndsWith('/data', $dataDir);
    }

    public function testDataDirUsesS3DataDirEnvOverride(): void
    {
        $this->resetConfig($this->testDir);
        s3gw_test_env('S3_DATA_DIR', '/tmp/s3gateway-env-data');
        $this->assertSame('/tmp/s3gateway-env-data', Config::dataDir());
    }

    public function testTmpDirUsesS3TmpDirEnvOverride(): void
    {
        $this->resetConfig($this->testDir);
        s3gw_test_env('S3_TMP_DIR', '/tmp/s3gateway-env-tmp');
        $this->assertSame('/tmp/s3gateway-env-tmp', Config::tmpDir());
    }

    public function testLogFileUsesS3LogFileEnvOverride(): void
    {
        $this->resetConfig($this->testDir);
        s3gw_test_env('S3_LOG_FILE', '/tmp/s3gateway-env-error.log');
        $this->assertSame('/tmp/s3gateway-env-error.log', Config::logFile());
    }

    public function testConfigFileUsesS3ConfigFileEnvOverride(): void
    {
        if (!is_dir($this->testDir)) {
            mkdir($this->testDir, 0777, true);
        }
        $configFile = $this->testDir . '/config.ini';
        file_put_contents($configFile, "[general]\nMAX_KEYS=42\n");

        $this->resetConfigCache();
        s3gw_test_env('S3_CONFIG_FILE', $configFile);

        $this->assertSame(42, Config::maxKeys());
    }

    public function testResolvePathAbsoluteIsReturnedAsIs(): void
    {
        $this->resetConfig($this->testDir);
        $absolute = '/absolute/path/to/somewhere';
        $this->assertEquals($absolute, Config::resolvePath($absolute));
    }

    public function testResolvePathRelativeIsJoinedToProjectRoot(): void
    {
        $this->resetConfig($this->testDir);
        $resolved = Config::resolvePath('foo/bar');
        // Relative paths are resolved against the project src/ parent (project root).
        $this->assertStringEndsWith('foo/bar', $resolved);
        $this->assertStringNotContainsString('..', $resolved);
    }

    public function testTrustProxyHeadersDefaultFalse(): void
    {
        $this->resetConfig($this->testDir);
        $this->assertFalse(Config::trustProxyHeaders());
    }

    public function testTrustProxyHeadersTrueWhenConfigured(): void
    {
        $this->resetConfig($this->testDir);
        $this->setConfigValue('TRUST_PROXY_HEADERS', 'true');
        $this->assertTrue(Config::trustProxyHeaders());
    }

    public function testTrustProxyHeadersFalseWhenNotTrueLiteral(): void
    {
        $this->resetConfig($this->testDir);
        // Any value other than the literal 'true' must be treated as false,
        // so a misconfigured proxy header cannot silently enable spoofing.
        $this->setConfigValue('TRUST_PROXY_HEADERS', '1');
        $this->assertFalse(Config::trustProxyHeaders());
    }

    public function testLogFileDefaultsOutsideProject(): void
    {
        $this->resetConfig($this->testDir);
        $this->unsetConfigValue('TMP_DIR');
        $logFile = Config::logFile();
        // Default lives in the runtime root (parent of the project), never in
        // the app webroot or the project root.
        $this->assertStringStartsWith(S3_RUNTIME_ROOT, $logFile);
        $this->assertStringNotContainsString(S3_APP_ROOT . '/', $logFile . '/');
        $this->assertStringNotContainsString(S3_PROJECT_ROOT . '/', $logFile . '/');
        $this->assertStringEndsWith('/error_log', $logFile);
    }

    public function testLogFileConfiguredRelativeResolvesToProjectRoot(): void
    {
        $this->resetConfig($this->testDir);
        $this->unsetConfigValue('TMP_DIR');
        $this->setConfigValue('LOG_FILE', 'storage/error_log');
        $logFile = Config::logFile();
        $this->assertStringEndsWith('storage/error_log', $logFile);
        $this->assertStringNotContainsString('..', $logFile);
    }

    public function testLogFileConfiguredAbsoluteIsReturnedAsIs(): void
    {
        $this->resetConfig($this->testDir);
        $this->unsetConfigValue('TMP_DIR');
        $this->setConfigValue('LOG_FILE', '/var/log/s3gateway.log');
        $this->assertEquals('/var/log/s3gateway.log', Config::logFile());
    }

    public function testTmpDirDefaultsOutsideProject(): void
    {
        $this->resetConfig($this->testDir);
        $this->unsetConfigValue('TMP_DIR');
        $tmpDir = Config::tmpDir();
        $this->assertStringStartsWith(S3_RUNTIME_ROOT, $tmpDir);
        $this->assertStringEndsWith('/tmp', $tmpDir);
    }

    public function testTmpDirConfigured(): void
    {
        $this->resetConfig($this->testDir);
        $this->unsetConfigValue('TMP_DIR');
        $this->setConfigValue('TMP_DIR', '/custom/cache');
        $this->assertEquals('/custom/cache', Config::tmpDir());
    }

    public function testMaxTimestampSkewConfigured(): void
    {
        $this->resetConfig($this->testDir);
        $this->setConfigValue('MAX_TIMESTAMP_SKEW', '60');
        $this->assertEquals(60, Config::maxTimestampSkew());
    }

    public function testMaxUploadSizeConfiguredInBytes(): void
    {
        $this->resetConfig($this->testDir);
        // 100 KB = 102400 bytes
        $this->setConfigValue('MAX_UPLOAD_SIZE', '100');
        $this->assertEquals(102400, Config::maxUploadSize());
    }

    public function testMultipartUploadTtlConfigured(): void
    {
        $this->resetConfig($this->testDir);
        $this->setConfigValue('MULTIPART_UPLOAD_TTL', '3600');
        $this->assertEquals(3600, Config::multipartUploadTtl());
    }

    public function testListBucketsCacheTimeoutConfigured(): void
    {
        $this->resetConfig($this->testDir);
        $this->setConfigValue('LIST_BUCKETS_CACHE_TIMEOUT', '120');
        $this->assertEquals(120, Config::listBucketsCacheTimeout());
    }

    public function testListBucketsCacheTimeoutZeroDisablesCache(): void
    {
        $this->resetConfig($this->testDir);
        $this->setConfigValue('LIST_BUCKETS_CACHE_TIMEOUT', '0');
        $this->assertEquals(0, Config::listBucketsCacheTimeout());
    }

    // ─── Access key configuration ─────────────────────────────────────

    private function injectAccessKey(string $accessKeyId, array $data): void
    {
        $ref = new \ReflectionClass(Config::class);
        $keysProp = $ref->getProperty('accessKeys');
        $current = $keysProp->getValue() ?? [];
        $current[$accessKeyId] = $data;
        $keysProp->setValue(null, $current);
    }

    public function testGetSecretKeyReturnsConfiguredKey(): void
    {
        $this->resetConfig($this->testDir);
        $this->injectAccessKey('ak1', [
            'secret_key' => 'secret-1',
            'allowed_buckets' => ['*'],
            'file_max_size' => 0,
        ]);
        $this->assertEquals('secret-1', Config::getSecretKey('ak1'));
    }

    public function testGetFileMaxSizeReturnsBytesForConfiguredKey(): void
    {
        $this->resetConfig($this->testDir);
        // 256 KB -> 262144 bytes
        $this->injectAccessKey('sized-key', [
            'secret_key' => 's',
            'allowed_buckets' => ['*'],
            'file_max_size' => 262144,
        ]);
        $this->assertEquals(262144, Config::getFileMaxSize('sized-key'));
    }

    public function testGetFileMaxSizeZeroForUnknownKey(): void
    {
        $this->resetConfig($this->testDir);
        $this->assertEquals(0, Config::getFileMaxSize('unknown-key'));
    }

    public function testGetFileMaxSizeZeroWhenUnset(): void
    {
        $this->resetConfig($this->testDir);
        $this->injectAccessKey('nosize-key', [
            'secret_key' => 's',
            'allowed_buckets' => ['*'],
            'file_max_size' => 0,
        ]);
        $this->assertEquals(0, Config::getFileMaxSize('nosize-key'));
    }

    public function testIsBucketAllowedWildcardAllowsAnyBucket(): void
    {
        $this->resetConfig($this->testDir);
        $this->injectAccessKey('wildcard-key', [
            'secret_key' => 's',
            'allowed_buckets' => ['*'],
            'file_max_size' => 0,
        ]);
        $this->assertTrue(Config::isBucketAllowed('wildcard-key', 'anything'));
        $this->assertTrue(Config::isBucketAllowed('wildcard-key', 'other-bucket'));
    }

    public function testIsBucketAllowedSpecificListPermitsOnlyListedBuckets(): void
    {
        $this->resetConfig($this->testDir);
        $this->injectAccessKey('limited-key', [
            'secret_key' => 's',
            'allowed_buckets' => ['bucket-a', 'bucket-b'],
            'file_max_size' => 0,
        ]);
        $this->assertTrue(Config::isBucketAllowed('limited-key', 'bucket-a'));
        $this->assertTrue(Config::isBucketAllowed('limited-key', 'bucket-b'));
        $this->assertFalse(Config::isBucketAllowed('limited-key', 'bucket-c'));
    }

    public function testIsBucketAllowedFalseForUnknownAccessKey(): void
    {
        $this->resetConfig($this->testDir);
        // Unknown access key must never be allowed, regardless of bucket name.
        $this->assertFalse(Config::isBucketAllowed('unknown-key', 'any-bucket'));
    }

    public function testGetSecretKeyReturnsNullForUnknownKey(): void
    {
        $this->resetConfig($this->testDir);
        $this->assertNull(Config::getSecretKey('does-not-exist'));
    }
}
