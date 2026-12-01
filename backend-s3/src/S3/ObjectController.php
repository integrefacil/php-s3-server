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

class ObjectController
{
    private readonly QuotaGuard $quota;

    public function __construct(private readonly FileStorage $storage, ?QuotaGuard $quota = null)
    {
        $this->quota = $quota ?? new QuotaGuard($storage->getUsageStore());
    }

    public function putObject(Request $request, Response $response, string $accessKeyId): void
    {
        $bucket = $request->getBucket();
        $key = $request->getKey();

        if (empty($bucket)) {
            throw S3Exception::invalidBucketName();
        }

        if (empty($key)) {
            throw S3Exception::invalidRequest('Key required');
        }

        if (!$this->storage->bucketExists($bucket)) {
            throw S3Exception::noSuchBucket('/' . $bucket);
        }

        $copySource = $request->getHeader('X-Amz-Copy-Source');

        if ($copySource) {
            $this->handleCopyObject($copySource, $bucket, $key, $accessKeyId, $response);
            return;
        }

        // Project the write against the per-key quota and the per-object
        // limits before reading the body. The chosen budget is enforced while
        // streaming, so a forged Content-Length cannot bypass it.
        $destPath = $this->storage->getPathResolver()->objectPath($bucket, $key);
        clearstatcache(true, $destPath);
        $replaced = is_file($destPath);
        $oldBytes = $replaced ? (int)filesize($destPath) : 0;

        $this->quota->assertObjects($accessKeyId, $replaced ? 0 : 1);
        $maxSize = $this->quota->maxUploadBytes($accessKeyId, $oldBytes);

        // aws-chunked includes framing in Content-Length; the decoded length is
        // the real payload size.
        $declared = $request->getHeader('X-Amz-Decoded-Content-Length')
            ?? $request->getHeader('Content-Length');
        if ($declared !== null) {
            $this->quota->assertDeclaredSize($accessKeyId, (int)$declared, $oldBytes);
        }

        $this->storage->getDiskGuard()->assertCanWrite(
            $declared !== null ? (int)$declared : 0
        );

        $sha256Context = hash_init('sha256');

        $meta = $this->storage->putObjectFromStream(
            $bucket,
            $key,
            function (callable $sink) use ($request, $maxSize, $sha256Context): void {
                $request->streamBody(function (string $chunk) use ($sink, $sha256Context): void {
                    hash_update($sha256Context, $chunk);
                    $sink($chunk);
                }, $maxSize);
            },
            function (string $etag) use ($request, $sha256Context): void {
                // Validate both digests BEFORE the temp file is renamed: a bad
                // request must never overwrite a previously stored object.
                Authenticator::verifyPayloadHash($request, hash_final($sha256Context));
                ContentMd5::verify($request->getHeader('Content-MD5'), $etag);
            }
        );

        if ($meta === null) {
            throw S3Exception::internalError('Failed to write object file', "/{$bucket}/{$key}");
        }

        $response
            ->setHeader('ETag', '"' . $meta['etag'] . '"')
            ->setHeader('Content-Type', 'application/xml')
            ->sendEmpty(200);
    }

