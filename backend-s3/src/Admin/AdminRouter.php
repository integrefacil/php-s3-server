<?php
declare(strict_types=1);

namespace S3Gateway\Admin;

use S3Gateway\Admin\Controllers\AuditController;
use S3Gateway\Admin\Controllers\AuthController;
use S3Gateway\Admin\Controllers\BucketAdminController;
use S3Gateway\Admin\Controllers\DashboardController;
use S3Gateway\Admin\Controllers\KeyController;
use S3Gateway\Admin\Controllers\MaintenanceController;
use S3Gateway\Admin\Controllers\ObjectAdminController;
use S3Gateway\Admin\Controllers\SettingsController;
use S3Gateway\Admin\Database\Connection;
use S3Gateway\Admin\Database\Migrator;
use S3Gateway\Admin\Database\SqliteSessionHandler;
use S3Gateway\Admin\Database\UserRepository;
use S3Gateway\Admin\Security\AdminAuth;
use S3Gateway\Admin\Security\AuditLog;
use S3Gateway\Admin\Security\Csrf;
use S3Gateway\Admin\Security\NativeSessionStore;
use S3Gateway\Admin\Security\RateLimiter;
use S3Gateway\Admin\Security\SessionStore;
use S3Gateway\Admin\Support\AdminContext;
use S3Gateway\Admin\Support\ConfigEditor;
use S3Gateway\Admin\Support\Flash;
use S3Gateway\Admin\Support\FormState;
use S3Gateway\Admin\Support\View;
use S3Gateway\Config;
use S3Gateway\Exception\S3Exception;
use S3Gateway\Http\Request;
use S3Gateway\Http\Response;
use S3Gateway\Logger;
use S3Gateway\Storage\FileStorage;

/**
 * Front controller for the `/admin` panel.
 *
 * It runs before S3 SigV4 authentication and never emits the gateway CORS
 * headers: the panel is session-authenticated and same-origin only.
 */
final class AdminRouter
{
    /** @var array<string,string> */
    private const array ASSETS = [
        'app.css' => 'text/css; charset=utf-8',
        'basecoat.min.js' => 'text/javascript; charset=utf-8',
        'admin.js' => 'text/javascript; charset=utf-8',
        'inter-latin-wght-normal.woff2' => 'font/woff2',
        'favicon.svg' => 'image/svg+xml',
        'auth-illustration.svg' => 'image/svg+xml',
    ];

    public function __construct(private ?Request $request = null, private ?Response $response = null, private readonly ?\PDO $pdo = null, private readonly ?SessionStore $session = null, private ?View $view = null)
    {
    }

    public function matches(): bool
    {
        if (!Config::adminEnabled()) {
            return false;
        }

        $base = Config::adminPath();
        $uri = $this->request()->getUri();

        return $uri === $base || str_starts_with($uri, $base . '/');
    }

