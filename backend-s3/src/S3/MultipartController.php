<?php
declare(strict_types=1);

namespace S3Gateway\S3;

use S3Gateway\Auth\Authenticator;
use S3Gateway\Config;
use S3Gateway\Exception\S3Exception;
use S3Gateway\Http\Request;
use S3Gateway\Http\Response;
use S3Gateway\Storage\FileStorage;
use S3Gateway\Storage\QuotaGuard;

class MultipartController
{
    private readonly QuotaGuard $quota;

    public function __construct(private readonly FileStorage $storage, ?QuotaGuard $quota = null)
    {
        $this->quota = $quota ?? new QuotaGuard($storage->getUsageStore());
    }

    public function createMultipartUpload(Request $request, Response $response): void
    {
        $bucket = $request->getBucket();
        $key = $request->getKey();

        if (empty($bucket)) {
            throw S3Exception::invalidBucketName();
        }

        if (empty($key)) {
            throw S3Exception::invalidRequest('Key required for multipart upload');
        }

        if (!$this->storage->bucketExists($bucket)) {
            throw S3Exception::noSuchBucket('/' . $bucket);
        }

        $uploadId = bin2hex(random_bytes(16));

        if (!$this->storage->createMultipartUpload($bucket, $uploadId)) {
            throw S3Exception::internalError('Failed to create multipart upload', "/{$bucket}/{$key}");
        }

        $xml = XmlResponse::createMultipartUpload($bucket, $key, $uploadId);

        $response
            ->setHeader('Content-Type', 'application/xml')
            ->setBody($xml)
            ->send();
    }

    public function uploadPart(Request $request, Response $response, string $accessKeyId): void
    {
        $bucket = $request->getBucket();
        $key = $request->getKey();
        $uploadId = $request->getQueryParam('uploadId');
        $partNumber = (int)$request->getQueryParam('partNumber');

        if (empty($bucket) || empty($key)) {
            throw S3Exception::invalidRequest('Bucket and key required');
        }

        if (empty($uploadId)) {
            throw S3Exception::invalidRequest('uploadId required');
        }

        if ($partNumber < 1 || $partNumber > 10000) {
            throw S3Exception::invalidRequest('Invalid partNumber (must be 1-10000)');
        }

        $uploadDir = $this->storage->getPathResolver()->multipartPath($bucket, $uploadId);

        if (!file_exists($uploadDir)) {
            throw S3Exception::noSuchUpload("/{$bucket}/{$key}");
        }

        // Stream the part with the per-key/quota budget; hash in the same pass.
        $partPath = $this->storage->getPathResolver()->partPath($bucket, $uploadId, $partNumber);
        clearstatcache(true, $partPath);
        $replaced = is_file($partPath);
        $oldBytes = $replaced ? (int)filesize($partPath) : 0;

        $this->quota->assertObjects($accessKeyId, $replaced ? 0 : 1);
        $maxSize = $this->quota->maxUploadBytes($accessKeyId, $oldBytes);

        $declared = $request->getHeader('X-Amz-Decoded-Content-Length')
            ?? $request->getHeader('Content-Length');
        if ($declared !== null) {
            $this->quota->assertDeclaredSize($accessKeyId, (int)$declared, $oldBytes);
        }

        $this->storage->getDiskGuard()->assertCanWrite(
            $declared !== null ? (int)$declared : 0
        );

        $sha256Context = hash_init('sha256');

        $partMeta = $this->storage->savePartFromStream(
            $bucket,
            $uploadId,
            $partNumber,
            function (callable $sink) use ($request, $maxSize, $sha256Context): void {
                $request->streamBody(function (string $chunk) use ($sink, $sha256Context): void {
                    hash_update($sha256Context, $chunk);
                    $sink($chunk);
                }, $maxSize);
            },
            function (string $etag) use ($request, $sha256Context): void {
                // Validate before the part is committed; a mismatch must not
                // replace a previously uploaded part.
                Authenticator::verifyPayloadHash($request, hash_final($sha256Context));
                ContentMd5::verify($request->getHeader('Content-MD5'), $etag);
            }
        );

        if ($partMeta === null) {
            throw S3Exception::internalError('Failed to write part file', "/{$bucket}/{$key}");
        }

        $response
            ->setHeader('ETag', '"' . $partMeta['etag'] . '"')
            ->sendEmpty(200);
    }

    public function listParts(Request $request, Response $response): void
    {
        $bucket = $request->getBucket();
        $key = $request->getKey();
        $uploadId = $request->getQueryParam('uploadId');

        if (empty($bucket) || empty($key)) {
            throw S3Exception::invalidRequest('Bucket and key required');
        }

        if (empty($uploadId)) {
            throw S3Exception::invalidRequest('uploadId required');
        }

        $uploadDir = $this->storage->getPathResolver()->multipartPath($bucket, $uploadId);
        if (!file_exists($uploadDir)) {
            throw S3Exception::noSuchUpload("/{$bucket}/{$key}");
        }

        $parts = $this->storage->listParts($bucket, $uploadId);
        $xml = XmlResponse::listParts($bucket, $key, $uploadId, $parts);

        $response
            ->setHeader('Content-Type', 'application/xml')
            ->setBody($xml)
            ->send();
    }

