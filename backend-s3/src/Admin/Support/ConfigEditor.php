<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Support;

use S3Gateway\Storage\PathResolver;

/**
 * Read-modify-write of the gateway's `config.ini`.
 *
 * The gateway keeps reading the same file; this class only guarantees that a
 * save is atomic (temp + rename), validated, backed up, and serialized in a
 * deterministic way. Comments are not preserved: the file is regenerated with
 * a header on every save.
 *
 * @phpstan-type Model array{general: array<string,string>, keys: array<string, array<string,string>>}
 * @phpstan-type Changes array<string, array{old: ?string, new: ?string}>
 */
final readonly class ConfigEditor
{
    /** @var array<string,true> */
    private const array BOOL_KEYS = [
        'APP_DEBUG' => true,
        'TRUST_PROXY_HEADERS' => true,
        'ADMIN_ENABLED' => true,
    ];

    /** @var array<string,true> */
    private const array INT_KEYS = [
        'MAX_UPLOAD_SIZE' => true,
        'MAX_OBJECT_SIZE' => true,
        'STORAGE_QUOTA' => true,
        'MAX_OBJECTS' => true,
        'MIN_FREE_SPACE' => true,
        'MAX_KEYS' => true,
        'MAX_TIMESTAMP_SKEW' => true,
        'MULTIPART_UPLOAD_TTL' => true,
        'LIST_BUCKETS_CACHE_TIMEOUT' => true,
    ];

    /** @var array<string,true> */
    private const array STRING_KEYS = [
        'ADMIN_PATH' => true,
        'ADMIN_HOST' => true,
        'ADMIN_UPLOAD_KEY' => true,
        'LOG_FILE' => true,
        'TMP_DIR' => true,
        'DATA_DIR' => true,
        'S3_PUBLIC_HOST' => true,
    ];

    public function __construct(private string $file)
    {
    }

    public function file(): string
    {
        return $this->file;
    }

    /**
     * @return Model
     */
    public function read(): array
    {
        $model = ['general' => [], 'keys' => []];

        if (!is_file($this->file)) {
            return $model;
        }

        $parsed = parse_ini_file($this->file, true, INI_SCANNER_RAW);
        if ($parsed === false) {
            throw new \RuntimeException('Cannot parse the gateway config file');
        }

        foreach ($parsed as $section => $values) {
            if (!is_array($values)) {
                continue;
            }

            $flat = [];
            foreach ($values as $name => $value) {
                if (is_scalar($value)) {
                    $flat[(string)$name] = (string)$value;
                }
            }

            if ($section === 'general') {
                $model['general'] = $flat;
                continue;
            }

            if (str_starts_with((string)$section, 'keys.')) {
                $id = substr((string)$section, 5);
                if ($id !== '') {
                    $model['keys'][$id] = $flat;
                }
            }
        }

        return $model;
    }

    /**
     * @return Changes
     */
    public function setGeneralValues(#[\SensitiveParameter] array $values): array
    {
        return $this->mutate(function (array $model) use ($values): array {
            $changes = [];

            foreach ($values as $key => $raw) {
                if ($raw === null) {
                    continue;
                }

                $key = (string)$key;
                $value = $this->normalizeGeneral($key, (string)$raw);
                $old = $model['general'][$key] ?? null;

                if ($old === $value) {
                    continue;
                }

                $model['general'][$key] = $value;
                $changes[$key] = ['old' => $old, 'new' => $value];
            }

            return [$model, $changes];
        });
    }

    /**
     * Create or update an access key. Unknown per-key options are preserved.
     *
     * @param array{secret_key?: ?string, allowed_buckets?: ?string, file_max_size?: ?int, storage_quota?: ?int, max_objects?: ?int} $fields
     * @return Changes
     */
    public function saveKey(string $id, #[\SensitiveParameter] array $fields): array
    {
        $this->assertKeyId($id);

        return $this->mutate(function (array $model) use ($id, $fields): array {
            $exists = isset($model['keys'][$id]);
            $current = $model['keys'][$id] ?? [];
            $changes = [];

            $secret = $fields['secret_key'] ?? null;
            if ($secret !== null && $secret !== '') {
                if (strlen($secret) < 24) {
                    throw new \InvalidArgumentException('Secret key must be at least 24 characters');
                }
                $this->record($changes, $current, 'secret_key', $secret);
                $current['secret_key'] = $secret;
            } elseif (!$exists) {
                throw new \InvalidArgumentException('A secret key is required for a new access key');
            }

            $buckets = $fields['allowed_buckets'] ?? null;
            if ($buckets !== null) {
                $buckets = trim($buckets);
                if ($buckets === '') {
                    $buckets = '*';
                }
                $this->assertAllowedBuckets($buckets);
                $this->record($changes, $current, 'allowed_buckets', $buckets);
                $current['allowed_buckets'] = $buckets;
            }

            foreach (['file_max_size', 'storage_quota', 'max_objects'] as $name) {
                $value = $fields[$name] ?? null;
                if ($value === null) {
                    if (array_key_exists($name, $current)) {
                        $changes[$name] = ['old' => $current[$name], 'new' => null];
                        unset($current[$name]);
                    }
                    continue;
                }
                if ($value < 0) {
                    throw new \InvalidArgumentException("{$name} must be zero or greater");
                }
                $this->record($changes, $current, $name, (string)$value);
                $current[$name] = (string)$value;
            }

            $model['keys'][$id] = $current;

            return [$model, $changes];
        });
    }

    /**
     * @return Changes
     */
    public function deleteKey(string $id): array
    {
        $this->assertKeyId($id);

        return $this->mutate(function (array $model) use ($id): array {
            if (!isset($model['keys'][$id])) {
                throw new \InvalidArgumentException('Access key not found');
            }

            $old = [];
            foreach ($model['keys'][$id] as $name => $value) {
                $old[(string)$name] = $value;
            }

            unset($model['keys'][$id]);

            return [$model, ['__deleted__' => ['old' => (string)json_encode($old), 'new' => null]]];
        });
    }

    /**
     * @param array<string, array{old: ?string, new: ?string}> $changes
     * @param array<string,string> $current
     */
    private function record(array &$changes, array $current, string $name, string $value): void
    {
        $old = $current[$name] ?? null;
        if ($old !== $value) {
            $changes[$name] = ['old' => $old, 'new' => $value];
        }
    }

    /**
     * @param callable(array<string,mixed>): array{0: array<string,mixed>, 1: array<string, array{old: ?string, new: ?string}>} $callback
     * @return array<string, array{old: ?string, new: ?string}>
     */
    private function mutate(callable $callback): array
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create config directory: {$dir}");
        }

        $lockPath = $this->file . '.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open the config lock file');
        }
        @chmod($lockPath, 0600);

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock the config file');
            }

            $model = $this->read();
            [$updated, $changes] = $callback($model);

            $this->backup();
            $this->write($updated);

            return $changes;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param array<string,mixed> $model
     */
    private function write(array $model): void
    {
        $content = $this->serialize($model);
        $temp = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';

        $fp = @fopen($temp, 'wb');
        if ($fp === false) {
            throw new \RuntimeException('Cannot write the config file');
        }

        try {
            if (fwrite($fp, $content) === false) {
                throw new \RuntimeException('Cannot write the config file');
            }
            fflush($fp);
            if (function_exists('fsync')) {
                fsync($fp);
            }
        } finally {
            fclose($fp);
        }

        @chmod($temp, 0600);

        if (!@rename($temp, $this->file)) {
            @unlink($temp);
            throw new \RuntimeException('Cannot replace the config file');
        }

        @chmod($this->file, 0600);
    }

    /**
     * @param array<string,mixed> $model
     */
    private function serialize(array $model): string
    {
        $lines = [
            '; S3 gateway configuration.',
            '; This file is managed by the admin panel; comments are regenerated on save.',
            '',
            '[general]',
        ];

        /** @var array<string,string> $general */
        $general = is_array($model['general'] ?? null) ? $model['general'] : [];
        foreach ($general as $key => $value) {
            $lines[] = $key . '=' . $this->formatValue((string)$value);
        }

        /** @var array<string,array<string,string>> $keys */
        $keys = is_array($model['keys'] ?? null) ? $model['keys'] : [];
        foreach ($keys as $id => $values) {
            $lines[] = '';
            $lines[] = '[keys.' . $id . ']';
            foreach ($values as $name => $value) {
                $lines[] = $name . '=' . $this->formatValue((string)$value);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    private function formatValue(string $value): string
    {
        if (preg_match('/^-?\d+$/', $value) === 1) {
            return $value;
        }

        if ($value === 'true' || $value === 'false') {
            // Quoted so PHP's default INI scanner keeps the literal string
            // instead of coercing `true` to "1" and `false` to "".
            return '"' . $value . '"';
        }

        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);

        return '"' . $escaped . '"';
    }

    private function backup(): void
    {
        if (!is_file($this->file)) {
            return;
        }

        $backup = $this->file . '.bak-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(2));
        @copy($this->file, $backup);
        @chmod($backup, 0600);

        $this->pruneBackups(10);
    }

    private function pruneBackups(int $keep): void
    {
        $files = glob($this->file . '.bak-*');
        if ($files === false || count($files) <= $keep) {
            return;
        }

        sort($files, SORT_STRING);
        foreach (array_slice($files, 0, count($files) - $keep) as $file) {
            @unlink($file);
        }
    }

    private function normalizeGeneral(string $key, string $value): string
    {
        if (isset(self::BOOL_KEYS[$key])) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true) ? 'true' : 'false';
        }

        if (isset(self::INT_KEYS[$key])) {
            if (!preg_match('/^\d+$/', trim($value))) {
                throw new \InvalidArgumentException("{$key} must be a non-negative integer");
            }

            return (string)(int)trim($value);
        }

        if (isset(self::STRING_KEYS[$key])) {
            $value = trim($value);

            if ($key === 'ADMIN_PATH' && $value !== '') {
                if (!str_starts_with($value, '/')) {
                    $value = '/' . $value;
                }
                $value = rtrim($value, '/');
                if ($value === '' || !preg_match('#^/[A-Za-z0-9._/-]+$#', $value) || str_contains($value, '//')) {
                    throw new \InvalidArgumentException('ADMIN_PATH must be a URL path such as /admin');
                }
            }

            if (in_array($key, ['ADMIN_HOST', 'S3_PUBLIC_HOST'], true) && $value !== ''
                && preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/', $value) !== 1) {
                throw new \InvalidArgumentException("{$key} must be a hostname, optionally with a port");
            }

            if ($key === 'ADMIN_UPLOAD_KEY' && $value !== ''
                && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$/', $value) !== 1) {
                throw new \InvalidArgumentException('ADMIN_UPLOAD_KEY must be an access key id');
            }

            return $value;
        }

        throw new \InvalidArgumentException("Unknown configuration key: {$key}");
    }

    private function assertKeyId(string $id): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$/', $id) !== 1) {
            throw new \InvalidArgumentException(
                'Access key id must be 3-64 characters using letters, numbers, dot, underscore or hyphen'
            );
        }
    }

    private function assertAllowedBuckets(string $value): void
    {
        if ($value === '*') {
            return;
        }

        $resolver = new PathResolver();
        foreach (explode(',', $value) as $bucket) {
            $bucket = trim($bucket);
            if ($bucket === '' || !$resolver->isValidBucketName($bucket)) {
                throw new \InvalidArgumentException("Invalid bucket name in allowed_buckets: {$bucket}");
            }
        }
    }
}
