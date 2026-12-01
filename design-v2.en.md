# Design Document v2

## 1. Core Objective

Implement a lightweight, S3-compatible API gateway based on the local filesystem (PHP 8.5+). Focus on core S3 operations, using folders as buckets and files as objects, without introducing a database or independent metadata storage.

### 1.1 Repository layout

- `backend-s3/` — data plane (the gateway) plus the optional admin panel under `src/Admin/`.
- `admin-ui/` and `assets/admin/` — panel build sources and committed compiled assets.
- `admin.php` — panel CLI (migrations, users, TOTP, audit purge).

The panel is a module, not a second framework: it runs on the same PHP 8.5 process and calls `FileStorage`, `UsageStore` and `Config` directly. Its own state (users, sessions, audit, login attempts, settings history) lives in SQLite; objects and usage counters stay filesystem-only, so the S3 data plane works with the panel disabled or without `pdo_sqlite`.

Runtime files stay outside the S3 webroot: `data/` defaults to the project root, while `config.ini`, `admin.sqlite`, `tmp/` and `error_log` default to the project parent. The `S3_PROJECT_ROOT`, `S3_CONFIG_FILE`, `S3_DATA_DIR`, `S3_TMP_DIR`, `S3_LOG_FILE` and `S3_ADMIN_DB` environment variables override these locations.

## 2. Design Principles

- **Minimalism**: Explicitly excludes ACL, Versioning, Object Lock, Lifecycle, Server-Side Encryption, cross-region replication, and other non-core capabilities.
- **Filesystem as source of truth**: All metadata (size / mtime / mime / etag) is read in real time from the filesystem, with no independent metadata storage.
- **Error boundary convergence**: External responses return fixed S3 error codes and short messages; internal details are written only to logs.
- **Backward compatibility**: Does not break the existing data directory structure or configuration file format.
- **Modern PHP**: Uses PHP 8.5+, `declare(strict_types=1)`, typed constants, readonly dependencies, `#[\SensitiveParameter]`, `json_validate()`, `array_any()` and selective `#[\NoDiscard]`. PHPStan and Rector run in CI.

## 3. Architecture Overview

Request lifecycle (single entry point):

```
HTTP Request
   |
   v
Entry script  -- set error handling / timezone (UTC) / load dependencies
   |
   v
Routing dispatch
   |
   |- 1. OPTIONS preflight -> 200 directly (allow cross-origin for all hosts)
   |- 2. Early request size check  (reject oversized requests based on Content-Length header)
   |- 3. Authentication             (returns accessKeyId)
   |- 4. Per-key quota validation   (takes the larger of header and body length)
   |- 5. Dispatch -> route to controller by method / bucket / key / query params
                |
                v
      Bucket / Object / Multipart controller
                |
                v
      File storage layer (path resolution + metadata reading)
                |
                v
      Local filesystem (data/)
```

Exception handling is unified in the routing layer: business exceptions are converted to the corresponding HTTP status code and XML error body; parameter validation exceptions are converted to `InvalidRequest`; other unexpected exceptions are converted to `InternalError` (500), with full stack traces recorded in logs.

## 4. Supported S3 Operations

### 4.1 Bucket

| Operation | Method | Path | Description |
| --- | --- | --- | --- |
| ListBuckets | GET | `/` | Lists all valid bucket subdirectories under the data directory |
| CreateBucket | PUT | `/{bucket}` | Creates a directory; returns `BucketAlreadyExists` (409) if it exists |
| DeleteBucket | DELETE | `/{bucket}` | Only empty buckets can be deleted (.multipart remnants are auto-cleaned); check and delete are non-atomic, concurrent races allowed |
| HeadBucket | HEAD | `/{bucket}` | 200 when the bucket exists, 404 otherwise; empty body |
| GetBucketLocation | GET | `/{bucket}?location` | Returns an empty `LocationConstraint` (us-east-1 semantics) |
| ListObjects (V1) | GET | `/{bucket}` | Supports `prefix` / `marker` / `max-keys` / `delimiter` / `encoding-type` |
| ListObjectsV2 | GET | `/{bucket}?list-type=2` | Supports `prefix` / `continuation-token` / `start-after` / `fetch-owner` / `delimiter` / `encoding-type` |

