<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Controllers;

use S3Gateway\Config;
use S3Gateway\Storage\PathResolver;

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

        $dialog = (string)($this->query('dialog', '') ?? '');
        $editId = (string)($this->query('id', '') ?? '');
        $editKey = null;
        if ($dialog === 'edit' && $editId !== '') {
            foreach ($rows as $row) {
                if ($row['id'] === $editId) {
                    $editKey = $row;
                    break;
                }
            }
        }

        $this->render('keys/index.twig', [
            'active' => 'keys',
            'keys' => $rows,
            'edit_key' => $editKey,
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

        $rawId = trim((string)$this->post('id', ''));
        $rawBuckets = (string)$this->post('allowed_buckets', '');
        $rawFileMax = (string)$this->post('file_max_size', '');
        $rawQuota = (string)$this->post('storage_quota', '');
        $rawObjects = (string)$this->post('max_objects', '');

        $model = $this->ctx->config->read();
        $errors = [];

        if ($rawId === '') {
            $errors['id'] = 'Enter a key id.';
        } elseif (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$/', $rawId) !== 1) {
            $errors['id'] = 'Use 3-64 letters, numbers, dots, underscores or hyphens.';
        } elseif (isset($model['keys'][$rawId])) {
            $errors['id'] = 'An access key with this id already exists.';
        }

        $allowed = $this->validateAllowedBuckets($rawBuckets, $errors);
        $fileMax = $this->numeric($rawFileMax, 'file_max_size', $errors);
        $quota = $this->numeric($rawQuota, 'storage_quota', $errors);
        $maxObjects = $this->numeric($rawObjects, 'max_objects', $errors);

        if ($errors !== []) {
            $this->backWithErrors(
                $this->ctx->adminPath . '/keys?dialog=create',
                $errors,
                $this->keyValues($rawId, $rawBuckets, $rawFileMax, $rawQuota, $rawObjects)
            );
            return;
        }

        $secret = $this->generateSecret();

        try {
            $this->ctx->config->saveKey($rawId, [
                'secret_key' => $secret,
                'allowed_buckets' => $allowed,
                'file_max_size' => $fileMax,
                'storage_quota' => $quota,
                'max_objects' => $maxObjects,
            ]);
        } catch (\InvalidArgumentException $e) {
            $this->backWithErrors(
                $this->ctx->adminPath . '/keys?dialog=create',
                ['_form' => $e->getMessage()],
                $this->keyValues($rawId, $rawBuckets, $rawFileMax, $rawQuota, $rawObjects)
            );
            return;
        }

        $this->ctx->record('key.create', $rawId);
        $this->ctx->flash->add('success', "Access key \"{$rawId}\" created. Copy the secret now; it will not be shown again:");
        $this->ctx->flash->add('secret', $secret);
        $this->redirect($this->ctx->adminPath . '/keys');
    }

    public function update(): void
    {
        if (!$this->requireAuth()) {
            return;
        }
        $this->requirePost();

        $id = trim((string)$this->post('id', ''));
        $rawBuckets = (string)$this->post('allowed_buckets', '');
        $rawFileMax = (string)$this->post('file_max_size', '');
        $rawQuota = (string)$this->post('storage_quota', '');
        $rawObjects = (string)$this->post('max_objects', '');

        $model = $this->ctx->config->read();
        $errors = [];

        if ($id === '' || !isset($model['keys'][$id])) {
            $errors['_form'] = 'Access key not found.';
        }

        $allowed = $this->validateAllowedBuckets($rawBuckets, $errors);
        $fileMax = $this->numeric($rawFileMax, 'file_max_size', $errors);
        $quota = $this->numeric($rawQuota, 'storage_quota', $errors);
        $maxObjects = $this->numeric($rawObjects, 'max_objects', $errors);

        $back = $this->ctx->adminPath . '/keys?dialog=edit&id=' . rawurlencode($id);
        $old = $this->keyValues($id, $rawBuckets, $rawFileMax, $rawQuota, $rawObjects);

        if ($errors !== []) {
            $this->backWithErrors($back, $errors, $old);
            return;
        }

        try {
            $changes = $this->ctx->config->saveKey($id, [
                'allowed_buckets' => $allowed,
                'file_max_size' => $fileMax,
                'storage_quota' => $quota,
                'max_objects' => $maxObjects,
            ]);
        } catch (\InvalidArgumentException $e) {
            $this->backWithErrors($back, ['_form' => $e->getMessage()], $old);
            return;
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
            $this->ctx->flash->add('error', $e->getMessage());
            $this->redirect($this->ctx->adminPath . '/keys');
            return;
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

        try {
            $this->ctx->config->deleteKey($id);
        } catch (\InvalidArgumentException $e) {
            $this->ctx->flash->add('error', $e->getMessage());
            $this->redirect($this->ctx->adminPath . '/keys');
            return;
        }

        $this->ctx->record('key.delete', $id);
        $this->ctx->flash->add('success', "Access key \"{$id}\" deleted.");
        $this->redirect($this->ctx->adminPath . '/keys');
    }

    /**
     * @param array<string,string> $errors
     */
    private function validateAllowedBuckets(string $raw, array &$errors): string
    {
        $allowed = trim($raw);
        if ($allowed === '') {
            return '*';
        }

        if ($allowed === '*') {
            return '*';
        }

        $resolver = new PathResolver();
        foreach (explode(',', $allowed) as $bucket) {
            $bucket = trim($bucket);
            if ($bucket === '' || !$resolver->isValidBucketName($bucket)) {
                $errors['allowed_buckets'] = "Invalid bucket name: \"{$bucket}\".";
                break;
            }
        }

        return $allowed;
    }

    /**
     * @param array<string,string> $errors
     */
    private function numeric(string $raw, string $field, array &$errors): ?int
    {
        $value = trim($raw);
        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d+$/', $value) !== 1) {
            $errors[$field] = 'Use only digits.';
            return null;
        }

        return (int)$value;
    }

    /**
     * @return array<string,string>
     */
    private function keyValues(string $id, string $buckets, string $fileMax, string $quota, string $objects): array
    {
        return [
            'id' => $id,
            'allowed_buckets' => $buckets,
            'file_max_size' => $fileMax,
            'storage_quota' => $quota,
            'max_objects' => $objects,
        ];
    }

    private function generateSecret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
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
