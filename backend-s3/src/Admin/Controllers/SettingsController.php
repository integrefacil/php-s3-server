<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Controllers;

use S3Gateway\Admin\HttpError;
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

        $values = [];

        foreach (self::INT_FIELDS as $field) {
            $values[$field] = (string)$this->post($field, '0');
        }

        foreach (self::STRING_FIELDS as $field) {
            $values[$field] = (string)$this->post($field, '');
        }

        foreach (self::BOOL_FIELDS as $field) {
            $values[$field] = $this->post($field) === '1' ? 'true' : 'false';
        }

        try {
            $changes = $this->ctx->config->setGeneralValues($values);
        } catch (\InvalidArgumentException $e) {
            throw new HttpError(422, $e->getMessage());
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
