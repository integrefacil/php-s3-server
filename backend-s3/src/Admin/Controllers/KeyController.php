<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Controllers;

use S3Gateway\Admin\HttpError;
use S3Gateway\Admin\Support\ConfigEditor;
use S3Gateway\Config;

final class KeyController extends Controller
{
    public function index(): void
    {
        if (!$this->requireAuth()) {
            return;
        }

        $model = $this->ctx->config->read();
        $usage = $this->ctx->storage->getUsageStore();
        $rows = [];

        foreach ($model['keys'] as $id => $values) {
            $allowed = (string)($values['allowed_buckets'] ?? '*');
            $bucketList = $allowed === '*'
                ? ['*']
                : array_values(array_filter(array_map(trim(...), explode(',', $allowed)), static fn(string $b): bool => $b !== ''));

            $counters = $usage->getTotals($bucketList);

            $fileMax = isset($values['file_max_size']) ? (int)$values['file_max_size'] : 0;
            $quota = isset($values['storage_quota']) ? (int)$values['storage_quota'] : Config::storageQuota() / 1024;
            $maxObjects = isset($values['max_objects']) ? (int)$values['max_objects'] : Config::maxObjects();

            $rows[] = [
                'id' => $id,
                'allowed_buckets' => $allowed,
                'file_max_size' => $fileMax,
                'storage_quota' => (int)$quota,
                'max_objects' => (int)$maxObjects,
                'quota_inherited' => !isset($values['storage_quota']),
                'objects_inherited' => !isset($values['max_objects']),
                'usage' => $counters,
            ];
        }

        $this->render('keys/index.twig', [
            'active' => 'keys',
            'keys' => $rows,
            'buckets' => $this->ctx->storage->listBuckets(),
            'global_quota' => (int)(Config::storageQuota() / 1024),
            'global_max_objects' => Config::maxObjects(),
        ]);
    }

    public function create(): void
    {
        if (!$this->requireAuth()) {
            return;
        }
        $this->requirePost();

        $id = (string)$this->post('id', '');
        $secret = $this->generateSecret();

        try {
            $this->ctx->config->saveKey($id, [
                'secret_key' => $secret,
                'allowed_buckets' => (string)$this->post('allowed_buckets', '*'),
                'file_max_size' => $this->intOrNull($this->post('file_max_size')),
                'storage_quota' => $this->intOrNull($this->post('storage_quota')),
                'max_objects' => $this->intOrNull($this->post('max_objects')),
            ]);
        } catch (\InvalidArgumentException $e) {
            throw new HttpError(422, $e->getMessage());
        }

        $this->ctx->record('key.create', $id);
        $this->ctx->flash->add('success', "Access key \"{$id}\" created. Copy the secret now; it will not be shown again:");
        $this->ctx->flash->add('secret', $secret);
        $this->redirect($this->ctx->adminPath . '/keys');
    }

    public function update(): void
    {
        if (!$this->requireAuth()) {
            return;
        }
        $this->requirePost();

        $id = (string)$this->post('id', '');

        try {
            $changes = $this->ctx->config->saveKey($id, [
                'allowed_buckets' => (string)$this->post('allowed_buckets', '*'),
                'file_max_size' => $this->intOrNull($this->post('file_max_size')),
                'storage_quota' => $this->intOrNull($this->post('storage_quota')),
                'max_objects' => $this->intOrNull($this->post('max_objects')),
            ]);
        } catch (\InvalidArgumentException $e) {
            throw new HttpError(422, $e->getMessage());
        }

        if ($changes === []) {
            $this->ctx->flash->add('info', 'No changes to save.');
        } else {
            $this->history($id, $changes);
            $this->ctx->record('key.update', $id, ['changes' => $this->sanitize($changes)]);
            $this->ctx->flash->add('success', "Access key \"{$id}\" updated.");
        }

        $this->redirect($this->ctx->adminPath . '/keys');
    }

    public function rotate(): void
    {
        if (!$this->requireAuth()) {
            return;
        }
        $this->requirePost();

        $id = (string)$this->post('id', '');
        $secret = $this->generateSecret();

        try {
            $this->ctx->config->saveKey($id, ['secret_key' => $secret]);
        } catch (\InvalidArgumentException $e) {
            throw new HttpError(422, $e->getMessage());
        }

        $this->ctx->record('key.rotate', $id);
        $this->ctx->flash->add('success', "Secret rotated for \"{$id}\". Copy the new secret now; it will not be shown again:");
        $this->ctx->flash->add('secret', $secret);
        $this->redirect($this->ctx->adminPath . '/keys');
    }

    public function delete(): void
    {
        if (!$this->requireAuth()) {
            return;
        }
        $this->requirePost();

        $id = (string)$this->post('id', '');
        $confirmation = (string)$this->post('confirm', '');

        if ($confirmation !== $id) {
            throw new HttpError(422, 'Type the access key id exactly to confirm deletion.');
        }

        try {
            $this->ctx->config->deleteKey($id);
        } catch (\InvalidArgumentException $e) {
            throw new HttpError(422, $e->getMessage());
        }

        $this->ctx->record('key.delete', $id);
        $this->ctx->flash->add('success', "Access key \"{$id}\" deleted.");
        $this->redirect($this->ctx->adminPath . '/keys');
    }

    private function generateSecret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function intOrNull(?string $value): ?int
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        if (!preg_match('/^\d+$/', trim($value))) {
            throw new HttpError(422, 'Numeric fields must contain only digits.');
        }

        return (int)trim($value);
    }

    /**
     * @param array<string, array{old: ?string, new: ?string}> $changes
     */
    private function history(string $id, array $changes): void
    {
        $stmt = $this->ctx->pdo->prepare(
            'INSERT INTO settings_history (at, actor, key, old_value, new_value) VALUES (?, ?, ?, ?, ?)'
        );

        foreach ($changes as $field => $change) {
            $stmt->execute([
                time(),
                $this->ctx->username(),
                "keys.{$id}.{$field}",
                $change['old'],
                $change['new'],
            ]);
        }
    }

    /**
     * @param array<string, array{old: ?string, new: ?string}> $changes
     * @return array<string, array{old: ?string, new: ?string}>
     */
    private function sanitize(array $changes): array
    {
        if (isset($changes['secret_key'])) {
            $changes['secret_key'] = ['old' => '***', 'new' => '***'];
        }

        return $changes;
    }
}
