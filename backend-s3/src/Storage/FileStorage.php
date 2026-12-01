<?php
declare(strict_types=1);

namespace S3Gateway\Storage;

use S3Gateway\Config;
use S3Gateway\Exception\S3Exception;
use S3Gateway\Logger;
use Symfony\Component\Filesystem\Path;

class FileStorage
{
    private const int STREAM_BUFFER_SIZE = 65536;

    private readonly PathResolver $pathResolver;
    private readonly MetaReader $metaReader;
    private readonly UsageStore $usage;
    private readonly DiskGuard $disk;

    public function __construct(?UsageStore $usage = null, ?DiskGuard $disk = null)
    {
        $this->pathResolver = new PathResolver();
        $this->metaReader = new MetaReader($this->pathResolver);
        $dataDir = $this->pathResolver->getDataDir();
        $this->usage = $usage ?? new UsageStore($dataDir);
        $this->disk = $disk ?? new DiskGuard($dataDir);
        $this->usage->ensureInitialized();
    }

    public function getPathResolver(): PathResolver
    {
        return $this->pathResolver;
    }

    public function getMetaReader(): MetaReader
    {
        return $this->metaReader;
    }

    public function getUsageStore(): UsageStore
    {
        return $this->usage;
    }

    public function getDiskGuard(): DiskGuard
    {
        return $this->disk;
    }

    public function listBuckets(): array
    {
        $dataDir = $this->pathResolver->getDataDir();

        if (!is_dir($dataDir)) {
            return [];
        }

        $buckets = [];
        $items = @scandir($dataDir);

        if ($items === false) {
            return [];
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || $item[0] === '.') {
                continue;
            }

            // Skip entries that don't satisfy bucket-name rules (e.g. leftover
            // non-bucket directories) so listBuckets never crashes on them.
            if (!$this->pathResolver->isValidBucketName($item)) {
                continue;
            }

            $path = $this->pathResolver->bucketPath($item);
            if (is_dir($path)) {
                $buckets[] = $item;
            }
        }

