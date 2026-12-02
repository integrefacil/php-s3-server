<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Support;

use S3Gateway\Admin\Database\SqliteSessionHandler;
use S3Gateway\Admin\Database\UserRepository;
use S3Gateway\Admin\Security\AdminAuth;
use S3Gateway\Admin\Security\AuditLog;
use S3Gateway\Admin\Security\Csrf;
use S3Gateway\Admin\Security\RateLimiter;
use S3Gateway\Admin\Security\SessionStore;
use S3Gateway\Http\Request;
use S3Gateway\Http\Response;
use S3Gateway\Storage\FileStorage;

/**
 * Request-scoped services shared by the admin controllers.
 */
final readonly class AdminContext
{
    public function __construct(
        public Request $request,
        public Response $response,
        public \PDO $pdo,
        public SessionStore $session,
        public View $view,
        public AdminAuth $auth,
        public Csrf $csrf,
        public AuditLog $audit,
        public RateLimiter $rateLimiter,
        public ConfigEditor $config,
        public FileStorage $storage,
        public SqliteSessionHandler $sessions,
        public UserRepository $users,
        public Flash $flash,
        public FormState $formState,
        public string $adminPath,
        public bool $secure,
    ) {
    }

    /**
     * @return array<string,mixed>|null
     */
    public function user(): ?array
    {
        return $this->auth->user();
    }

    public function username(): ?string
    {
        return $this->auth->username();
    }

    /**
     * @param array<string,mixed> $meta
     */
    public function record(string $action, ?string $target = null, array $meta = []): void
    {
        $this->audit->record(
            $this->username(),
            $action,
            $target,
            $meta,
            (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            (string)($_SERVER['HTTP_USER_AGENT'] ?? '')
        );
    }
}
