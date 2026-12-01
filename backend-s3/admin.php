<?php

declare(strict_types=1);

/**
 * Admin panel CLI.
 *
 * Usage:
 *   php admin.php migrate
 *   php admin.php user:create <username> [--password=...]
 *   php admin.php user:passwd <username> [--password=...]
 *   php admin.php user:list
 *   php admin.php user:disable <username>
 *   php admin.php user:enable <username>
 *   php admin.php totp:enable <username>
 *   php admin.php totp:confirm <username> <code>
 *   php admin.php totp:disable <username>
 *   php admin.php audit:purge [days]
 */

// CLI-only: never expose user provisioning or migrations over HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/bootstrap.php';

date_default_timezone_set('UTC');

use S3Gateway\Admin\Database\Connection;
use S3Gateway\Admin\Database\Migrator;
use S3Gateway\Admin\Database\SqliteSessionHandler;
use S3Gateway\Admin\Database\UserRepository;
use S3Gateway\Admin\Security\AuditLog;
use S3Gateway\Admin\Security\Totp;
use S3Gateway\Config;

/** @var list<string> $argvCopy */
$argvCopy = $_SERVER['argv'] ?? [];
array_shift($argvCopy);
$command = array_shift($argvCopy) ?? 'help';

/** @var array<string,string> $options */
$options = [];
$positional = [];
foreach ($argvCopy as $arg) {
    if (str_starts_with($arg, '--')) {
        $parts = explode('=', substr($arg, 2), 2);
        $options[$parts[0]] = $parts[1] ?? 'true';
    } else {
        $positional[] = $arg;
    }
}

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function promptPassword(): string
{
    fwrite(STDOUT, 'Password: ');
    $line = fgets(STDIN);
    fwrite(STDOUT, "\n");
    if ($line === false) {
        fail('No password provided.');
    }

    return rtrim($line, "\r\n");
}

function passwordFrom(array $options): string
{
    if (isset($options['password'])) {
        return $options['password'];
    }

    return promptPassword();
}

if ($command === 'help' || $command === '--help') {
    $usage = <<<'TXT'
Admin panel CLI

Commands:
  migrate                          Create/upgrade the admin database
  user:create <username>           Create an admin user
  user:passwd <username>           Reset a password
  user:list                        List users
  user:disable <username>          Disable a user
  user:enable <username>           Enable a user
  totp:enable <username>           Generate a TOTP secret (not confirmed yet)
  totp:confirm <username> <code>   Confirm TOTP with a code from the app
  totp:disable <username>          Remove TOTP
  audit:purge [days]               Delete audit rows older than N days (default 180)

Options:
  --password=<value>               Non-interactive password (CI/automation)
TXT;
    echo $usage . "\n";
    exit(0);
}

$dbFile = Config::adminDatabaseFile();
$pdo = Connection::open($dbFile);
(new Migrator(__DIR__ . '/src/Admin/migrations'))->migrate($pdo);

$users = new UserRepository($pdo);

switch ($command) {
    case 'migrate':
        echo "Admin database ready: {$dbFile}\n";
        exit(0);

    case 'user:create':
        $username = $positional[0] ?? '';
        if (preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username) !== 1) {
            fail('Username must be 3-64 characters using letters, numbers, dot, underscore or hyphen.');
        }
        if ($users->findByUsername($username) !== null) {
            fail("User already exists: {$username}");
        }
        $password = passwordFrom($options);
        if (strlen($password) < 12) {
            fail('Password must be at least 12 characters.');
        }
        $id = $users->create($username, $password);
        (new AuditLog($pdo))->record($username, 'cli.user_create', $username);
        echo "Created admin user {$username} (id {$id})\n";
        exit(0);

    case 'user:passwd':
        $username = $positional[0] ?? '';
        $user = $users->findByUsername($username);
        if ($user === null) {
            fail("User not found: {$username}");
        }
        $password = passwordFrom($options);
        if (strlen($password) < 12) {
            fail('Password must be at least 12 characters.');
        }
        $users->updatePassword((int)$user['id'], $password);
        // Changing a password must invalidate every existing session.
        (new SqliteSessionHandler($pdo))->deleteForUser((int)$user['id']);
        (new AuditLog($pdo))->record($username, 'cli.user_password', $username);
        echo "Password updated for {$username}\n";
        exit(0);

    case 'user:list':
        foreach ($users->all() as $user) {
            printf(
                "%-24s id=%d totp=%s disabled=%s last_login=%s\n",
                (string)$user['username'],
                (int)$user['id'],
                (int)$user['totp_enabled'] === 1 ? 'on' : 'off',
                (int)$user['disabled'] === 1 ? 'yes' : 'no',
                $user['last_login_at'] === null ? '-' : gmdate('Y-m-d H:i:s', (int)$user['last_login_at'])
            );
        }
        exit(0);

    case 'user:disable':
    case 'user:enable':
        $username = $positional[0] ?? '';
        $user = $users->findByUsername($username);
        if ($user === null) {
            fail("User not found: {$username}");
        }
        $users->setDisabled((int)$user['id'], $command === 'user:disable');
        if ($command === 'user:disable') {
            (new SqliteSessionHandler($pdo))->deleteForUser((int)$user['id']);
        }
        echo ($command === 'user:disable' ? 'Disabled ' : 'Enabled ') . $username . "\n";
        exit(0);

    case 'totp:enable':
        $username = $positional[0] ?? '';
        $user = $users->findByUsername($username);
        if ($user === null) {
            fail("User not found: {$username}");
        }
        $result = $users->enableTotp((int)$user['id']);
        $uri = (new Totp())->otpauthUri('S3 Gateway', $username, $result['secret']);
        echo "Secret: {$result['secret']}\n";
        echo "URI:    {$uri}\n";
        echo "Run `totp:confirm {$username} <code>` to activate it.\n";
        exit(0);

    case 'totp:confirm':
        $username = $positional[0] ?? '';
        $code = $positional[1] ?? '';
        $user = $users->findByUsername($username);
        if ($user === null) {
            fail("User not found: {$username}");
        }
        $secret = $user['totp_secret'];
        if (!is_string($secret) || $secret === '') {
            fail('No TOTP secret pending. Run totp:enable first.');
        }
        if (!(new Totp())->verify($secret, $code)) {
            fail('Invalid code.');
        }
        $users->confirmTotp((int)$user['id']);
        echo "TOTP enabled for {$username}\n";
        exit(0);

    case 'totp:disable':
        $username = $positional[0] ?? '';
        $user = $users->findByUsername($username);
        if ($user === null) {
            fail("User not found: {$username}");
        }
        $users->disableTotp((int)$user['id']);
        echo "TOTP disabled for {$username}\n";
        exit(0);

    case 'audit:purge':
        $days = (int)($positional[0] ?? '180');
        $removed = (new AuditLog($pdo))->purgeOlderThan(max(1, $days) * 86400);
        echo "Removed {$removed} audit row(s)\n";
        exit(0);

    default:
        fail("Unknown command: {$command}. Run `php admin.php help`.");
}
