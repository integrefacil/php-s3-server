# Implementation Plan: Security & S3-Fidelity Hardening

- **Slug:** `001-security-fidelity-hardening`
- **Spec:** [spec.md](./spec.md)

## Technical Context

- PHP 8.1+, plain procedural-style classes, no framework.
- Flow: `index.php` → `Router::handle` → auth → controllers → `FileStorage`
  → filesystem.
- Requests: body currently buffered via `Request::getBody()`
  (`file_get_contents('php://input')`), with aws-chunked/chunked decoding.
- ETag today: `md5(key . size)` — replaced by content MD5.
- Listing cache: JSON file per bucket under `{project}/tmp/listbuckets`.

## Constitution Check

| Principle | Verdict |
|-----------|---------|
| Filesystem as source of truth | OK — content ETags recomputed via `md5_file`, no sidecars |
| Security before convenience | OK — fail-closed ACLs; key collisions rejected (US5 deviation justified: no silent data loss) |
| S3 fidelity with minimalism | OK — no new API surface; ETag/KeyCount/416 converge to AWS behavior |
| Error boundary convergence | OK — errors stay S3-shaped; debug header logging removed |
| Bounded memory | OK — streaming with budget (US2) |
| Backward compatibility | Config format unchanged; new optional keys `LOG_FILE`, `TMP_DIR`; intentional break: ETag format + key rejection rules (documented) |
| Modern PHP | OK — PHP 8.1+ constructs only |

## Structure Decision

Keep the existing layering. Changes are localized:

1. **`S3Exception`** — gain an optional headers map; new factories
   `contentSha256Mismatch()`, `rangeNotSatisfiable(resource, size)`.
2. **`Config`** — new `logFile()` / `tmpDir()` (defaults in project parent).
3. **`Request`** — add `streamBody(callable, int)` (streams raw or
   aws-chunked-decoded chunks), `readBodyLimited(int)`; drop manual
   Transfer-Encoding chunked decoding; stop debug-logging secret headers.
4. **`Authenticator`** — strict date requirement, presigned URL algorithm /
   date / method validation; static `verifyPayloadHash(Request, hex)`.
5. **`PathResolver`** — reject empty/`.`/`..` segments; keep `+` literal.
6. **`MetaReader`** — `calculateEtag(string $filePath)` → `md5_file`.
7. **`FileStorage`** — `putObjectFromStream`, `savePartFromStream` (temp +
   rename, MD5 while streaming), `putObjectFromString` returns metadata,
   `completeMultipartUpload` computes per-part MD5 during assembly, validates
   provided part ETags, emits content MD5 of the assembled object, `flock`
   guard; atomic `copyObject`; cache invalidation on writes.
8. **Controllers** — pass `accessKeyId` into `putObject` / `uploadPart` /
   `listBuckets`; copy enforces source ACL; payload verification calls;
   `readBodyLimited` + `LIBXML_NONET` on XML endpoints; 416 carries size.
9. **`XmlResponse`** — V2 `KeyCount` includes CommonPrefixes.
10. **`Router`** — store authenticated key id; POST-only early size check
    (PUT streamed); apply exception headers; `Allow` on 405; `nosniff`.
11. **`cleanup_multipart.php`** — newest part mtime for TTL.
12. **`index.php`** — `display_errors` gated by `APP_DEBUG`; log file from
    `Config`.

## Complexity Tracking

| Complexity | Justification |
|-----------|---------------|
| Streaming aws-chunked decoder (line-oriented state machine) | Required for bounded memory on signed chunked uploads |
| Composite ETag computation during assembly | AWS requires `md5(concat(md5(part))) - N`; computing while copying avoids a second full read |
| Key rejection (throw instead of sanitize) | Only way to avoid silent overwrites on colliding keys |
| Cache invalidation on writes | Cheap (unlink one file) and removes surprise staleness |

## Rollout

- Unit tests updated for intentional behavior changes (ETag format, key
  rejection, date requirement, KeyCount).
- E2E `full_test.py` remains the integration gate (boto3).
- Docs updated: README (pt/en/zh links), `design-v2.en.md` config table.
