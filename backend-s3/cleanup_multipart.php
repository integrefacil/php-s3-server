<?php

declare(strict_types=1);

/**
 * Multipart upload residual cleanup.
 *
 * Removes unfinished multipart uploads older than MULTIPART_UPLOAD_TTL
 * (default 86400 seconds = 1 day). Run it from cron, for example:
 *   0 3 * * * /usr/bin/php /path/to/backend-s3/cleanup_multipart.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/bootstrap.php';

date_default_timezone_set('UTC');

use S3Gateway\Config;
use S3Gateway\Storage\FileStorage;
use S3Gateway\Storage\MultipartCleaner;

$dataDir = Config::dataDir();

if (!is_dir($dataDir)) {
    echo "Data directory not found: {$dataDir}\n";
    exit(0);
}

$result = (new MultipartCleaner(new FileStorage(), $dataDir))->cleanup(Config::multipartUploadTtl());

foreach ($result['details'] as $detail) {
    echo "Removed expired upload: {$detail}\n";
}

echo "\nCleanup complete: removed {$result['removed']} upload(s), freed " . formatBytes($result['freed_bytes']) . "\n";

function formatBytes(int $bytes): string
{
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    }
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    }

    return $bytes . ' B';
}
