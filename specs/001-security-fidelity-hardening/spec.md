# Feature Spec: Security & S3-Fidelity Hardening

- **Slug:** `001-security-fidelity-hardening`
- **Status:** Implemented
- **Scope:** authz gaps, memory DoS, payload integrity, real ETags, key
  canonicalization, S3 conformance fixes.

## Problem Statement

Deep review of the gateway found two authorization gaps (CopyObject reads
source buckets without ACL check; ListBuckets ignores per-key bucket ACLs),
a memory-exhaustion vector on chunked uploads (unbounded body buffering),
no payload-integrity verification (`x-amz-content-sha256` is trusted
blindly), non-content ETags (`md5(key.size)`) that break client integrity
checks, silent key collisions from path canonicalization, and several small
S3 conformance bugs (V2 `KeyCount`, missing `Content-Range` on 416,
unreliable manual chunked decoding).

## User Stories

### US1 (P1) — Close authorization gaps
As an operator, I want bucket ACLs enforced on every operation, so a key
restricted to one bucket cannot read data from or learn about other buckets.

**Independent Test:** copy an object from a non-allowed bucket with a
restricted key → 403 AccessDenied; ListBuckets with a restricted key returns
only allowed buckets.

**Acceptance:**
- CopyObject verifies the source bucket against the caller's ACL.
- ListBuckets is filtered by `allowed_buckets` (wildcard keys see all).
- Wildcard keys (`*`) keep full visibility.

### US2 (P1) — Bounded-memory streaming uploads
As an operator, I want uploads streamed to disk with a byte budget, so a
client cannot exhaust PHP memory with chunked or oversized bodies.

**Independent Test:** streaming a body larger than the configured limit
aborts with EntityTooLarge and leaves no partial file or temp file behind.

**Acceptance:**
- PUT object and UploadPart stream `php://input` in chunks to a temp file
  (atomic rename on success).
- Limit = per-key `file_max_size` falling back to `MAX_UPLOAD_SIZE`;
  enforced while streaming (no full-body buffering).
- XML endpoints (DeleteObjects, CompleteMultipartUpload) read with the
  global cap.
- The decoded body length is validated against `x-amz-decoded-content-length`
  (aws-chunked) or `Content-Length` (plain), and truncated/malformed
  `aws-chunked` framing is rejected with `IncompleteBody` (400).
- No `.tmp` leftovers after failure or success.

### US3 (P1) — Payload integrity verification
As an operator, I want the request payload checked against
`x-amz-content-sha256`, so signed requests cannot silently upload different
bytes than signed.

**Independent Test:** a PUT whose body hash differs from the header fails
with `XAmzContentSHA256Mismatch` (400) and stores nothing.

**Acceptance:**
- After streaming, compare computed SHA-256 of the decoded body with the
  header when it is a hex digest.
- Skip when header is `UNSIGNED-PAYLOAD` or starts with `STREAMING-`.
- Applies to PutObject, UploadPart, DeleteObjects, CompleteMultipartUpload.

### US4 (P1) — Real content ETags
As a client, I want ETags that are content digests (AWS semantics), so
integrity checks and sync tools work correctly.

**Independent Test:** changing file content while keeping the same size
changes the ETag; a multipart `CompleteMultipartUpload` ETag equals the value
a subsequent `HEAD` reports.

**Acceptance:**
- Single PUT ETag = MD5 hex of content.
- Part ETag = MD5 hex of part content.
- Multipart final ETag = MD5 hex of the assembled content (same value as
  HEAD/GET/ListObjects). The AWS composite `…-N` form is intentionally not
  emitted (requires per-object metadata persistence, out of scope).
- Listing/HEAD/GET/Copy all agree.

### US5 (P2) — Reject colliding keys
As an operator, I want keys that would silently collapse onto another key
(`a//b`, `a/./b`, `a/../b`) rejected instead of overwriting data.

**Independent Test:** PUT with key `a//b` → 400; `file..txt` still works.

**Acceptance:**
- Empty, `.` and `..` path segments throw `InvalidRequest` (400).
- `+` in keys stays literal (no space conversion), matching S3.

### US6 (P2) — S3 conformance fixes
As a client, I want AWS-conformant responses for listing, ranges and
multipart edge cases.

**Acceptance:**
- ListObjectsV2 `KeyCount` counts Contents + CommonPrefixes.
- 416 responses include `Content-Range: bytes */size`.
- Manual Transfer-Encoding chunked decoding removed (SAPI de-chunks);
  `aws-chunked` still decoded, trailers tolerated.
- 405 responses include an `Allow` header.

### US7 (P2) — Operational hardening
As an operator, I want logs/cache outside the webroot and no secrets in logs.

**Acceptance:**
- `LOG_FILE` / `TMP_DIR` config with defaults in the project parent dir.
- Authorization/security-token headers never logged.
- `display_errors` follows `APP_DEBUG`.
- ListObjects cache invalidated on writes to the bucket.
- `cleanup_multipart.php` uses newest part mtime.
- Atomic CopyObject (temp + rename).
- Multipart completion serialized with a lock and validates part ETags
  against content.
- Dependencies audit clean: `symfony/filesystem` bumped to `^6.4.50`
  (CVE-2026-135803, `://` prefix path escaping).

## Functional Requirements

- FR1: CopyObject must enforce source-bucket ACL (P1).
- FR2: ListBuckets must be ACL-filtered (P1).
- FR3: Uploads must stream with an enforced byte budget (P1).
- FR4: Payload hash must be verified when a digest header is present (P1).
- FR5: ETags must be content MD5 (single and multipart), consistent across
  all endpoints (P1).
- FR6: Colliding/ambiguous keys must be rejected (P2).
- FR7: V2 KeyCount must include common prefixes (P2).
- FR8: 416 must carry `Content-Range: bytes */size` (P2).
- FR9: Error/log defaults must not expose data in the webroot (P2).
- FR10: Presigned URLs must validate algorithm, date binding and exact
  method (P2).

## Success Criteria

- All pre-existing behaviors covered by the 206-test baseline keep passing
  (after intentional test updates for changed semantics).
- New regression tests exist for every P1 fix.
- E2E script (`full_test.py`) still passes against a live server.

## Assumptions

- `UNSIGNED-PAYLOAD` and `STREAMING-*` payload-hash values skip verification
  (same trust model as AWS).
- Content ETags are recomputed from disk (`md5_file`) instead of stored
  sidecar metadata, preserving "filesystem as source of truth"; the listing
  cache and in-process memoization amortize the cost. The AWS composite
  multipart ETag is dropped in favor of content MD5 for endpoint consistency.
- Keys containing `..` path segments are rejected rather than sanitized
  (deviation from AWS, justified by Constitution §2: no silent data loss).
