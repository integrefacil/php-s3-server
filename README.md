# PHP S3 Compatible Gateway

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](https://opensource.org/licenses/MIT)
[![中文文档](https://img.shields.io/badge/%E4%B8%AD%E6%96%87-zh-red)](./README-zh.md)

A lightweight S3-compatible object storage server implemented in PHP, using local filesystem as storage backend.

## Features

- S3 Object API compatibility (PUT/GET/DELETE/HEAD)
- Bucket API: List/Create/Delete, HeadBucket and GetBucketLocation
- Batch DeleteObjects, including `Quiet` mode
- Multipart upload support (create/UploadPart/complete/abort)
- AWS Signature V4 authentication (SigV2 / Bearer Token deprecated)
- Payload integrity verification (`x-amz-content-sha256` and optional `Content-MD5`)
- Content-based ETags (MD5 of object content, consistent across PUT/HEAD/GET/List)
- Pure filesystem storage (no database required)
- Per-key upload size limits (integer KB), enforced while streaming
- Opt-in per-key storage/object quotas and free-space reserve (non-standard)
- Per-key bucket access control (enforced on List/Copy/Read/Write)
- ListObjects result caching for large buckets (invalidated on writes)
- CORS preflight with explicit allowed/exposed headers (works without .htaccess)
- PHP 8.5 baseline (typed constants, `#[\SensitiveParameter]`, `json_validate`,
  `array_any`, `#[\NoDiscard]`)

## Repository Layout

```
backend-s3/          S3 data plane and admin panel (PHP 8.5)
  src/               gateway (SigV4, storage, quotas)
  src/Admin/         control plane (Twig + Basecoat Luma + SQLite)
  assets/admin/      compiled panel CSS/JS (committed; no Node at runtime)
  admin-ui/          Tailwind/Basecoat build sources (dev only)
  admin.php          panel CLI: migrations, users, TOTP, audit purge
data/                Default object storage (outside backend-s3/, gitignored)
config.ini           Runtime configuration (outside the webroot, gitignored)
admin.sqlite         Panel state (outside the webroot, gitignored)
```

Everything runs on **PHP 8.5**. The panel is a module of the gateway, not a
second framework: it shares the runtime and calls `FileStorage`, `UsageStore`
and `Config` in process. Only admin state (users, sessions, audit, login
attempts, settings history) lives in SQLite; objects and usage counters remain
filesystem-only, so the S3 data plane still works with the panel disabled or
without `pdo_sqlite`.

## Design Document

See [design-v2.en.md](./design-v2.en.md) for the full design specification.

## Quick Start

1. **Upload to your web server**

PHP **8.5+** is required. Upload the contents of `backend-s3/` as the S3
webroot (or use the standalone release archive, which already contains the
gateway at its root). Do not expose `data/`, `config.ini`, `tmp/` or the
repository root through the web server.

2. **Configure**

Create `../config.ini` (parent directory of the project root; in this monorepo
that is the parent of the repository, set permission `600`). If a legacy
`.config.ini` exists in the project root, it is automatically migrated on first
run:
```ini
[general]
DATA_DIR=../data
APP_DEBUG=false

[keys.key1]
secret_key=your-secret-key1
allowed_buckets=bucket1,bucket2
file_max_size=10240

[keys.key2]
secret_key=your-secret-key2
allowed_buckets=bucket3

[keys.admin_key]
secret_key=admin-secret-key
```

3. **Start using**

Connect using any S3-compatible client:

```python
import boto3

s3 = boto3.client(
    's3',
    endpoint_url='https://your-domain.com',
    aws_access_key_id='key1',
    aws_secret_access_key='your-secret-key1',
    region_name='us-east-1',  # Can be any value
    verify=True
)

# Upload file
s3.upload_file('local.txt', 'bucket', 'remote.txt')

# Download file
s3.download_file('bucket', 'remote.txt', 'local.txt')
```

## Deployment Topologies

Recommended: the same code and document root, but two hostnames.

```
s3.example.com     -> docroot: backend-s3/
admin.example.com  -> docroot: backend-s3/   + ADMIN_HOST=admin.example.com
```

The panel lives at `/admin` on both. Pinning `ADMIN_HOST` in production is what
isolates the panel origin from objects served by the bucket API (a stored HTML
object must never run on the admin origin). During development, leave
`ADMIN_HOST` empty to accept any host.

Never point a document root at the repository root: `data/`, `config.ini`,
`admin.sqlite`, `tmp/` and `error_log` must stay outside the webroot. If your
host does not allow changing the document root, publish the contents of
`backend-s3/` as the S3 webroot instead (the standalone release archive already
has this layout). Ready-to-adapt Apache, nginx and shared-hosting examples are
in [`deploy/`](./deploy/README.md).

## Configuration

The configuration is stored in `../config.ini` (INI format), located in the
parent directory of the project root to avoid web exposure. Set file permission
`600`.

Runtime locations can be overridden without editing the project:

| Environment variable | Overrides |
|---|---|
| `S3_PROJECT_ROOT` | Project root used for relative paths |
| `S3_CONFIG_FILE` | Absolute path to `config.ini` |
| `S3_DATA_DIR` | Object storage directory |
| `S3_TMP_DIR` | Listing cache directory |
| `S3_LOG_FILE` | Error log file |
| `S3_ADMIN_DB` | Admin panel SQLite file |

The `S3_*` variables take precedence over the equivalent INI keys. This is
useful for shared hosting, containers and the E2E test suite, which never
touches the real `config.ini`.

**General (`[general]`)**

| Variable | Description | Default |
|----------|-------------|---------|
| `DATA_DIR` | Data storage directory | `<project-root>/data` (`../data` in the example) |
| `APP_DEBUG` | Application debug mode | `false` |
| `MAX_KEYS` | Max objects returned per listing | `100000` |
| `MAX_TIMESTAMP_SKEW` | Max auth timestamp skew (seconds) | `300` |
| `MAX_UPLOAD_SIZE` | Single-request/part size limit (KB) | `8192` (8MB) |
| `MAX_OBJECT_SIZE` | Whole-object limit, multipart included (KB; `0` = no limit) | `0` |
| `STORAGE_QUOTA` | Default per-key storage quota (KB; `0` = no limit) | `0` |
| `MAX_OBJECTS` | Default per-key object/inode cap (`0` = no limit) | `0` |
| `MIN_FREE_SPACE` | Free disk space that must remain on `DATA_DIR` (KB; `0` = off) | `0` |
| `MULTIPART_UPLOAD_TTL` | Multipart residual timeout (seconds) | `86400` |
| `LIST_BUCKETS_CACHE_TIMEOUT` | ListObjects cache TTL (seconds) | `60` |
| `TRUST_PROXY_HEADERS` | Trust X-Forwarded-* headers | `false` |
| `LOG_FILE` | Error log file (default: project parent dir) | `../error_log` |
| `TMP_DIR` | Listing cache dir (default: project parent dir) | `../tmp` |
| `ADMIN_ENABLED` | Serve the `/admin` panel | `false` |
| `ADMIN_PATH` | Panel URL prefix (reserved; shadows a bucket of the same name) | `/admin` |
| `ADMIN_HOST` | Host allowed to serve the panel; empty = any host | empty |
| `ADMIN_UPLOAD_KEY` | Access key that owns panel uploads; empty = uploads disabled | empty |
| `S3_PUBLIC_HOST` | Public S3 host used in presigned links when the panel runs on another host | empty |
| `ADMIN_DB` | SQLite file for panel state (default: runtime root) | `../admin.sqlite` |

Do not put `DATA_DIR` in the same directory as the gateway files. It is recommended to put it in a parent directory to avoid exposing the storage directory. The log and cache directories also default to the parent directory for the same reason.

### Access Keys Configuration

Access keys are configured with the `keys.{access_key_id}` section format:

```ini
[keys.my_access_key]
secret_key=your-secret-key
allowed_buckets=bucket1,bucket2
file_max_size=10240
```

| Field | Required | Description |
|-------|----------|-------------|
| `secret_key` | Yes | The secret key for authentication |
| `allowed_buckets` | No | Comma-separated list of buckets, or `*` for all (default: `*`) |
| `file_max_size` | No | Max **object** size in KB, unset means no limit |
| `storage_quota` | No | Per-key total bytes in KB; overrides `STORAGE_QUOTA`; `0` = unlimited |
| `max_objects` | No | Per-key object cap; overrides `MAX_OBJECTS`; `0` = unlimited |

An omitted per-key limit inherits the global default; an explicit `0` means
unlimited for that key.

### Admin panel

The panel is an optional module of the gateway. It is disabled by default and
does not change S3 behaviour when `ADMIN_ENABLED=false` (a bucket literally
named `admin` keeps working).

Requirements and setup:

1. PHP `pdo_sqlite` (the gateway itself does not need it).
2. Enable it and choose who owns panel uploads:
   ```ini
   [general]
   ADMIN_ENABLED="true"
   ADMIN_PATH=/admin
   ADMIN_HOST=             # empty in dev; set admin.example.com in production
   ADMIN_UPLOAD_KEY=tenant-a
   ```
3. Create the first user (there is no remote bootstrap screen on purpose):
   ```bash
   php backend-s3/admin.php migrate
   php backend-s3/admin.php user:create admin
   ```
4. Build the assets once (they are committed too):
   ```bash
   cd backend-s3
   npm ci && npm run build:admin
   ```

The UI is Basecoat 1.3 (Luma) themed with the shadcn preset `b6tOz1yIk`:
olive palette, Inter (self-hosted variable font) and the default `0.625rem`
radius. The layout follows the shadcn `dashboard-01` block (inset sidebar,
KPI cards with gradient, SVG area chart, audit table) ported to Twig and
Basecoat because `dashboard-01` itself is React-only. Content is capped at
`max-w-7xl` and rendered as a page with its own header. Login and TOTP use a
split card with a self-hosted illustration panel. Compiled assets live in
`assets/admin/` and are served by PHP, so the panel needs no Node at runtime.

Features: dashboard (KPI cards, per-bucket SVG chart, filterable audit
table), bucket create/delete, object browse/download/delete, upload attributed to
`ADMIN_UPLOAD_KEY` (respecting that key's quota, `file_max_size`,
`MAX_OBJECT_SIZE` and `MIN_FREE_SPACE`), access-key CRUD and rotation, global
settings (limits, admin host, upload key, error log), multipart cleanup,
usage reconciliation, audit log and optional TOTP.

Every CRUD list is a Basecoat table. Create/edit forms open in Basecoat Dialog
modals; destructive actions use the shadcn-style Alert Dialog (Cancel plus a
destructive button, no typed confirmation and no Escape/backdrop dismissal).
Listing mode and the audit action filter use the Basecoat Combobox, and row
actions use the Dropdown Menu. Forms validate reactively and render errors
below the field (`data-invalid`, `aria-invalid`, `role="alert"`), including
field-level errors returned by the server after a redirect.

Security notes:

- Credentials are Argon2id hashes. Sessions live in SQLite, are revocable by
  disabling the user or resetting the password, and use a `__Host-` cookie over
  HTTPS.
- Every mutation is POST + CSRF, rate limited, and written to the audit table.
- Panel downloads are always `Content-Disposition: attachment` with
  `application/octet-stream`, so a stored HTML object cannot execute on the
  panel origin.
- `config.ini` writes are atomic (temp + rename), validated, locked with
  `flock`, backed up to `config.ini.bak-*` and mode `0600`. Comments in the INI
  are regenerated on save.
- Set `ADMIN_HOST` in production. Without it the panel shares the gateway
  origin, and an object uploaded by any client could run JavaScript in the same
  origin as the panel.
- The panel also exposes a 2FA CLI: `totp:enable`, `totp:confirm`,
  `totp:disable`. `audit:purge` enforces retention.

### Storage limits (non-standard extensions)

These controls do **not** exist in AWS S3 or Cloudflare R2. S3/R2 have no
per-bucket or per-key storage cap: capacity is controlled by billing/account
limits, and disk/inode exhaustion is invisible to the client. Code or tooling
that depends on `QuotaExceeded`, `InsufficientStorage`, `storage_quota` or
`max_objects` will not behave the same against another S3 endpoint.

```ini
[general]
# 1 GB of stored bytes (objects + in-flight multipart parts), 0 = unlimited
STORAGE_QUOTA=1048576
# 50k objects/inodes, 0 = unlimited
MAX_OBJECTS=50000
# Keep at least 1 GB free on the DATA_DIR filesystem, 0 = off
MIN_FREE_SPACE=1048576
# Whole-object cap (multipart included), 0 = unlimited
MAX_OBJECT_SIZE=0

[keys.tenant-a]
secret_key=...
allowed_buckets=tenant-a
# Optional per-key overrides (KB / object count)
storage_quota=524288
max_objects=25000
```

How they are enforced:

- **Per-key, not per-bucket.** A key's usage is the sum of the buckets listed
  in `allowed_buckets` (`*` means every bucket). Keys that share a bucket share
  the same usage; give each tenant its own buckets if you need isolation.
- **In-flight multipart counts.** Uploaded parts consume quota and inode slots
  until the upload is completed, aborted or expired by
  `cleanup_multipart.php`.
- **Quotas are soft under concurrency.** Each request is checked against the
  current usage, but simultaneous requests can briefly overshoot by up to
  `concurrency × MAX_UPLOAD_SIZE`.
- **Counters live in `data/.usage.json`** and are updated atomically under a
  lock. The file is rebuilt automatically when missing/corrupt; run
  `php backend-s3/reconcile_usage.php` after a crash or restore to repair drift.
- **`MAX_OBJECTS` is a logical inode cap**, not the filesystem's free-inode
  count (PHP does not expose `statvfs`). Directories and temporary files also
  use inodes, so leave headroom and monitor `df -i` externally.
- **`MIN_FREE_SPACE`** checks the filesystem before and during writes. It is
  disabled by default; 1 GB (`1048576`) is a sensible production value.

Error responses:

| Code | HTTP | Meaning |
|---|---|---|
| `QuotaExceeded` | 403 | Per-key byte or object quota exhausted |
| `InsufficientStorage` | 507 | `MIN_FREE_SPACE` reserve would be crossed |

> **Behavior change (multipart):** before these limits existed, `MAX_UPLOAD_SIZE`
> was also applied to the assembled object, so multipart uploads could not
> exceed it. Now `MAX_UPLOAD_SIZE` only bounds a single request/part; use
> `MAX_OBJECT_SIZE` (or `file_max_size`) to cap the whole object. At the same
> time, `file_max_size` is now checked against the **total** object at
> `CompleteMultipartUpload`, not per part.

## Supported Operations

- Bucket: List, Create, Delete, Head (HeadBucket), GetLocation
- Object: Put, Get, Head, Delete, Copy, List, DeleteObjects (batch)
- Multipart: Create, UploadPart, Complete, Abort, ListParts

`DeleteObjects` supports S3 `Quiet` mode: when `<Quiet>true</Quiet>` is sent,
only errors are returned. `Content-MD5` is validated on PUT and UploadPart
when the client sends it.

## Storage

Objects are stored at: `{DATA_DIR}/{bucket}/{key}`. The default is
`<project-root>/data`; production deployments usually set `DATA_DIR=../data`
(outside the webroot).

## Maintenance

Run `php backend-s3/cleanup_multipart.php` periodically (e.g. via crontab) to
clean up abandoned multipart upload remnants:

```
0 3 * * * /usr/bin/php /path/to/simple-php-s3-server/backend-s3/cleanup_multipart.php
```

The script resolves the same `config.ini` and `S3_*` overrides as the gateway.
The panel exposes the same operation under Settings → Run cleanup.

If you enable quotas, also rebuild the usage counters after a crash, a restore
or a manual change to `data/`:

```bash
php backend-s3/reconcile_usage.php           # rebuild and print totals
php backend-s3/reconcile_usage.php --check   # print the stored counters only
```

## Known Limitations

### Keys with `..`, `//` or `./` segments are rejected

Keys whose canonical filesystem form would collide with another key (`a//b`,
`a/./b`, `a/../b` → `a/b`) are rejected with `InvalidRequest` (400) instead of
being silently merged (which would overwrite data). A `+` in a key is a literal
character (S3 semantics); encode a real plus as `%2B`.

### ETags are content digests

ETags are the MD5 of the object content, computed on demand from disk, and are
**the same value across every endpoint** (PUT, Copy, HEAD, GET, ListObjects and
multipart `CompleteMultipartUpload`). The AWS composite multipart form
(`md5(md5(part1)..md5(partN))-N`) is intentionally **not** emitted: it would
require persisting per-object metadata, which the filesystem-only design avoids.
Tools that verify the AWS composite multipart ETag (e.g. rclone/s3cmd/s5cmd)
should disable that check for this gateway.

Since the ETag is recomputed from disk, it stays correct even for files written
outside the API — at the cost of a full read of the object on HEAD/GET/Range
requests and on ListObjects/ListParts cache misses.

### aws-chunked chunk signatures are not verified

`aws-chunked` framing (`STREAMING-AWS4-HMAC-SHA256-PAYLOAD`) is decoded but the
per-chunk signatures and trailers (`x-amz-checksum-*`) are not cryptographically
verified. The decoded length is bounded by the upload limit and validated
against `x-amz-decoded-content-length` (and `Content-Length` for plain bodies),
so a truncated or malformed body is rejected with `IncompleteBody` (400) instead
of being silently stored. Requests using `STREAMING-UNSIGNED-PAYLOAD-TRAILER`
are also accepted (trailers ignored).

### MinIO Client Not Supported

This gateway does **not** support MinIO client of Python. It inserts line breaks (`\n`) in the `Authorization` header, which violates HTTP specifications:

```
Authorization: AWS4-HMAC-SHA256 Credential=key/date/\n /s3/aws4_request, ...
```

This causes Apache to fail parsing the request. LiteSpeed handles this correctly. Nginx has not been tested.

Please use AWS CLI, boto3, or other standard S3 clients instead.

### PHP 8.6 is experimental

Production targets PHP 8.5. PHP 8.6 (released on 2026-11-19) is stable and the
PHPUnit/PHPStan/Rector suite runs on it through an experimental CI job, but the
composer platform pin stays on `8.5.99` until the next planned runtime bump.
There is no framework with its own PHP support matrix in the runtime path, so
the 8.6 upgrade is only a matter of scheduling.

## Development

Requirements: PHP 8.5, Composer 2, Node 22 (only to rebuild panel assets), and
Python 3 with `boto3` for the S3 E2E suite.

```bash
cd backend-s3
composer install
composer test             # PHPUnit 13 (gateway + admin)
composer analyse          # PHPStan (level 5)
composer rector           # Rector dry-run (PHP 8.5 set)
composer check            # test + analyse + rector
composer test:e2e         # boto3 E2E against the PHP built-in server
composer test:e2e:admin   # HTTP E2E for the admin panel
npm ci && npm run build:admin   # rebuild assets/admin/*
php admin.php user:create admin # provision a panel user
```

`composer.json` pins `"php": "~8.5.0"` and `config.platform.php` to `8.5.99`,
so dependency resolution matches the shared runtime.

## License

MIT
