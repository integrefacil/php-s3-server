<?php
declare(strict_types=1);

namespace S3Gateway\Tests\Security;

use PHPUnit\Framework\TestCase;
use S3Gateway\Auth\Authenticator;
use S3Gateway\Exception\S3Exception;
use S3Gateway\Http\Request;
use S3Gateway\Http\Response;
use S3Gateway\S3\ObjectController;
use S3Gateway\Storage\FileStorage;
use S3Gateway\Tests\ResetsConfig;

/**
 * Regression tests for the security/fidelity hardening feature set
 * (specs/001-security-fidelity-hardening): ACL enforcement, payload
 * integrity, streaming budgets, content ETags and key collision rejection.
 */
class SecurityHardeningTest extends TestCase
{
    use ResetsConfig;

    private ObjectController $controller;
    private FileStorage $storage;
    private string $testDir;
    private array $originalServer;

    protected function setUp(): void
    {
        $this->originalServer = $_SERVER;
        $this->testDir = sys_get_temp_dir() . '/s3gateway_security_test_' . uniqid();
        $this->resetConfig($this->testDir);
        $this->storage = new FileStorage();
        $this->controller = new ObjectController($this->storage);
        $this->injectAccessKey('wildcard-key', ['secret_key' => 's', 'allowed_buckets' => ['*'], 'file_max_size' => 0]);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        $this->cleanupDir($this->testDir);
    }

    private function injectAccessKey(string $accessKeyId, array $data): void
    {
        $ref = new \ReflectionClass(\S3Gateway\Config::class);
        $keysProp = $ref->getProperty('accessKeys');
        $current = $keysProp->getValue() ?? [];
        $current[$accessKeyId] = $data;
        $keysProp->setValue(null, $current);
    }