    private function handleCopyObject(
        string $copySource,
        string $destBucket,
        string $destKey,
        string $accessKeyId,
        Response $response
    ): void {
        $copySource = rawurldecode($copySource);
        $copySource = ltrim($copySource, '/');
        $sourceParts = explode('/', $copySource, 2);

        if (count($sourceParts) < 2) {
            throw S3Exception::invalidRequest('Invalid x-amz-copy-source header format');
        }

        $sourceBucket = $sourceParts[0];
        $sourceKey = $sourceParts[1];

        // Authorization: the caller must hold permission on the SOURCE bucket.
        // Previously only the destination (URL) bucket was checked, letting a
        // key restricted to one bucket copy objects out of any other bucket.
        if (!Config::isBucketAllowed($accessKeyId, $sourceBucket)) {
            throw S3Exception::accessDenied("Access denied for bucket: {$sourceBucket}");
        }

        if (str_contains($sourceKey, '?versionId=')) {
            [$sourceKey, ] = explode('?versionId=', $sourceKey, 2);
        }

        // Surface a missing source bucket as NoSuchBucket (not NoSuchKey) so
        // clients get the correct diagnosis when the bucket itself is gone.
        if (!$this->storage->bucketExists($sourceBucket)) {
            throw S3Exception::noSuchBucket('/' . $sourceBucket);
        }

        $sourcePath = $this->storage->getPathResolver()->objectPath($sourceBucket, $sourceKey);
        $destPath = $this->storage->getPathResolver()->objectPath($destBucket, $destKey);

        if (!is_file($sourcePath)) {
            throw S3Exception::noSuchKey($copySource);
        }

        // COPY has no request body: bound it by the object limits and quota,
        // not by MAX_UPLOAD_SIZE.
        clearstatcache(true, $sourcePath);
        clearstatcache(true, $destPath);
        $sourceBytes = (int)filesize($sourcePath);
        $replaced = is_file($destPath);
        $oldBytes = $replaced ? (int)filesize($destPath) : 0;

        $this->quota->assertDeclaredSize($accessKeyId, $sourceBytes, $oldBytes, false);
        $this->quota->assertObjects($accessKeyId, $replaced ? 0 : 1);
        $this->storage->getDiskGuard()->assertCanWrite($sourceBytes);

        if (!$this->storage->copyObject($sourceBucket, $sourceKey, $destBucket, $destKey)) {
            // copy() reports a generic failure; surface a 507 when the disk
            // reserve is the likely cause.
            $this->storage->getDiskGuard()->assertCanWrite();
            throw S3Exception::internalError('Failed to copy object', "/{$destBucket}/{$destKey}");
        }

        $meta = $this->storage->getObjectMeta($destBucket, $destKey);
        if ($meta === null) {
            throw S3Exception::internalError('Failed to read object metadata', "/{$destBucket}/{$destKey}");
        }

        $lastModified = $meta['mtime'];

        $xml = XmlResponse::copyObject('"' . $meta['etag'] . '"', $lastModified);

        $response
            ->setHeader('Content-Type', 'application/xml')
            ->setBody($xml)
            ->send();
    }

    public function getObject(Request $request, Response $response): void
    {
        $bucket = $request->getBucket();
        $key = $request->getKey();

        if (empty($bucket) || empty($key)) {
            throw S3Exception::invalidRequest('Bucket and key required');
        }

        if (!$this->storage->bucketExists($bucket)) {
            throw S3Exception::noSuchBucket('/' . $bucket);
        }

        $filePath = $this->storage->getPathResolver()->objectPath($bucket, $key);

        // is_file covers both "not exists" and "is a directory" (key maps to a folder).
        if (!is_file($filePath)) {
            throw S3Exception::noSuchKey("/{$bucket}/{$key}");
        }

        $meta = $this->storage->getObjectMeta($bucket, $key);
        if ($meta === null) {
            throw S3Exception::noSuchKey("/{$bucket}/{$key}");
        }

        $fileSize = $meta['size'];
        $rangeHeader = $request->getHeader('Range') ?? '';
        $options = [
            'filename' => basename(rawurldecode($key)),
            'mime' => $meta['mime'],
            'etag' => $meta['etag'],
            'lastModified' => $meta['mtime'],
        ];

        if ($rangeHeader) {
            $rangeInfo = $this->parseRangeHeader($rangeHeader, $fileSize);

            if ($rangeInfo === null) {
                throw S3Exception::rangeNotSatisfiable("/{$bucket}/{$key}", $fileSize);
            }

            $options['start'] = $rangeInfo['start'];
            $options['end'] = $rangeInfo['end'];
            $options['partial'] = true;
        }

        $response->sendFile($filePath, $options);
    }

    private function parseRangeHeader(string $rangeHeader, int $fileSize): ?array
    {
        $rangeHeader = trim($rangeHeader);

        if (preg_match('/^bytes=(\d+)-(\d*)$/', $rangeHeader, $matches)) {
            $start = (int)$matches[1];

            if ($matches[2] !== '') {
                $end = (int)$matches[2];
            } else {
                $end = $fileSize - 1;
            }

            if ($start < 0 || $start >= $fileSize) {
                return null;
            }

            if ($end >= $fileSize) {
                $end = $fileSize - 1;
            }

            if ($start > $end) {
                return null;
            }

            return ['start' => $start, 'end' => $end];
        }

        if (preg_match('/^bytes=-(\d+)$/', $rangeHeader, $matches)) {
            $suffix = (int)$matches[1];

            // bytes=-0 means "last 0 bytes" → unsatisfiable (RFC 7233). Return null
            // so the caller emits 416 instead of serving the whole file as 206.
            if ($suffix <= 0) {
                return null;
            }

            if ($suffix > $fileSize) {
                $suffix = $fileSize;
            }

            $start = $fileSize - $suffix;
            return ['start' => $start, 'end' => $fileSize - 1];
        }

        return null;
    }

