<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Controllers;

use S3Gateway\Admin\HttpError;
use S3Gateway\Auth\Presigner;
use S3Gateway\Config;
use S3Gateway\Exception\S3Exception;
use S3Gateway\Storage\QuotaGuard;

final class ObjectAdminController extends Controller
{
    private const int PAGE_SIZE = 200;

    public function index(): void
    {
        if (!$this->requireAuth()) {
            return;
        }

        $bucket = (string)$this->query('bucket', '');
        if ($bucket === '' || !$this->ctx->storage->bucketExists($bucket)) {
            throw new HttpError(404, 'Bucket not found.');
        }

        $prefix = (string)$this->query('prefix', '');
        $rawMode = (string)($this->query('delimiter', 'folders') ?? 'folders');
        $mode = in_array($rawMode, ['recursive', ''], true) ? 'recursive' : 'folders';
        $delimiter = $mode === 'recursive' ? '' : '/';
        $after = (string)$this->query('after', '');

        $listing = $this->ctx->storage->listObjects(
            $bucket,
            $prefix,
            self::PAGE_SIZE,
            0,
            $delimiter,
            '',
            $after
        );

        $objects = [];
        foreach ($listing['objects'] as $object) {
            $objects[] = [
                'key' => (string)$object['key'],
                'size' => (int)$object['size'],
                'mtime' => (int)($object['timestamp'] ?? 0),
                'etag' => (string)$object['etag'],
            ];
        }

        $upload = $this->uploadData();

        $this->render('buckets/objects.twig', array_merge($upload, [
            'active' => 'buckets',
            'bucket' => $bucket,
            'prefix' => $prefix,
            'mode' => $mode,
            'after' => $after,
            'objects' => $objects,
            'prefixes' => $listing['commonPrefixes'],
            'truncated' => (bool)$listing['isTruncated'],
            'next_marker' => (string)$listing['nextMarker'],
            'uploads_enabled' => $upload['upload_key_known'],
        ]));
    }

    public function download(): void
    {
        if (!$this->requireAuth()) {
            return;
        }

        [$bucket, $key] = $this->objectFromQuery();
        $filePath = $this->ctx->storage->getPathResolver()->objectPath($bucket, $key);

        if (!is_file($filePath)) {
            throw new HttpError(404, 'Object not found.');
        }

        $meta = $this->ctx->storage->getObjectMeta($bucket, $key);
        if ($meta === null) {
            throw new HttpError(404, 'Object not found.');
        }

        $this->ctx->record('object.download', "{$bucket}/{$key}");

        $this->ctx->response
            ->setHeader('Cache-Control', 'no-store')
            ->sendFile($filePath, [
                'filename' => basename($key),
                // Never let a stored object render as HTML/JS on the panel origin.
                'mime' => 'application/octet-stream',
                'disposition' => 'attachment',
                'etag' => $meta['etag'],
                'lastModified' => $meta['mtime'],
            ]);
    }

    public function link(): void
    {
        if (!$this->requireAuth()) {
            return;
        }

        [$bucket, $key] = $this->objectFromQuery();
        $accessKeyId = $this->keyForBucket($bucket);
        $secret = $accessKeyId === null ? null : Config::getSecretKey($accessKeyId);

        if ($accessKeyId === null || $secret === null) {
            throw new HttpError(409, 'No access key can read this bucket. Configure ADMIN_UPLOAD_KEY or a key with the right allowed_buckets.');
        }

        $publicHost = Config::s3PublicHost();
        $host = $publicHost !== '' ? $publicHost : (string)($_SERVER['HTTP_HOST'] ?? 'localhost');

        $presigner = new Presigner($host, $publicHost !== '' || $this->ctx->secure);
        $url = $presigner->getUrl($accessKeyId, $secret, $bucket, $key, 900);

        $this->ctx->record('object.link', "{$bucket}/{$key}");
        $this->ctx->flash->add('success', $url);
        $this->redirect($this->ctx->adminPath . '/objects?bucket=' . rawurlencode($bucket)
            . '&prefix=' . rawurlencode(dirname($key) === '.' ? '' : dirname($key) . '/'));
    }

