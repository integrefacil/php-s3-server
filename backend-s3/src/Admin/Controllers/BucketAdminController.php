<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Controllers;

final class BucketAdminController extends Controller
{
    public function index(): void
    {
        if (!$this->requireAuth()) {
            return;
        }

        $usage = $this->ctx->storage->getUsageStore();
        $snapshot = $usage->snapshot();
        $rows = [];

        foreach ($this->ctx->storage->listBuckets() as $bucket) {
            $counters = $snapshot['buckets'][$bucket] ?? null;
            $rows[] = [
                'name' => $bucket,
                'bytes' => $counters['bytes'] ?? 0,
                'objects' => $counters['objects'] ?? 0,
                'pending_bytes' => $counters['pending_bytes'] ?? 0,
                'pending_parts' => $counters['pending_parts'] ?? 0,
            ];
        }

        $this->render('buckets/index.twig', [
            'active' => 'buckets',
            'buckets' => $rows,
        ]);
    }

    public function create(): void
    {
        if (!$this->requireAuth()) {
            return;
        }
        $this->requirePost();

        $bucket = trim((string)$this->post('bucket', ''));
        $errors = [];

        if ($bucket === '' || !$this->ctx->storage->getPathResolver()->isValidBucketName($bucket)) {
            $errors['bucket'] = 'Use 3-63 lowercase letters, numbers, dots or hyphens.';
        } elseif ($this->ctx->storage->bucketExists($bucket)) {
            $errors['bucket'] = 'A bucket with this name already exists.';
        } elseif (!$this->ctx->storage->createBucket($bucket)) {
            $errors['bucket'] = 'The bucket could not be created.';
        }

        if ($errors !== []) {
            $this->backWithErrors(
                $this->ctx->adminPath . '/buckets?dialog=create',
                $errors,
                ['bucket' => $bucket]
            );
            return;
        }

        $this->ctx->record('bucket.create', $bucket);
        $this->ctx->flash->add('success', "Bucket \"{$bucket}\" created.");
        $this->redirect($this->ctx->adminPath . '/buckets');
    }

    public function delete(): void
    {
        if (!$this->requireAuth()) {
            return;
        }
        $this->requirePost();

        $bucket = (string)$this->post('bucket', '');

        if (!$this->ctx->storage->deleteBucket($bucket)) {
            $this->ctx->flash->add('error', "Bucket \"{$bucket}\" is not empty or does not exist.");
            $this->redirect($this->ctx->adminPath . '/buckets');
            return;
        }

        $this->ctx->record('bucket.delete', $bucket);
        $this->ctx->flash->add('success', "Bucket \"{$bucket}\" deleted.");
        $this->redirect($this->ctx->adminPath . '/buckets');
    }
}
