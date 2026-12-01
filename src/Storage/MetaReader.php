<?php

namespace S3Gateway\Storage;

class MetaReader
{
    private PathResolver $pathResolver;

    /** @var array<string,string> In-process ETag memo keyed by path:size:mtime. */
    private static array $etagCache = [];

    public function __construct(PathResolver $pathResolver)
    {
        $this->pathResolver = $pathResolver;
    }

    public function getObjectMeta(string $bucket, string $key): ?array
    {
        $filePath = $this->pathResolver->objectPath($bucket, $key);

        if (!file_exists($filePath)) {
            return null;
        }

        clearstatcache(true, $filePath);

        $size = filesize($filePath);

        if ($size === false) {
            return null;
        }

        $mtime = filemtime($filePath);
        if ($mtime === false) {
            return null;
        }

        $mime = $this->detectMimeType($filePath);
        $etag = $this->calculateEtag($filePath);

        return [
            'size' => $size,
            'mtime' => $mtime,
            'mime' => $mime,
            'etag' => $etag
        ];
    }

    public function getFileSize(string $filePath): int
    {
        if (!file_exists($filePath)) {
            return 0;
        }

        clearstatcache(true, $filePath);
        $size = filesize($filePath);

        return $size !== false ? $size : 0;
    }

    public function getFileMtime(string $filePath): int
    {
        if (!file_exists($filePath)) {
            return 0;
        }

        clearstatcache(true, $filePath);
        $mtime = filemtime($filePath);

        return $mtime !== false ? $mtime : 0;
    }

    /**
     * Content ETag (AWS semantics): MD5 hex digest of the file contents.
     * Computed from disk on demand so the filesystem remains the single
     * source of truth. Results are memoized in-process by (path, mtime, size)
     * so a single request that reads the same object's metadata more than once
     * does not re-hash the file.
     */
    public function calculateEtag(string $filePath): string
    {
        clearstatcache(true, $filePath);
        $size = @filesize($filePath);
        $mtime = @filemtime($filePath);
        $cacheKey = $filePath . ':' . (int)$size . ':' . (int)$mtime;

        if (isset(self::$etagCache[$cacheKey])) {
            return self::$etagCache[$cacheKey];
        }

        $etag = @md5_file($filePath);
        $etag = $etag !== false ? $etag : '';

        // Bound the cache: a long-lived process touching many files must not
        // grow without limit.
        if (count(self::$etagCache) >= 2048) {
            self::$etagCache = [];
        }
        self::$etagCache[$cacheKey] = $etag;

        return $etag;
    }

    private function detectMimeType(string $filePath): string
    {
        $mime = @mime_content_type($filePath);
        return $mime !== false ? $mime : 'application/octet-stream';
    }

    public function getPartMeta(string $bucket, string $uploadId, int $partNumber): ?array
    {
        $partPath = $this->pathResolver->partPath($bucket, $uploadId, $partNumber);

        if (!file_exists($partPath)) {
            return null;
        }

        clearstatcache(true, $partPath);

        $size = filesize($partPath);
        if ($size === false) {
            return null;
        }

        $mtime = filemtime($partPath);
        if ($mtime === false) {
            return null;
        }

        return [
            'number' => $partNumber,
            'size' => $size,
            'mtime' => $mtime,
            'etag' => $this->calculateEtag($partPath)
        ];
    }
}
