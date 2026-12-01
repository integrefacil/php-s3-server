<?php
declare(strict_types=1);

namespace S3Gateway\Tests\Admin;

use PHPUnit\Framework\TestCase;
use S3Gateway\Admin\AdminRouter;
use S3Gateway\Admin\Database\Migrator;
use S3Gateway\Admin\Database\UserRepository;
use S3Gateway\Admin\Security\ArraySessionStore;
use S3Gateway\Admin\Support\View;
use S3Gateway\Config;
use S3Gateway\Http\Request;
use S3Gateway\Http\Response;
use S3Gateway\Tests\ResetsConfig;

final class CapturingResponse extends Response
{
    public int $status = 200;
    /** @var array<string,string> */
    public array $headers = [];
    public string $body = '';
    public ?string $file = null;

    public function setStatusCode(int $code): self
    {
        $this->status = $code;
        return $this;
    }

    public function setHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function setBody(string $body): self
    {
        $this->body = $body;
        return $this;
    }

    public function send(): void
    {
    }

    public function sendEmpty(int $statusCode = 204): void
    {
        $this->status = $statusCode;
    }

    public function sendFile(string $filePath, array $options = []): void
    {
        $this->file = $filePath;
    }
}

final class AdminRouterTest extends TestCase
{
    use ResetsConfig;

    private string $dir;
    private \PDO $pdo;
    private ArraySessionStore $session;
    private View $view;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s3gw-admin-router-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);

        $this->resetConfig($this->dir . '/data');
        $this->setConfigValue('ADMIN_ENABLED', 'true');

        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        new Migrator(dirname(__DIR__, 2) . '/src/Admin/migrations')->migrate($this->pdo);

        $this->session = new ArraySessionStore();
        $this->view = new View(
            dirname(__DIR__, 2) . '/src/Admin/views',
            $this->dir . '/twig',
            true
        );

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/admin';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        unset($_SERVER['CONTENT_TYPE'], $_SERVER['CONTENT_LENGTH']);
    }

    protected function tearDown(): void
    {
        unset(
            $_SERVER['REQUEST_METHOD'],
            $_SERVER['REQUEST_URI'],
            $_SERVER['QUERY_STRING'],
            $_SERVER['HTTP_HOST'],
            $_SERVER['REMOTE_ADDR']
        );
        $_POST = [];
        $this->cleanupDir($this->dir);
    }

    public function testDisabledPanelDoesNotMatch(): void
    {
        $this->setConfigValue('ADMIN_ENABLED', 'false');

        $this->assertFalse($this->router()->matches());
    }

    public function testMatchesAdminPrefixOnly(): void
    {
        $this->assertTrue($this->router()->matches());

        $_SERVER['REQUEST_URI'] = '/admin/login';
        $this->assertTrue($this->router()->matches());

        $_SERVER['REQUEST_URI'] = '/adminx';
        $this->assertFalse($this->router()->matches());

        $_SERVER['REQUEST_URI'] = '/bucket/admin';
        $this->assertFalse($this->router()->matches());
    }

    public function testUnprovisionedPanelReturns503(): void
    {
        $response = new CapturingResponse();
        $this->router($response)->handle();

        $this->assertSame(503, $response->status);
        $this->assertStringContainsString('not provisioned', $response->body);
    }

    public function testHostMismatchReturns404(): void
    {
        $this->seedUser();
        $this->setConfigValue('ADMIN_HOST', 'admin.example.com');
        $_SERVER['HTTP_HOST'] = 'evil.example.com';

        $response = new CapturingResponse();
        $this->router($response)->handle();

        $this->assertSame(404, $response->status);
    }

    public function testServesAssetsWithoutAuthentication(): void
    {
        $_SERVER['REQUEST_URI'] = '/admin/assets/app.css';

        $response = new CapturingResponse();
        $this->router($response)->handle();

        $this->assertNotNull($response->file);
        $this->assertStringEndsWith('/assets/admin/app.css', $response->file);
    }

    public function testLoginPageRendersWhenProvisioned(): void
    {
        $this->seedUser();
        $_SERVER['REQUEST_URI'] = '/admin/login';

        $response = new CapturingResponse();
        $this->router($response)->handle();

        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('Sign in', $response->body);
        $this->assertArrayHasKey('Content-Security-Policy', $response->headers);
    }

    public function testDashboardRedirectsAnonymousUsers(): void
    {
        $this->seedUser();

        $response = new CapturingResponse();
        $this->router($response)->handle();

        $this->assertSame(303, $response->status);
        $this->assertSame('/admin/login', $response->headers['Location'] ?? null);
    }

    public function testUnknownAdminRouteReturns404Page(): void
    {
        $this->seedUser();
        $_SERVER['REQUEST_URI'] = '/admin/nope';

        $response = new CapturingResponse();
        $this->router($response)->handle();

        $this->assertSame(404, $response->status);
        $this->assertStringContainsString('404', $response->body);
    }

    private function router(?Response $response = null): AdminRouter
    {
        return new AdminRouter(
            new Request(),
            $response ?? new CapturingResponse(),
            $this->pdo,
            $this->session,
            $this->view
        );
    }

    private function seedUser(): void
    {
        new UserRepository($this->pdo)->create('admin', 'correct-horse-battery-staple');
    }
}
