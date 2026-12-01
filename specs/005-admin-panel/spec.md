# Feature Spec: Admin Panel as an In-Process Module

- **Slug:** `005-admin-panel`
- **Status:** Implemented
- **Supersedes:** the Laravel `backend-panel/` decision recorded in spec 003.

## Problem Statement

Managing buckets, objects, access keys and gateway limits required SSH access
and manual edits to `config.ini`. The previous plan scaffolded a separate
Laravel 13 + Inertia + React control plane, which duplicates the runtime,
adds a database/ORM/queue stack and a second deployable for what is, in
practice, a small set of forms over files the gateway already reads.

## Goals

- Provide a browser UI for the gateway without adding a second backend.
- Reuse `FileStorage`, `UsageStore`, `QuotaGuard`, `DiskGuard` and `Config`
  in process, so storage rules and accounting are not re-implemented.
- Keep the S3 data plane free of new runtime dependencies: the gateway must
  work with the panel disabled and without `pdo_sqlite`.
- Use modern PHP (8.5) and a strict security posture for an admin surface.
- Use the shadcn/ui design language without React and without CDN at runtime.

## Non-Goals

- A multi-tenant SaaS control plane.
- Storing object metadata in a database.
- Replacing the S3 API for object operations (the panel calls storage
  in process, but the S3 contract is unchanged).
- Editing `ADMIN_ENABLED` / `ADMIN_PATH` from the UI (lockout prevention).

## Functional Requirements

1. **Enablement.** `ADMIN_ENABLED` defaults to `false`; when false, `/admin`
   keeps its normal S3 meaning (a bucket named `admin` is still reachable).
   `ADMIN_PATH` is configurable and reserved when enabled.
2. **Provisioning.** No remote bootstrap. Users are created with
   `php admin.php user:create`; an unprovisioned panel returns `503` with the
   CLI instruction.
3. **Authentication.** Argon2id passwords, optional TOTP, revocable sessions,
   idle (30 min) and absolute (12 h) timeouts.
4. **Dashboard.** Bytes, objects, in-flight multipart, disk free, effective
   limits, recent audit, error-log tail and configuration warnings.
5. **Buckets.** List with counters, create, delete (name confirmation,
   bucket must be empty), browse objects with prefix/delimiter/continuation.
6. **Objects.** Download (`attachment`, `application/octet-stream`), delete
   with confirmation, presigned link, upload.
7. **Uploads.** Attributed to `ADMIN_UPLOAD_KEY`; enforce that key's
   `file_max_size`, `storage_quota`, `max_objects` and the global
   `MAX_UPLOAD_SIZE`, `MAX_OBJECT_SIZE`, `MIN_FREE_SPACE`. Empty
   `ADMIN_UPLOAD_KEY` disables uploads.
8. **Access keys.** Create (secret shown once), update limits and allowed
   buckets, rotate secret, delete with confirmation.
9. **Settings.** Global limits, `ADMIN_HOST`, `ADMIN_UPLOAD_KEY`,
   `S3_PUBLIC_HOST`, `APP_DEBUG`, `TRUST_PROXY_HEADERS`; atomic
   `config.ini` writes with validation and backups.
10. **Maintenance.** Multipart cleanup and usage reconciliation.
11. **Audit.** Every mutation, login, failure and maintenance action is
    recorded with actor, target, IP, user agent and metadata.
12. **Host isolation.** When `ADMIN_HOST` is set, requests for another host
    return `404`.

## Security Requirements

- Session cookie `__Host-s3admin` over HTTPS (`s3admin` on plain HTTP),
  `HttpOnly`, `SameSite=Strict`, `Path=/`; regenerated on login.
- CSRF token on every mutation; mutations are POST-only.
- Login throttling keyed by IP and username.
- Strict CSP (`script-src 'self'`, no inline scripts or styles), `nosniff`,
  `frame-ancestors 'none'`, `no-store` on authenticated pages.
- Panel responses never inherit the gateway CORS headers.
- `config.ini` writes: `flock`, validation, temp + `rename`, `0600`,
  timestamped backup, re-parse before commit.
- Admin SQLite file outside the docroot with `0600`.
- Object downloads cannot render as HTML on the panel origin.
- Provisioning and TOTP are CLI-only.

## Non-Standard Notes

The panel itself and its `ADMIN_*`/`S3_PUBLIC_HOST` settings do not exist in
AWS S3 or Cloudflare R2. Quota semantics referenced by panel uploads are the
project's own extensions (see spec 004).

## Acceptance Criteria

- `composer check` green (PHPUnit, PHPStan, Rector).
- `python3 backend-s3/tests/e2e/admin_test.py` green.
- `python3 backend-s3/tests/e2e/full_test.py` green (no S3 regression).
- `php admin.php help` documents the CLI.
- No `backend-panel/` directory; the `.s3-monorepo` marker preserves runtime
  paths in the monorepo and the standalone release layout.
- README (en/zh), design v2 (en/zh), deploy examples and the constitution
  describe the in-process panel and the `pdo_sqlite` requirement.
