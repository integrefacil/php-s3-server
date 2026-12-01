<?php

declare(strict_types=1);

/**
 * Rebuild the per-bucket usage counters used by quotas.
 *
 * Usage: php reconcile_usage.php [--check]
 *
 * Run it after a crash, after restoring a backup, or periodically via cron.
 * The gateway also rebuilds automatically when .usage.json is missing, but
 * doing it out of band avoids a slow first upload.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/bootstrap.php';

date_default_timezone_set('UTC');

use S3Gateway\Config;
use S3Gateway\Storage\UsageStore;

$checkOnly = in_array('--check', $argv ?? [], true);
$dataDir = Config::dataDir();

if (!is_dir($dataDir)) {
    echo "Data directory not found: {$dataDir}\n";
    exit(0);
}

$store = new UsageStore($dataDir);

if (!$checkOnly) {
    $store->rebuild();
}

$snapshot = $checkOnly ? $store->current() : $store->snapshot();
$totals = ['bytes' => 0, 'objects' => 0, 'pending_bytes' => 0, 'pending_parts' => 0];

foreach ($snapshot['buckets'] as $bucket => $counters) {
    foreach ($totals as $name => $value) {
        $totals[$name] = $value + $counters[$name];
    }

    if ($checkOnly) {
        echo sprintf(
            "%-32s bytes=%d objects=%d pending_bytes=%d pending_parts=%d\n",
            $bucket,
            $counters['bytes'],
            $counters['objects'],
            $counters['pending_bytes'],
            $counters['pending_parts']
        );
    }
}

echo sprintf(
    "%s: %d bucket(s), bytes=%d objects=%d pending_bytes=%d pending_parts=%d\n",
    $checkOnly ? 'Usage' : 'Rebuilt usage',
    count($snapshot['buckets']),
    $totals['bytes'],
    $totals['objects'],
    $totals['pending_bytes'],
    $totals['pending_parts']
);