> The `max-keys` upper bound is controlled by the `MAX_KEYS` config (default 100000); `continuation-token` uses URL-safe base64(`lastKey`) encoding.

> **Result caching**: To alleviate disk pressure from full scans of large buckets, the complete scan result is cached at `{TMP_DIR}/listbuckets/{bucket}.json`. The format is a JSON array where each element is a `[key, size, mtime, etag]` tuple (compact storage, avoiding field name redundancy). If the cache file exists and its age (judged by file mtime) is less than `LIST_BUCKETS_CACHE_TIMEOUT` (default 60 seconds), it is loaded directly and prefix filtering, delimiter grouping, and pagination are performed in memory; otherwise the filesystem is rescanned and the cache updated. Requests with pagination parameters (marker / continuation-token / max-keys / delimiter / prefix) also use the cache, reusing the same complete scan result. API writes (PUT/DELETE/COPY/multipart completion) invalidate the cache immediately; staleness within the TTL only remains possible for out-of-band filesystem writes.

> **Known limitation**: On a cache miss, the entire bucket directory is still recursively scanned, sorted, and paginated. Future optimizations based on pure filesystem characteristics: when prefix matches a real subdirectory, scan only that subdirectory (directory convergence); when using a delimiter, scan only up to that level (early truncation); use directory entry lexicographic order for in-directory binary search of the marker.

### 4.2 Object

| Operation | Method | Path | Description |
| --- | --- | --- | --- |
| PutObject | PUT | `/{bucket}/{key}` | Body streamed to disk with the size budget enforced while streaming; files exceeding `MAX_UPLOAD_SIZE` must use Multipart; optional `Content-MD5` is validated before commit |
| CopyObject | PUT | `/{bucket}/{key}` | Triggered via `X-Amz-Copy-Source` header, server-side copy |
| GetObject | GET | `/{bucket}/{key}` | Supports `Range: bytes=` single-range requests (206) |
| HeadObject | HEAD | `/{bucket}/{key}` | Returns size/content-type/etag/last-modified/accept-ranges |
| DeleteObject | DELETE | `/{bucket}/{key}` | Cleans up empty directories after deletion |
| DeleteObjects | POST | `/{bucket}?delete` | Batch delete, up to 1000 keys per request, XML request/response; supports `Quiet` mode |

### 4.3 Multipart Upload

| Operation | Method | Path | Description |
| --- | --- | --- | --- |
| CreateMultipartUpload | POST | `/{bucket}/{key}?uploads` | Returns a 32-bit hex `uploadId` |
| UploadPart | PUT | `/{bucket}/{key}?partNumber=N&uploadId=ID` | partNumber in [1, 10000]; optional `Content-MD5` is validated before commit |
| CompleteMultipartUpload | POST | `/{bucket}/{key}?uploadId=ID` | Validates each part ETag against the part content, then atomically assembles; final ETag is the content MD5 (consistent with HEAD/GET/List) |
| AbortMultipartUpload | DELETE | `/{bucket}/{key}?uploadId=ID` | Deletes the `.multipart/{uploadId}` directory |
| ListParts | GET | `/{bucket}/{key}?uploadId=ID` | Returns in ascending partNumber order |

> **Residual cleanup**: When a client abandons an upload without aborting or a process crashes, `.multipart/{uploadId}` remnants persist. The project root provides a `cleanup_multipart.php` script that cleans up part directories exceeding `MULTIPART_UPLOAD_TTL` (default 86400 seconds); it is recommended to run it periodically via crontab.

## 5. Authentication and Authorization

Supports 2 authentication methods, dispatched uniformly by the auth module:

| Method | Trigger | Description |
| --- | --- | --- |
| AWS SigV4 (Header) | `Authorization: AWS4-HMAC-SHA256 ...` | Fully supported, including `SignedHeaders` / `x-amz-content-sha256` |
| Presigned URL (SigV4) | Query params contain `X-Amz-Credential` | Partial support: GET objects only; payload is always `UNSIGNED-PAYLOAD`; `X-Amz-Expires` in [1, 604800] |

> SigV2 and Bearer Token are deprecated and no longer supported.

General constraints:

