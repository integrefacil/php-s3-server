<?php
declare(strict_types=1);

namespace S3Gateway\Tests\Storage;

use PHPUnit\Framework\TestCase;
use S3Gateway\Config;
use S3Gateway\Exception\S3Exception;
use S3Gateway\Storage\QuotaGuard;
use S3Gateway\Storage\UsageStore;
use S3Gateway\Tests\ResetsConfig;

class QuotaGuardTest extends TestCase
{
    use ResetsConfig;

    private string $testDir;
    private UsageStore $store;
    private QuotaGuard $quota;

    protected function setUp(): void
    {
        $this->testDir = sys_get_temp_dir() . '/s3gateway_quota_test_' . uniqid();
        $this->resetConfig($this->testDir);
        mkdir($this->testDir, 0755, true);
        $this->store = new UsageStore($this->testDir);
        $this->quota = new QuotaGuard($this->store);
    }

    protected function tearDown(): void
    {
        $this->cleanupDir($this->testDir);
    }

    private function injectAccessKey(string $accessKeyId, array $data): void
    {
        $ref = new \ReflectionClass(Config::class);
        $keysProp = $ref->getProperty('accessKeys');
        $current = $keysProp->getValue() ?? [];
        $current[$accessKeyId] = $data;
        $keysProp->setValue(null, $current);
    }

    private function key(string $accessKeyId, array $allowedBuckets = ['*'], ?int $quota = null, ?int $maxObjects = null): void
    {
        $data = [
            'secret_key' => 's',
            'allowed_buckets' => $allowedBuckets,
            'file_max_size' => 0,
        ];

        if ($quota !== null) {
            $data['storage_quota'] = $quota;
        }
        if ($maxObjects !== null) {
            $data['max_objects'] = $maxObjects;
        }

        $this->injectAccessKey($accessKeyId, $data);
    }

    public function testUnlimitedBudgetReturnsZero(): void
    {
        $this->setConfigValue('MAX_UPLOAD_SIZE', '0');
        $this->setConfigValue('MAX_OBJECT_SIZE', '0');
        $this->key('k');

        $this->assertSame(0, $this->quota->maxUploadBytes('k'));
    }

    public function testQuotaRemainingBecomesTheBudget(): void
    {
        $this->setConfigValue('STORAGE_QUOTA', '1'); // 1024 bytes
        $this->key('k', ['bucket']);
        $this->store->recordObjectWrite('bucket', 0, false, 600);

        $this->assertSame(424, $this->quota->maxUploadBytes('k'));
        $this->assertSame(1024, $this->quota->maxUploadBytes('k', 600));
    }

    public function testDeclaredSizeOverQuotaThrowsQuotaExceeded(): void
    {
        $this->setConfigValue('STORAGE_QUOTA', '1');
        $this->key('k', ['bucket']);
        $this->store->recordObjectWrite('bucket', 0, false, 600);

        try {
            $this->quota->assertDeclaredSize('k', 500);
            $this->fail('Expected QuotaExceeded');
        } catch (S3Exception $e) {
            $this->assertSame('QuotaExceeded', $e->getS3Code());
            $this->assertSame(403, $e->getHttpStatus());
        }
    }

    public function testPerKeyQuotaOverridesGlobal(): void
    {
        $this->setConfigValue('STORAGE_QUOTA', '1');
        $this->key('k', ['bucket'], 2048);
        $this->store->recordObjectWrite('bucket', 0, false, 600);

        $this->assertSame(1448, $this->quota->maxUploadBytes('k'));
    }

    public function testExplicitZeroOnKeyMeansUnlimited(): void
    {
        $this->setConfigValue('STORAGE_QUOTA', '1');
        $this->setConfigValue('MAX_UPLOAD_SIZE', '0');
        $this->key('k', ['bucket'], 0);
        $this->store->recordObjectWrite('bucket', 0, false, 4096);

        $this->assertSame(0, $this->quota->maxUploadBytes('k'));
    }

    public function testWildcardKeySumsEveryBucket(): void
    {
        $this->setConfigValue('STORAGE_QUOTA', '2');
        $this->key('k', ['*']);
        $this->store->recordObjectWrite('a', 0, false, 500);
        $this->store->recordObjectWrite('b', 0, false, 700);

        $this->assertSame(848, $this->quota->maxUploadBytes('k'));
    }

    public function testBytesAccountingCreditsPartsAndOverwrites(): void
    {
        $this->setConfigValue('STORAGE_QUOTA', '2'); // 2048
        $this->key('k', ['bucket']);
        $this->store->recordObjectWrite('bucket', 0, false, 500);
        $this->store->recordPartWrite('bucket', 0, false, 600);

        // 2048 - 500 - 600 + 100 (overwrite) = 1048
        $this->quota->assertBytes('k', 1000, 100);
        $this->assertTrue(true);
    }

    public function testBytesAccountingRemovesAssembledParts(): void
    {
        $this->setConfigValue('STORAGE_QUOTA', '2'); // 2048
        $this->key('k', ['bucket']);
        $this->store->recordObjectWrite('bucket', 0, false, 500);
        $this->store->recordPartWrite('bucket', 0, false, 1200);

        // Pending parts become the final object: 2048 - 500 - 1200 + 1200 = 1548.
        $this->quota->assertBytes('k', 1200, 0, 1200);
        $this->assertTrue(true);
    }

    public function testObjectCapBlocksNewObject(): void
    {
        $this->setConfigValue('MAX_OBJECTS', '1');
        $this->key('k', ['bucket']);
        $this->store->recordObjectWrite('bucket', 0, false, 10);

        $this->expectException(S3Exception::class);
        $this->quota->assertObjects('k', 1);
    }

    public function testObjectCapAllowsOverwriteAndAssembly(): void
    {
        $this->setConfigValue('MAX_OBJECTS', '1');
        $this->key('k', ['bucket']);
        $this->store->recordObjectWrite('bucket', 0, false, 10);

        // Overwrite: no new inode.
        $this->quota->assertObjects('k', 0);

        // Two pending parts become a single object: 1 - 2 + 1 = 0 net new.
        $this->store->recordPartWrite('bucket', 0, false, 5);
        $this->store->recordPartWrite('bucket', 0, false, 5);
        $this->quota->assertObjects('k', 0, 2);
        $this->assertTrue(true);
    }
}
