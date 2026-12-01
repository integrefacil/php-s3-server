<?php
declare(strict_types=1);

namespace S3Gateway\Storage;

use S3Gateway\Config;
use S3Gateway\Logger;

/**
 * Persistent byte/object counters per bucket.
 *
 * This is what makes per-key quotas O(1): the quota of a key is the sum of the
 * counters of the buckets it can access, so no per-object ownership metadata
 * (and no extra inode per object) is required.
 *
 * The counters are advisory under concurrent writers and can drift after a
 * crash; `reconcile_usage.php` rebuilds them from the filesystem.
 *
 * Non-standard extension: AWS S3 and Cloudflare R2 do not expose these limits.
 */
final readonly class UsageStore
{
    private const string FILE = '.usage.json';
    private const string LOCK_FILE = '.usage.lock';
    private const int VERSION = 1;

    private readonly string $dataDir;

    public function __construct(?string $dataDir = null)
    {
        $dataDir ??= Config::dataDir();
        $this->dataDir = rtrim($dataDir, '/');
    }

    /**
     * @return array{bytes:int,objects:int,pending_bytes:int,pending_parts:int}
     */
    public function getBucket(string $bucket): array
    {
        return $this->snapshot()['buckets'][$bucket] ?? $this->emptyCounters();
    }

    /**
     * Sum the counters of the given buckets. `['*']` means every bucket.
     *
     * @param list<string> $buckets
     * @return array{bytes:int,objects:int,pending_bytes:int,pending_parts:int}
     */
    public function getTotals(array $buckets): array
    {
        $snapshot = $this->snapshot();
        $all = $snapshot['buckets'];
        $selected = in_array('*', $buckets, true) ? array_keys($all) : $buckets;

        $totals = $this->emptyCounters();
        foreach ($selected as $bucket) {
            $counters = $all[$bucket] ?? null;
            if ($counters === null) {
                continue;
            }

            $totals['bytes'] += $counters['bytes'];
            $totals['objects'] += $counters['objects'];
            $totals['pending_bytes'] += $counters['pending_bytes'];
            $totals['pending_parts'] += $counters['pending_parts'];
        }

        return $totals;
    }

    public function recordObjectWrite(string $bucket, int $oldBytes, bool $replaced, int $newBytes): void
    {
        $this->mutate(static function (array &$counters) use ($oldBytes, $replaced, $newBytes): void {
            $counters['bytes'] += $newBytes - ($replaced ? $oldBytes : 0);
            if (!$replaced) {
                $counters['objects']++;
            }
        }, $bucket);
    }

    public function recordObjectDelete(string $bucket, int $bytes): void
    {
        $this->mutate(static function (array &$counters) use ($bytes): void {
            $counters['bytes'] -= $bytes;
            $counters['objects']--;
        }, $bucket);
    }

    public function recordPartWrite(string $bucket, int $oldBytes, bool $replaced, int $newBytes): void
    {
        $this->mutate(static function (array &$counters) use ($oldBytes, $replaced, $newBytes): void {
            $counters['pending_bytes'] += $newBytes - ($replaced ? $oldBytes : 0);
            if (!$replaced) {
                $counters['pending_parts']++;
            }
        }, $bucket);
    }

    public function recordPartsRemoved(string $bucket, int $bytes, int $parts): void
    {
        $this->mutate(static function (array &$counters) use ($bytes, $parts): void {
            $counters['pending_bytes'] -= $bytes;
            $counters['pending_parts'] -= $parts;
        }, $bucket);
    }

    /**
     * Make sure a trustworthy snapshot exists before the first mutation.
     * Without this, a write that creates the file for the first time would be
     * counted twice when the lazy rebuild runs after the object was written.
     */
    public function ensureInitialized(): void
    {
        if ($this->readFile() !== null) {
            return;
        }

        $this->rebuild();
    }

    public function removeBucket(string $bucket): void
    {
        $this->mutate(static function (array &$counters): void {
            $counters = ['bytes' => 0, 'objects' => 0, 'pending_bytes' => 0, 'pending_parts' => 0];
        }, $bucket, true);
    }

    /**
     * Rebuild all counters from the filesystem. Run it while writes are idle
     * (or via cron) to repair drift.
     */
    public function rebuild(): void
    {
        $lock = $this->lock();
        if ($lock === null) {
            Logger::error('UsageStore: could not acquire usage lock');
            return;
        }

        try {
            $this->writeFileUnlocked($this->buildSnapshot());
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * Read the counters without rebuilding or writing anything.
     *
     * @return array{version:int,updated:int,buckets:array<string,array{bytes:int,objects:int,pending_bytes:int,pending_parts:int}>}
     */
    public function current(): array
    {
        return $this->readFile() ?? [
            'version' => self::VERSION,
            'updated' => 0,
            'buckets' => [],
        ];
    }

    /**
     * @return array{version:int,updated:int,buckets:array<string,array{bytes:int,objects:int,pending_bytes:int,pending_parts:int}>}
     */
    public function snapshot(): array
    {
        $snapshot = $this->readFile();
        if ($snapshot !== null) {
            return $snapshot;
        }

        $this->rebuild();

        return $this->readFile() ?? ['version' => self::VERSION, 'updated' => time(), 'buckets' => []];
    }

    /**
     * @param callable(array{bytes:int,objects:int,pending_bytes:int,pending_parts:int}):void $callback
     */
    private function mutate(callable $callback, string $bucket, bool $remove = false): void
    {
        $lock = $this->lock();
        if ($lock === null) {
            Logger::error('UsageStore: could not acquire usage lock');
            return;
        }

        try {
            clearstatcache();
            // Do not rebuild here: the mutation was already applied to the
            // filesystem, so a post-write scan would count it twice. Callers
            // that touch real data use ensureInitialized() at construction.
            $snapshot = $this->readFileUnlocked() ?? [
                'version' => self::VERSION,
                'updated' => 0,
                'buckets' => [],
            ];
            $snapshot['buckets'] ??= [];

            $counters = $snapshot['buckets'][$bucket] ?? $this->emptyCounters();
            $callback($counters);
            $counters = $this->clamp($counters);

            if ($remove || $this->isEmpty($counters)) {
                unset($snapshot['buckets'][$bucket]);
            } else {
                $snapshot['buckets'][$bucket] = $counters;
            }

            $snapshot['version'] = self::VERSION;
            $snapshot['updated'] = time();
            $this->writeFileUnlocked($snapshot);
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * @return resource|null
     */
    private function lock()
    {
        if (!is_dir($this->dataDir) && !@mkdir($this->dataDir, 0755, true) && !is_dir($this->dataDir)) {
            return null;
        }

        $fp = @fopen($this->dataDir . '/' . self::LOCK_FILE, 'c');
        if ($fp === false) {
            return null;
        }

        if (!@flock($fp, LOCK_EX)) {
            @fclose($fp);
            return null;
        }

        return $fp;
    }

    /**
     * @return array{version:int,updated:int,buckets:array<string,array{bytes:int,objects:int,pending_bytes:int,pending_parts:int}>}|null
     */
    private function readFile(): ?array
    {
        if (!is_file($this->dataDir . '/' . self::FILE)) {
            return null;
        }

        $fp = @fopen($this->dataDir . '/' . self::LOCK_FILE, 'c');
        if ($fp === false) {
            return $this->readFileUnlocked();
        }

        @flock($fp, LOCK_SH);
        try {
            return $this->readFileUnlocked();
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    /**
     * @return array{version:int,updated:int,buckets:array<string,array{bytes:int,objects:int,pending_bytes:int,pending_parts:int}>}|null
     */
    private function readFileUnlocked(): ?array
    {
        $raw = @file_get_contents($this->dataDir . '/' . self::FILE);
        if ($raw === false || $raw === '' || !json_validate($raw)) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['buckets']) || !is_array($decoded['buckets'])) {
            return null;
        }

        $buckets = [];
        foreach ($decoded['buckets'] as $name => $counters) {
            if (!is_string($name) || !is_array($counters)) {
                continue;
            }
            $buckets[$name] = $this->clamp([
                'bytes' => (int)($counters['bytes'] ?? 0),
                'objects' => (int)($counters['objects'] ?? 0),
                'pending_bytes' => (int)($counters['pending_bytes'] ?? 0),
                'pending_parts' => (int)($counters['pending_parts'] ?? 0),
            ]);
        }

        return [
            'version' => self::VERSION,
            'updated' => (int)($decoded['updated'] ?? 0),
            'buckets' => $buckets,
        ];
    }

    /**
     * @param array{version:int,updated:int,buckets:array<string,array{bytes:int,objects:int,pending_bytes:int,pending_parts:int}>} $snapshot
     */
    private function writeFileUnlocked(array $snapshot): void
    {
        $json = json_encode($snapshot, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            Logger::error('UsageStore: failed to encode usage snapshot');
            return;
        }

        $target = $this->dataDir . '/' . self::FILE;
        $temp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temp, $json) === false || !@rename($temp, $target)) {
            @unlink($temp);
            Logger::error('UsageStore: failed to persist usage snapshot');
        }
    }

    /**
     * @return array{version:int,updated:int,buckets:array<string,array{bytes:int,objects:int,pending_bytes:int,pending_parts:int}>}
     */
    private function buildSnapshot(): array
    {
        $buckets = [];

        $items = is_dir($this->dataDir) ? @scandir($this->dataDir) : false;
        if ($items !== false) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..' || $item[0] === '.') {
                    continue;
                }

                $bucketPath = $this->dataDir . '/' . $item;
                if (!is_dir($bucketPath)) {
                    continue;
                }

                $buckets[$item] = $this->scanBucket($item);
            }
        }

        return ['version' => self::VERSION, 'updated' => time(), 'buckets' => $buckets];
    }

    /**
     * @return array{bytes:int,objects:int,pending_bytes:int,pending_parts:int}
     */
    private function scanBucket(string $bucket): array
    {
        $bucketPath = $this->dataDir . '/' . $bucket;
        $counters = $this->emptyCounters();

        if (!is_dir($bucketPath)) {
            return $counters;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($bucketPath, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $path = $file->getPathname();
            if (str_contains($path, '/.multipart/')) {
                continue;
            }
            if (preg_match('/\.[0-9a-f]{8}\.tmp$/', $path) === 1) {
                continue;
            }

            $size = $file->getSize();
            if ($size === false) {
                continue;
            }

            $counters['bytes'] += $size;
            $counters['objects']++;
        }

        foreach (glob($bucketPath . '/.multipart/*', GLOB_ONLYDIR) ?: [] as $uploadDir) {
            $parts = @scandir($uploadDir);
            if ($parts === false) {
                continue;
            }

            foreach ($parts as $part) {
                if (!ctype_digit($part)) {
                    continue;
                }

                $partPath = $uploadDir . '/' . $part;
                clearstatcache(true, $partPath);
                $size = @filesize($partPath);
                if ($size === false) {
                    continue;
                }

                $counters['pending_bytes'] += $size;
                $counters['pending_parts']++;
            }
        }

        return $counters;
    }

    /**
     * @return array{bytes:int,objects:int,pending_bytes:int,pending_parts:int}
     */
    private function emptyCounters(): array
    {
        return ['bytes' => 0, 'objects' => 0, 'pending_bytes' => 0, 'pending_parts' => 0];
    }

    /**
     * @param array{bytes:int,objects:int,pending_bytes:int,pending_parts:int} $counters
     * @return array{bytes:int,objects:int,pending_bytes:int,pending_parts:int}
     */
    private function clamp(array $counters): array
    {
        foreach (['bytes', 'objects', 'pending_bytes', 'pending_parts'] as $name) {
            $counters[$name] = max(0, $counters[$name]);
        }

        return $counters;
    }

    /**
     * @param array{bytes:int,objects:int,pending_bytes:int,pending_parts:int} $counters
     */
    private function isEmpty(array $counters): bool
    {
        return $counters['bytes'] === 0
            && $counters['objects'] === 0
            && $counters['pending_bytes'] === 0
            && $counters['pending_parts'] === 0;
    }
}
