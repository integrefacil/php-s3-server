<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Controllers;

use S3Gateway\Admin\HttpError;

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

        $bucket = (string)$this->post('bucket', '');

        if (!$this->ctx->storage->createBucket($bucket)) {
            throw new HttpError(422, 'Invalid bucket name, or the bucket already exists.');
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
        $confirmation = (string)$this->post('confirm', '');

        if ($confirmation !== $bucket) {
            throw new HttpError(422, 'Type the bucket name exactly to confirm deletion.');
        }

        if (!$this->ctx->storage->deleteBucket($bucket)) {
            throw new HttpError(409, "Bucket \"{$bucket}\" is not empty or does not exist.");
        }

        $this->ctx->record('bucket.delete', $bucket);
        $this->ctx->flash->add('success', "Bucket \"{$bucket}\" deleted.");
        $this->redirect($this->ctx->adminPath . '/buckets');
    }
}
