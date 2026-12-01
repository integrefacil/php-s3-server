# Tasks: S3 Compatibility Hardening

Status: `[x]` done, `[ ]` pending.

## US1 — Bucket discovery

- [x] T1 `BucketController::headBucket` (200/404, empty body).
- [x] T2 `BucketController::getBucketLocation` + `XmlResponse::bucketLocation`.
- [x] T3 Router: HEAD with empty key dispatches HeadBucket; GET `?location`
      dispatches GetBucketLocation before ListObjects.
- [x] T4 HEAD errors are emitted without an XML body.

## US2 — DeleteObjects Quiet

- [x] T5 Parse `<Quiet>` case-insensitively in `ObjectController`.
- [x] T6 `XmlResponse::deleteObjects` accepts a quiet flag and omits
      `<Deleted>` while preserving `<Error>`.
- [x] T7 Validate optional `Content-MD5` over the DeleteObjects XML body.

## US3 — Content-MD5

- [x] T8 `S3Exception::badDigest()` / `invalidDigest()`.
- [x] T9 `S3\ContentMd5::verify(header, actualMd5Hex)`.
- [x] T10 `FileStorage::putObjectFromStream` / `savePartFromStream` accept a
      pre-commit validator (runs before rename, cleans temp on throw).
- [x] T11 `ObjectController::putObject` / `MultipartController::uploadPart`
      validate SHA-256 and Content-MD5 in the pre-commit hook.
- [x] T12 Tests: matching digest persists; mismatch returns BadDigest and does
      not overwrite an existing object/part; malformed returns InvalidDigest.

## US4 — CORS

- [x] T13 `Router::sendCorsHeaders` with explicit allow/expose lists.
- [x] T14 `Response::sendFile` emits accumulated headers (CORS on downloads).
- [x] T15 Remove duplicated CORS configuration from `.htaccess`.
- [x] T16 Tests: preflight headers; object GET via presigned URL carries
      `Access-Control-Allow-Origin`.

## Docs

- [x] T17 README (en/zh): features, supported operations, Quiet/Content-MD5.
- [x] T18 design-v2 (en/zh): new operations and pre-commit integrity checks.
- [x] T19 Spec `002-s3-compat-hardening`.

## Validation

- [x] T20 PHPUnit: 249 tests green.
- [x] T21 E2E boto3: 57 checks green.
