<?php
declare(strict_types=1);

namespace S3Gateway\Tests\S3;

use PHPUnit\Framework\TestCase;
use S3Gateway\Exception\S3Exception;
use S3Gateway\Http\Request;
use S3Gateway\Http\Response;
use S3Gateway\S3\ObjectController;
use S3Gateway\Storage\FileStorage;
use S3Gateway\Tests\ResetsConfig;

class ObjectControllerTest extends TestCase
{
    use ResetsConfig;

    private ObjectController $controller;
    private FileStorage $storage;
    private string $testDir;

    protected function setUp(): void
    {
        $this->testDir = sys_get_temp_dir() . '/s3gateway_object_test_' . uniqid();
        $this->resetConfig($this->testDir);
        $this->storage = new FileStorage();
        $this->controller = new ObjectController($this->storage);
    }

    protected function tearDown(): void
    {
        $this->cleanupDir($this->testDir);
    }

    private function createRequest(string $method, string $uri, string $queryString = ''): Request
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['QUERY_STRING'] = $queryString;
        return new Request();
    }

    public function testGetObjectReturnsContentAndMetadataHeaders(): void
    {
        $this->storage->createBucket('obj-bucket');
        $this->storage->putObjectFromString('obj-bucket', 'file.txt', 'hello world');

        $request = $this->createRequest('GET', '/obj-bucket/file.txt');

        // Spy that captures the options getObject hands to sendFile, instead of
        // emitting headers (headers_list() is unreliable in the CLI SAPI).
        $response = new class extends Response {
            public ?string $capturedFile = null;
            public array $capturedOptions = [];
            #[\Override]
            public function sendFile(string $filePath, array $options = []): void
            {
                $this->capturedFile = $filePath;
                $this->capturedOptions = $options;
            }
        };

        $this->controller->getObject($request, $response);

        $this->assertNotNull($response->capturedFile);
        $this->assertEquals('hello world', file_get_contents($response->capturedFile));

        // GET must pass through the same metadata HEAD exposes.
        $this->assertNotEmpty($response->capturedOptions['etag']);
        $this->assertArrayHasKey('lastModified', $response->capturedOptions);
        $this->assertArrayHasKey('mime', $response->capturedOptions);
        $this->assertEquals('file.txt', $response->capturedOptions['filename']);
    }

    public function testGetObjectOnDirectoryKeyReturnsNoSuchKey(): void
    {
        $this->storage->createBucket('dir-bucket');
        // Putting a nested key creates the 'folder' directory on disk.
        $this->storage->putObjectFromString('dir-bucket', 'folder/file.txt', 'data');

        $request = $this->createRequest('GET', '/dir-bucket/folder');
        $response = new Response();

        $this->expectException(S3Exception::class);
        $this->controller->getObject($request, $response);
    }

    public function testGetObjectOnMissingKeyReturnsNoSuchKey(): void
    {
        $this->storage->createBucket('missing-bucket');

        $request = $this->createRequest('GET', '/missing-bucket/nope.txt');
        $response = new Response();

        $this->expectException(S3Exception::class);
        $this->controller->getObject($request, $response);
    }

    public function testPutThenListEtagConsistency(): void
    {
        $this->storage->createBucket('etag-bucket');
        $this->storage->putObjectFromString('etag-bucket', 'my%20file.txt', 'test data');

        // ETag is the content MD5, independent of the key spelling.
        $expectedEtag = md5('test data');

        // ETag as returned by LIST (from disk, decoded key)
        $result = $this->storage->listObjects('etag-bucket');
        $this->assertCount(1, $result['objects']);
        $this->assertEquals($expectedEtag, $result['objects'][0]['etag']);
    }

    public function testCopyThenListEtagConsistency(): void
    {
        $this->storage->createBucket('copy-bucket');
        $this->storage->putObjectFromString('copy-bucket', 'source.txt', 'data');
        (void) $this->storage->copyObject('copy-bucket', 'source.txt', 'copy-bucket', 'dest%20file.txt');

        // ETag is the content MD5.
        $expectedEtag = md5('data');

        // ETag as returned by LIST (from disk, decoded key)
        $result = $this->storage->listObjects('copy-bucket');
        $destObj = null;
        foreach ($result['objects'] as $obj) {
            if ($obj['key'] === 'dest file.txt') {
                $destObj = $obj;
                break;
            }
        }
        $this->assertNotNull($destObj, 'Copied object not found in LIST');
        $this->assertEquals($expectedEtag, $destObj['etag']);
    }

    public function testGetObjectOnNonExistentBucketThrowsNoSuchBucket(): void
    {
        $request = $this->createRequest('GET', '/nonexistent-bucket/file.txt');
        $response = new Response();

        try {
            $this->controller->getObject($request, $response);
            $this->fail('Expected NoSuchBucket exception');
        } catch (S3Exception $e) {
            $this->assertEquals('NoSuchBucket', $e->getS3Code());
            $this->assertEquals(404, $e->getHttpStatus());
        }
    }

    public function testDeleteObjectsRejectsTooManyKeys(): void
    {
        $this->storage->createBucket('del-bucket');

        // Build XML with 1001 keys
        $xml = '<Delete>';
        for ($i = 0; $i < 1001; $i++) {
            $xml .= '<Object><Key>file' . $i . '.txt</Key></Object>';
        }
        $xml .= '</Delete>';

        $request = $this->createRequest('POST', '/del-bucket', 'delete');
        $bodyRef = new \ReflectionProperty(Request::class, 'body');
        $bodyRef->setValue($request, $xml);

        $response = new Response();

        try {
            $this->controller->deleteObjects($request, $response);
            $this->fail('Expected InvalidRequest exception');
        } catch (S3Exception $e) {
            $this->assertEquals('InvalidRequest', $e->getS3Code());
        }
    }

    public function testDeleteObjectsOnMissingBucketThrowsNoSuchBucket(): void
    {
        $xml = '<Delete><Object><Key>file.txt</Key></Object></Delete>';
        $request = $this->createRequest('POST', '/missing-bucket', 'delete');
        $bodyRef = new \ReflectionProperty(Request::class, 'body');
        $bodyRef->setValue($request, $xml);

        try {
            $this->controller->deleteObjects($request, new Response());
            $this->fail('Expected NoSuchBucket exception');
        } catch (S3Exception $e) {
            $this->assertEquals('NoSuchBucket', $e->getS3Code());
            $this->assertEquals(404, $e->getHttpStatus());
        }
    }

    public function testCopyObjectFromMissingBucketThrowsNoSuchBucket(): void
    {
        $this->storage->createBucket('dest-bucket');

        // The key must be allowed on both source and destination buckets.
        $this->injectAccessKey('wildcard-key', ['secret_key' => 's', 'allowed_buckets' => ['*'], 'file_max_size' => 0]);

        // Headers are parsed from $_SERVER['HTTP_*'] in Request::parseHeaders.
        $_SERVER['HTTP_X_AMZ_COPY_SOURCE'] = '/missing-source-bucket/source.txt';
        try {
            $request = $this->createRequest('PUT', '/dest-bucket/dest.txt');
            $this->controller->putObject($request, new Response(), 'wildcard-key');
            $this->fail('Expected NoSuchBucket exception');
        } catch (S3Exception $e) {
            $this->assertEquals('NoSuchBucket', $e->getS3Code());
            $this->assertEquals(404, $e->getHttpStatus());
        } finally {
            unset($_SERVER['HTTP_X_AMZ_COPY_SOURCE']);
        }
    }

    public function testCopyObjectFromDisallowedSourceBucketIsDenied(): void
    {
        $this->storage->createBucket('src-bucket');
        $this->storage->createBucket('dest-bucket');
        $this->storage->putObjectFromString('src-bucket', 'secret.txt', 'secret data');

        // Key is only allowed on dest-bucket — source access must be denied.
        $this->injectAccessKey('limited-key', ['secret_key' => 's', 'allowed_buckets' => ['dest-bucket'], 'file_max_size' => 0]);

        $_SERVER['HTTP_X_AMZ_COPY_SOURCE'] = '/src-bucket/secret.txt';
        try {
            $request = $this->createRequest('PUT', '/dest-bucket/copy.txt');
            $this->controller->putObject($request, new Response(), 'limited-key');
            $this->fail('Expected AccessDenied exception');
        } catch (S3Exception $e) {
            $this->assertEquals('AccessDenied', $e->getS3Code());
            $this->assertEquals(401, $e->getHttpStatus());
        } finally {
            unset($_SERVER['HTTP_X_AMZ_COPY_SOURCE']);
        }

        // Nothing must have been written to the destination.
        $this->assertFalse($this->storage->objectExists('dest-bucket', 'copy.txt'));
    }

    public function testDeleteObjectsQuietOmitsDeletedEntries(): void
    {
        $this->storage->createBucket('quiet-bucket');
        $this->storage->putObjectFromString('quiet-bucket', 'a.txt', 'a');

        $xml = '<Delete><Object><Key>a.txt</Key></Object><Quiet>true</Quiet></Delete>';
        $request = $this->createRequest('POST', '/quiet-bucket', 'delete');
        $bodyRef = new \ReflectionProperty(Request::class, 'body');
        $bodyRef->setValue($request, $xml);

        ob_start();
        $this->controller->deleteObjects($request, new Response());
        $output = ob_get_clean();

        $parsed = simplexml_load_string($output);
        $this->assertNotFalse($parsed);
        $this->assertCount(0, $parsed->Deleted);
        $this->assertFalse($this->storage->objectExists('quiet-bucket', 'a.txt'));
    }

    public function testPutObjectAcceptsMatchingContentMd5(): void
    {
        $this->storage->createBucket('md5-ok-bucket');
        $body = 'hello md5';

        $_SERVER['HTTP_CONTENT_MD5'] = base64_encode(md5($body, true));
        try {
            $request = $this->createRequest('PUT', '/md5-ok-bucket/obj.txt');
            $bodyRef = new \ReflectionProperty(Request::class, 'body');
            $bodyRef->setValue($request, $body);

            $this->controller->putObject($request, new Response(), 'wildcard-key');
        } finally {
            unset($_SERVER['HTTP_CONTENT_MD5']);
        }

        $path = $this->storage->getPathResolver()->objectPath('md5-ok-bucket', 'obj.txt');
        $this->assertSame($body, file_get_contents($path));
    }

    public function testPutObjectRejectsBadContentMd5WithoutOverwriting(): void
    {
        $this->storage->createBucket('md5-bucket');
        $this->storage->putObjectFromString('md5-bucket', 'obj.txt', 'old content');

        // Header deliberately corresponds to a different body.
        $_SERVER['HTTP_CONTENT_MD5'] = base64_encode(md5('other content', true));
        try {
            $request = $this->createRequest('PUT', '/md5-bucket/obj.txt');
            $bodyRef = new \ReflectionProperty(Request::class, 'body');
            $bodyRef->setValue($request, 'new content');

            $this->controller->putObject($request, new Response(), 'wildcard-key');
            $this->fail('Expected BadDigest exception');
        } catch (S3Exception $e) {
            $this->assertEquals('BadDigest', $e->getS3Code());
            $this->assertEquals(400, $e->getHttpStatus());
        } finally {
            unset($_SERVER['HTTP_CONTENT_MD5']);
        }

        $path = $this->storage->getPathResolver()->objectPath('md5-bucket', 'obj.txt');
        $this->assertSame('old content', file_get_contents($path));
    }

    /**
     * Inject an access key into Config's static cache.
     */
    private function injectAccessKey(string $accessKeyId, array $data): void
    {
        $ref = new \ReflectionClass(\S3Gateway\Config::class);
        $keysProp = $ref->getProperty('accessKeys');
        $current = $keysProp->getValue() ?? [];
        $current[$accessKeyId] = $data;
        $keysProp->setValue(null, $current);
    }
}