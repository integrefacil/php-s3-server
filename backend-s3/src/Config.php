<?php
declare(strict_types=1);

namespace S3Gateway;

use Symfony\Component\Filesystem\Path;

class Config
{
    private const int DEFAULT_MAX_KEYS = 100000;
    private const int DEFAULT_MAX_TIMESTAMP_SKEW = 300;
    private const int DEFAULT_MAX_UPLOAD_KB = 8192;
    private const int DEFAULT_MULTIPART_UPLOAD_TTL = 86400;
    private const int DEFAULT_LIST_BUCKETS_CACHE_TIMEOUT = 60;

    private static ?array $config = null;
    private static ?array $accessKeys = null;

    private static function appRoot(): string
    {
        return defined('S3_APP_ROOT') ? S3_APP_ROOT : dirname(__DIR__);
    }

    private static function projectRoot(): string
    {
        if (defined('S3_PROJECT_ROOT')) {
            return S3_PROJECT_ROOT;
        }

        $appRoot = self::appRoot();
        $parent = dirname($appRoot);

        return is_dir($parent . '/backend-panel') ? $parent : $appRoot;
    }

    private static function runtimeRoot(): string
    {
        return defined('S3_RUNTIME_ROOT') ? S3_RUNTIME_ROOT : dirname(self::projectRoot());
    }

    private static function env(string $key): ?string
    {
        $value = getenv($key);

        return ($value === false || $value === '') ? null : $value;
    }

    private static function load(): void
    {
        if (self::$config !== null) {
            return;
        }

        self::$config = [];
        self::$accessKeys = [];

        $iniFile = self::env('S3_CONFIG_FILE') ?? Path::join(self::runtimeRoot(), 'config.ini');
        if (file_exists($iniFile)) {
            $iniContent = parse_ini_file($iniFile, true);
            if ($iniContent !== false) {
                foreach ($iniContent as $section => $value) {
                    if ($section === 'general' && is_array($value)) {
                        self::$config = array_merge(self::$config, $value);
                    } elseif (is_array($value) && str_starts_with($section, 'keys.')) {
                        $accessKeyId = substr($section, 5);

                        if (!isset($value['secret_key'])) {
                            continue;
                        }

                        $accessKey = [
                            'secret_key' => $value['secret_key'],
                            'allowed_buckets' => ['*'],
                            'file_max_size' => 0
                        ];

                        if (isset($value['allowed_buckets'])) {
                            if ($value['allowed_buckets'] === '*') {
                                $accessKey['allowed_buckets'] = ['*'];
                            } else {
                                $accessKey['allowed_buckets'] = array_map(trim(...), explode(',', $value['allowed_buckets']));
                            }
                        }

                        if (isset($value['file_max_size'])) {
                            // Integer KB only.
                            $accessKey['file_max_size'] = (int)$value['file_max_size'] * 1024;
                        }

                        self::$accessKeys[$accessKeyId] = $accessKey;
                    }
                }
            }
        }
    }

    public static function get(string $key, $default = null)
    {
        self::load();
        return self::$config[$key] ?? $default;
    }

    public static function dataDir(): string
    {
        $default = Path::join(self::projectRoot(), 'data');
        $dir = self::env('S3_DATA_DIR') ?? self::get('DATA_DIR', $default);
        // Guard against an explicit empty value collapsing to the project root.
        $dir = trim((string)$dir);
        if ($dir === '') {
            $dir = $default;
        }
        return self::resolvePath($dir);
    }

    public static function resolvePath(string $path): string
    {
        if (Path::isAbsolute($path)) {
            return $path;
        }
        return Path::join(self::projectRoot(), $path);
    }

    public static function appDebug(): bool
    {
        return self::get('APP_DEBUG', 'false') === 'true';
    }

    public static function maxKeys(): int
    {
        return (int)self::get('MAX_KEYS', self::DEFAULT_MAX_KEYS);
    }

    public static function maxTimestampSkew(): int
    {
        return (int)self::get('MAX_TIMESTAMP_SKEW', self::DEFAULT_MAX_TIMESTAMP_SKEW);
    }

    /**
     * Global per-request / per-part upload size limit in bytes.
     * Reads MAX_UPLOAD_SIZE (unit KB, default 8192 = 8MB). 0 means no limit.
     */
    public static function maxUploadSize(): int
    {
        return (int)self::get('MAX_UPLOAD_SIZE', self::DEFAULT_MAX_UPLOAD_KB) * 1024;
    }

    public static function multipartUploadTtl(): int
    {
        return (int)self::get('MULTIPART_UPLOAD_TTL', self::DEFAULT_MULTIPART_UPLOAD_TTL);
    }

    public static function listBucketsCacheTimeout(): int
    {
        return (int)self::get('LIST_BUCKETS_CACHE_TIMEOUT', self::DEFAULT_LIST_BUCKETS_CACHE_TIMEOUT);
    }

    public static function getSecretKey(string $accessKeyId): ?string
    {
        self::load();
        if (!isset(self::$accessKeys[$accessKeyId])) {
            return null;
        }

        return self::$accessKeys[$accessKeyId]['secret_key'] ?? null;
    }

    public static function isBucketAllowed(string $accessKeyId, string $bucketName): bool
    {
        self::load();
        if (!isset(self::$accessKeys[$accessKeyId])) {
            return false;
        }

        $allowedBuckets = self::$accessKeys[$accessKeyId]['allowed_buckets'] ?? [];

        return array_any(
            $allowedBuckets,
            static fn(string $allowed): bool => $allowed === '*' || $allowed === $bucketName
        );
    }

    public static function getFileMaxSize(string $accessKeyId): int
    {
        self::load();
        if (!isset(self::$accessKeys[$accessKeyId])) {
            return 0;
        }

        return self::$accessKeys[$accessKeyId]['file_max_size'] ?? 0;
    }

    /**
     * Whether to trust X-Forwarded-* headers from a reverse proxy.
     * Defaults to false so direct-exposure deployments are not vulnerable to
     * client-supplied forwarding headers. Enable explicitly behind a trusted proxy.
     */
    public static function trustProxyHeaders(): bool
    {
        return self::get('TRUST_PROXY_HEADERS', 'false') === 'true';
    }

    /**
     * Log file path. Defaults to the project PARENT directory (where config.ini
     * lives) so the log is never inside the webroot. Relative LOG_FILE values
     * are resolved against the project root, like DATA_DIR.
     */
    public static function logFile(): string
    {
        $default = Path::join(self::runtimeRoot(), 'error_log');
        $file = self::env('S3_LOG_FILE') ?? self::get('LOG_FILE');

        if ($file === null || trim((string)$file) === '') {
            return $default;
        }

        return self::resolvePath(trim((string)$file));
    }

    /**
     * Temp/cache directory (listings cache). Defaults to the project PARENT
     * directory to avoid web exposure; TMP_DIR can override, resolved like
     * DATA_DIR.
     */
    public static function tmpDir(): string
    {
        $default = Path::join(self::runtimeRoot(), 'tmp');
        $dir = self::env('S3_TMP_DIR') ?? self::get('TMP_DIR');

        if ($dir === null || trim((string)$dir) === '') {
            return $default;
        }

        return self::resolvePath(trim((string)$dir));
    }
}
