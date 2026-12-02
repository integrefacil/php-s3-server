<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Controllers;

use S3Gateway\Admin\Support\LogTail;
use S3Gateway\Config;

final class SettingsController extends Controller
{
    /** @var list<string> */
    private const array INT_FIELDS = [
        'MAX_UPLOAD_SIZE',
        'MAX_OBJECT_SIZE',
        'STORAGE_QUOTA',
        'MAX_OBJECTS',
        'MIN_FREE_SPACE',
        'MULTIPART_UPLOAD_TTL',
        'LIST_BUCKETS_CACHE_TIMEOUT',
    ];

    /** @var list<string> */
    private const array STRING_FIELDS = [
        'ADMIN_HOST',
        'ADMIN_UPLOAD_KEY',
        'S3_PUBLIC_HOST',
    ];

    /** @var list<string> */
    private const array BOOL_FIELDS = [
        'APP_DEBUG',
        'TRUST_PROXY_HEADERS',
    ];

    public function index(): void
    {
        if (!$this->requireAuth()) {
            return;
        }

        $model = $this->ctx->config->read();
        $general = $model['general'];

        $this->render('settings.twig', [
            'active' => 'settings',
            'general' => $general,
            'int_fields' => self::INT_FIELDS,
            'string_fields' => self::STRING_FIELDS,
            'bool_fields' => self::BOOL_FIELDS,
            'admin_enabled' => Config::adminEnabled(),
            'admin_path' => Config::adminPath(),
            'config_file' => $this->ctx->config->file(),
            'db_file' => Config::adminDatabaseFile(),
            'data_dir' => Config::dataDir(),
            'log_file' => Config::logFile(),
            'log' => LogTail::lines(Config::logFile(), 20),
        ]);
    }

    public function save(): void
    {
        if (!$this->requireAuth()) {
            return;
        }
        $this->requirePost();

        $raw = [];
        $old = [];
        $errors = [];

        foreach (self::INT_FIELDS as $field) {
            $value = trim((string)$this->post($field, ''));
            $raw[$field] = $value;
            $old[$field] = $value;

            if (preg_match('/^\d+$/', $value) !== 1) {
                $errors[$field] = 'Use a non-negative integer.';
            }
        }

        foreach (self::STRING_FIELDS as $field) {
            $value = trim((string)$this->post($field, ''));
            $raw[$field] = $value;
            $old[$field] = $value;
        }

        foreach (self::BOOL_FIELDS as $field) {
            $old[$field] = $this->post($field) === '1' ? '1' : '';
        }

        foreach (['ADMIN_HOST', 'S3_PUBLIC_HOST'] as $field) {
            $value = $raw[$field];
            if ($value !== '' && preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/', $value) !== 1) {
                $errors[$field] = 'Use a hostname, optionally with a port.';
            }
        }

        $uploadKey = $raw['ADMIN_UPLOAD_KEY'];
        if ($uploadKey !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$/', $uploadKey) !== 1) {
            $errors['ADMIN_UPLOAD_KEY'] = 'Use an access key id.';
        }

        if ($errors !== []) {
            $this->backWithErrors($this->ctx->adminPath . '/settings', $errors, $old);
            return;
        }

        $values = [];

        foreach (self::INT_FIELDS as $field) {
            $values[$field] = $raw[$field];
        }

        foreach (self::STRING_FIELDS as $field) {
            $values[$field] = $raw[$field];
        }

        foreach (self::BOOL_FIELDS as $field) {
            $values[$field] = $old[$field] === '1' ? 'true' : 'false';
        }

        try {
            $changes = $this->ctx->config->setGeneralValues($values);
        } catch (\InvalidArgumentException $e) {
            $this->backWithErrors($this->ctx->adminPath . '/settings', ['_form' => $e->getMessage()], $old);
            return;
        }

        if ($changes === []) {
            $this->ctx->flash->add('info', 'No changes to save.');
            $this->redirect($this->ctx->adminPath . '/settings');
            return;
        }

        $stmt = $this->ctx->pdo->prepare(
            'INSERT INTO settings_history (at, actor, key, old_value, new_value) VALUES (?, ?, ?, ?, ?)'
        );

        foreach ($changes as $key => $change) {
            $stmt->execute([time(), $this->ctx->username(), $key, $change['old'], $change['new']]);
        }

        $this->ctx->record('settings.update', null, ['changes' => $changes]);
        $this->ctx->flash->add('success', 'Settings saved. They take effect on the next request.');
        $this->redirect($this->ctx->adminPath . '/settings');
    }
}
