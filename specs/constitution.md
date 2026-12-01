# Project Constitution

Single source of truth for the design principles that every change to the
PHP S3 Compatible Gateway must respect. Any plan that violates a principle
must justify the violation explicitly in its Constitution Check section.

## Principles

1. **Filesystem is the source of truth.**
   Objects are files, buckets are directories. Metadata (size, mtime, mime,
   etag) is derived from the filesystem. No database. Sidecar metadata is
   allowed only where recomputing on demand would be prohibitively expensive
   (currently: none). Aggregate, rebuildable caches (listing scan cache and
   `.usage.json` quota counters) are not metadata: they must be reconstructible
   from the filesystem at any time.

2. **Security before convenience.**
   Authorization (bucket ACLs, path traversal, payload integrity) must fail
   closed: unknown access keys, unknown buckets and ambiguous inputs are
   denied by default. Silent data corruption/overwrite is treated as a
   security bug (e.g., colliding keys must be rejected, not merged).

3. **S3 fidelity with minimalism.**
   Implement the documented S3 subset with AWS-conformant error codes,
   ETag semantics and XML shapes. Exclude ACL, versioning, lifecycle, SSE,
   replication. Do not invent new API surface.

4. **Error boundary convergence.**
   Clients receive fixed S3 error codes and short messages. Internal details
   (stack traces, filesystem paths, secrets) go only to server-side logs.

5. **Bounded memory.**
   Request bodies are streamed to disk with a byte budget enforced while
   streaming; no endpoint may buffer an unbounded body in memory.

6. **Backward compatibility.**
   The data directory layout (`{data}/{bucket}/{key}` and
   `{bucket}/.multipart/{uploadId}`), the `config.ini` format and the
   supported S3 operations are stable. New optional config keys must have
   safe defaults.

7. **Modern PHP.**
   PHP 8.5+, `declare(strict_types=1)`, typed properties and class
   constants, readonly dependencies, strict comparisons, `hash_equals` for
   secret comparison, `#[\SensitiveParameter]` on secret-bearing parameters,
   atomic writes (temp file + rename). Static analysis (PHPStan) and Rector
   run in CI; PHP 8.6 is adopted only after Laravel publishes support for it.

8. **Separated data and control planes.**
   `backend-s3/` is the S3 data plane; `backend-panel/` is the administrative
   control plane. The panel never writes object files directly: object and
   bucket operations go through the S3 API. The panel may read/write
   `config.ini` atomically and perform read-only scans for statistics. Object
   metadata remains filesystem-only; the panel database stores only panel
   concerns (users, audit log, settings).

9. **Non-standard extensions are opt-in and documented.**
   Features that AWS S3 and Cloudflare R2 do not provide (per-key storage and
   object quotas, free-space reserve) must default to disabled (`0`), be
   configured through optional keys and be documented as non-standard,
   including their error codes (`QuotaExceeded`, `InsufficientStorage`) and
   operational caveats. Portable S3 clients must keep working with the
   defaults.

## Governance

- Security-related changes require regression tests proving the attack is
  closed (auth bypass, traversal, size bypass, integrity bypass).
- Breaking behavior changes (e.g., ETag format, key rejection rules) must be
  documented in the spec, the design document and the release notes.
- Plans are checked against this constitution; violations must be justified.
