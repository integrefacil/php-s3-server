<?php

namespace S3Gateway\Tests\Http;

use PHPUnit\Framework\TestCase;
use S3Gateway\Http\Response;
use S3Gateway\Http\Router;
use S3Gateway\Tests\ResetsConfig;

class RouterCorsTest extends TestCase
{
    use ResetsConfig;

    private string $testDir;
    private array $originalServer;

    protected function setUp(): void
    {
        $this->originalServer = $_SERVER;
        $this->testDir = sys_get_temp_dir() . '/s3gateway_cors_test_' . uniqid();
        $this->resetConfig($this->testDir);

        $_SERVER['REQUEST_METHOD'] = 'OPTIONS';
        $_SERVER['REQUEST_URI'] = '/cors-bucket/key.txt';
        $_SERVER['QUERY_STRING'] = '';
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        $this->cleanupDir($this->testDir);
    }

    public function testPreflightAdvertisesExplicitHeadersAndExposesMetadata(): void
    {
        $router = new Router();

        $spy = new class extends Response {
            /** @var array<string,string> */
            public array $capturedHeaders = [];
            public int $capturedStatus = 0;

            public function setHeader(string $name, string $value): self
            {
                $this->capturedHeaders[$name] = $value;
                return parent::setHeader($name, $value);
            }

            public function sendEmpty(int $statusCode = 204): void
            {
                $this->capturedStatus = $statusCode;
            }
        };

        $responseProp = new \ReflectionProperty(Router::class, 'response');
        $responseProp->setValue($router, $spy);

        $router->handle();

        $this->assertSame(200, $spy->capturedStatus);
        $this->assertSame('*', $spy->capturedHeaders['Access-Control-Allow-Origin']);
        $this->assertStringContainsString('PUT', $spy->capturedHeaders['Access-Control-Allow-Methods']);
        $this->assertStringContainsString(
            'authorization',
            strtolower($spy->capturedHeaders['Access-Control-Allow-Headers'])
        );
        $this->assertStringContainsString('ETag', $spy->capturedHeaders['Access-Control-Expose-Headers']);
        $this->assertStringContainsString('Content-Range', $spy->capturedHeaders['Access-Control-Expose-Headers']);
    }
}
