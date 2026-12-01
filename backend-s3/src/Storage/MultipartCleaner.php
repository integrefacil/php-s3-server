<?php
declare(strict_types=1);

namespace S3Gateway\Storage;

use Symfony\Component\Filesystem\Path;

/**
 * Removes abandoned multipart uploads. Shared by the cron script and the
 * admin panel so both apply exactly the same TTL rules.
 */
final readonly class MultipartCleaner
{
    public function __construct(
        private FileStorage $storage,
        private string $dataDir
    ) {
    }

    /**
     * @return array{removed:int,freed_bytes:int,details:list<string>}
     */
    public function cleanup(int $ttl): array
    {
        $removed = 0;
        $freed = 0;
        $details = [];

        if (!is_dir($this->dataDir)) {
            return ['removed' => 0, 'freed_bytes' => 0, 'details' => []];
        }

        $now = time();

        foreach (glob($this->dataDir . '/*', GLOB_ONLYDIR) ?: [] as $bucketDir) {
            $bucket = basename($bucketDir);
            $multipartDir = Path::join($bucketDir, '.multipart');

            if (!is_dir($multipartDir)) {
                continue;
            }

            foreach (glob($multipartDir . '/*', GLOB_ONLYDIR) ?: [] as $uploadDir) {
                $uploadId = basename($uploadDir);

                // Stray directories that are not valid upload ids are left
                // alone: abortMultipartUpload() rejects them by design.
                if (strlen($uploadId) !== 32 || !ctype_xdigit($uploadId)) {
                    continue;
                }

                $mtime = $this->newestMtime($uploadDir);

                if (($now - $mtime) <= $ttl) {
                    continue;
                }

                $size = $this->dirSize($uploadDir);
                $this->storage->abortMultipartUpload($bucket, $uploadId);

                if (!is_dir($uploadDir)) {
                    $removed++;
                    $freed += $size;
                    $details[] = "{$bucket}/{$uploadId} (age: " . ($now - $mtime) . 's)';
                }
            }
        }

        return ['removed' => $removed, 'freed_bytes' => $freed, 'details' => $details];
    }

    private function dirSize(string $dir): int
    {
        $size = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $size += $file->getSize();
            }
        }

        return $size;
    }

    /**
     * Age is measured from the NEWEST part file: the directory mtime does not
     * change when parts are added, so using it would delete long-running
     * uploads that are still active.
     */
    private function newestMtime(string $dir): int
    {
        $newest = (int)filemtime($dir);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $newest = max($newest, (int)$file->getMTime());
            }
        }

        return $newest;
    }
}
