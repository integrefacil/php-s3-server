# Deployment examples

The recommended layout uses one document root and two hostnames:

```
s3.example.com     -> /path/to/php-s3-server/backend-s3
admin.example.com  -> /path/to/php-s3-server/backend-s3   (ADMIN_HOST=admin.example.com)
```

The panel lives at `/admin` on both. Pinning `ADMIN_HOST` is what keeps objects
served by the S3 API on a different origin than the panel session cookie.

`data/`, `config.ini`, `admin.sqlite`, `tmp/` and `error_log` must stay outside
the document root. The defaults already do this when the repository root is the
project root:

```
php-s3-server/          <- repository root (never a document root)
  .s3-monorepo          <- layout marker (not present in release archives)
  backend-s3/           <- document root (gateway + panel)
  data/                 <- default object storage
../config.ini           <- runtime config (parent of the repository)
../config.ini.bak-*     <- automatic backups written by the panel
../admin.sqlite         <- panel state (users, sessions, audit)
../tmp/                 <- listing cache
../error_log            <- error log
```

## Apache

Use [`apache-gateway.conf.example`](./apache-gateway.conf.example) as a starting
point. `AllowOverride All` is required because the gateway ships its own
`backend-s3/.htaccess` (Authorization forwarding and front-controller rewrite).

To isolate the panel origin, add a second vhost with the same `DocumentRoot`
and `ServerName admin.example.com`, then set `ADMIN_HOST=admin.example.com`.

## nginx

Use [`nginx-gateway.conf.example`](./nginx-gateway.conf.example). The S3 gateway
emits CORS headers itself, so no nginx CORS configuration is needed. Make sure
`client_max_body_size` is at least `MAX_UPLOAD_SIZE` (or the per-key
`file_max_size`).

The example denies direct access to source files (`.twig`, `.sql`, `src/`,
`tests/`, `vendor/`, `admin-ui/`) and to the CLI scripts. Keep those rules:
PHP-FPM would otherwise execute `admin.php`/`cleanup_multipart.php` over HTTP,
and `try_files` would serve Twig templates as plain text.

## Admin panel

1. `pdo_sqlite` must be enabled in PHP.
2. Set `ADMIN_ENABLED="true"`, `ADMIN_HOST` and `ADMIN_UPLOAD_KEY` in
   `config.ini`.
3. Provision the first user once:

   ```bash
   php /path/to/php-s3-server/backend-s3/admin.php migrate
   php /path/to/php-s3-server/backend-s3/admin.php user:create admin
   ```

4. Permissions: the web server user needs to read/write `../config.ini`
   (`0600`, owned by the PHP user), `../admin.sqlite` and its `-wal`/`-shm`
   siblings (`0600`), and `data/`.

Backups:

```bash
sqlite3 ../admin.sqlite ".backup '/backup/admin.sqlite'"
# or, without the sqlite3 CLI:
php -r '$p=new PDO("sqlite:../admin.sqlite");$p->exec("VACUUM INTO \"/backup/admin.sqlite\"");'
```

## Capacity and quotas

The gateway can enforce storage limits that S3/R2 do not provide (see the
"Storage limits" section of the root README):

- Set `MIN_FREE_SPACE` (KB) to keep a reserve on the `data/` filesystem. The
  default is `0` (off); `1048576` (1 GB) is a safe production value.
- Set `STORAGE_QUOTA` / `MAX_OBJECTS` globally, or `storage_quota` /
  `max_objects` per access key. `0` means unlimited.
- The counters live in `data/.usage.json`; the web server user must be able to
  write it and `data/.usage.lock`.
- `MAX_OBJECTS` is a logical object/inode cap. It does not know the filesystem's
  free inode count, so monitor the volume externally:

  ```bash
  df -h /path/to/data
  df -i /path/to/data
  ```

- Rebuild the counters after a crash or restore (CLI or Settings → Rebuild
  counters):

  ```bash
  php backend-s3/reconcile_usage.php
  ```

- Keep the multipart cleanup running; abandoned parts count against quota and
  inodes until their TTL expires:

  ```bash
  0 3 * * * /usr/bin/php /path/to/php-s3-server/backend-s3/cleanup_multipart.php
  ```

- Panel audit rows are kept for 180 days. Purge them explicitly if you need a
  different window:

  ```bash
  php backend-s3/admin.php audit:purge 90
  ```

## Shared hosting without a configurable document root

If the host only allows the repository root as the document root, copy
[`root.htaccess.example`](./root.htaccess.example) to `.htaccess` at the
repository root. It rewrites requests to `backend-s3/index.php` and denies
access to `data/`, `tmp/`, `config.ini`, `config.ini.bak-*` and `admin.sqlite`.

This fallback is less safe than a dedicated document root because a
misconfiguration can expose runtime files. Prefer a separate vhost.
