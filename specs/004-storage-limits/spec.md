# Feature Spec: Storage Limits, Disk Guard and Multipart Fidelity

- **Slug:** `004-storage-limits`
- **Status:** Implemented
- **Scope:** per-key storage/object quotas, free-space guard, logical inode cap,
  whole-object limits and the multipart size-contract fix.

## Problem Statement

AWS S3 and Cloudflare R2 do not enforce a per-bucket or per-key storage cap:
capacity is a billing account concern and the storage backend is effectively
unbounded. This gateway stores objects on a local filesystem, which is finite
and shared with the operating system. Without local controls, one tenant can
exhaust disk space or inodes and take down every other tenant.

The gateway already had `MAX_UPLOAD_SIZE` and per-key `file_max_size`, but:

- `MAX_UPLOAD_SIZE` was also checked against the object assembled by
  `CompleteMultipartUpload`, so multipart could not actually exceed a single
  request/part. The documentation claimed the opposite.
- `file_max_size` was applied per part, not to the whole object, so a multipart
  upload could exceed a key's object limit by multiplying parts.
- There was no total per-key byte/object accounting.
- There was no free-space reserve and no inode guard.

## User Stories

### US1 (P1) — Per-key byte quota

As an operator, I want to cap how many bytes each access key can store, so one
tenant cannot fill the shared disk.

**Acceptance:**
- `STORAGE_QUOTA` sets the default per-key quota in KB; `0` means unlimited.
- A key's `storage_quota` overrides it; explicit `0` means unlimited.
- Usage is the sum of the buckets in the key's `allowed_buckets` (`*` = all).
- New objects, overwrites, COPY and multipart parts/complete are accounted.
- Delete, abort and multipart cleanup release usage.
- In-flight multipart parts count against the quota.
- Overwrites credit the replaced bytes; in-place part replacement credits the
  old part.
- Exceeding the quota returns `QuotaExceeded` (403) and writes nothing.

### US2 (P1) — Per-key object/inode cap

As an operator, I want to cap the number of objects a key can create, so the
filesystem does not run out of inodes.

**Acceptance:**
- `MAX_OBJECTS` sets the default per-key cap; `0` means unlimited.
- A key's `max_objects` overrides it; explicit `0` means unlimited.
- The count includes stored objects plus in-flight multipart parts.
- Overwrites and part replacements do not increase the count.
- Completing a multipart upload replaces N pending parts with one object.
- Exceeding the cap returns `QuotaExceeded` (403).

### US3 (P1) — Free-space reserve

As an operator, I want the gateway to stop writing before the data filesystem
is full, so the host stays usable.

**Acceptance:**
- `MIN_FREE_SPACE` (KB, default `0` = off) defines the reserve.
- The reserve is checked before a write and every 4 MiB while streaming or
  assembling.
- A write that would cross the reserve returns `InsufficientStorage` (507).
- A failed `fwrite` caused by a full disk maps to `InsufficientStorage`, not a
  generic `500`.

### US4 (P1) — Multipart size fidelity

As a client, I want multipart uploads to be bounded by the object size, not by
the single-request limit.

**Acceptance:**
- `MAX_UPLOAD_SIZE` bounds only a request body / a single part.
- `MAX_OBJECT_SIZE` (KB, default `0` = unlimited) bounds the assembled object.
- `file_max_size` is validated against the total object at complete.
- Parts remain bounded by `min(MAX_UPLOAD_SIZE, MAX_OBJECT_SIZE, file_max_size)`.
- Docs describe the behavior change and how to keep the old 8 MB ceiling.

### US5 (P1) — Non-standard behavior is documented

As a developer, I want to know which limits do not exist in AWS S3/R2, so I do
not rely on them in portable code.

**Acceptance:**
- README (en/zh) has a "Storage limits (non-standard extensions)" section.
- The non-standard config keys and error codes are listed.
- The shared-bucket semantics, soft-quota concurrency caveat and logical-inode
  caveat are documented.

## Non-Goals

- Per-bucket quota configuration (counters are per bucket internally, but no
  bucket-level limit is exposed).
- Reading the filesystem's free inode count (PHP has no `statvfs`).
- Reservation-based strict quota under concurrency (current enforcement is soft;
  overshoot is bounded by `concurrency × MAX_UPLOAD_SIZE`).
- Panel UI or an admin API for quotas (the panel can read `data/.usage.json`).
- Enforcing the S3 minimum part size (5 MiB) or the 5 TB object hard limit.

## Decisions

| Topic | Decision |
|---|---|
| Quota scope | Per access key, computed over `allowed_buckets` |
| Shared buckets | Keys that share a bucket share the usage; tenants should own buckets |
| In-flight multipart | Counts toward quota and object cap until complete/abort/TTL |
| Inode control | Logical `MAX_OBJECTS` (objects + parts), not `statvfs` |
| Defaults | All new limits `0` (disabled) to preserve S3 behavior |
| Errors | `QuotaExceeded` 403, `InsufficientStorage` 507 (both non-standard) |
| Accounting store | `data/.usage.json` with `flock` + atomic rename |
| Repair | Automatic rebuild on missing/corrupt file; `reconcile_usage.php` CLI |

## Configuration

```ini
[general]
MAX_UPLOAD_SIZE=8192      ; per request/part (KB), existing
MAX_OBJECT_SIZE=0         ; whole object (KB), 0 = unlimited
STORAGE_QUOTA=0           ; default per-key bytes (KB), 0 = unlimited
MAX_OBJECTS=0             ; default per-key objects, 0 = unlimited
MIN_FREE_SPACE=0          ; data filesystem reserve (KB), 0 = off

[keys.tenant-a]
secret_key=...
allowed_buckets=tenant-a
file_max_size=10240       ; whole object (KB)
storage_quota=1048576     ; per-key override (KB)
max_objects=10000         ; per-key override
```

## Acceptance Tests

- `UsageStoreTest`: byte/object deltas, overwrite, delete, pending parts,
  totals, rebuild from filesystem, corrupt snapshot, bucket removal.
- `QuotaGuardTest`: unlimited defaults, remaining budget, per-key override,
  explicit zero, wildcard usage, replaced bytes, assembled parts, object cap.
- `DiskGuardTest`: disabled guard, reserve check, 507 mapping, periodic ticks.
- `StorageLimitsTest`: PUT over quota, overwrite credit, delete frees, object
  cap, COPY quota, multipart object above `MAX_UPLOAD_SIZE`, `file_max_size`
  total, pending part quota/abort, object cap with parts.
- Config parsing tests for the new global and per-key keys.
- PHPUnit, PHPStan and Rector stay clean; E2E stays green.
