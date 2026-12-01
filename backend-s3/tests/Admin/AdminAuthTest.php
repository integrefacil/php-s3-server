<?php
declare(strict_types=1);

namespace S3Gateway\Tests\Admin;

use PHPUnit\Framework\TestCase;
use S3Gateway\Admin\Database\Migrator;
use S3Gateway\Admin\Database\SqliteSessionHandler;
use S3Gateway\Admin\Database\UserRepository;
use S3Gateway\Admin\Security\AdminAuth;
use S3Gateway\Admin\Security\ArraySessionStore;
use S3Gateway\Admin\Security\Totp;

final class AdminAuthTest extends TestCase
{
    private \PDO $pdo;
    private UserRepository $users;
    private ArraySessionStore $session;
    private AdminAuth $auth;
    private string $password = 'correct-horse-battery-staple';

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        new Migrator(dirname(__DIR__, 2) . '/src/Admin/migrations')->migrate($this->pdo);

        $this->users = new UserRepository($this->pdo);
        $this->users->create('admin', $this->password);

        $this->session = new ArraySessionStore();
        $this->auth = new AdminAuth(
            $this->users,
            $this->session,
            new SqliteSessionHandler($this->pdo)
        );
    }

    public function testRejectsWrongPassword(): void
    {
        $this->assertSame('invalid', $this->auth->attempt('admin', 'wrong-password'));
        $this->assertFalse($this->auth->check());
    }

    public function testRejectsUnknownUser(): void
    {
        $this->assertSame('invalid', $this->auth->attempt('ghost', 'whatever'));
    }

    public function testLoginAndSessionLifecycle(): void
    {
        $this->assertSame('ok', $this->auth->attempt('admin', $this->password));
        $this->assertTrue($this->auth->check());
        $this->assertSame('admin', $this->auth->username());

        $this->auth->logout();
        $this->assertFalse($this->auth->check());
    }

    public function testDisabledUserCannotLogIn(): void
    {
        $user = $this->users->findByUsername('admin');
        $this->assertNotNull($user);
        $this->users->setDisabled((int)$user['id'], true);

        $this->assertSame('invalid', $this->auth->attempt('admin', $this->password));
    }

    public function testTotpFlow(): void
    {
        $user = $this->users->findByUsername('admin');
        $this->assertNotNull($user);
        $id = (int)$user['id'];

        $secret = $this->users->enableTotp($id)['secret'];
        $totp = new Totp();
        $this->users->confirmTotp($id);

        $this->assertSame('totp', $this->auth->attempt('admin', $this->password));
        $this->assertTrue($this->auth->pendingTotp());
        $this->assertFalse($this->auth->check());

        $this->assertFalse($this->auth->completeTotp('000000'));
        $this->assertTrue($this->auth->completeTotp($totp->codeAt($secret)));
        $this->assertTrue($this->auth->check());
        $this->assertSame('admin', $this->auth->username());
    }

    public function testIdleTimeoutLogsOut(): void
    {
        $this->assertSame('ok', $this->auth->attempt('admin', $this->password));

        $this->session->set('admin_last_seen', time() - AdminAuth::IDLE_TIMEOUT - 5);

        $this->assertFalse($this->auth->check());
        $this->assertFalse($this->auth->check());
    }

    public function testVerifyPasswordForReauthentication(): void
    {
        $this->assertSame('ok', $this->auth->attempt('admin', $this->password));

        $this->assertTrue($this->auth->verifyPassword($this->password));
        $this->assertFalse($this->auth->verifyPassword('nope'));
    }
}
