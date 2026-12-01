<?php

declare(strict_types=1);

/**
 * Shared bootstrap for the S3 gateway.
 *
 * The gateway can run in two layouts:
 *
 * 1. Monorepo (this repository):
 *      repo/
 *        backend-s3/        <- webroot / application root
 *        backend-panel/
 *        data/              <- default object storage (outside the webroot)
 *      config.ini           <- in the repo PARENT by default
 *      tmp/
 *      error_log
 *
 * 2. Standalone (release archive):
 *      app/                 <- webroot / application root
 *        src/
 *        index.php
 *      data/                <- default object storage (inside the app root)
 *      config.ini           <- in the app PARENT by default
 *      tmp/
 *      error_log
 *
 * Runtime locations can be overridden with:
 *   S3_PROJECT_ROOT, S3_CONFIG_FILE, S3_DATA_DIR, S3_TMP_DIR, S3_LOG_FILE
 */

$appRoot = __DIR__;
$parent = dirname($appRoot);

// A sibling backend-panel/ directory marks the monorepo layout. The release
// archive contains only the gateway, so it keeps the standalone layout.
$projectRoot = getenv('S3_PROJECT_ROOT');
if ($projectRoot === false || $projectRoot === '') {
    $projectRoot = is_dir($parent . '/backend-panel') ? $parent : $appRoot;
}

if (!defined('S3_APP_ROOT')) {
    define('S3_APP_ROOT', $appRoot);
    define('S3_PROJECT_ROOT', $projectRoot);
    define('S3_RUNTIME_ROOT', dirname($projectRoot));
}

require_once S3_APP_ROOT . '/vendor/autoload.php';
