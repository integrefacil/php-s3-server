# Tasks: Security & S3-Fidelity Hardening

Status: `[x]` done, `[ ]` pending. Grouped by story.

## Setup

- [x] T1 Baseline: run existing PHPUnit suite (206 tests green).
- [x] T2 Toolchain: static PHP 8.3 + Composer for local validation.

## US1 — Authorization gaps (P1)

- [x] T3 `S3Exception::accessDenied` reuse for cross-bucket copy denial.
- [x] T4 `ObjectController::handleCopyObject` checks source-bucket ACL.
- [x] T5 `Router` stores authenticated access key id; passes it to
      controllers.
- [x] T6 `BucketController::listBuckets` filters by `allowed_buckets`.
- [x] T7 Tests: copy denied cross-bucket; ListBuckets filtered; wildcard
      unaffected.

## US2 — Bounded-memory streaming uploads (P1)

- [x] T8 `Request::streamBody(callable $sink, int $maxBytes)`: chunked read
      of `php://input` with inline budget enforcement.
- [x] T9 `Request::streamAwsChunked` streaming decoder (line-oriented);
      trailers tolerated; `readLineFrom` helper.
- [x] T10 `Request::readBodyLimited(int)` for XML endpoints.
- [x] T11 `FileStorage::putObjectFromStream` / `savePartFromStream`
      (temp + rename, MD5 while streaming, cleanup on failure).
- [x] T12 `putObjectFromString` returns size/etag metadata (kept for tests).
- [x] T13 `MultipartController::uploadPart` + `ObjectController::putObject`
      use streaming with per-key/global budget.
- [x] T14 `Router` drops the blanket pre-dispatch `checkRequestSize` for
      PUT (streaming enforces); keeps it for POST XML bodies.
- [x] T15 Tests: stream limit abort leaves no temp/partial files.

## US3 — Payload integrity (P1)

- [x] T16 `S3Exception::contentSha256Mismatch()`.
- [x] T17 `Authenticator::verifyPayloadHash(Request, string)` static helper.
- [x] T18 Controllers verify SHA-256 of decoded body after streaming/read
      (skip UNSIGNED-PAYLOAD / STREAMING-*).
- [x] T19 Tests: mismatch → 400 XAmzContentSHA256Mismatch; skip cases pass.

## US4 — Real content ETags (P1)

- [x] T20 `MetaReader::calculateEtag(string $filePath)` → `md5_file`.
- [x] T21 Part ETag = content MD5; `completeMultipartUpload` computes
      per-part MD5 during assembly, validates client-provided ETags
      (`hash_equals`), emits content MD5 of the assembled object (revised:
      composite `-N` form dropped for endpoint consistency).
- [x] T22 Listing (`scanFilesystem`) uses `md5_file`.
- [x] T23 Tests: content change with same size changes ETag; content-MD5
      format; listing/HEAD/complete all agree.

## US5 — Colliding keys (P2)

- [x] T24 `PathResolver::sanitizeKey`: throw on empty/`.`/`..` segments;
      remove `+`→space conversion.
- [x] T25 `FileStorage::listObjects` prefix decode drops `+`→space.
- [x] T26 Tests: `a//b`, `a/./b`, `a/../b` rejected; `file..txt` and `a+b`
      preserved.

## US6 — S3 conformance (P2)

- [x] T27 `XmlResponse::listObjectsV2` KeyCount = Contents + CommonPrefixes.
- [x] T28 `rangeNotSatisfiable(resource, size)` adds
      `Content-Range: bytes */size`; `Router` applies exception headers.
- [x] T29 Remove manual Transfer-Encoding chunked decoding (SAPI handles).
- [x] T30 405 responses carry `Allow` header.
- [x] T31 Tests for KeyCount, 416 header, Allow.

## US7 — Operational hardening (P2)

- [x] T32 `Config::logFile()` / `Config::tmpDir()` with parent-dir defaults.
- [x] T33 `index.php`: `display_errors` from `APP_DEBUG`; log path from
      Config; drop webroot `error_log`.
- [x] T34 `Logger`: no `chmod 0666`.
- [x] T35 `Request` debug logging filters `authorization`,
      `x-amz-security-token`, `cookie`.
- [x] T36 Cache invalidation on put/delete/copy/complete.
- [x] T37 `copyObject` atomic via temp + rename.
- [x] T38 `flock` around multipart assembly.
- [x] T39 `cleanup_multipart.php` TTL from newest part file.
- [x] T40 Tests: cache invalidated after write; cleanup logic sane.

## Polish

- [x] T41 Update design doc + READMEs (config keys, ETag semantics, key
      rules, known limitations).
- [x] T42 CI: add composer audit + test workflow.
- [x] T43 Full suite green; `full_test.py` unchanged still valid.
- [x] T44 `streamBody` feeds the buffered body when auth already read it
      (php://input is one-shot; prevents empty PUTs for clients that omit
      `x-amz-content-sha256`).
- [x] T45 Roll back the stored object/part when payload-hash verification
      fails.
- [x] T46 E2E: content-ETag and cross-bucket ACL sections in `full_test.py`
      (restricted key: ListBuckets filtered, Copy/Get denied, allowed
      bucket read/write OK).
- [x] T47 Run E2E against a live built-in server (41/41 green) and the full
      PHPUnit suite (233 tests green).
- [x] T48 `composer audit` clean: upgraded `symfony/filesystem` to
      `^6.4.50` (CVE-2026-135803 — path escaping via `://` prefixes in
      `Path::isAbsolute`/`Path::join`).
