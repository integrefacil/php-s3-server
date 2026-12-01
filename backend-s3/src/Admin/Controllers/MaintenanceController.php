<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Controllers;

use S3Gateway\Admin\Support\Bytes;
use S3Gateway\Config;
use S3Gateway\Storage\MultipartCleaner;

final class MaintenanceController extends Controller
{
    public function cleanup(): void
    {
        if (!$this->requireAuth()) {
            return;
        }
        $this->requirePost();

        $result = new MultipartCleaner($this->ctx->storage, Config::dataDir())
            ->cleanup(Config::multipartUploadTtl());

        $this->ctx->record('maintenance.multipart_cleanup', null, [
            'removed' => $result['removed'],
            'freed_bytes' => $result['freed_bytes'],
        ]);
        $this->ctx->flash->add(
            'success',
            "Multipart cleanup: removed {$result['removed']} upload(s), freed " . Bytes::format($result['freed_bytes']) . '.'
        );
        $this->redirect($this->ctx->adminPath . '/settings');
    }

    public function reconcile(): void
    {
        if (!$this->requireAuth()) {
            return;
        }
        $this->requirePost();

        $this->ctx->storage->getUsageStore()->rebuild();
        $this->ctx->record('maintenance.usage_reconcile');
        $this->ctx->flash->add('success', 'Usage counters rebuilt from the filesystem.');
        $this->redirect($this->ctx->adminPath . '/settings');
    }
}
