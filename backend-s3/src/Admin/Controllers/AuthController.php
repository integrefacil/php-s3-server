<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Controllers;

final class AuthController extends Controller
{
    public function showLogin(): void
    {
        if ($this->ctx->auth->check()) {
            $this->redirect($this->ctx->adminPath);
            return;
        }

        if ($this->ctx->auth->pendingTotp()) {
            $this->redirect($this->ctx->adminPath . '/login/totp');
            return;
        }

        $this->render('login.twig', ['active' => 'login']);
    }

    public function login(): void
    {
        $this->requirePost();

        $username = (string)$this->post('username', '');
        $password = (string)($_POST['password'] ?? '');
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');

        $wait = $this->ctx->rateLimiter->retryAfter($ip, $username);
        if ($wait > 0) {
            $this->ctx->record('auth.locked', $username, ['retry_after' => $wait]);
            $this->ctx->formState->store(
                ['_form' => "Too many failed attempts. Try again in {$wait} seconds."],
                ['username' => $username]
            );
            $this->render('login.twig', ['active' => 'login', 'username' => $username], 429);
            return;
        }

        if ($username === '' || $password === '') {
            $errors = [];
            if ($username === '') {
                $errors['username'] = 'Enter your username.';
            }
            if ($password === '') {
                $errors['password'] = 'Enter your password.';
            }

            $this->ctx->formState->store($errors, ['username' => $username]);
            $this->render('login.twig', ['active' => 'login', 'username' => $username], 422);
            return;
        }

        $result = $this->ctx->auth->attempt($username, $password);

        if ($result === 'invalid') {
            $this->ctx->rateLimiter->record($ip, $username, false);
            $this->ctx->record('auth.failed', $username);
            $this->ctx->formState->store(
                ['_form' => 'Invalid username or password.'],
                ['username' => $username]
            );
            $this->render('login.twig', ['active' => 'login', 'username' => $username], 401);
            return;
        }

        if ($result === 'totp') {
            // The password was correct; only the second factor remains.
            $this->ctx->rateLimiter->clear($ip, $username);
            $this->ctx->flash->add('info', 'Enter the code from your authenticator app.');
            $this->redirect($this->ctx->adminPath . '/login/totp');
            return;
        }

        $this->ctx->rateLimiter->clear($ip, $username);
        $this->ctx->csrf->rotate();
        $this->ctx->record('auth.login', $username);

        // Opportunistic housekeeping: expired sessions, old login attempts and
        // audit rows beyond the 180-day retention window.
        $this->ctx->sessions->gc(0);
        $this->ctx->rateLimiter->purgeOlderThan(\S3Gateway\Admin\Security\RateLimiter::WINDOW * 4);
        $this->ctx->audit->purgeOlderThan(180 * 86400);

        $this->redirect($this->ctx->adminPath);
    }

    public function showTotp(): void
    {
        if (!$this->ctx->auth->pendingTotp()) {
            $this->redirect($this->ctx->adminPath . '/login');
            return;
        }

        $this->render('totp.twig', ['active' => 'login']);
    }

    public function verifyTotp(): void
    {
        $this->requirePost();

        $code = (string)$this->post('code', '');
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');

        $wait = $this->ctx->rateLimiter->retryAfter($ip, 'totp');
        if ($wait > 0) {
            $this->ctx->formState->store(
                ['_form' => "Too many failed codes. Try again in {$wait} seconds."]
            );
            $this->render('totp.twig', ['active' => 'login'], 429);
            return;
        }

        if (!$this->ctx->auth->completeTotp($code)) {
            $this->ctx->rateLimiter->record($ip, 'totp', false);
            $this->ctx->record('auth.totp_failed');
            $this->ctx->formState->store(['code' => 'Invalid or expired code.']);
            $this->render('totp.twig', ['active' => 'login'], 401);
            return;
        }

        $this->ctx->rateLimiter->clear($ip, 'totp');
        $this->ctx->csrf->rotate();
        $this->ctx->record('auth.login', $this->ctx->username(), ['totp' => true]);
        $this->redirect($this->ctx->adminPath);
    }

    public function logout(): void
    {
        $this->requirePost();
        $this->ctx->record('auth.logout');
        $this->ctx->auth->logout();
        $this->redirect($this->ctx->adminPath . '/login');
    }

    public function toggleTheme(): void
    {
        $this->requirePost();
        $current = $this->theme();
        $this->ctx->session->set('admin_theme', $current === 'dark' ? 'light' : 'dark');

        $next = (string)($_SERVER['HTTP_REFERER'] ?? '');
        $refererPath = parse_url($next, PHP_URL_PATH);
        $path = $this->ctx->adminPath;
        if (is_string($refererPath) && str_starts_with($refererPath, $this->ctx->adminPath)) {
            $path = $refererPath;
        }

        $this->redirect($path);
    }
}