- Timestamp skew upper bound is controlled by `MAX_TIMESTAMP_SKEW` config (default 300 seconds); exceeding it returns `ExpiredToken`.
- A signing date is mandatory: requests without `X-Amz-Date`/`Date` are rejected with `InvalidRequest` instead of silently substituting the server time.
- Bucket permissions: each access key can configure `allowed_buckets` (`*` means all). ACLs are enforced on every operation, including `CopyObject` (source bucket) and `ListBuckets` (filtered to allowed buckets).
- Header-auth HEAD/GET signature fallback: when a signature does not match, the alternate method is tried, working around some web servers that forward HEAD as GET.
- Presigned URLs bind the exact HTTP method (no GET/HEAD fallback), require `X-Amz-Algorithm=AWS4-HMAC-SHA256`, and the credential date must match `X-Amz-Date`.

## 6. Request and Storage Limits

Layered enforcement of request, object, per-key and filesystem limits:

1. **Early check** (pre-auth): Compares the declared size against `MAX_UPLOAD_SIZE`, rejecting oversized requests before reading the body.
2. **Streaming budget** (PUT object / UploadPart): the body is streamed to disk in chunks while a budget of `min(MAX_UPLOAD_SIZE, MAX_OBJECT_SIZE, file_max_size, remaining quota)` is enforced — the body is never fully buffered, so chunked requests cannot exhaust memory or bypass the quota by lying about `Content-Length`.
3. **Buffered-body cap** (POST XML endpoints): `DeleteObjects` / `CompleteMultipartUpload` bodies are read with `MAX_UPLOAD_SIZE` and rejected with `EntityTooLarge` beyond it.
4. **Multipart assembly check**: the assembled object is validated against `MAX_OBJECT_SIZE` and `file_max_size` (whole object), and against the per-key quota, before it replaces the destination.
5. **Filesystem guard**: `MIN_FREE_SPACE` is checked before and during writes (every 4 MiB); a write that would cross the reserve fails with `InsufficientStorage` (507).

`MAX_UPLOAD_SIZE` (default 8 MB) bounds a single request/part only. Whole-object uploads above it use Multipart; cap them with `MAX_OBJECT_SIZE` (`0` = unlimited) or the per-key `file_max_size`. This is intentionally different from the old behavior, where `MAX_UPLOAD_SIZE` was also applied to the assembled object.

### 6.1 Per-key quotas and inode caps (non-standard)

AWS S3 and Cloudflare R2 have no per-key storage or inode quota; capacity is a
billing/operational concern. These limits are a local extension:

- `STORAGE_QUOTA` (default per key, KB) and the per-key `storage_quota`.
- `MAX_OBJECTS` (default per key) and the per-key `max_objects`.
- Usage is the sum of the buckets in the key's `allowed_buckets` (`*` = all).
  Keys sharing a bucket share the same usage, so tenants should own separate
  buckets.
- Usage includes **in-flight multipart parts**, so a key cannot bypass the
  quota by uploading parts without completing. Abort/expiry releases them.
- Counters live in `data/.usage.json` (per-bucket bytes, objects, pending bytes
  and pending parts), updated atomically under `flock`. A missing or corrupt
  file is rebuilt from the filesystem before the first mutation; the
  `reconcile_usage.php` CLI repairs drift after a crash/restore.
- `MAX_OBJECTS` counts stored objects plus parts. It is a logical inode cap,
  not the filesystem's free-inode count (PHP has no `statvfs`); directories and
  temporary files add overhead, so leave headroom.
- Quotas are soft under concurrency: each request is checked against current
  usage, but N simultaneous requests can overshoot by up to
  `N × MAX_UPLOAD_SIZE`.

Errors: `QuotaExceeded` (403) and `InsufficientStorage` (507). Neither code
exists in AWS S3 or Cloudflare R2.

After the body is written, its SHA-256 is compared against the `x-amz-content-sha256` header (when it is a hex digest): a mismatch returns `XAmzContentSHA256Mismatch` (400) and the stored object/part is rolled back. `UNSIGNED-PAYLOAD` and `STREAMING-*` values skip verification.

## 7. Storage Layout

