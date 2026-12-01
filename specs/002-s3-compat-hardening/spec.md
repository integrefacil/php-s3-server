# Feature Spec: S3 Compatibility Hardening

- **Slug:** `002-s3-compat-hardening`
- **Status:** Implemented
- **Scope:** HeadBucket, GetBucketLocation, DeleteObjects `Quiet`,
  `Content-MD5`, application-level CORS.

## Problem Statement

A comparative review against other PHP S3 gateways found five small but
high-impact compatibility gaps:

1. `HEAD /{bucket}` fell through to HeadObject and returned 400, breaking
   `head_bucket` clients.
2. `GET /{bucket}?location` fell through to ListObjects and returned the wrong
   XML document.
3. `DeleteObjects` always returned `<Deleted>` entries, ignoring S3 `Quiet`.
4. `Content-MD5` sent by clients was ignored; a corrupt upload could be stored.
5. CORS was split between `.htaccess` and PHP, used `Allow-Headers: *` (which
   does not reliably cover `Authorization`) and did not expose `ETag` /
   `Content-Range`, nor was it emitted on `sendFile()` responses.

## User Stories

### US1 (P0) — Bucket discovery works

As an S3 client, I want `HeadBucket` and `GetBucketLocation` to return the
standard responses, so bucket existence/region checks do not fail.

**Acceptance:**
- `HEAD /{bucket}` returns 200 with an empty body for an existing bucket and
  404 for a missing one.
- `GET /{bucket}?location` returns `<LocationConstraint>` (empty for
  us-east-1 semantics).
- Both enforce bucket-name validation, existence and existing ACL checks.

### US2 (P1) — Batch delete honors Quiet

As an S3 client, I want `DeleteObjects` with `<Quiet>true</Quiet>` to return
only errors, matching AWS.

**Acceptance:**
- `Quiet` is parsed case-insensitively.
- `Deleted` entries are omitted when quiet; `Error` entries are always kept.
- An optional `Content-MD5` over the XML body is validated.

### US3 (P1) — Upload integrity

As an operator, I want `Content-MD5` validated before a write is committed, so
a bad body cannot overwrite a previously stored object.

**Acceptance:**
- `PutObject` and `UploadPart` validate the base64 MD5 when the header exists.
- Malformed header → `InvalidDigest` (400); mismatch → `BadDigest` (400).
- Validation runs before the atomic rename; existing objects/parts survive a
  rejected request.
- `x-amz-content-sha256` validation moves to the same pre-commit hook, so it
  also stops overwriting an existing object on mismatch.

### US4 (P1) — CORS works for browser clients

As a browser S3 client, I want explicit allowed/exposed headers on preflight
and on object responses.

**Acceptance:**
- CORS is emitted by PHP (`Router`) on all S3 responses, including errors and
  `sendFile()` downloads; `.htaccess` no longer duplicates it.
- `Access-Control-Allow-Headers` lists `Authorization` and the common
  `x-amz-*` headers instead of `*`.
- `Access-Control-Expose-Headers` includes `ETag`, `Content-Range` and
  `Last-Modified`.

## Compatibility Notes

- No breaking changes for existing operations; the new endpoints are additive.
- `HEAD` error responses no longer carry an XML body (HTTP compliant).
- CORS now works on nginx/PHP-FPM without `.htaccess`; Apache deployments use
  the same PHP layer.

## Validation

- PHPUnit: 249 tests / 505 assertions.
- E2E (`full_test.py`, boto3 + PHP built-in server): 57 checks, 0 failures.
- Covered: HeadBucket existing/missing, GetBucketLocation, Quiet batch delete,
  Content-MD5 accept/reject/no-persist, CORS preflight and object GET.

## Out of Scope

- Object metadata/Content-Type sidecar.
- ListMultipartUploads.
- AWS checksum trailers (`x-amz-checksum-*`) validation.
- Conditional requests, read-only keys, Docker packaging.
