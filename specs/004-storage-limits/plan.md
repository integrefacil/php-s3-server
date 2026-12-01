# Implementation Plan: Storage Limits, Disk Guard and Multipart Fidelity

## 1. Configuration

- Add to `Config`:
  - `maxObjectSize()` — `MAX_OBJECT_SIZE` KB, `0` = unlimited.
  - `storageQuota()` / `getStorageQuota($key)` — `STORAGE_QUOTA` KB default and
    per-key `storage_quota` override.
  - `maxObjects()` / `getMaxObjects($key)` — `MAX_OBJECTS` and per-key
    `max_objects`.
  - `minFreeSpace()` — `MIN_FREE_SPACE` KB.
  - `getAllowedBuckets($key)`.
- Per-key values are only stored when present so absence inherits the global;
  explicit `0` means unlimited.
- Negative values are clamped to `0` (unlimited).

## 2. Usage accounting (`UsageStore`)

- Store `data/.usage.json`:
  ```json
  {"version":1,"updated":0,"buckets":{"bucket":{"bytes":0,"objects":0,"pending_bytes":0,"pending_parts":0}}}
  ```
- Mutations are read-modify-write under `data/.usage.lock` (`flock`), with an
  atomic temp+rename write.
- `snapshot()` rebuilds when the file is missing/corrupt; `current()` is a
  read-only variant for the CLI.
- `FileStorage` calls `ensureInitialized()` in its constructor so the first
  mutation never runs before a trustworthy snapshot exists (otherwise a lazy
  post-write rebuild would count the object twice).
- Rebuild scans buckets, ignoring `.multipart` object files, temp files and
  counting numeric part files separately.

## 3. Accounting hooks in `FileStorage`

| Operation | Counter update |
|---|---|
| `putObjectFromStream` | replace or add bytes; add object if new |
| `copyObject` | same on the destination |
| `deleteObject` | subtract bytes and one object |
| `savePartFromStream` | replace or add pending bytes/parts |
| `completeMultipartUpload` | add/replace object; remove assembled pending parts |
| `abortMultipartUpload` | remove the upload's pending parts |
| `cleanupAllMultipartDirs` | remove every pending part in the bucket |
| `deleteBucket` | remove the bucket entry |

`cleanup_multipart.php` now calls `abortMultipartUpload()` instead of deleting
directories directly, so counters stay correct.

## 4. Enforcement (`QuotaGuard`)

- `usage($key)` = `UsageStore::getTotals(Config::getAllowedBuckets($key))`.
- `maxUploadBytes($key, $replacedBytes, $includeObjectLimit)` returns the
  minimum of `MAX_UPLOAD_SIZE`, `MAX_OBJECT_SIZE`, `file_max_size` and the
  remaining quota; `0` means unlimited.
- `maxObjectBytes()` is the same without `MAX_UPLOAD_SIZE`, for COPY.
- `assertDeclaredSize()` classifies a rejection as `QuotaExceeded` when the
  quota is the binding limit, otherwise `EntityTooLarge`.
- `assertBytes()` checks a known final size (COPY, multipart complete),
  crediting replaced bytes and consumed pending parts.
- `assertObjects()` checks the object/inode cap, crediting parts consumed by a
  multipart completion.

Enforcement points:

| Operation | Checks |
|---|---|
| `PutObject` | object slot, stream budget, declared size, disk reserve |
| `CopyObject` | object budget (no request limit), object slot, disk reserve |
| `UploadPart` | object slot, stream budget (pending included), declared size, disk |
| `CompleteMultipartUpload` | final bytes/objects, `MAX_OBJECT_SIZE`/`file_max_size`, disk |
| `DeleteObject(s)` | release only |
| `Abort` / cleanup | release only |

## 5. Disk guard (`DiskGuard`)

- `MIN_FREE_SPACE` reserve; checks before writes and every 4 MiB via `tick()`.
- `disk_free_space()` is injectable for tests.
- Failed `fwrite` is translated to `InsufficientStorage` when the reserve is
  the likely cause.
- Used by `FileStorage` (streaming/assembly) and controllers (preflight).

## 6. Multipart fidelity

- Remove the `MAX_UPLOAD_SIZE` check from `completeMultipartUpload`.
- Add `MAX_OBJECT_SIZE`; `completeMultipartUpload` accepts an effective limit so
  the controller can pass `min(MAX_OBJECT_SIZE, file_max_size)`.
- `file_max_size` is checked against the total object, not each part.
- Update the docs that claimed multipart could exceed `MAX_UPLOAD_SIZE` while
  the code rejected it.

## 7. Error codes

- `S3Exception::quotaExceeded()` → `QuotaExceeded`, HTTP 403.
- `S3Exception::insufficientStorage()` → `InsufficientStorage`, HTTP 507.

Both are documented as non-standard.

## 8. Operational tooling

- `backend-s3/reconcile_usage.php` (`composer usage:reconcile`):
  - default: rebuild counters from the filesystem and print totals;
  - `--check`: print the stored counters without rebuilding.
- `deploy/README.md`: reserve, `df -h`/`df -i`, cleanup and reconcile cron.
- `README.md` (Admin panel section): stats come from `data/.usage.json`.

## 9. Docs

- `README.md` / `README-zh.md`: new config rows, per-key fields, a
  "Storage limits (non-standard extensions)" section, error table and the
  multipart behavior-change note.
- `design-v2.en.md` / `design-v2.md`: layered enforcement, counters, caveats,
  storage layout and config tables.
- `specs/004-storage-limits/`.

## 10. Verification

```bash
cd backend-s3
composer validate --strict
composer audit
composer check          # PHPUnit + PHPStan + Rector
composer test:e2e
php reconcile_usage.php --check
```

Expected: all PHPUnit tests green, PHPStan level 5 clean, Rector dry-run clean,
E2E green.

## 11. Risks and mitigations

- **Double counting on first use:** `ensureInitialized()` runs before mutations;
  the mutation path never rebuilds.
- **Counter drift after a crash:** `reconcile_usage.php` + automatic rebuild.
- **Quota overshoot under concurrency:** documented as soft; bounded by the
  number of in-flight requests × `MAX_UPLOAD_SIZE`.
- **Shared buckets:** documented; panel should assign disjoint buckets.
- **Inode guard is logical:** documented; operators monitor `df -i`.
- **aws-chunked framing:** declared size prefers
  `x-amz-decoded-content-length` over `Content-Length`.
- **Large first request after upgrade:** the first `FileStorage` construction
  scans the data directory once to create `.usage.json`; operators can prebuild
  it with `reconcile_usage.php`.
