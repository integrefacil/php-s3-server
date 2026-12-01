# Backend Panel (control plane)

Administrative panel for the S3 gateway. This directory is intentionally a
placeholder for the first migration step: the data plane (`backend-s3/`) is
being modernized before the panel is scaffolded.

## Planned stack

- **Laravel 13** (PHP `~8.5.0`, same runtime as `backend-s3/`)
- **Inertia.js + React**
- **shadcn/ui** + Tailwind CSS
- **SQLite/MySQL only for panel data**: users, audit log, settings. Object
  metadata remains filesystem-only and is never stored in the panel database.

## Planned scope

- Authentication (password + 2FA), policies and audit log.
- Bucket and object browser backed by the gateway S3 API (server-side calls).
- Access key management (`allowed_buckets`, `file_max_size`, `storage_quota`,
  `max_objects`) in `config.ini`.
- Storage statistics from `data/.usage.json` (read-only: per-bucket bytes,
  objects and in-flight multipart parts) and abandoned multipart cleanup via
  the scheduler.
- Presigned URL generation.

## Integration boundary (to be decided)

The panel must not write objects directly to `DATA_DIR`. Object operations go
through the gateway S3 API so path canonicalization, atomic writes, ETags and
multipart layout stay in one place. Direct filesystem access is limited to:

- reading `config.ini` (atomic writes with `flock` + rename, mode `600`);
- read-only scans for statistics;
- invoking the multipart cleanup script.

## PHP version

Both backends are pinned to PHP 8.5:

```json
"require": { "php": "~8.5.0" },
"config": { "platform": { "php": "8.5.99" } }
```

PHP 8.6 is stable but Laravel 13 officially supports PHP 8.3–8.5 only. Revisit
8.6 when Laravel publishes support for it.
