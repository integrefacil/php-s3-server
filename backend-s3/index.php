<?php

declare(strict_types=1);

while (ob_get_level() > 0) {
    ob_end_clean();
}

ini_set('output_buffering', '0');
ini_set('implicit_flush', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/bootstrap.php';

// Migrate a legacy .config.ini to the runtime config location. The legacy file
// could live at the old project root (monorepo root) or at the app root.
$newConfig = S3_RUNTIME_ROOT . '/config.ini';
$legacyConfigs = [S3_PROJECT_ROOT . '/.config.ini', S3_APP_ROOT . '/.config.ini'];
$configOverride = getenv('S3_CONFIG_FILE');
if ($configOverride === false || $configOverride === '') {
    foreach ($legacyConfigs as $legacyConfig) {
        if (is_file($legacyConfig) && !file_exists($newConfig)) {
            @rename($legacyConfig, $newConfig);
        }
    }
}

// All timestamps (logs, XML CreationDate/LastModified, HTTP Last-Modified) use UTC
// to match the "Z" suffix emitted by XmlResponse and the RFC 7232 HTTP-date spec.
date_default_timezone_set('UTC');

// Errors go to the log file; display_errors only in debug mode so production
// responses never leak paths or stack traces to clients.
ini_set('display_errors', \S3Gateway\Config::appDebug() ? '1' : '0');

// Log file defaults to the project parent directory (outside the webroot);
// override via the LOG_FILE config key.
S3Gateway\Logger::init(S3Gateway\Config::logFile());

set_error_handler(function($errno, $errstr, $errfile, $errline) {
    // Honour the @ operator: PHP still calls custom handlers for suppressed
    // diagnostics, and logging them made expected unlink() misses look like
    // failures in the admin panel's log viewer.
    if ((error_reporting() & $errno) === 0) {
        return false;
    }

    S3Gateway\Logger::error(sprintf("Error [%d]: %s in %s:%d", $errno, $errstr, $errfile, $errline));
    return false;
});

set_exception_handler(function($e) {
    S3Gateway\Logger::exception($e, 'Uncaught Exception');

    http_response_code(500);
    header('Content-Type: application/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?>';
    echo '<Error><Code>InternalError</Code><Message>Internal server error</Message></Error>';
});

use S3Gateway\Admin\AdminRouter;
use S3Gateway\Http\Router;

try {
    // The admin panel owns its path prefix and bypasses S3 SigV4 entirely.
    // When ADMIN_ENABLED is false this is a no-op and /admin stays a bucket.
    $admin = new AdminRouter();
    if ($admin->matches()) {
        $admin->handle();
        return;
    }

    $router = new Router();
    $router->handle();
} catch (Throwable $e) {
    S3Gateway\Logger::exception($e, 'Unhandled Throwable');

    http_response_code(500);
    header('Content-Type: application/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?>';
    echo '<Error><Code>InternalError</Code><Message>Internal server error</Message></Error>';
}