    public function handle(): void
    {
        try {
            $this->baseHeaders();

            if (!$this->hostMatches()) {
                $this->sendPlain(404, 'Not found', 'The requested page does not exist.');
                return;
            }

            $relative = $this->relativePath();
            if ($this->serveAsset($relative)) {
                return;
            }

            if (!extension_loaded('pdo_sqlite')) {
                $this->sendPlain(
                    503,
                    'Admin panel unavailable',
                    'The PHP pdo_sqlite extension is required for the admin panel. The S3 API is unaffected.'
                );
                return;
            }

            $dbFile = Config::adminDatabaseFile();
            $pdo = $this->pdo ?? Connection::open($dbFile);

            new Migrator(__DIR__ . '/migrations')->migrate($pdo);

            $users = new UserRepository($pdo);
            if ($users->countEnabled() === 0) {
                $this->sendPlain(
                    503,
                    'Admin panel not provisioned',
                    'No admin user exists yet. Run: php backend-s3/admin.php user:create <username>'
                );
                return;
            }

            $sessionHandler = new SqliteSessionHandler($pdo);
            $session = $this->session ?? new NativeSessionStore($sessionHandler, $this->secure());
            $session->start();

            $context = $this->buildContext($pdo, $session, $sessionHandler);
            $this->dispatch($context, $relative);
        } catch (HttpError $e) {
            $this->renderError($e->status, $e->publicMessage);
        } catch (S3Exception $e) {
            $this->renderError($e->getHttpStatus(), $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            $this->renderError(400, $e->getMessage());
        } catch (\Throwable $e) {
            Logger::exception($e, 'Admin panel error');
            $this->renderError(500, Config::appDebug() ? $e->getMessage() : 'Internal server error.');
        }
    }

    private function dispatch(AdminContext $ctx, string $relative): void
    {
        $auth = new AuthController($ctx);
        $dashboard = new DashboardController($ctx);
        $buckets = new BucketAdminController($ctx);
        $objects = new ObjectAdminController($ctx);
        $keys = new KeyController($ctx);
        $settings = new SettingsController($ctx);
        $audit = new AuditController($ctx);
        $maintenance = new MaintenanceController($ctx);

        $method = $this->request()->getMethod();

        /** @var array<string, callable():void> $routes */
        $routes = [
            'GET /login' => $auth->showLogin(...),
            'POST /login' => $auth->login(...),
            'GET /login/totp' => $auth->showTotp(...),
            'POST /login/totp' => $auth->verifyTotp(...),
            'POST /logout' => $auth->logout(...),
            'POST /theme' => $auth->toggleTheme(...),
            'GET /' => $dashboard->index(...),
            'GET /buckets' => $buckets->index(...),
            'POST /buckets/create' => $buckets->create(...),
            'POST /buckets/delete' => $buckets->delete(...),
            'GET /objects' => $objects->index(...),
            'GET /objects/download' => $objects->download(...),
            'GET /objects/link' => $objects->link(...),
            'GET /objects/upload' => $objects->showUpload(...),
            'POST /objects/upload' => $objects->upload(...),
            'POST /objects/delete' => $objects->delete(...),
            'GET /keys' => $keys->index(...),
            'POST /keys/create' => $keys->create(...),
            'POST /keys/update' => $keys->update(...),
            'POST /keys/rotate' => $keys->rotate(...),
            'POST /keys/delete' => $keys->delete(...),
            'GET /settings' => $settings->index(...),
            'POST /settings' => $settings->save(...),
            'GET /audit' => $audit->index(...),
            'POST /maintenance/multipart' => $maintenance->cleanup(...),
            'POST /maintenance/reconcile' => $maintenance->reconcile(...),
        ];

        $route = $routes[$method . ' ' . $relative] ?? null;
        if ($route === null) {
            throw new HttpError(404, 'The requested page does not exist.');
        }

        $route();
    }

    private function buildContext(\PDO $pdo, SessionStore $session, SqliteSessionHandler $handler): AdminContext
    {
        $users = new UserRepository($pdo);
        $auth = new AdminAuth($users, $session, $handler);
        $view = $this->view ??= new View(
            __DIR__ . '/views',
            Config::tmpDir() . '/twig',
            Config::appDebug()
        );

        return new AdminContext(
            request: $this->request(),
            response: $this->response(),
            pdo: $pdo,
            session: $session,
            view: $view,
            auth: $auth,
            csrf: new Csrf($session),
            audit: new AuditLog($pdo),
            rateLimiter: new RateLimiter($pdo),
            config: new ConfigEditor(Config::configFile()),
            storage: new FileStorage(),
            sessions: $handler,
            users: $users,
            flash: new Flash($session),
            formState: new FormState($session),
            adminPath: Config::adminPath(),
            secure: $this->secure(),
        );
    }

    private function serveAsset(string $relative): bool
    {
        if (!preg_match('#^/assets/([A-Za-z0-9._-]+)$#', $relative, $m)) {
            return false;
        }


        $name = $m[1];
        if (!isset(self::ASSETS[$name])) {
            return false;
        }

        $file = Config::appRoot() . '/assets/admin/' . $name;
        if (!is_file($file)) {
            return false;
        }

        $this->response()
            ->setHeader('Cache-Control', 'public, max-age=604800')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->sendFile($file, ['mime' => self::ASSETS[$name], 'filename' => $name]);

        return true;
    }

    private function relativePath(): string
    {
        $base = Config::adminPath();
        $uri = $this->request()->getUri();
        $relative = substr($uri, strlen($base));

        return $relative === '' ? '/' : $relative;
    }

    private function hostMatches(): bool
    {
        $expected = Config::adminHost();
        if ($expected === '') {
            return true;
        }

        $host = strtolower((string)$this->request()->getHeader('host'));
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;
        $host = rtrim($host, '.');

        return $host === $expected;
    }

    private function baseHeaders(): void
    {
        $this->response()
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Referrer-Policy', 'no-referrer')
            ->setHeader('X-Frame-Options', 'DENY')
            ->setHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        if ($this->secure()) {
            $this->response()->setHeader('Strict-Transport-Security', 'max-age=31536000');
        }
    }

    private function sendPlain(int $status, string $title, string $message): void
    {
        $body = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $this->escape($title) . '</title></head><body>'
            . '<main><h1>' . $this->escape($title) . '</h1><p>' . $this->escape($message) . '</p></main>'
            . '</body></html>';

        $this->response()
            ->setStatusCode($status)
            ->setHeader('Content-Type', 'text/html; charset=utf-8')
            ->setHeader('Content-Security-Policy', "default-src 'none'; base-uri 'none'; form-action 'none'")
            ->setHeader('Cache-Control', 'no-store')
            ->setBody($body)
            ->send();
    }

    private function renderError(int $status, string $message): void
    {
        $this->baseHeaders();

        $view = $this->view;
        if ($view === null) {
            // The failure may have happened before the context was built (for
            // example a broken database), where Twig is still unavailable.
            $this->sendPlain($status, 'Request failed', $message);
            return;
        }

        $body = $view->render('error.twig', [
            'status' => $status,
            'message' => $message,
            'admin_path' => Config::adminPath(),
            'theme' => 'light',
            'current_user' => null,
            'flash' => [],
            'csrf_token' => '',
            'asset_base' => Config::adminPath() . '/assets',
            'asset_version' => '0',
            'active' => '',
            'php_version' => PHP_VERSION,
        ]);

        $this->response()
            ->setStatusCode($status)
            ->setHeader('Content-Type', 'text/html; charset=utf-8')
            ->setHeader('Content-Security-Policy', "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'; object-src 'none'")
            ->setHeader('Cache-Control', 'no-store')
            ->setBody($body)
            ->send();
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function secure(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';
        if ($https !== '' && strtolower((string)$https) !== 'off') {
            return true;
        }

        if (Config::trustProxyHeaders()) {
            $proto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
            if ($proto === 'https') {
                return true;
            }
        }

        return false;
    }

    private function request(): Request
    {
        return $this->request ??= new Request();
    }

    private function response(): Response
    {
        return $this->response ??= new Response();
    }
}
