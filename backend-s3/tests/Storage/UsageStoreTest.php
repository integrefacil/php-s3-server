<?php
declare(strict_types=1);

namespace S3Gateway\Tests\Storage;

use PHPUnit\Framework\TestCase;
use S3Gateway\Storage\UsageStore;
use S3Gateway\Tests\ResetsConfig;

class UsageStoreTest extends TestCase
{
    use ResetsConfig;

    private string $testDir;
    private UsageStore $store;

    protected function setUp(): void
    {
        $this->testDir = sys_get_temp_dir() . '/s3gateway_usage_test_' . uniqid();
        $this->resetConfig($this->testDir);
        mkdir($this->testDir, 0755, true);
        $this->store = new UsageStore($this->testDir);
    }

    protected function tearDown(): void
    {
        $this->cleanupDir($this->testDir);
    }

    public function testNewObjectAddsBytesAndObject(): void
    {
        $this->store->recordObjectWrite('bucket', 0, false, 100);

        $counters = $this->store->getBucket('bucket');
        $this->assertSame(100, $counters['bytes']);
        $this->assertSame(1, $counters['objects']);
        $this->assertSame(0, $counters['pending_bytes']);
        $this->assertSame(0, $counters['pending_parts']);
    }

    public function testOverwriteReplacesBytesWithoutAddingObject(): void
    {
        $this->store->recordObjectWrite('bucket', 0, false, 100);
        $this->store->recordObjectWrite('bucket', 100, true, 250);

        $counters = $this->store->getBucket('bucket');
        $this->assertSame(250, $counters['bytes']);
        $this->assertSame(1, $counters['objects']);
    }

    public function testDeleteFreesBytesAndObject(): void
    {
        $this->store->recordObjectWrite('bucket', 0, false, 100);
        $this->store->recordObjectDelete('bucket', 100);

        $this->assertSame(
            ['bytes' => 0, 'objects' => 0, 'pending_bytes' => 0, 'pending_parts' => 0],
            $this->store->getBucket('bucket')
        );
    }

    public function testPartCountersTrackPendingBytesAndReplacements(): void
    {
        $this->store->recordPartWrite('bucket', 0, false, 10);
        $this->assertSame(10, $this->store->getBucket('bucket')['pending_bytes']);
        $this->assertSame(1, $this->store->getBucket('bucket')['pending_parts']);

        $this->store->recordPartWrite('bucket', 10, true, 20);
        $this->assertSame(20, $this->store->getBucket('bucket')['pending_bytes']);
        $this->assertSame(1, $this->store->getBucket('bucket')['pending_parts']);

        $this->store->recordPartsRemoved('bucket', 20, 1);
        $this->assertSame(0, $this->store->getBucket('bucket')['pending_bytes']);
        $this->assertSame(0, $this->store->getBucket('bucket')['pending_parts']);
    }

    public function testTotalsSumOnlySelectedBuckets(): void
    {
        $this->store->recordObjectWrite('a', 0, false, 100);
        $this->store->recordObjectWrite('b', 0, false, 200);
        $this->store->recordObjectWrite('b', 200, true, 300);

        $this->assertSame(100, $this->store->getTotals(['a'])['bytes']);
        $this->assertSame(300, $this->store->getTotals(['b'])['bytes']);
        $this->assertSame(400, $this->store->getTotals(['a', 'b'])['bytes']);
        $this->assertSame(400, $this->store->getTotals(['*'])['bytes']);
        $this->assertSame(2, $this->store->getTotals(['*'])['objects']);
    }

    public function testRemoveBucketDeletesCounters(): void
    {
        $this->store->recordObjectWrite('bucket', 0, false, 100);
        $this->store->removeBucket('bucket');

        $this->assertSame(
            ['bytes' => 0, 'objects' => 0, 'pending_bytes' => 0, 'pending_parts' => 0],
            $this->store->getBucket('bucket')
        );
    }

    public function testMissingSnapshotIsRebuiltFromFilesystem(): void
    {
        $bucketDir = $this->testDir . '/photos';
        mkdir($bucketDir . '/nested', 0755, true);
        file_put_contents($bucketDir . '/first.txt', '12345');
        file_put_contents($bucketDir . '/nested/second.txt', '123');

        $partDir = $bucketDir . '/.multipart/0123456789abcdef0123456789abcdef';
        mkdir($partDir, 0755, true);
        file_put_contents($partDir . '/1', '1234567');
        file_put_contents($partDir . '/2', '123456789');

        // A stray temp file must not be counted as an object.
        file_put_contents($bucketDir . '/.deadbeef.tmp', 'ignored');

        $this->assertSame(5 + 3, $this->store->getBucket('photos')['bytes']);
        $this->assertSame(2, $this->store->getBucket('photos')['objects']);
        $this->assertSame(16, $this->store->getBucket('photos')['pending_bytes']);
        $this->assertSame(2, $this->store->getBucket('photos')['pending_parts']);
    }

    public function testCorruptSnapshotIsRebuilt(): void
    {
        $bucketDir = $this->testDir . '/docs';
        mkdir($bucketDir, 0755, true);
        file_put_contents($bucketDir . '/a.txt', 'hello');
        file_put_contents($this->testDir . '/.usage.json', '{not json');

        $this->assertSame(5, $this->store->getBucket('docs')['bytes']);
        $this->assertSame(1, $this->store->getBucket('docs')['objects']);
    }

    public function testRebuildReplacesStaleCounters(): void
    {
        $bucketDir = $this->testDir . '/docs';
        mkdir($bucketDir, 0755, true);
        file_put_contents($bucketDir . '/a.txt', 'hello');

        $this->store->recordObjectWrite('docs', 0, false, 999);
        $this->store->rebuild();

        $this->assertSame(5, $this->store->getBucket('docs')['bytes']);
        $this->assertSame(1, $this->store->getBucket('docs')['objects']);
    }
}
