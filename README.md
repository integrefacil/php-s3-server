# PHP S3 Compatible Gateway

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](https://opensource.org/licenses/MIT)
[![中文文档](https://img.shields.io/badge/%E4%B8%AD%E6%96%87-zh-red)](./README-zh.md)

A lightweight S3-compatible object storage server implemented in PHP, using local filesystem as storage backend.

## Features

- S3 Object API compatibility (PUT/GET/DELETE/HEAD)
- Bucket API: List/Create/Delete, HeadBucket and GetBucketLocation
- Batch DeleteObjects, including `Quiet` mode
- Multipart upload support (create/UploadPart/complete/abort)
- AWS Signature V4 authentication (SigV2 / Bearer Token deprecated)
- Payload integrity verification (`x-amz-content-sha256` and optional `Content-MD5`)
- Content-based ETags (MD5 of object content, consistent across PUT/HEAD/GET/List)
- Pure filesystem storage (no database required)
- Per-key upload size limits (integer KB), enforced while streaming
- Per-key bucket access control (enforced on List/Copy/Read/Write)
- ListObjects result caching for large buckets (invalidated on writes)
- CORS preflight with explicit allowed/exposed headers (works without .htaccess)

## Design Document

See [design-v2.en.md](./design-v2.en.md) for the full design specification.

## Quick Start

1. **Upload to your web server**

Upload all files to your website root directory.

2. **Configure**

Create `../config.ini` (parent directory of the project, set permission `600`). If a legacy `.config.ini` exists in the project root, it is automatically migrated on first run:
```ini
[general]
DATA_DIR=../data
APP_DEBUG=false

[keys.key1]
secret_key=your-secret-key1
allowed_buckets=bucket1,bucket2
file_max_size=10240

[keys.key2]
secret_key=your-secret-key2
allowed_buckets=bucket3

[keys.admin_key]
secret_key=admin-secret-key
```

3. **Start using**

Connect using any S3-compatible client:

```python
import boto3

s3 = boto3.client(
    's3',
    endpoint_url='https://your-domain.com',
    aws_access_key_id='key1',
    aws_secret_access_key='your-secret-key1',
    region_name='us-east-1',  # Can be any value
    verify=True
)

# Upload file
s3.upload_file('local.txt', 'bucket', 'remote.txt')

# Download file
s3.download_file('bucket', 'remote.txt', 'local.txt')
```

## Configuration

The configuration is stored in `../config.ini` (INI format), located in the parent directory of the project to avoid web exposure. Set file permission `600`.

**General (`[general]`)**

| Variable | Description | Default |
|----------|-------------|---------|
| `DATA_DIR` | Data storage directory | `../data` |
| `APP_DEBUG` | Application debug mode | `false` |
| `MAX_KEYS` | Max objects returned per listing | `100000` |
| `MAX_TIMESTAMP_SKEW` | Max auth timestamp skew (seconds) | `300` |
| `MAX_UPLOAD_SIZE` | Single-request/part size limit (KB) | `8192` (8MB) |
| `MULTIPART_UPLOAD_TTL` | Multipart residual timeout (seconds) | `86400` |
| `LIST_BUCKETS_CACHE_TIMEOUT` | ListObjects cache TTL (seconds) | `60` |
| `TRUST_PROXY_HEADERS` | Trust X-Forwarded-* headers | `false` |
| `LOG_FILE` | Error log file (default: project parent dir) | `../error_log` |
| `TMP_DIR` | Listing cache dir (default: project parent dir) | `../tmp` |

Do not put `DATA_DIR` in the same directory as the gateway files. It is recommended to put it in a parent directory to avoid exposing the storage directory. The log and cache directories also default to the parent directory for the same reason.

### Access Keys Configuration

Access keys are configured with the `keys.{access_key_id}` section format:

```ini
[keys.my_access_key]
secret_key=your-secret-key
allowed_buckets=bucket1,bucket2
file_max_size=10240
```

| Field | Required | Description |
|-------|----------|-------------|
| `secret_key` | Yes | The secret key for authentication |
| `allowed_buckets` | No | Comma-separated list of buckets, or `*` for all (default: `*`) |
| `file_max_size` | No | Max upload size in KB, unset means no limit |

## Supported Operations

- Bucket: List, Create, Delete, Head (HeadBucket), GetLocation
- Object: Put, Get, Head, Delete, Copy, List, DeleteObjects (batch)
- Multipart: Create, UploadPart, Complete, Abort, ListParts

`DeleteObjects` supports S3 `Quiet` mode: when `<Quiet>true</Quiet>` is sent,
only errors are returned. `Content-MD5` is validated on PUT and UploadPart
when the client sends it.

## Storage

Objects are stored at: `../data/{bucket}/{key}`

## Maintenance

Run `php cleanup_multipart.php` periodically (e.g. via crontab) to clean up abandoned multipart upload remnants:

```
0 3 * * * /usr/bin/php /path/to/simple-php-s3-server/cleanup_multipart.php
```

## Known Limitations

### Keys with `..`, `//` or `./` segments are rejected

Keys whose canonical filesystem form would collide with another key (`a//b`,
`a/./b`, `a/../b` → `a/b`) are rejected with `InvalidRequest` (400) instead of
being silently merged (which would overwrite data). A `+` in a key is a literal
character (S3 semantics); encode a real plus as `%2B`.

### ETags are content digests

ETags are the MD5 of the object content, computed on demand from disk, and are
**the same value across every endpoint** (PUT, Copy, HEAD, GET, ListObjects and
multipart `CompleteMultipartUpload`). The AWS composite multipart form
(`md5(md5(part1)..md5(partN))-N`) is intentionally **not** emitted: it would
require persisting per-object metadata, which the filesystem-only design avoids.
Tools that verify the AWS composite multipart ETag (e.g. rclone/s3cmd/s5cmd)
should disable that check for this gateway.

Since the ETag is recomputed from disk, it stays correct even for files written
outside the API — at the cost of a full read of the object on HEAD/GET/Range
requests and on ListObjects/ListParts cache misses.

### aws-chunked chunk signatures are not verified

`aws-chunked` framing (`STREAMING-AWS4-HMAC-SHA256-PAYLOAD`) is decoded but the
per-chunk signatures and trailers (`x-amz-checksum-*`) are not cryptographically
verified. The decoded length is bounded by the upload limit and validated
against `x-amz-decoded-content-length` (and `Content-Length` for plain bodies),
so a truncated or malformed body is rejected with `IncompleteBody` (400) instead
of being silently stored. Requests using `STREAMING-UNSIGNED-PAYLOAD-TRAILER`
are also accepted (trailers ignored).

### MinIO Client Not Supported

This gateway does **not** support MinIO client of Python. It inserts line breaks (`\n`) in the `Authorization` header, which violates HTTP specifications:

```
Authorization: AWS4-HMAC-SHA256 Credential=key/date/\n /s3/aws4_request, ...
```

This causes Apache to fail parsing the request. LiteSpeed handles this correctly. Nginx has not been tested.

Please use AWS CLI, boto3, or other standard S3 clients instead.

## License

MIT