    private function createRequest(string $method, string $uri): Request
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['QUERY_STRING'] = '';
        return new Request();
    }

    // ─── US3: payload integrity ──────────────────────────────────────

    public function testPutObjectRejectsPayloadHashMismatch(): void
    {
        $this->storage->createBucket('hash-bucket');

        // Client signed a hash that does not match the sent (empty) body.
        $_SERVER['HTTP_X_AMZ_CONTENT_SHA256'] = 'deadbeef';

        try {
            $request = $this->createRequest('PUT', '/hash-bucket/obj.txt');
            $this->controller->putObject($request, new Response(), 'wildcard-key');
            $this->fail('Expected XAmzContentSHA256Mismatch exception');
        } catch (S3Exception $e) {
            $this->assertEquals('XAmzContentSHA256Mismatch', $e->getS3Code());
            $this->assertEquals(400, $e->getHttpStatus());
        } finally {
            unset($_SERVER['HTTP_X_AMZ_CONTENT_SHA256']);
        }

        // The rolled-back object must not exist.
        $this->assertFalse($this->storage->objectExists('hash-bucket', 'obj.txt'));
    }

    public function testPutObjectAcceptsMatchingPayloadHash(): void
    {
        $this->storage->createBucket('hash-ok-bucket');

        // Empty body in the CLI SAPI; the signed hash must match it.
        $_SERVER['HTTP_X_AMZ_CONTENT_SHA256'] = hash('sha256', '');

        try {
            $request = $this->createRequest('PUT', '/hash-ok-bucket/obj.txt');
            $this->controller->putObject($request, new Response(), 'wildcard-key');
        } finally {
            unset($_SERVER['HTTP_X_AMZ_CONTENT_SHA256']);
        }

        $this->assertTrue($this->storage->objectExists('hash-ok-bucket', 'obj.txt'));
    }

    public function testVerifyPayloadHashSkipsUnsignedPayload(): void
    {
        $this->storage->createBucket('hash-skip-bucket');

        $_SERVER['HTTP_X_AMZ_CONTENT_SHA256'] = 'UNSIGNED-PAYLOAD';

        try {
            $request = $this->createRequest('PUT', '/hash-skip-bucket/obj.txt');
            $this->controller->putObject($request, new Response(), 'wildcard-key');
        } finally {
            unset($_SERVER['HTTP_X_AMZ_CONTENT_SHA256']);
        }

        $this->assertTrue($this->storage->objectExists('hash-skip-bucket', 'obj.txt'));
    }

    public function testVerifyPayloadHashSkipsStreamingValues(): void
    {
        $this->storage->createBucket('hash-stream-bucket');

        $_SERVER['HTTP_X_AMZ_CONTENT_SHA256'] = 'STREAMING-AWS4-HMAC-SHA256-PAYLOAD';

        try {
            $request = $this->createRequest('PUT', '/hash-stream-bucket/obj.txt');
            $this->controller->putObject($request, new Response(), 'wildcard-key');
        } finally {
            unset($_SERVER['HTTP_X_AMZ_CONTENT_SHA256']);
        }

        $this->assertTrue($this->storage->objectExists('hash-stream-bucket', 'obj.txt'));
    }

    public function testVerifyPayloadHashThrowsOnHexMismatch(): void
    {
        $this->storage->createBucket('verify-bucket');
        $request = $this->createRequest('GET', '/verify-bucket/key.txt');

        // No header -> passes silently.
        Authenticator::verifyPayloadHash($request, hash('sha256', 'anything'));

        // Hex header that mismatches -> throws.
        $_SERVER['HTTP_X_AMZ_CONTENT_SHA256'] = 'deadbeef';
        $request = $this->createRequest('GET', '/verify-bucket/key.txt');

        try {
            Authenticator::verifyPayloadHash($request, hash('sha256', 'other-content'));
            $this->fail('Expected XAmzContentSHA256Mismatch exception');
        } catch (S3Exception $e) {
            $this->assertEquals('XAmzContentSHA256Mismatch', $e->getS3Code());
        } finally {
            unset($_SERVER['HTTP_X_AMZ_CONTENT_SHA256']);
        }
    }

    // ─── US2: streaming budget ───────────────────────────────────────

    public function testStreamBodyEnforcesBudget(): void
    {
        $input = fopen('php://memory', 'r+');
        fwrite($input, str_repeat('x', 4096));
        rewind($input);

        $request = $this->createRequest('PUT', '/bucket/key');
        $received = 0;

        try {
            $request->streamBody(function (string $chunk) use (&$received): void {
                $received += strlen($chunk);
            }, 1024, $input);
            $this->fail('Expected EntityTooLarge exception');
        } catch (S3Exception $e) {
            $this->assertEquals('EntityTooLarge', $e->getS3Code());
        }

        // The sink must never receive more than the budget.
        $this->assertLessThanOrEqual(1024, $received);
    }

    public function testStreamBodyWithinBudget(): void
    {
        $input = fopen('php://memory', 'r+');
        fwrite($input, 'hello stream');
        rewind($input);

        $request = $this->createRequest('PUT', '/bucket/key');
        $collected = '';

        $total = $request->streamBody(function (string $chunk) use (&$collected): void {
            $collected .= $chunk;
        }, 100, $input);

        $this->assertEquals(12, $total);
        $this->assertEquals('hello stream', $collected);
    }

    public function testStreamBodyDecodesAwsChunked(): void
    {
        // Build an aws-chunked body: two frames + terminating 0 frame.
        $frame1 = 'hello ';
        $frame2 = 'chunked';
        $body = sprintf(
            "%x;chunk-signature=sig1\r\n%s\r\n%x;chunk-signature=sig2\r\n%s\r\n0\r\nx-amz-checksum-crc32:abc\r\n\r\n",
            strlen($frame1), $frame1,
            strlen($frame2), $frame2
        );

        $input = fopen('php://memory', 'r+');
        fwrite($input, $body);
        rewind($input);

        $_SERVER['HTTP_CONTENT_ENCODING'] = 'aws-chunked';
        $request = $this->createRequest('PUT', '/bucket/key');
        $collected = '';

        try {
            $request->streamBody(function (string $chunk) use (&$collected): void {
                $collected .= $chunk;
            }, 1024, $input);
        } finally {
            unset($_SERVER['HTTP_CONTENT_ENCODING']);
        }

        $this->assertEquals('hello chunked', $collected);
    }

    public function testStreamBodyRejectsTruncatedAwsChunked(): void
    {
        // Frame header declares 5 bytes but only 3 are present, then EOF.
        $body = "5\r\nhel";
        $input = fopen('php://memory', 'r+');
        fwrite($input, $body);
        rewind($input);

        $_SERVER['HTTP_CONTENT_ENCODING'] = 'aws-chunked';
        $request = $this->createRequest('PUT', '/bucket/key');

        try {
            $request->streamBody(function (string $chunk): void {
            }, 1024, $input);
            $this->fail('Expected IncompleteBody exception');
        } catch (S3Exception $e) {
            $this->assertEquals('IncompleteBody', $e->getS3Code());
            $this->assertEquals(400, $e->getHttpStatus());
        } finally {
            unset($_SERVER['HTTP_CONTENT_ENCODING']);
        }
    }

    public function testStreamBodyRejectsMissingTerminatingFrame(): void
    {
        // Well-formed data frame but no terminating 0 frame before EOF.
        $body = "5\r\nhello\r\n";
        $input = fopen('php://memory', 'r+');
        fwrite($input, $body);
        rewind($input);

        $_SERVER['HTTP_CONTENT_ENCODING'] = 'aws-chunked';
        $request = $this->createRequest('PUT', '/bucket/key');

        try {
            $request->streamBody(function (string $chunk): void {
            }, 1024, $input);
            $this->fail('Expected IncompleteBody exception');
        } catch (S3Exception $e) {
            $this->assertEquals('IncompleteBody', $e->getS3Code());
        } finally {
            unset($_SERVER['HTTP_CONTENT_ENCODING']);
        }
    }

    public function testStreamBodyRejectsMalformedChunkSize(): void
    {
        $body = "zz;chunk-signature=sig\r\nhello\r\n0\r\n\r\n";
        $input = fopen('php://memory', 'r+');
        fwrite($input, $body);
        rewind($input);

        $_SERVER['HTTP_CONTENT_ENCODING'] = 'aws-chunked';
        $request = $this->createRequest('PUT', '/bucket/key');

        try {
            $request->streamBody(function (string $chunk): void {
            }, 1024, $input);
            $this->fail('Expected InvalidRequest exception');
        } catch (S3Exception $e) {
            $this->assertEquals('InvalidRequest', $e->getS3Code());
        } finally {
            unset($_SERVER['HTTP_CONTENT_ENCODING']);
        }
    }

    public function testStreamBodyValidatesDecodedContentLength(): void
    {
        $body = "5\r\nhello\r\n0\r\n\r\n";
        $input = fopen('php://memory', 'r+');
        fwrite($input, $body);
        rewind($input);

        $_SERVER['HTTP_CONTENT_ENCODING'] = 'aws-chunked';
        // Declares 99 decoded bytes but the body carries 5.
        $_SERVER['HTTP_X_AMZ_DECODED_CONTENT_LENGTH'] = '99';
        $request = $this->createRequest('PUT', '/bucket/key');

        try {
            $request->streamBody(function (string $chunk): void {
            }, 1024, $input);
            $this->fail('Expected IncompleteBody exception');
        } catch (S3Exception $e) {
            $this->assertEquals('IncompleteBody', $e->getS3Code());
        } finally {
            unset($_SERVER['HTTP_CONTENT_ENCODING'], $_SERVER['HTTP_X_AMZ_DECODED_CONTENT_LENGTH']);
        }
    }

    public function testStreamBodyValidatesContentLength(): void
    {
        $input = fopen('php://memory', 'r+');
        fwrite($input, 'hello');
        rewind($input);

        // Declares 999 bytes but the stream carries 5.
        $_SERVER['CONTENT_LENGTH'] = '999';
        $request = $this->createRequest('PUT', '/bucket/key');

        try {
            $request->streamBody(function (string $chunk): void {
            }, 1024, $input);
            $this->fail('Expected IncompleteBody exception');
        } catch (S3Exception $e) {
            $this->assertEquals('IncompleteBody', $e->getS3Code());
        } finally {
            unset($_SERVER['CONTENT_LENGTH']);
        }
    }

    public function testPutObjectFromStreamCleansTempOnFailure(): void
    {
        $this->storage->createBucket('atomic-fail-bucket');

        try {
            (void) $this->storage->putObjectFromStream('atomic-fail-bucket', 'obj.txt', function (callable $sink): void {
                $sink('partial');
                throw new \RuntimeException('simulated stream failure');
            });
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertEquals('simulated stream failure', $e->getMessage());
        }

        $this->assertFalse($this->storage->objectExists('atomic-fail-bucket', 'obj.txt'));

        $bucketPath = $this->storage->getPathResolver()->bucketPath('atomic-fail-bucket');
        $this->assertEmpty(glob($bucketPath . '/*.tmp'), 'No temp files may remain after failure');
    }

    public function testStreamBodyFeedsBufferedBodyWhenAlreadyRead(): void
    {
        // When authentication already buffered the body (SigV4 without
        // x-amz-content-sha256), streamBody must feed from the cache instead
        // of re-reading the one-shot php://input stream.
        $request = $this->createRequest('PUT', '/bucket/key');
        $bodyRef = new \ReflectionProperty(Request::class, 'body');
        $bodyRef->setValue($request, str_repeat('y', 5000));

        $collected = '';
        $total = $request->streamBody(function (string $chunk) use (&$collected): void {
            $collected .= $chunk;
        }, 10000);

        $this->assertEquals(5000, $total);
        $this->assertEquals(str_repeat('y', 5000), $collected);

        // The budget still applies to the cached path.
        try {
            $request->streamBody(function (string $chunk): void {
            }, 1000);
            $this->fail('Expected EntityTooLarge exception');
        } catch (S3Exception $e) {
            $this->assertEquals('EntityTooLarge', $e->getS3Code());
        }
    }

    // ─── US4: content ETags ──────────────────────────────────────────

    public function testEtagChangesWhenContentChangesWithSameSize(): void
    {
        $this->storage->createBucket('etag-content-bucket');

        $meta1 = $this->storage->putObjectFromString('etag-content-bucket', 'obj.txt', 'aaaa');
        $meta2 = $this->storage->putObjectFromString('etag-content-bucket', 'obj.txt', 'bbbb');

        $this->assertNotNull($meta1);
        $this->assertNotNull($meta2);
        $this->assertEquals(4, $meta1['size']);
        $this->assertEquals(4, $meta2['size']);
        // Same key + same size, different content -> different ETag.
        $this->assertNotEquals($meta1['etag'], $meta2['etag']);
        $this->assertEquals(md5('aaaa'), $meta1['etag']);
        $this->assertEquals(md5('bbbb'), $meta2['etag']);

        // HEAD (getObjectMeta) agrees with the stored ETag.
        $headMeta = $this->storage->getObjectMeta('etag-content-bucket', 'obj.txt');
        $this->assertEquals(md5('bbbb'), $headMeta['etag']);
    }

    // ─── US5: key collision rejection ────────────────────────────────

    public function testCollidingKeysAreRejected(): void
    {
        $this->storage->createBucket('collision-bucket');
        $this->storage->putObjectFromString('collision-bucket', 'a/b', 'base');

        // These would silently overwrite 'a/b' on disk — they must throw.
        foreach (['a//b', 'a/./b', 'a/../b'] as $key) {
            try {
                $this->storage->putObjectFromString('collision-bucket', $key, 'evil');
                $this->fail("Expected rejection for key: {$key}");
            } catch (\InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }

        // The original object is untouched.
        $meta = $this->storage->getObjectMeta('collision-bucket', 'a/b');
        $this->assertNotNull($meta);
        $this->assertEquals(4, $meta['size']);
    }

    public function testPlusSignInKeyStaysLiteral(): void
    {
        $this->storage->createBucket('plus-bucket');
        $this->storage->putObjectFromString('plus-bucket', 'a+b.txt', 'plus');

        $result = $this->storage->listObjects('plus-bucket');
        $this->assertCount(1, $result['objects']);
        $this->assertEquals('a+b.txt', $result['objects'][0]['key']);
        $this->assertEquals(md5('plus'), $result['objects'][0]['etag']);
    }

    public function testListingSkipsInflightTempFiles(): void
    {
        $this->storage->createBucket('inflight-bucket');
        $this->storage->putObjectFromString('inflight-bucket', 'real.txt', 'data');

        // Simulate an in-flight atomic-write temp file (`.{8hex}.tmp`).
        $bucketPath = $this->storage->getPathResolver()->bucketPath('inflight-bucket');
        file_put_contents($bucketPath . '/real.txt.deadbeef.tmp', 'partial');

        $result = $this->storage->listObjects('inflight-bucket');
        $keys = array_column($result['objects'], 'key');
        $this->assertEquals(['real.txt'], $keys);
    }

    // ─── US6: 416 carries Content-Range ──────────────────────────────

    public function testRangeNotSatisfiableCarriesContentRangeHeader(): void
    {
        $e = S3Exception::rangeNotSatisfiable('/bucket/key', 100);
        $this->assertEquals('bytes */100', $e->getHeaders()['Content-Range'] ?? '');

        // Without a known size, no header is attached.
        $e2 = S3Exception::rangeNotSatisfiable('/bucket/key');
        $this->assertArrayNotHasKey('Content-Range', $e2->getHeaders());
    }

    // ─── US2: XML body cap ───────────────────────────────────────────

    public function testReadBodyLimitedThrowsWhenBodyExceedsCap(): void
    {
        $request = $this->createRequest('POST', '/bucket');

        // Inject a 200-byte body via reflection (CLI SAPI has no php://input).
        $bodyRef = new \ReflectionProperty(Request::class, 'body');
        $bodyRef->setValue($request, str_repeat('x', 200));

        try {
            $request->readBodyLimited(100);
            $this->fail('Expected EntityTooLarge exception');
        } catch (S3Exception $e) {
            $this->assertEquals('EntityTooLarge', $e->getS3Code());
        }
    }

    public function testReadBodyLimitedPassesWithinCap(): void
    {
        $request = $this->createRequest('POST', '/bucket');

        $bodyRef = new \ReflectionProperty(Request::class, 'body');
        $bodyRef->setValue($request, '<Delete/>');

        $this->assertEquals('<Delete/>', $request->readBodyLimited(1024));
    }
}