        return $buckets;
    }

    public function listObjects(
        string $bucket,
        string $prefix = '',
        int $maxKeys = 1000,
        int $skip = 0,
        string $delimiter = '',
        string $startAfter = '',
        string $marker = ''
    ): array {
        $allFiles = $this->getScanCache($bucket);
        if ($allFiles === null) {
            $allFiles = $this->scanFilesystem($bucket);
            $this->setScanCache($bucket, $allFiles);
        }

        // prefix 过滤在内存中执行（缓存的是完整扫描结果）。
        // '+' is literal in S3 keys; only %2B decodes to a plus.
        $decodedPrefix = $prefix ? rawurldecode($prefix) : '';
        if ($decodedPrefix !== '') {
            $allFiles = array_filter($allFiles, fn($f) => str_starts_with($f['key'], $decodedPrefix));
            $allFiles = array_values($allFiles);
        }

        usort($allFiles, fn($a, $b) => strcmp($a['key'], $b['key']));

        // 1. delimiter 分组（不再先过滤文件列表，过滤移到合并列表上以正确处理
        //    common prefix 的 marker/startAfter 续页）。
        $commonPrefixes = [];
        $objects = [];

        if ($delimiter !== '') {
            $seenPrefixes = [];
            foreach ($allFiles as $file) {
                $keyAfterPrefix = $prefix !== '' ? substr($file['key'], strlen($prefix)) : $file['key'];
                $delimPos = strpos($keyAfterPrefix, $delimiter);

                if ($delimPos !== false) {
                    $commonPrefix = $prefix . substr($keyAfterPrefix, 0, $delimPos + strlen($delimiter));
                    if (!isset($seenPrefixes[$commonPrefix])) {
                        $seenPrefixes[$commonPrefix] = true;
                        $commonPrefixes[] = $commonPrefix;
                    }
                } else {
                    $objects[] = $file;
                }
            }
        } else {
            $objects = $allFiles;
        }

        // 2. 合并为统一排序列表（object 和 common prefix 按 sortKey 混排）。
        $merged = [];
        foreach ($objects as $obj) {
            $merged[] = ['type' => 'object', 'sortKey' => $obj['key'], 'data' => $obj];
        }
        foreach ($commonPrefixes as $cp) {
            $merged[] = ['type' => 'prefix', 'sortKey' => $cp, 'data' => $cp];
        }
        usort($merged, fn($a, $b) => strcmp($a['sortKey'], $b['sortKey']));

        // 3. 在合并列表上过滤 marker/startAfter（V2 startAfter 优先于 V1 marker）。
        //    过滤 merged 而非原始文件列表，确保 delimiter 续页时 common prefix 不重复。
        $filterAfter = $startAfter !== '' ? $startAfter : $marker;
        if ($filterAfter !== '') {
            $merged = array_filter($merged, fn($item) => strcmp($item['sortKey'], $filterAfter) > 0);
            $merged = array_values($merged);
        }

        // 4. 分页。
        $totalCount = count($merged);
        $sliced = array_slice($merged, $skip, $maxKeys);
        $isTruncated = ($skip + count($sliced)) < $totalCount;

        $resultObjects = [];
        $resultPrefixes = [];
        $nextMarker = '';
        foreach ($sliced as $item) {
            if ($item['type'] === 'object') {
                $resultObjects[] = $item['data'];
            } else {
                $resultPrefixes[] = $item['data'];
            }
            $nextMarker = $item['sortKey'];
        }

        return [
            'objects' => $resultObjects,
            'commonPrefixes' => $resultPrefixes,
            'isTruncated' => $isTruncated,
            'nextMarker' => $isTruncated ? $nextMarker : '',
        ];
    }

    private function scanFilesystem(string $bucket): array
    {
        $bucketPath = $this->pathResolver->bucketPath($bucket);

        if (!is_dir($bucketPath)) {
            return [];
        }

        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($bucketPath, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $fileInfo) {
            $path = $fileInfo->getPathname();

            if (str_contains($this->pathResolver->normalize($path), '/.multipart/')) {
                continue;
            }

            // Skip our own in-flight atomic-write temp files (`.{8hex}.tmp`)
            // so a concurrent upload never surfaces as a listed object.
            if (preg_match('/\.[0-9a-f]{8}\.tmp$/', $path)) {
                continue;
            }

            if ($fileInfo->isFile()) {
                $relativePath = $this->pathResolver->getRelativePath($bucketPath, $path);

                $s3Key = $this->encodeKey($relativePath);
                clearstatcache(true, $path);
                $size = $fileInfo->getSize();

                $files[] = [
                    'key' => $s3Key,
                    'size' => $size,
                    'timestamp' => $fileInfo->getMTime(),
                    'etag' => $this->metaReader->calculateEtag($path)
                ];
            }
        }

        return $files;
    }

    /**
     * ListObjects 结果缓存：缓存完整扫描结果，分页请求复用同一份缓存。
     * 格式 JSON 数组，每元素 [key, size, mtime, etag] 四元组（紧凑）。
     * TTL 由 LIST_BUCKETS_CACHE_TIMEOUT 配置（默认 60 秒），按文件 mtime 判断。
     */
    private function getScanCache(string $bucket): ?array
    {
        $cacheFile = $this->scanCachePath($bucket);
        if (!file_exists($cacheFile)) {
            return null;
        }

        $ttl = Config::listBucketsCacheTimeout();
        if ($ttl <= 0) {
            return null;
        }
        if ((time() - filemtime($cacheFile)) > $ttl) {
            return null;
        }

        $contents = (string)file_get_contents($cacheFile);
        if (!json_validate($contents)) {
            return null;
        }

        $data = json_decode($contents, true);
        if (!is_array($data)) {
            return null;
        }

        $files = [];
        foreach ($data as $row) {
            $files[] = [
                'key' => $row[0],
                'size' => $row[1],
                'timestamp' => $row[2],
                'etag' => $row[3],
            ];
        }
        return $files;
    }

    private function setScanCache(string $bucket, array $files): void
    {
        if (Config::listBucketsCacheTimeout() <= 0) {
            return;
        }
        $cacheFile = $this->scanCachePath($bucket);
        $dir = dirname($cacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
            if (!is_dir($dir)) {
                return;
            }
        }

        $rows = [];
        foreach ($files as $f) {
            $rows[] = [$f['key'], $f['size'], $f['timestamp'], $f['etag']];
        }

        // 原子写入：先写 .tmp 再 rename
        $tmp = $cacheFile . '.tmp';
        if (file_put_contents($tmp, json_encode($rows)) === false) {
            return;
        }
        @rename($tmp, $cacheFile);
    }

    private function scanCachePath(string $bucket): string
    {
        return Path::join(Config::tmpDir(), 'listbuckets', $bucket . '.json');
    }

    /**
     * Invalidate the listing cache for a bucket after any write so listings
     * reflect changes immediately instead of up to the TTL (which only
     * remains relevant for out-of-band filesystem writes).
     */
    private function invalidateScanCache(string $bucket): void
    {
        @unlink($this->scanCachePath($bucket));
    }

    /**
     * Convert a filesystem-relative path to the S3 key form.
     * The key is returned in its raw (decoded) form; URL-encoding for
     * encoding-type=url responses is applied at the XML layer (XmlResponse).
     */
    private function encodeKey(string $path): string
    {
        return $path;
    }

    public function createBucket(string $bucket): bool
    {
        if (!$this->pathResolver->isValidBucketName($bucket)) {
            return false;
        }

        $bucketPath = $this->pathResolver->bucketPath($bucket);
        return $this->pathResolver->ensureDir($bucketPath);
    }

    public function deleteBucket(string $bucket): bool
    {
        $bucketPath = $this->pathResolver->bucketPath($bucket);

        if (!file_exists($bucketPath)) {
            return false;
        }

        // Remove any multipart staging dir so it doesn't block bucket removal.
        $this->cleanupAllMultipartDirs($bucket);

        $items = @scandir($bucketPath);
        if ($items === false) {
            return false;
        }

        $items = array_values(array_diff($items, ['.', '..', '.multipart']));

        // Only delete when no business entries remain.
        $deleted = count($items) === 0 && @rmdir($bucketPath);
        if ($deleted) {
            $this->usage->removeBucket($bucket);
        }

        return $deleted;
    }

    public function bucketExists(string $bucket): bool
    {
        return is_dir($this->pathResolver->bucketPath($bucket));
    }

    public function isBucketEmpty(string $bucket): bool
    {
        $bucketPath = $this->pathResolver->bucketPath($bucket);

        if (!is_dir($bucketPath)) {
            return true;
        }

        $items = @scandir($bucketPath);
        if ($items === false) {
            return true;
        }

        $items = array_diff($items, ['.', '..']);

        if (count($items) === 1) {
            $item = array_first($items);
            if ($item === '.multipart') {
                $mpDir = $bucketPath . '/.multipart';
                $mpItems = @scandir($mpDir);
                if ($mpItems !== false && count(array_diff($mpItems, ['.', '..'])) === 0) {
                    @rmdir($mpDir);
                    return true;
                }
            }
        }

        return count($items) === 0;
    }

    public function getObjectMeta(string $bucket, string $key): ?array
    {
        return $this->metaReader->getObjectMeta($bucket, $key);
    }

    /**
     * Store an object from a string (kept for tests and small writes).
     * Returns ['size' => int, 'etag' => string] or null on failure.
     */
    public function putObjectFromString(string $bucket, string $key, string $content): ?array
    {
        return $this->putObjectFromStream($bucket, $key, function (callable $sink) use ($content): void {
            $sink($content);
        });
    }

    /**
     * Write an object atomically (temp + rename), computing its content MD5
     * while streaming. $validator, when provided, receives the final MD5 and
     * runs BEFORE the rename; throwing from it aborts the write and leaves any
     * previously stored object untouched.
     *
     * @return array{size:int,etag:string}|null
     */
    #[\NoDiscard]
    public function putObjectFromStream(string $bucket, string $key, callable $streamSource, ?callable $validator = null): ?array
    {
        $filePath = $this->pathResolver->objectPath($bucket, $key);

        if (!$this->pathResolver->ensureParentDir($filePath)) {
            return null;
        }

        // Existing object size is needed for byte counters and quota credits.
        clearstatcache(true, $filePath);
        $replaced = is_file($filePath);
        $oldBytes = $replaced ? (int)filesize($filePath) : 0;

        // Atomic write: temp file in the same directory, then rename.
        $tempPath = $filePath . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $fp = @fopen($tempPath, 'wb');
        if ($fp === false) {
            return null;
        }

        $hashContext = hash_init('md5');
        $totalBytes = 0;
        $etag = '';

        try {
            $streamSource(function (string $chunk) use ($fp, $hashContext, &$totalBytes): void {
                $this->disk->tick(strlen($chunk));
                if (fwrite($fp, $chunk) === false) {
                    throw $this->writeFailure();
                }
                hash_update($hashContext, $chunk);
                $totalBytes += strlen($chunk);
            });

            $etag = hash_final($hashContext);

            if ($validator !== null) {
                $validator($etag);
            }
        } catch (\Throwable $e) {
            @fclose($fp);
            @unlink($tempPath);
            throw $e;
        }

        fclose($fp);

        if (!@rename($tempPath, $filePath)) {
            @unlink($tempPath);
            return null;
        }

        $this->usage->recordObjectWrite($bucket, $oldBytes, $replaced, $totalBytes);
        $this->invalidateScanCache($bucket);

        return [
            'size' => $totalBytes,
            'etag' => $etag,
        ];
    }

    #[\NoDiscard]
    public function copyObject(string $sourceBucket, string $sourceKey, string $destBucket, string $destKey): bool
    {
        $sourcePath = $this->pathResolver->objectPath($sourceBucket, $sourceKey);
        $destPath = $this->pathResolver->objectPath($destBucket, $destKey);

        if (!is_file($sourcePath)) {
            return false;
        }

        if (!$this->pathResolver->ensureParentDir($destPath)) {
            return false;
        }

        clearstatcache(true, $sourcePath);
        clearstatcache(true, $destPath);
        $sourceSize = filesize($sourcePath);
        if ($sourceSize === false) {
            return false;
        }
        $sourceBytes = $sourceSize;
        $replaced = is_file($destPath);
        $oldBytes = $replaced ? (int)filesize($destPath) : 0;

        // Atomic copy: copy to a sibling temp file, then rename over the
        // destination. A plain copy() would expose a partially-written object
        // to concurrent readers.
        $tempPath = $destPath . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!@copy($sourcePath, $tempPath)) {
            @unlink($tempPath);
            return false;
        }

        if (!@rename($tempPath, $destPath)) {
            @unlink($tempPath);
            return false;
        }

        $this->usage->recordObjectWrite($destBucket, $oldBytes, $replaced, $sourceBytes);
        $this->invalidateScanCache($destBucket);

        return true;
    }

    public function deleteObject(string $bucket, string $key): bool
    {
        $filePath = $this->pathResolver->objectPath($bucket, $key);

        if (!is_file($filePath)) {
            return false;
        }

        clearstatcache(true, $filePath);
        $bytes = (int)filesize($filePath);

        $result = @unlink($filePath);

        if ($result) {
            $this->usage->recordObjectDelete($bucket, $bytes);
            $this->invalidateScanCache($bucket);
            $this->cleanupEmptyDirectories($bucket, dirname($filePath));
        }

        return $result;
    }

    public function objectExists(string $bucket, string $key): bool
    {
        return file_exists($this->pathResolver->objectPath($bucket, $key));
    }

    private function cleanupEmptyDirectories(string $bucket, string $startDir): void
    {
        $bucketPath = $this->pathResolver->bucketPath($bucket);
        $dir = $this->pathResolver->normalize($startDir);

        $maxIterations = 100;
        $iterations = 0;

        while ($dir !== $bucketPath && $dir !== $this->pathResolver->getDataDir() && is_dir($dir) && $iterations < $maxIterations) {
            $items = @scandir($dir);
            if ($items === false) {
                break;
            }

            $items = array_diff($items, ['.', '..']);
            if (count($items) === 0) {
                @rmdir($dir);
                $dir = $this->pathResolver->normalize(dirname($dir));
            } else {
                break;
            }
            $iterations++;
        }
    }

    public function listParts(string $bucket, string $uploadId): array
    {
        $uploadDir = $this->pathResolver->multipartPath($bucket, $uploadId);

        if (!is_dir($uploadDir)) {
            return [];
        }

        $parts = [];
        $items = @scandir($uploadDir);

        if ($items === false) {
            return [];
        }

        foreach ($items as $item) {
            if (!ctype_digit($item)) {
                continue;
            }

            $partMeta = $this->metaReader->getPartMeta($bucket, $uploadId, (int)$item);
            if ($partMeta !== null) {
                $parts[] = $partMeta;
            }
        }

        usort($parts, fn($a, $b) => $a['number'] <=> $b['number']);

        return $parts;
    }

    /**
     * Save a part from a string (kept for tests). Returns true on success.
     */
    public function savePart(string $bucket, string $uploadId, int $partNumber, string $content): bool
    {
        $result = $this->savePartFromStream($bucket, $uploadId, $partNumber, function (callable $sink) use ($content): void {
            $sink($content);
        });
        return $result !== null;
    }

    /**
     * Save a part by streaming content from $streamSource (callable receiving
     * a sink). Atomic (temp + rename) and computes the part content MD5 while
     * streaming. $validator, when provided, receives the final MD5 and runs
     * BEFORE the rename, so a rejected part never replaces an existing one.
     * Returns ['number','size','mtime','etag'] or null on failure.
     */
    #[\NoDiscard]
    public function savePartFromStream(string $bucket, string $uploadId, int $partNumber, callable $streamSource, ?callable $validator = null): ?array
    {
        $uploadDir = $this->pathResolver->multipartPath($bucket, $uploadId);

        if (!$this->pathResolver->ensureDir($uploadDir)) {
            return null;
        }

        $partPath = $this->pathResolver->partPath($bucket, $uploadId, $partNumber);
        clearstatcache(true, $partPath);
        $replaced = is_file($partPath);
        $oldBytes = $replaced ? (int)filesize($partPath) : 0;

        $tempPath = $partPath . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $fp = @fopen($tempPath, 'wb');
        if ($fp === false) {
            return null;
        }

        $hashContext = hash_init('md5');
        $totalBytes = 0;
        $etag = '';

        try {
            $streamSource(function (string $chunk) use ($fp, $hashContext, &$totalBytes): void {
                $this->disk->tick(strlen($chunk));
                if (fwrite($fp, $chunk) === false) {
                    throw $this->writeFailure();
                }
                hash_update($hashContext, $chunk);
                $totalBytes += strlen($chunk);
            });

            $etag = hash_final($hashContext);

            if ($validator !== null) {
                $validator($etag);
            }
        } catch (\Throwable $e) {
            @fclose($fp);
            @unlink($tempPath);
            throw $e;
        }

        fclose($fp);

        if (!@rename($tempPath, $partPath)) {
            @unlink($tempPath);
            return null;
        }

        $this->usage->recordPartWrite($bucket, $oldBytes, $replaced, $totalBytes);

        return [
            'number' => $partNumber,
            'size' => $totalBytes,
            'mtime' => time(),
            'etag' => $etag,
        ];
    }

    /**
     * Assemble the final object from uploaded parts.
     *
     * $parts maps partNumber => expected ETag (hex, quotes trimmed). When the
     * expected ETag is a non-empty string it is verified against the part's
     * content MD5 computed during assembly; a non-string value (legacy tests)
     * skips verification. The final ETag is the content MD5 of the assembled
     * object, so it matches HEAD/GET/ListObjects (see MetaReader). The AWS
     * composite md5(concat(md5(part_i)))-N form is intentionally NOT emitted:
     * it would require persisting per-object metadata, which is out of scope
     * for the filesystem-only design.
     */
    #[\NoDiscard]
    public function completeMultipartUpload(
        string $bucket,
        string $key,
        string $uploadId,
        array $parts,
        ?int $maxObjectSize = null
    ): ?array {
        $uploadDir = $this->pathResolver->multipartPath($bucket, $uploadId);
        $filePath = $this->pathResolver->objectPath($bucket, $key);

        if (!file_exists($uploadDir)) {
            return null;
        }

        if (!$this->pathResolver->ensureParentDir($filePath)) {
            return null;
        }

        clearstatcache(true, $filePath);
        $replaced = is_file($filePath);
        $oldBytes = $replaced ? (int)filesize($filePath) : 0;
        $partCount = count($parts);

        // Serialize concurrent completions of the same upload.
        $lockFp = @fopen($uploadDir . '/.lock', 'c');
        if ($lockFp === false || !flock($lockFp, LOCK_EX)) {
            if (is_resource($lockFp)) {
                @fclose($lockFp);
            }
            return null;
        }

        // Atomic assemble: write to a sibling temp file, then rename onto the
        // final path. The original object stays untouched on any failure.
        $tempPath = $filePath . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $fp = @fopen($tempPath, 'wb');
        if (!$fp) {
            @flock($lockFp, LOCK_UN);
            @fclose($lockFp);
            return null;
        }

        $totalBytesWritten = 0;
        $finalHashContext = hash_init('md5');

        try {
            ksort($parts);

            foreach ($parts as $partNumber => $expectedEtag) {
                $partPath = $this->pathResolver->partPath($bucket, $uploadId, $partNumber);
                if (!file_exists($partPath)) {
                    fclose($fp);
                    @unlink($tempPath);
                    return null;
                }

                clearstatcache(true, $partPath);
                $partSize = filesize($partPath);

                $partFp = @fopen($partPath, 'rb');
                if (!$partFp) {
                    fclose($fp);
                    @unlink($tempPath);
                    return null;
                }

                $partHashContext = hash_init('md5');

                try {
                    while (!feof($partFp)) {
                        $buffer = fread($partFp, self::STREAM_BUFFER_SIZE);
                        if ($buffer !== false && $buffer !== '') {
                            $this->disk->tick(strlen($buffer));
                            if (fwrite($fp, $buffer) === false) {
                                throw $this->writeFailure();
                            }
                            hash_update($partHashContext, $buffer);
                            hash_update($finalHashContext, $buffer);
                        }
                    }
                } finally {
                    fclose($partFp);
                }

                $partMd5Hex = hash_final($partHashContext);

                // Verify the ETag the client sent for this part against the
                // actual content (string values only, for backwards compat
                // with direct storage callers).
                if (is_string($expectedEtag) && $expectedEtag !== '' && !hash_equals($partMd5Hex, trim($expectedEtag, '"'))) {
                    fclose($fp);
                    @unlink($tempPath);
                    throw S3Exception::invalidPart("Part ETag mismatch: {$partNumber}", "/{$bucket}/{$key}");
                }

                $totalBytesWritten += $partSize;
            }

            fclose($fp);

            clearstatcache(true, $tempPath);
            $finalSize = filesize($tempPath);

            if ($finalSize !== $totalBytesWritten) {
                @unlink($tempPath);
                return null;
            }

            $objectLimit = $maxObjectSize ?? Config::maxObjectSize();
            if ($objectLimit > 0 && $finalSize > $objectLimit) {
                @unlink($tempPath);
                throw S3Exception::entityTooLarge($finalSize, $objectLimit);
            }

            if (!@rename($tempPath, $filePath)) {
                @unlink($tempPath);
                return null;
            }

            $this->usage->recordObjectWrite($bucket, $oldBytes, $replaced, $finalSize);
            // Keep the pending counters when cleanup fails (they stay on disk);
            // overcounting is safer than letting a failed cleanup bypass quota.
            if ($this->safeDeleteDirectory($uploadDir)) {
                $this->usage->recordPartsRemoved($bucket, $totalBytesWritten, $partCount);
            }

            $this->invalidateScanCache($bucket);

            // Content MD5 of the assembled object, matching HEAD/GET/ListObjects.
            $etag = hash_final($finalHashContext);

            \S3Gateway\Logger::info("Multipart upload completed: bucket={$bucket}, key={$key}, uploadId={$uploadId}, size={$finalSize}, etag={$etag}");

            return [
                'size' => $finalSize,
                'etag' => $etag,
            ];
        } catch (S3Exception $e) {
            if (is_resource($fp)) {
                @fclose($fp);
            }
            @unlink($tempPath);
            throw $e;
        } catch (\Exception $e) {
            if (is_resource($fp)) {
                @fclose($fp);
            }
            @unlink($tempPath);
            Logger::error('FileStorage::completeMultipartUpload error: ' . $e->getMessage());
            return null;
        } finally {
            @flock($lockFp, LOCK_UN);
            @fclose($lockFp);
        }
    }

    public function abortMultipartUpload(string $bucket, string $uploadId): bool
    {
        $uploadDir = $this->pathResolver->multipartPath($bucket, $uploadId);

        if (file_exists($uploadDir)) {
            $pending = $this->partUsage($uploadDir);
            if ($this->safeDeleteDirectory($uploadDir)) {
                $this->usage->recordPartsRemoved($bucket, $pending['bytes'], $pending['parts']);
            }
        }

        return true;
    }

    public function cleanupAllMultipartDirs(string $bucket): void
    {
        $multipartBaseDir = $this->pathResolver->bucketPath($bucket) . '/.multipart';

        if (!is_dir($multipartBaseDir)) {
            return;
        }

        $bytes = 0;
        $parts = 0;
        foreach (glob($multipartBaseDir . '/*', GLOB_ONLYDIR) ?: [] as $uploadDir) {
            $pending = $this->partUsage($uploadDir);
            $bytes += $pending['bytes'];
            $parts += $pending['parts'];
        }

        if ($this->safeDeleteDirectory($multipartBaseDir) && $parts > 0) {
            $this->usage->recordPartsRemoved($bucket, $bytes, $parts);
        }
    }

    public function createMultipartUpload(string $bucket, string $uploadId): bool
    {
        $uploadDir = $this->pathResolver->multipartPath($bucket, $uploadId);
        return $this->pathResolver->ensureDir($uploadDir);
    }

    /**
     * @return array{bytes:int,parts:int}
     */
    private function partUsage(string $uploadDir): array
    {
        $bytes = 0;
        $parts = 0;

        $items = @scandir($uploadDir);
        if ($items === false) {
            return ['bytes' => 0, 'parts' => 0];
        }

        foreach ($items as $item) {
            if (!ctype_digit($item)) {
                continue;
            }

            $path = $uploadDir . '/' . $item;
            clearstatcache(true, $path);
            $size = @filesize($path);
            if ($size === false) {
                continue;
            }

            $bytes += $size;
            $parts++;
        }

        return ['bytes' => $bytes, 'parts' => $parts];
    }

    /**
     * Translate a failed write into InsufficientStorage when the free-space
     * reserve is the likely cause; otherwise keep the generic failure.
     */
    private function writeFailure(): \Throwable
    {
        try {
            $this->disk->assertCanWrite();
        } catch (S3Exception $e) {
            return $e;
        }

        return new \RuntimeException('Failed to write temp file');
    }

    private function safeDeleteDirectory(string $dir): bool
    {
        if (!file_exists($dir)) {
            return true;
        }

        if (!is_dir($dir)) {
            return false;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }

        return @rmdir($dir);
    }
}
