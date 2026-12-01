# Tasks: Storage Limits, Disk Guard and Multipart Fidelity

## Configuration

- [x] T1 Add `MAX_OBJECT_SIZE`, `STORAGE_QUOTA`, `MAX_OBJECTS` and
  `MIN_FREE_SPACE` getters to `Config`.
- [x] T2 Parse per-key `storage_quota` and `max_objects`; absence inherits the
  global, explicit `0` means unlimited.
- [x] T3 Add `Config::getAllowedBuckets()`.

## Accounting

- [x] T4 Add `UsageStore` (`data/.usage.json`, `flock`, atomic rename).
- [x] T5 Rebuild missing/corrupt snapshots; add `ensureInitialized()` so the
  first mutation is not counted twice.
- [x] T6 Hook `putObjectFromStream`, `copyObject`, `deleteObject`,
  `savePartFromStream`, `completeMultipartUpload`, `abortMultipartUpload`,
  `cleanupAllMultipartDirs` and `deleteBucket`.
- [x] T7 Make `cleanup_multipart.php` release pending counters.
- [x] T8 Add `reconcile_usage.php` and the `usage:reconcile` composer script.

## Enforcement

- [x] T9 Add `QuotaGuard` (bytes, object slots, declared-size classification).
- [x] T10 Enforce on `PutObject`, `CopyObject`, `UploadPart` and
  `CompleteMultipartUpload`.
- [x] T11 Prefer `x-amz-decoded-content-length` for declared sizes (aws-chunked).
- [x] T12 Add `DiskGuard` with preflight and periodic checks.
- [x] T13 Map full-disk writes to `InsufficientStorage` (507).

## Multipart fidelity

- [x] T14 Stop applying `MAX_UPLOAD_SIZE` to the assembled object.
- [x] T15 Add `MAX_OBJECT_SIZE` and pass `min(MAX_OBJECT_SIZE, file_max_size)` to
  the assembler.
- [x] T16 Validate `file_max_size` against the whole object at complete.
- [x] T17 Document the behavior change.

## Errors and docs

- [x] T18 Add `QuotaExceeded` (403) and `InsufficientStorage` (507).
- [x] T19 Update `README.md` (limits table, per-key fields, non-standard
  section, multipart note, maintenance).
- [x] T20 Update `README-zh.md`.
- [x] T21 Update `design-v2.en.md` and `design-v2.md`.
- [x] T22 Update `deploy/README.md` (reserve, `df -i`, cleanup, reconcile).
- [x] T23 Update the admin-panel documentation (usage source and new key fields).
- [x] T24 Add this spec.

## Tests

- [x] T25 `UsageStoreTest` (deltas, rebuild, corrupt file, pending parts).
- [x] T26 `QuotaGuardTest` (budget, overrides, wildcard, objects).
- [x] T27 `DiskGuardTest` (disabled, reserve, 507, ticks).
- [x] T28 `StorageLimitsTest` (PUT/COPY/multipart quota, object cap, disk
  reserve, `MAX_OBJECT_SIZE`).
- [x] T29 Config parsing tests for the new keys.
- [x] T30 E2E: per-key byte quota, object cap, multipart above
  `MAX_UPLOAD_SIZE` (66 checks).

## Validation

- [x] T31 PHPUnit green: 295 tests / 609 assertions.
- [x] T32 PHPStan level 5 clean.
- [x] T33 Rector dry-run clean.
- [x] T34 `php -l` clean.
- [x] T35 E2E green: 66/66.
- [x] T36 `reconcile_usage.php` and `cleanup_multipart.php` verified manually.

## Follow-ups

- [ ] T37 Reservation-based strict quota for concurrent writers (optional).
- [ ] T38 Panel UI for usage/quotas (reads `data/.usage.json`).
- [ ] T39 Consider a real free-inode probe where `exec` is available.