| Type | Path |
| --- | --- |
| Data root directory | `{project}/data/` (configurable via `DATA_DIR`, relative paths based on project root) |
| Bucket | `{dataDir}/{bucket}` |
| Object | `{dataDir}/{bucket}/{key}` (`/` in key maps to directory hierarchy) |
| Multipart Parts | `{dataDir}/{bucket}/.multipart/{uploadId}/{partNumber}` |
| Usage counters (quotas) | `{dataDir}/.usage.json` + `{dataDir}/.usage.lock` (per-bucket bytes, objects, pending parts) |
| List scan result cache | `{tmpDir}/listbuckets/{bucket}.json` (JSON array, each element `[key, size, mtime, etag]`); `TMP_DIR` config, default `{projectParent}/tmp` |
| Error log | `LOG_FILE` config, default `{projectParent}/error_log` (outside the webroot) |

Conventions:

- `.multipart` is a reserved directory name; no segment of an Object key may be `.multipart`.
- Bucket name validation: 3-63 characters, lowercase letters/digits/`-`/`.`, starts and ends with alphanumeric, no consecutive `.`, not an IP address, no `xn--` prefix, not a Windows reserved device name.
- Key validation: length <= 1024; URL-decoded once; `+` is a literal character (only `%2B` decodes to a plus); empty, `.` and `..` path segments are REJECTED (they would collide with other keys on disk); control characters and Windows illegal characters (`: * ? " < > |`) are rejected.
- `uploadId` validation: 32-bit hex, preventing path traversal.
- Atomic writes: whole uploads, part uploads, copies and multipart assembly all write to a temporary file first, then atomically replace the target file; on failure, rollback does not corrupt the original object.
- Multipart assembly is serialized per upload with an advisory lock.

## 8. Metadata Strategy

No independent metadata storage; all read in real time by the storage layer:

| Field | Source |
| --- | --- |
| size | file size |
| mtime | file modification time (UTC output) |
| mime | inferred via MIME detection, falls back to `application/octet-stream` on failure |
| etag | content MD5 (AWS semantics): always `md5(content)`, identical across PUT / Copy / HEAD / GET / ListObjects / CompleteMultipartUpload |

> ETags are recomputed from disk on demand (`md5_file`, memoized in-process by path+size+mtime) so they stay correct even for files written outside the API; the listing cache (60s default TTL) amortizes the cost. Reads of large objects on HEAD/GET/Range requests and on ListObjects/ListParts cache misses therefore cost a full disk read. The AWS composite multipart ETag (`md5(md5(part1)..md5(partN))-N`) is intentionally not emitted because it would require persisting per-object metadata.

## 9. Error Handling

- All business exceptions carry an S3 error code, message, HTTP status code, and resource identifier.
- The response body is XML (`Content-Type: application/xml`), containing `Code` / `Message` / `Resource` / `RequestId` (random identifier).
- Error code list:

| S3 Code | HTTP | Trigger |
| --- | --- | --- |
| AccessDenied | 401 | Missing/invalid authentication |
| InvalidAccessKeyId | 403 | access key does not exist |
| SignatureDoesNotMatch | 403 | Signature validation failed |
| NoSuchBucket | 404 | bucket directory does not exist |
| NoSuchKey | 404 | object file does not exist |
| NoSuchUpload | 404 | multipart uploadId does not exist |
| BucketAlreadyExists | 409 | createBucket conflict |
| BucketNotEmpty | 409 | deleteBucket on non-empty |
| InvalidBucketName | 400 | bucket name validation failed |
| InvalidRequest | 400 | Parameter error / `InvalidArgumentException` |
| MalformedXML | 400 | Request XML parsing failed |
| InvalidPart | 400 | Part file missing or ETag mismatch |
| InvalidRange | 416 | Range not satisfiable (includes `Content-Range: bytes */size`) |
| EntityTooLarge | 400 | Exceeds `MAX_UPLOAD_SIZE`, `MAX_OBJECT_SIZE` or `file_max_size` |
| QuotaExceeded | 403 | Per-key byte or object quota exhausted (non-standard) |
| InsufficientStorage | 507 | Free-space reserve (`MIN_FREE_SPACE`) would be crossed (non-standard) |
| XAmzContentSHA256Mismatch | 400 | Signed payload hash does not match the sent body |
| BadDigest | 400 | `Content-MD5` does not match the sent body |
| InvalidDigest | 400 | `Content-MD5` is not valid base64 of 16 bytes |
| IncompleteBody | 400 | Body shorter than `Content-Length` / `x-amz-decoded-content-length`, or truncated/malformed aws-chunked framing |
| ExpiredToken | 400 | Timestamp skew too large or presigned URL expired |
| MethodNotAllowed | 405 | Unsupported HTTP method (includes `Allow` header) |
| InternalError | 500 | Unexpected exception |

