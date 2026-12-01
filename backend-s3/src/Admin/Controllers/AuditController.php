<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Controllers;

final class AuditController extends Controller
{
    private const int PAGE_SIZE = 50;

    public function index(): void
    {
        if (!$this->requireAuth()) {
            return;
        }

        $action = $this->query('action', '') ?? '';
        $actor = $this->query('actor', '') ?? '';
        $page = max(1, (int)($this->query('page', '1') ?? '1'));
        $offset = ($page - 1) * self::PAGE_SIZE;

        $entries = $this->ctx->audit->page(self::PAGE_SIZE, $offset, $action, $actor);
        $total = $this->ctx->audit->count($action, $actor);
        $pages = max(1, (int)ceil($total / self::PAGE_SIZE));

        foreach ($entries as &$entry) {
            $meta = $entry['meta'] ?? null;
            if (is_string($meta) && $meta !== '') {
                $decoded = json_decode($meta, true);
                $entry['meta'] = is_array($decoded) ? $decoded : [];
            } else {
                $entry['meta'] = [];
            }
        }
        unset($entry);

        $this->render('audit.twig', [
            'active' => 'audit',
            'entries' => $entries,
            'actions' => $this->ctx->audit->distinctActions(),
            'filters' => ['action' => $action, 'actor' => $actor],
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ]);
    }
}
