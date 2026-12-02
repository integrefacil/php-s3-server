<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Controllers;

use S3Gateway\Admin\HttpError;
use S3Gateway\Admin\Support\AdminContext;

abstract class Controller
{
    public function __construct(protected readonly AdminContext $ctx)
    {
    }

    /**
     * @param array<string,mixed> $data
     */
    protected function render(string $template, array $data = [], int $status = 200): void
    {
        $assetFile = \S3Gateway\Config::appRoot() . '/assets/admin/app.css';
        $version = @filemtime($assetFile);
        $form = $this->ctx->formState->pull();

        $payload = array_merge([
            'admin_path' => $this->ctx->adminPath,
            'current_user' => $this->ctx->user(),
            'csrf_token' => $this->ctx->csrf->token(),
            'flash' => $this->ctx->flash->pull(),
            'form_errors' => $form['errors'],
            'form_old' => $form['old'],
            'dialog' => (string)($this->query('dialog', '') ?? ''),
            'theme' => $this->theme(),
            'asset_base' => $this->ctx->adminPath . '/assets',
            'asset_version' => $version === false ? '0' : (string)$version,
            'active' => '',
            'php_version' => PHP_VERSION,
        ], $data);

        $body = $this->ctx->view->render($template, $payload);

        $this->ctx->response
            ->setStatusCode($status)
            ->setHeader('Content-Type', 'text/html; charset=utf-8')
            ->setHeader('Content-Security-Policy', "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'; object-src 'none'")
            ->setHeader('Cache-Control', 'no-store')
            ->setBody($body)
            ->send();
    }

    /**
     * Send the user back to a form with field-level errors and the submitted
     * values, so the view can render them below each control.
     *
     * @param array<string,string> $errors
     * @param array<string,string> $old
     */
    protected function backWithErrors(string $path, array $errors, array $old = []): void
    {
        $this->ctx->formState->store($errors, $old);
        $this->redirect($path);
    }

    protected function redirect(string $path, int $status = 303): void
    {
        $this->ctx->response
            ->setStatusCode($status)
            ->setHeader('Location', $path)
            ->setHeader('Cache-Control', 'no-store')
            ->setBody('')
            ->send();
    }

    protected function requireAuth(): bool
    {
        if ($this->ctx->auth->check()) {
            return true;
        }

        $this->ctx->flash->add('error', 'Please sign in to continue.');
        $this->redirect($this->ctx->adminPath . '/login');

        return false;
    }

    /**
     * Mutations must be POST and carry the session CSRF token.
     */
    protected function requirePost(): void
    {
        if ($this->ctx->request->getMethod() !== 'POST') {
            throw new HttpError(405, 'Method not allowed');
        }

        $token = $_POST['_csrf'] ?? null;
        if (!is_string($token) || !$this->ctx->csrf->validate($token)) {
            throw new HttpError(419, 'The form expired. Please try again.');
        }
    }

    protected function post(string $name, ?string $default = null): ?string
    {
        $value = $_POST[$name] ?? null;

        return is_string($value) ? trim($value) : $default;
    }

    protected function query(string $name, ?string $default = null): ?string
    {
        $value = $this->ctx->request->getQueryParam($name);

        return is_string($value) ? $value : $default;
    }

    protected function theme(): string
    {
        $theme = $this->ctx->session->get('admin_theme');

        return $theme === 'dark' ? 'dark' : 'light';
    }
}