    public function completeMultipartUpload(Request $request, Response $response, string $accessKeyId = ''): void
    {
        $bucket = $request->getBucket();
        $key = $request->getKey();
        $uploadId = $request->getQueryParam('uploadId');

        if (empty($bucket) || empty($key)) {
            throw S3Exception::invalidRequest('Bucket and key required');
        }

        if (empty($uploadId)) {
            throw S3Exception::invalidRequest('uploadId required');
        }

        $uploadDir = $this->storage->getPathResolver()->multipartPath($bucket, $uploadId);
        if (!file_exists($uploadDir)) {
            throw S3Exception::noSuchUpload("/{$bucket}/{$key}");
        }

        $input = $request->readBodyLimited(Config::maxUploadSize());
        Authenticator::verifyPayloadHash($request, hash('sha256', $input));

        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($input, \SimpleXMLElement::class, LIBXML_NONET);

        if (!$xml) {
            throw S3Exception::invalidXML("/{$bucket}/{$key}");
        }

        $partCount = count($xml->Part);
        if ($partCount > 10000) {
            throw S3Exception::invalidRequest('Cannot complete with more than 10000 parts', "/{$bucket}/{$key}");
        }

        $parts = [];
        foreach ($xml->Part as $part) {
            $partNumber = (int)$part->PartNumber;
            if ($partNumber < 1 || $partNumber > 10000) {
                throw S3Exception::invalidRequest("Invalid partNumber (must be 1-10000): {$partNumber}", "/{$bucket}/{$key}");
            }
            $parts[$partNumber] = (string)$part->ETag;
        }

        if (empty($parts)) {
            throw S3Exception::invalidRequest('No parts specified', "/{$bucket}/{$key}");
        }

        // Existence is pre-checked here for a fast, specific error; the
        // content-level ETag verification happens inside the storage layer
        // while parts are assembled (single read per part).
        $partBytes = 0;
        foreach (array_keys($parts) as $partNumber) {
            $partPath = $this->storage->getPathResolver()->partPath($bucket, $uploadId, $partNumber);
            if (!file_exists($partPath)) {
                throw S3Exception::invalidPart("Part file missing: {$partNumber}", "/{$bucket}/{$key}");
            }

            clearstatcache(true, $partPath);
            $partBytes += (int)filesize($partPath);
        }

        // Validate the final object against the per-object limits and the
        // per-key quota before assembling/copying any bytes.
        $objectPath = $this->storage->getPathResolver()->objectPath($bucket, $key);
        clearstatcache(true, $objectPath);
        $replaced = is_file($objectPath);
        $oldBytes = $replaced ? (int)filesize($objectPath) : 0;
        $partCount = count($parts);

        $this->quota->assertBytes($accessKeyId, $partBytes, $oldBytes, $partBytes);
        $this->quota->assertObjects($accessKeyId, $replaced ? 0 : 1, $partCount);

        $maxObjectSize = $this->effectiveObjectLimit($accessKeyId);
        if ($maxObjectSize > 0 && $partBytes > $maxObjectSize) {
            throw S3Exception::entityTooLarge($partBytes, $maxObjectSize);
        }

        $this->storage->getDiskGuard()->assertCanWrite($partBytes);

        $result = $this->storage->completeMultipartUpload(
            $bucket,
            $key,
            $uploadId,
            $parts,
            $maxObjectSize
        );
        if ($result === null) {
            throw S3Exception::internalError('Failed to complete multipart upload', "/{$bucket}/{$key}");
        }

        $scheme = 'http';
        if (Config::trustProxyHeaders() && $request->getHeader('X-Forwarded-Proto') === 'https') {
            $scheme = 'https';
        }
        $host = $request->getHeader('Host') ?? 'localhost';
        $location = "{$scheme}://{$host}/{$bucket}/{$key}";
        $xml = XmlResponse::completeMultipartUpload($bucket, $key, $location, $result['etag'], $result['size']);

        $response
            ->setHeader('Content-Type', 'application/xml')
            ->setBody($xml)
            ->send();
    }

    /**
     * Whole-object limit: the tighter of MAX_OBJECT_SIZE and file_max_size.
     * 0 means unlimited.
     */
    private function effectiveObjectLimit(string $accessKeyId): int
    {
        $limits = [];

        $objectLimit = Config::maxObjectSize();
        if ($objectLimit > 0) {
            $limits[] = $objectLimit;
        }

        $fileLimit = Config::getFileMaxSize($accessKeyId);
        if ($fileLimit > 0) {
            $limits[] = $fileLimit;
        }

        return $limits === [] ? 0 : min($limits);
    }

    public function abortMultipartUpload(Request $request, Response $response): void
    {
        $bucket = $request->getBucket();
        $key = $request->getKey();
        $uploadId = $request->getQueryParam('uploadId');

        if (empty($bucket)) {
            throw S3Exception::invalidBucketName();
        }

        if (empty($uploadId)) {
            throw S3Exception::invalidRequest('uploadId required');
        }

        $this->storage->abortMultipartUpload($bucket, $uploadId);
        $response->sendEmpty(204);
    }
}
