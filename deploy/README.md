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

## Shared hosting without a configurable document root

If the host only allows the repository root as the document root, copy
[`root.htaccess.example`](./root.htaccess.example) to `.htaccess` at the
repository root. It rewrites requests to `backend-s3/index.php` and denies
access to the panel, `data/`, `tmp/` and `config.ini`.

This fallback is less safe than a dedicated document root because a
misconfiguration can expose runtime files. Prefer a separate vhost.
