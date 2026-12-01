# Deployment examples

The recommended layout uses two document roots:

```
s3.example.com     -> /path/to/php-s3-server/backend-s3
admin.example.com  -> /path/to/php-s3-server/backend-panel/public
```

`data/`, `config.ini`, `tmp/` and `error_log` must stay outside both document
roots. The defaults already do this when the repository root is the project
root:

```
php-s3-server/          <- repository root (never a document root)
  backend-s3/           <- S3 document root
  backend-panel/        <- panel application (public/ is its document root)
  data/                 <- default object storage
../config.ini           <- runtime config (parent of the repository)
../tmp/                 <- listing cache
../error_log            <- error log
```

## Apache

Use [`apache-gateway.conf.example`](./apache-gateway.conf.example) as a starting
point. `AllowOverride All` is required because the gateway ships its own
`backend-s3/.htaccess` (Authorization forwarding and front-controller rewrite).

## nginx

Use [`nginx-gateway.conf.example`](./nginx-gateway.conf.example). The S3 gateway
emits CORS headers itself, so no nginx CORS configuration is needed. Make sure
`client_max_body_size` is at least `MAX_UPLOAD_SIZE` (or the per-key
`file_max_size`).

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

- Rebuild the counters after a crash or restore:

  ```bash
  php backend-s3/reconcile_usage.php
  ```

- Keep the multipart cleanup running; abandoned parts count against quota and
  inodes until their TTL expires:

  ```bash
  0 3 * * * /usr/bin/php /path/to/php-s3-server/backend-s3/cleanup_multipart.php
  ```

## Shared hosting without a configurable document root

If the host only allows the repository root as the document root, copy
[`root.htaccess.example`](./root.htaccess.example) to `.htaccess` at the
repository root. It rewrites requests to `backend-s3/index.php` and denies
access to the panel, `data/`, `tmp/` and `config.ini`.

This fallback is less safe than a dedicated document root because a
misconfiguration can expose runtime files. Prefer a separate vhost.