    public function headObject(Request $request, Response $response): void
    {
        $bucket = $request->getBucket();
        $key = $request->getKey();

        if (empty($bucket) || empty($key)) {
            throw S3Exception::invalidRequest('Bucket and key required');
        }

        if (!$this->storage->bucketExists($bucket)) {
            throw S3Exception::noSuchBucket('/' . $bucket);
        }

        $meta = $this->storage->getObjectMeta($bucket, $key);

        if ($meta === null) {
            throw S3Exception::noSuchKey("/{$bucket}/{$key}");
        }

        // Mirror GET's Content-Disposition so HEAD exposes the same metadata.
        $filename = basename(rawurldecode($key));
        $asciiFallback = preg_replace('/[^\x20-\x7e]/', '_', $filename);
        $asciiFallback = str_replace('"', '\\"', $asciiFallback);
        $disposition = 'inline; filename="' . $asciiFallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename);

        $response
            ->setHeader('Content-Length', (string)$meta['size'])
            ->setHeader('Content-Type', $meta['mime'])
            ->setHeader('Content-Disposition', $disposition)
            ->setHeader('Last-Modified', gmdate('D, d M Y H:i:s \G\M\T', $meta['mtime']))
            ->setHeader('ETag', '"' . $meta['etag'] . '"')
            ->setHeader('Accept-Ranges', 'bytes')
            ->sendEmpty(200);
    }

    public function deleteObject(Request $request, Response $response): void
    {
        $bucket = $request->getBucket();
        $key = $request->getKey();

        if (empty($bucket)) {
            throw S3Exception::invalidBucketName();
        }

        if (!$this->storage->bucketExists($bucket)) {
            throw S3Exception::noSuchBucket('/' . $bucket);
        }

        if (empty($key)) {
            throw S3Exception::invalidRequest('Key required');
        }

        $this->storage->deleteObject($bucket, $key);
        $response->sendEmpty(204);
    }

    public function deleteObjects(Request $request, Response $response): void
    {
        $bucket = $request->getBucket();

        if (empty($bucket)) {
            throw S3Exception::invalidBucketName();
        }

        if (!$this->storage->bucketExists($bucket)) {
            throw S3Exception::noSuchBucket('/' . $bucket);
        }

        $input = $request->readBodyLimited(Config::maxUploadSize());

        if (empty($input)) {
            throw S3Exception::invalidXML();
        }

        // Verify the signed payload hash against the request body.
        Authenticator::verifyPayloadHash($request, hash('sha256', $input));

        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($input, \SimpleXMLElement::class, LIBXML_NONET);

        if (!$xml) {
            throw S3Exception::invalidXML();
        }

        $objectCount = count($xml->Object);
        if ($objectCount > 1000) {
            throw S3Exception::invalidRequest('Cannot delete more than 1000 keys in a single request');
        }

        // Content-MD5 is optional but, when present, must match the XML body.
        ContentMd5::verify($request->getHeader('Content-MD5'), md5($input));

        $quiet = strtolower(trim((string)($xml->Quiet ?? ''))) === 'true';

        $deleted = [];
        $errors = [];
        $seen = [];

        foreach ($xml->Object as $object) {
            $key = (string)($object->Key ?? '');
            if (empty($key)) {
                continue;
            }

            // Deduplicate: a repeated Key should appear only once in the response.
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if ($this->storage->objectExists($bucket, $key)) {
                if ($this->storage->deleteObject($bucket, $key)) {
                    $deleted[] = $key;
                } else {
                    $errors[] = [
                        'key' => $key,
                        'code' => 'InternalError',
                        'message' => 'Error deleting file'
                    ];
                }
            } else {
                $deleted[] = $key;
            }
        }

        $xml = XmlResponse::deleteObjects($deleted, $errors, $quiet);

        $response
            ->setStatusCode(200)
            ->setHeader('Content-Type', 'application/xml')
            ->setBody($xml)
            ->send();
    }
}