    public function showUpload(): void
    {
        if (!$this->requireAuth()) {
            return;
        }

        $bucket = (string)$this->query('bucket', '');
        if ($bucket === '' || !$this->ctx->storage->bucketExists($bucket)) {
            throw new HttpError(404, 'Bucket not found.');
        }

        $this->redirect($this->objectsUrl($bucket) . '&dialog=upload');
    }

    public function upload(): void
    {
        if (!$this->requireAuth()) {
            return;
        }
        $this->requirePost();

        $bucket = (string)$this->post('bucket', '');
        $key = trim((string)$this->post('key', ''));

        if ($bucket === '' || !$this->ctx->storage->bucketExists($bucket)) {
            throw new HttpError(404, 'Bucket not found.');
        }

        $accessKeyId = Config::adminUploadKey();
        $errors = [];

        if ($key === '') {
            $errors['key'] = 'Enter the object key.';
        }

        if ($accessKeyId === '' || Config::getSecretKey($accessKeyId) === null) {
            $errors['_form'] = 'Panel uploads are disabled. Set ADMIN_UPLOAD_KEY to an access key defined in config.ini.';
        } elseif (!Config::isBucketAllowed($accessKeyId, $bucket)) {
            $errors['_form'] = "The upload key is not allowed to write to bucket \"{$bucket}\".";
        }

        $file = $_FILES['file'] ?? null;
        if (!is_array($file)) {
            $errors['file'] = 'Choose a file to upload.';
        }

        if ($errors !== []) {
            $this->backWithErrors($this->objectsUrl($bucket) . '&dialog=upload', $errors, ['key' => $key]);
            return;
        }

        /** @var array{error?: int, tmp_name?: string, size?: int} $file */
        $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            $this->backWithErrors(
                $this->objectsUrl($bucket) . '&dialog=upload',
                ['file' => $this->uploadErrorMessage($error)],
                ['key' => $key]
            );
            return;
        }

        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            $this->backWithErrors(
                $this->objectsUrl($bucket) . '&dialog=upload',
                ['file' => 'The uploaded file could not be read.'],
                ['key' => $key]
            );
            return;
        }

        $size = (int)($file['size'] ?? 0);

        try {
            $quota = new QuotaGuard($this->ctx->storage->getUsageStore());
            $destPath = $this->ctx->storage->getPathResolver()->objectPath($bucket, $key);
            clearstatcache(true, $destPath);
            $replaced = is_file($destPath);
            $oldBytes = $replaced ? (int)filesize($destPath) : 0;

            $quota->assertObjects($accessKeyId, $replaced ? 0 : 1);
            $maxBytes = $quota->maxUploadBytes($accessKeyId, $oldBytes);
            $quota->assertDeclaredSize($accessKeyId, $size, $oldBytes);
            $this->ctx->storage->getDiskGuard()->assertCanWrite($size);

            $meta = $this->ctx->storage->putObjectFromStream(
                $bucket,
                $key,
                function (callable $sink) use ($tmp, $maxBytes): void {
                    $fp = @fopen($tmp, 'rb');
                    if ($fp === false) {
                        throw new HttpError(500, 'Cannot read the uploaded file.');
                    }

                    $total = 0;
                    try {
                        while (!feof($fp)) {
                            $chunk = fread($fp, 65536);
                            if ($chunk === false) {
                                throw new HttpError(500, 'Cannot read the uploaded file.');
                            }
                            if ($chunk === '') {
                                break;
                            }
                            $total += strlen($chunk);
                            if ($maxBytes > 0 && $total > $maxBytes) {
                                throw S3Exception::entityTooLarge($total, $maxBytes);
                            }
                            $sink($chunk);
                        }
                    } finally {
                        fclose($fp);
                    }
                }
            );
        } catch (S3Exception|HttpError $e) {
            $this->backWithErrors(
                $this->objectsUrl($bucket) . '&dialog=upload',
                ['file' => $e->getMessage()],
                ['key' => $key]
            );
            return;
        }

        if ($meta === null) {
            $this->backWithErrors(
                $this->objectsUrl($bucket) . '&dialog=upload',
                ['_form' => 'Failed to store the object.'],
                ['key' => $key]
            );
            return;
        }

        $this->ctx->record('object.upload', "{$bucket}/{$key}", [
            'bytes' => $meta['size'],
            'etag' => $meta['etag'],
            'key_id' => $accessKeyId,
        ]);
        $this->ctx->flash->add('success', "Uploaded \"{$key}\" (" . \S3Gateway\Admin\Support\Bytes::format($meta['size']) . ').');
        $this->redirect($this->objectsUrl($bucket, $this->prefixOf($key)));
    }

    public function delete(): void
    {
        if (!$this->requireAuth()) {
            return;
        }
        $this->requirePost();

        $bucket = (string)$this->post('bucket', '');
        $key = (string)$this->post('key', '');

        if ($key === '' || !$this->ctx->storage->deleteObject($bucket, $key)) {
            $this->ctx->flash->add('error', 'Object not found.');
            $this->redirect($this->objectsUrl($bucket));
            return;
        }

        $this->ctx->record('object.delete', "{$bucket}/{$key}");
        $this->ctx->flash->add('success', "Deleted \"{$key}\".");
        $this->redirect($this->objectsUrl($bucket, $this->prefixOf($key)));
    }

    /**
     * @return array{upload_key: string, upload_key_known: bool, max_upload: int, max_object: int, file_max_size: int, quota: int, upload_max_filesize: string, post_max_size: string, client_max_bytes: int}
     */
    private function uploadData(): array
    {
        $key = Config::adminUploadKey();
        $maxUpload = Config::maxUploadSize();
        $maxObject = Config::maxObjectSize();
        $fileMax = $key === '' ? 0 : Config::getFileMaxSize($key);

        $limits = array_values(array_filter(
            [$fileMax, $maxUpload, $maxObject],
            static fn(int $value): bool => $value > 0
        ));

        return [
            'upload_key' => $key,
            'upload_key_known' => $key !== '' && Config::getSecretKey($key) !== null,
            'max_upload' => $maxUpload,
            'max_object' => $maxObject,
            'file_max_size' => $fileMax,
            'quota' => $key === '' ? 0 : Config::getStorageQuota($key),
            'upload_max_filesize' => (string)ini_get('upload_max_filesize'),
            'post_max_size' => (string)ini_get('post_max_size'),
            'client_max_bytes' => $limits === [] ? 0 : min($limits),
        ];
    }

    private function objectsUrl(string $bucket, string $prefix = ''): string
    {
        $url = $this->ctx->adminPath . '/objects?bucket=' . rawurlencode($bucket);
        if ($prefix !== '') {
            $url .= '&prefix=' . rawurlencode($prefix);
        }

        return $url;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function objectFromQuery(): array
    {
        $bucket = (string)$this->query('bucket', '');
        $key = (string)$this->query('key', '');

        if ($bucket === '' || $key === '' || !$this->ctx->storage->bucketExists($bucket)) {
            throw new HttpError(404, 'Object not found.');
        }

        return [$bucket, $key];
    }

    private function keyForBucket(string $bucket): ?string
    {
        $preferred = Config::adminUploadKey();
        if ($preferred !== '' && Config::getSecretKey($preferred) !== null && Config::isBucketAllowed($preferred, $bucket)) {
            return $preferred;
        }

        foreach (Config::accessKeyIds() as $id) {
            if (Config::getSecretKey($id) !== null && Config::isBucketAllowed($id, $bucket)) {
                return $id;
            }
        }

        return null;
    }

    private function prefixOf(string $key): string
    {
        $pos = strrpos($key, '/');

        return $pos === false ? '' : substr($key, 0, $pos + 1);
    }

    private function uploadErrorMessage(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file exceeds the server upload limit.',
            UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Try again.',
            UPLOAD_ERR_NO_FILE => 'Choose a file to upload.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server has no temporary directory configured.',
            UPLOAD_ERR_CANT_WRITE => 'The server cannot write the uploaded file to disk.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension blocked the upload.',
            default => 'The upload failed.',
        };
    }
}
