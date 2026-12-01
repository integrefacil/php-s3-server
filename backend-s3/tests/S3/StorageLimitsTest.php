<?php
declare(strict_types=1);

namespace S3Gateway\Tests\S3;

use PHPUnit\Framework\TestCase;
use S3Gateway\Config;
use S3Gateway\Exception\S3Exception;
use S3Gateway\Http\Request;
use S3Gateway\Http\Response;
use S3Gateway\S3\MultipartController;
use S3Gateway\S3\ObjectController;
use S3Gateway\Storage\FileStorage;
use S3Gateway\Tests\ResetsConfig;

class StorageLimitsTest extends TestCase
{
    use ResetsConfig;

    private string $testDir;
    private FileStorage $storage;
    private ObjectController $objects;
    private MultipartController $multipart;

    protected function setUp(): void
    {
        $this->testDir = sys_get_temp_dir() . '/s3gateway_limits_test_' . uniqid();
        $this->resetConfig($this->testDir);
        $this->setConfigValue('LIST_BUCKETS_CACHE_TIMEOUT', '0');
        $this->storage = new FileStorage();
        $this->objects = new ObjectController($this->storage);
        $this->multipart = new MultipartController($this->storage);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['CONTENT_LENGTH'], $_SERVER['CONTENT_TYPE'], $_SERVER['HTTP_HOST']);
        $this->cleanupDir($this->testDir);
    }

    private function injectKey(
        string $accessKeyId,
        array $allowedBuckets,
        ?int $quota = null,
        ?int $maxObjects = null,
        int $fileMaxSize = 0
    ): void {
        $data = [
            'secret_key' => 's',
            'allowed_buckets' => $allowedBuckets,
            'file_max_size' => $fileMaxSize,
        ];
        if ($quota !== null) {
            $data['storage_quota'] = $quota;
        }
        if ($maxObjects !== null) {
            $data['max_objects'] = $maxObjects;
        }

        $ref = new \ReflectionClass(Config::class);
        $keysProp = $ref->getProperty('accessKeys');
        $current = $keysProp->getValue() ?? [];
        $current[$accessKeyId] = $data;
        $keysProp->setValue(null, $current);
    }

    private function request(string $method, string $uri, string $query = '', ?string $body = null): Request
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['QUERY_STRING'] = $query;

        if ($body !== null) {
            $_SERVER['CONTENT_LENGTH'] = (string)strlen($body);
        } else {
            unset($_SERVER['CONTENT_LENGTH']);
        }

        $request = new Request();
        if ($body !== null) {
            new \ReflectionProperty(Request::class, 'body')->setValue($request, $body);
        }

        return $request;
    }

    private function put(string $key, string $body, string $accessKeyId = 'k'): void
    {
        $this->objects->putObject(
            $this->request('PUT', "/quota-bucket/{$key}", '', $body),
            new Response(),
            $accessKeyId
        );
    }

    public function testPutRejectsWhenQuotaWouldBeExceeded(): void
    {
        $this->storage->createBucket('quota-bucket');
        $this->injectKey('k', ['quota-bucket'], 1024);

        $this->put('a.txt', str_repeat('a', 600));
        $this->assertTrue($this->storage->objectExists('quota-bucket', 'a.txt'));

        try {
            $this->put('b.txt', str_repeat('b', 600));
            $this->fail('Expected QuotaExceeded');
        } catch (S3Exception $e) {
            $this->assertSame('QuotaExceeded', $e->getS3Code());
        }

        $this->assertFalse($this->storage->objectExists('quota-bucket', 'b.txt'));
        $this->assertSame(600, $this->storage->getUsageStore()->getBucket('quota-bucket')['bytes']);
    }

    public function testOverwriteCreditsTheReplacedObject(): void
    {
        $this->storage->createBucket('quota-bucket');
        $this->injectKey('k', ['quota-bucket'], 1024);

        $this->put('a.txt', str_repeat('a', 600));
        $this->put('a.txt', str_repeat('b', 900));

        $this->assertSame(900, $this->storage->getUsageStore()->getBucket('quota-bucket')['bytes']);
        $this->assertSame(900, (int)filesize($this->testDir . '/quota-bucket/a.txt'));
    }

    public function testDeleteFreesQuota(): void
    {
        $this->storage->createBucket('quota-bucket');
        $this->injectKey('k', ['quota-bucket'], 1024);

        $this->put('a.txt', str_repeat('a', 900));
        $this->storage->deleteObject('quota-bucket', 'a.txt');
        $this->put('b.txt', str_repeat('b', 900));

        $this->assertTrue($this->storage->objectExists('quota-bucket', 'b.txt'));
    }

    public function testObjectCapBlocksANewKeyButAllowsOverwrite(): void
    {
        $this->setConfigValue('MAX_OBJECTS', '1');
        $this->storage->createBucket('quota-bucket');
        $this->injectKey('k', ['quota-bucket']);

        $this->put('a.txt', 'one');

        try {
            $this->put('b.txt', 'two');
            $this->fail('Expected QuotaExceeded');
        } catch (S3Exception $e) {
            $this->assertSame('QuotaExceeded', $e->getS3Code());
        }

        $this->put('a.txt', 'replaced');
        $this->assertSame('replaced', file_get_contents($this->testDir . '/quota-bucket/a.txt'));
    }

    public function testCopyCountsAgainstTheQuotaAndCreditsOverwrite(): void
    {
        $this->setConfigValue('STORAGE_QUOTA', '1'); // 1024
        $this->storage->createBucket('quota-bucket');
        $this->injectKey('k', ['quota-bucket']);
        $this->storage->putObjectFromString('quota-bucket', 'source.txt', str_repeat('s', 600));

        // Copying would need 1200 bytes in total.
        $_SERVER['HTTP_X_AMZ_COPY_SOURCE'] = '/quota-bucket/source.txt';
        try {
            $this->objects->putObject(
                $this->request('PUT', '/quota-bucket/copy.txt', '', ''),
                $this->silentResponse(),
                'k'
            );
            $this->fail('Expected QuotaExceeded');
        } catch (S3Exception $e) {
            $this->assertSame('QuotaExceeded', $e->getS3Code());
        } finally {
            unset($_SERVER['HTTP_X_AMZ_COPY_SOURCE']);
        }
    }

    public function testCopySucceedsWhenQuotaAllowsIt(): void
    {
        $this->setConfigValue('STORAGE_QUOTA', '2'); // 2048
        $this->storage->createBucket('quota-bucket');
        $this->injectKey('k', ['quota-bucket']);
        $this->storage->putObjectFromString('quota-bucket', 'source.txt', str_repeat('s', 600));

        $_SERVER['HTTP_X_AMZ_COPY_SOURCE'] = '/quota-bucket/source.txt';
        try {
            $this->objects->putObject(
                $this->request('PUT', '/quota-bucket/copy.txt', '', ''),
                $this->silentResponse(),
                'k'
            );
        } finally {
            unset($_SERVER['HTTP_X_AMZ_COPY_SOURCE']);
        }

        $this->assertTrue($this->storage->objectExists('quota-bucket', 'copy.txt'));
        $this->assertSame(1200, $this->storage->getUsageStore()->getBucket('quota-bucket')['bytes']);
    }

    public function testMaxObjectSizeRejectsLargeSinglePut(): void
    {
        $this->setConfigValue('MAX_OBJECT_SIZE', '1'); // 1 KB
        $this->storage->createBucket('quota-bucket');
        $this->injectKey('k', ['quota-bucket']);

        try {
            $this->put('big.bin', str_repeat('a', 1500));
            $this->fail('Expected EntityTooLarge');
        } catch (S3Exception $e) {
            $this->assertSame('EntityTooLarge', $e->getS3Code());
        }

        $this->put('ok.bin', str_repeat('a', 600));
        $this->assertTrue($this->storage->objectExists('quota-bucket', 'ok.bin'));
    }

    public function testCopyHonoursMaxObjectSize(): void
    {
        $this->setConfigValue('MAX_OBJECT_SIZE', '1'); // 1 KB
        $this->storage->createBucket('quota-bucket');
        $this->injectKey('k', ['quota-bucket']);
        $this->storage->putObjectFromString('quota-bucket', 'large.bin', str_repeat('x', 1500));

        $_SERVER['HTTP_X_AMZ_COPY_SOURCE'] = '/quota-bucket/large.bin';
        try {
            $this->objects->putObject(
                $this->request('PUT', '/quota-bucket/copy.bin', '', ''),
                $this->silentResponse(),
                'k'
            );
            $this->fail('Expected EntityTooLarge');
        } catch (S3Exception $e) {
            $this->assertSame('EntityTooLarge', $e->getS3Code());
        } finally {
            unset($_SERVER['HTTP_X_AMZ_COPY_SOURCE']);
        }

        $this->assertFalse($this->storage->objectExists('quota-bucket', 'copy.bin'));
    }

    public function testDiskReserveBlocksUploadWith507(): void
    {
        $this->storage->createBucket('quota-bucket');
        $this->injectKey('k', ['quota-bucket']);

        $guard = new \S3Gateway\Storage\DiskGuard(
            $this->testDir,
            1024,
            static fn(string $path): int => 2048
        );
        $storage = new FileStorage(null, $guard);
        $controller = new ObjectController($storage);

        try {
            $controller->putObject(
                $this->request('PUT', '/quota-bucket/a.bin', '', str_repeat('a', 1500)),
                new Response(),
                'k'
            );
            $this->fail('Expected InsufficientStorage');
        } catch (S3Exception $e) {
            $this->assertSame('InsufficientStorage', $e->getS3Code());
            $this->assertSame(507, $e->getHttpStatus());
        }

        $this->assertFalse($storage->objectExists('quota-bucket', 'a.bin'));
    }

    public function testMultipartCanExceedMaxUploadSize(): void
    {
        $this->setConfigValue('MAX_UPLOAD_SIZE', '1'); // 1 KB per request/part
        $this->storage->createBucket('quota-bucket');
        $this->injectKey('k', ['quota-bucket']);

        $uploadId = bin2hex(random_bytes(16));
        $this->storage->createMultipartUpload('quota-bucket', $uploadId);
        $this->storage->savePart('quota-bucket', $uploadId, 1, str_repeat('a', 700));
        $this->storage->savePart('quota-bucket', $uploadId, 2, str_repeat('b', 700));

        $this->complete($uploadId, 'big.bin');

        $this->assertSame(1400, (int)filesize($this->testDir . '/quota-bucket/big.bin'));
        $this->assertSame(1400, $this->storage->getUsageStore()->getBucket('quota-bucket')['bytes']);
    }

    public function testMultipartHonoursFileMaxSizeOnTheWholeObject(): void
    {
        $this->storage->createBucket('quota-bucket');
        $this->injectKey('k', ['quota-bucket'], null, null, 1024);

        $uploadId = bin2hex(random_bytes(16));
        $this->storage->createMultipartUpload('quota-bucket', $uploadId);
        $this->storage->savePart('quota-bucket', $uploadId, 1, str_repeat('a', 700));
        $this->storage->savePart('quota-bucket', $uploadId, 2, str_repeat('b', 700));

        try {
            $this->complete($uploadId, 'big.bin');
            $this->fail('Expected EntityTooLarge');
        } catch (S3Exception $e) {
            $this->assertSame('EntityTooLarge', $e->getS3Code());
        }

        $this->assertFalse($this->storage->objectExists('quota-bucket', 'big.bin'));
    }

    public function testMultipartQuotaCountsPendingPartsAndAbortReleasesThem(): void
    {
        $this->storage->createBucket('quota-bucket');
        $this->injectKey('k', ['quota-bucket'], 1024);

        $uploadId = bin2hex(random_bytes(16));
        $this->storage->createMultipartUpload('quota-bucket', $uploadId);

        $this->uploadPart($uploadId, 1, str_repeat('a', 600));

        try {
            $this->uploadPart($uploadId, 2, str_repeat('b', 600));
            $this->fail('Expected QuotaExceeded');
        } catch (S3Exception $e) {
            $this->assertSame('QuotaExceeded', $e->getS3Code());
        }

        $this->assertSame(600, $this->storage->getUsageStore()->getBucket('quota-bucket')['pending_bytes']);

        $this->storage->abortMultipartUpload('quota-bucket', $uploadId);
        $this->assertSame(0, $this->storage->getUsageStore()->getBucket('quota-bucket')['pending_bytes']);

        $uploadId = bin2hex(random_bytes(16));
        $this->storage->createMultipartUpload('quota-bucket', $uploadId);
        $this->uploadPart($uploadId, 1, str_repeat('b', 600));
        $this->assertSame(600, $this->storage->getUsageStore()->getBucket('quota-bucket')['pending_bytes']);
    }

    public function testObjectCapCountsPendingParts(): void
    {
        $this->setConfigValue('MAX_OBJECTS', '2');
        $this->storage->createBucket('quota-bucket');
        $this->injectKey('k', ['quota-bucket']);

        $uploadId = bin2hex(random_bytes(16));
        $this->storage->createMultipartUpload('quota-bucket', $uploadId);

        $this->uploadPart($uploadId, 1, 'a');
        $this->uploadPart($uploadId, 2, 'b');

        try {
            $this->uploadPart($uploadId, 3, 'c');
            $this->fail('Expected QuotaExceeded');
        } catch (S3Exception $e) {
            $this->assertSame('QuotaExceeded', $e->getS3Code());
        }
    }

    private function silentResponse(): Response
    {
        return new class extends Response {
            #[\Override]
            public function send(): void
            {
            }

            #[\Override]
            public function sendEmpty(int $statusCode = 204): void
            {
            }
        };
    }

    private function uploadPart(string $uploadId, int $partNumber, string $body): void
    {
        $this->multipart->uploadPart(
            $this->request(
                'PUT',
                "/quota-bucket/big.bin?partNumber={$partNumber}&uploadId={$uploadId}",
                "partNumber={$partNumber}&uploadId={$uploadId}",
                $body
            ),
            new Response(),
            'k'
        );
    }

    private function complete(string $uploadId, string $key): void
    {
        $_SERVER['HTTP_HOST'] = 'localhost';

        $parts = $this->storage->listParts('quota-bucket', $uploadId);
        $xml = '<CompleteMultipartUpload>';
        foreach ($parts as $part) {
            $xml .= '<Part><PartNumber>' . $part['number'] . '</PartNumber><ETag>"'
                . $part['etag'] . '"</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';

        $response = new class extends Response {
            #[\Override]
            public function send(): void
            {
                // Suppress CLI output.
            }
        };

        $this->multipart->completeMultipartUpload(
            $this->request(
                'POST',
                "/quota-bucket/{$key}?uploadId={$uploadId}",
                "uploadId={$uploadId}",
                $xml
            ),
            $response,
            'k'
        );
    }
}