## 10. Configuration

The configuration file is located at `../config.ini` (parent directory of the project); file permission `600` should be set to prevent other users from reading secrets. INI format, divided into a `general` section and several `keys.{accessKeyId}` sections.

**General configuration (`[general]`)**

| Key | Required | Default | Description |
| --- | --- | --- | --- |
| DATA_DIR | No | `../data` | Data root directory, relative path based on project root |
| APP_DEBUG | No | `false` | Enable debug logging |
| MAX_KEYS | No | `100000` | Maximum number of objects returned |
| MAX_TIMESTAMP_SKEW | No | `300` | Maximum timestamp skew in seconds |
| MAX_UPLOAD_SIZE | No | `8192` | Single-request body and single-part size limit, in KB (default 8MB) |
| MAX_OBJECT_SIZE | No | `0` | Whole-object limit (multipart included), in KB; `0` = no limit |
| STORAGE_QUOTA | No | `0` | Default per-key storage quota, in KB; `0` = no limit |
| MAX_OBJECTS | No | `0` | Default per-key object/inode cap; `0` = no limit |
| MIN_FREE_SPACE | No | `0` | Free disk space that must remain on the data filesystem, in KB; `0` = off |
| MULTIPART_UPLOAD_TTL | No | `86400` | Multipart upload residual timeout in seconds; expired ones are deleted by the cleanup script |
| LIST_BUCKETS_CACHE_TIMEOUT | No | `60` | ListObjects result cache validity period, in seconds |
| TRUST_PROXY_HEADERS | No | `false` | Whether to trust X-Forwarded-* (enable behind a reverse proxy) |
| LOG_FILE | No | `../error_log` | Error log file; relative paths resolve against the project root, default is the project PARENT directory |
| TMP_DIR | No | `../tmp` | Listing cache directory; relative paths resolve against the project root, default is the project PARENT directory |

**Per-key configuration (`[keys.{accessKeyId}]`)**

| Key | Required | Default | Description |
| --- | --- | --- | --- |
| secret_key | Yes | - | Secret key |
| allowed_buckets | No | `*` (no limit) | Allowed buckets, comma-separated |
| file_max_size | No | `0` (no limit) | Whole-object size limit, in integer KB |
| storage_quota | No | inherits `STORAGE_QUOTA` | Per-key byte quota in KB; explicit `0` = unlimited |
| max_objects | No | inherits `MAX_OBJECTS` | Per-key object/inode cap; explicit `0` = unlimited |

## 11. Dependencies and Runtime Environment

- PHP >= 8.5 (pinned to `~8.5.0`; `config.platform.php` = `8.5.99`)
- `spatie/array-to-xml` ^3.4 -- XML response generation
- `symfony/filesystem` ^7.4 (LTS) -- Path normalization (`Path` utility)
- Dev dependencies: `phpunit/phpunit` ^13, `phpstan/phpstan` ^2, `rector/rector` ^2
- Entry point: `backend-s3/index.php`, recommended behind PHP-FPM / Apache + mod_php; if behind a reverse proxy, enable `TRUST_PROXY_HEADERS` as needed.
- Maintenance script: `backend-s3/cleanup_multipart.php`, recommended to run periodically via crontab to clean up expired multipart upload residuals.
- CI: PHP 8.5 (required) plus an experimental PHP 8.6 job. There is no framework support matrix, so promoting 8.6 is only a scheduling decision.

## 12. Out of Scope

- ACL / Bucket Policy / IAM policies
- Versioning / Object Lock / Lifecycle
- Server-side encryption (SSE-S3 / SSE-KMS / SSE-C)
- Cross-region replication, transfer acceleration
- Full Presigned URL support (POST / PUT not supported)
- Multipart upload extensions like `x-amz-server-side-encryption`, `x-amz-storage-class`
- Cryptographic verification of aws-chunked chunk signatures and checksum trailers (`STREAMING-*-TRAILER` bodies are accepted, trailers ignored)
- Virtual host-style addressing (host-style bucket); only path-style is supported
- SigV2 and Bearer Token authentication (deprecated)
