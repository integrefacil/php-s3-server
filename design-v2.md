# Design Document v2

## 1. 核心目标

基于本地文件系统实现一个轻量、S3 兼容的 API 网关（PHP 8.5+）。聚焦核心 S3 操作，使用文件夹模拟 Bucket、文件模拟 Object，不引入数据库与独立元数据存储。

### 1.1 仓库结构

本仓库包含两个可独立部署的后端：

- `backend-s3/` —— 数据平面（本网关）。
- `backend-s3/src/Admin/` —— 可选的网关内管理面板；`admin-ui/` 为构建源，`assets/admin/` 为已提交的编译产物。面板与网关共享 PHP 8.5 运行时，直接调用 `FileStorage`、`UsageStore` 和 `Config`；只有管理状态（用户、会话、审计、登录尝试、配置历史）存放在 SQLite，对象和用量计数仍以文件系统为唯一来源。

两者都固定使用 PHP 8.5。运行时文件位于 S3 Web 根目录之外：`data/` 默认在项目根目录，`config.ini`、`tmp/`、`error_log` 默认在项目上级目录。可通过 `S3_PROJECT_ROOT`、`S3_CONFIG_FILE`、`S3_DATA_DIR`、`S3_TMP_DIR`、`S3_LOG_FILE` 环境变量覆盖这些位置。

## 2. 设计原则

- **最小化**：明确排除 ACL、Versioning、Object Lock、Lifecycle、Server-Side Encryption、跨区域复制等非核心能力。
- **文件系统即真源**：所有元数据（size / mtime / mime / etag）从文件系统实时读取，无独立元数据存储。
- **错误边界收敛**：对外响应固定 S3 错误码与简短消息，内部细节仅写入日志。
- **保持兼容**：不破坏现有数据目录结构与配置文件格式。
- **现代 PHP**：使用 PHP 8.5+，`declare(strict_types=1)`、类型化常量、只读依赖、`#[\SensitiveParameter]`、`json_validate()`、`array_any()` 以及按需使用的 `#[\NoDiscard]`。CI 中运行 PHPStan 与 Rector。

## 3. 架构总览

请求生命周期（单一入口）：

```
HTTP 请求
   │
   ▼
入口脚本  ── 设置错误处理 / 时区(UTC) / 加载依赖
   │
   ▼
路由分发
   │
   ├─ 1. OPTIONS 预检 → 直接 200（允许所有主机跨域）
   ├─ 2. 早期请求大小检查  （基于 Content-Length 头拒绝超大请求）
   ├─ 3. 认证               （返回 accessKeyId）
   ├─ 4. 按键级配额校验      （取 header 与 body 长度的较大值）
   └─ 5. 分发 → 按 方法 / bucket / key / 查询参数 路由到控制器
                │
                ▼
      Bucket / Object / Multipart 控制器
                │
                ▼
      文件存储层（路径解析 + 元数据读取）
                │
                ▼
      本地文件系统（data/）
```

异常处理统一在路由层：业务异常转为对应 HTTP 状态码与 XML 错误体；参数校验异常转为 `InvalidRequest`；其他未预期异常转为 `InternalError`（500），日志记录完整堆栈。

## 4. 支持的 S3 操作

### 4.1 Bucket

| 操作 | 方法 | 路径 | 说明 |
| --- | --- | --- | --- |
| ListBuckets | GET | `/` | 列出 data 目录下所有合法 bucket 子目录 |
| CreateBucket | PUT | `/{bucket}` | 创建目录，已存在返回 `BucketAlreadyExists` (409) |
| DeleteBucket | DELETE | `/{bucket}` | 仅空 bucket 可删（含 `.multipart` 残留时自动清理）；检查与删除非原子，允许并发竞态 |
| HeadBucket | HEAD | `/{bucket}` | bucket 存在返回 200，不存在返回 404；无响应 body |
| GetBucketLocation | GET | `/{bucket}?location` | 返回空的 `LocationConstraint`（us-east-1 语义） |
| ListObjects (V1) | GET | `/{bucket}` | 支持 `prefix` / `marker` / `max-keys` / `delimiter` / `encoding-type` |
| ListObjectsV2 | GET | `/{bucket}?list-type=2` | 支持 `prefix` / `continuation-token` / `start-after` / `fetch-owner` / `delimiter` / `encoding-type` |

> `max-keys` 上限由 `MAX_KEYS` 配置（默认 100000）；`continuation-token` 采用 URL-safe base64(`lastKey`) 编码。

> **结果缓存**：为缓解大 bucket 全量扫描的磁盘压力，将完整扫描结果缓存于 `{TMP_DIR}/listbuckets/{bucket}.json`。格式为 JSON 数组，每元素为 `[key, size, mtime, etag]` 四元组（紧凑存储，避免字段名冗余）。若缓存文件存在且年龄（按文件 mtime 判断）小于 `LIST_BUCKETS_CACHE_TIMEOUT`（默认 60 秒），直接载入并在内存中执行 prefix 过滤、delimiter 分组与分页；否则重新扫描文件系统并更新缓存。带分页参数（marker / continuation-token / max-keys / delimiter / prefix）的请求同样走缓存，复用同一份完整扫描结果。API 写入（PUT/DELETE/COPY/分片完成）会立即失效缓存；仅当绕过 API 直接写文件时，TTL 内才可能返回旧列表。

> **已知限制**：缓存未命中时仍递归扫描整个 bucket 目录后排序分页。后续可按纯文件系统特性进一步优化：prefix 命中真实子目录时直接进入该子目录扫描（目录收敛）；使用 delimiter 时只扫描到该层级（提前截断）；利用目录项字典序对 marker 做目录内二分定位。

### 4.2 Object

| 操作 | 方法 | 路径 | 说明 |
| --- | --- | --- | --- |
| PutObject | PUT | `/{bucket}/{key}` | body 流式写入磁盘，边写边限流（per-key / 全局上限）；超过 `MAX_UPLOAD_SIZE` 的大文件必须走 Multipart；客户端发送的 `Content-MD5` 在提交前校验 |
| CopyObject | PUT | `/{bucket}/{key}` | 通过 `X-Amz-Copy-Source` 头触发，服务端复制 |
| GetObject | GET | `/{bucket}/{key}` | 支持 `Range: bytes=` 单段范围请求（206） |
| HeadObject | HEAD | `/{bucket}/{key}` | 返回 size/content-type/etag/last-modified/accept-ranges |
| DeleteObject | DELETE | `/{bucket}/{key}` | 删除后清理空目录 |
| DeleteObjects | POST | `/{bucket}?delete` | 批量删除，单次上限 1000 key，XML 请求/响应；支持 `Quiet` 模式 |

### 4.3 Multipart Upload

| 操作 | 方法 | 路径 | 说明 |
| --- | --- | --- | --- |
| CreateMultipartUpload | POST | `/{bucket}/{key}?uploads` | 返回 32 位 hex `uploadId` |
| UploadPart | PUT | `/{bucket}/{key}?partNumber=N&uploadId=ID` | partNumber ∈ [1, 10000]；客户端发送的 `Content-MD5` 在提交前校验 |
| CompleteMultipartUpload | POST | `/{bucket}/{key}?uploadId=ID` | 组装时按 part 内容校验 ETag 后原子组装；最终 ETag 为内容 MD5（与 HEAD/GET/List 一致） |
| AbortMultipartUpload | DELETE | `/{bucket}/{key}?uploadId=ID` | 删除 `.multipart/{uploadId}` 目录 |
| ListParts | GET | `/{bucket}/{key}?uploadId=ID` | 按 partNumber 升序返回 |

> **残留清理**：客户端放弃未 abort 或进程崩溃时，`.multipart/{uploadId}` 会残留。项目根提供 `cleanup_multipart.php` 脚本，清理超过 `MULTIPART_UPLOAD_TTL`（默认 86400 秒）的分片目录，建议通过 crontab 定期执行。

## 5. 认证与授权

支持 2 种认证方式，由认证模块统一调度：

| 方式 | 触发条件 | 说明 |
| --- | --- | --- |
| AWS SigV4 (Header) | `Authorization: AWS4-HMAC-SHA256 ...` | 完整支持，含 `SignedHeaders` / `x-amz-content-sha256` |
| Presigned URL (SigV4) | 查询参数含 `X-Amz-Credential` | 部分支持：仅 GET 对象；payload 固定为 `UNSIGNED-PAYLOAD`；`X-Amz-Expires` ∈ [1, 604800] |

> SigV2 与 Bearer Token 已弃用，不再支持。

通用约束：

- 时间偏移上限由 `MAX_TIMESTAMP_SKEW` 配置（默认 300 秒），超限返回 `ExpiredToken`。
- Bucket 权限：每个 access key 可配置 `allowed_buckets`（`*` 表示全部）。
- HEAD/GET 签名兼容回退：当签名不匹配时尝试另一种方法，规避部分 Web 服务器把 HEAD 转发为 GET 的行为。

## 6. 请求与存储限制

采用请求、对象、按键配额和文件系统四层检查：

1. **早期检查**（认证前）：基于声明的大小与 `MAX_UPLOAD_SIZE` 比较，拒绝超大请求，避免读 body。
2. **流式预算**（PUT object / UploadPart）：边写边按 `min(MAX_UPLOAD_SIZE, MAX_OBJECT_SIZE, file_max_size, 剩余配额)` 限流；body 不会整体进内存，伪造 `Content-Length` 也无法绕过配额。
3. **缓冲 body 上限**（POST XML 端点）：`DeleteObjects` / `CompleteMultipartUpload` 的 body 按 `MAX_UPLOAD_SIZE` 读取，超出返回 `EntityTooLarge`。
4. **Multipart 组装检查**：合并后的对象在替换目标前，按 `MAX_OBJECT_SIZE`、`file_max_size`（整个对象）和按键配额校验。
5. **文件系统保护**：写入前和写入过程中（每 4 MiB）检查 `MIN_FREE_SPACE`；会突破保留空间的写入返回 `InsufficientStorage` (507)。

`MAX_UPLOAD_SIZE`（默认 8MB）只限制单次请求/单个分片。更大的整对象应使用 Multipart，并用 `MAX_OBJECT_SIZE`（`0` = 不限制）或按键 `file_max_size` 限制总大小。这与旧行为不同：旧实现也会用 `MAX_UPLOAD_SIZE` 校验合并后的对象。

### 6.1 按密钥配额与 inode 上限（非标准）

AWS S3 和 Cloudflare R2 没有按密钥的存储或 inode 配额；容量属于计费/运维问题。这些限制是本地扩展：

- `STORAGE_QUOTA`（按键默认值，KB）和按键 `storage_quota`。
- `MAX_OBJECTS`（按键默认值）和按键 `max_objects`。
- 用量等于该密钥 `allowed_buckets` 中所有桶的用量之和（`*` = 全部）。多个密钥共享同一个桶时共享同一份用量，因此租户应使用独立桶。
- 用量包含**上传中的分片**，密钥无法通过只传分片不完成来绕过配额；取消或 TTL 清理后释放。
- 计数保存在 `data/.usage.json`（每个桶的 bytes、objects、pending bytes、pending parts），在 `flock` 保护下原子更新。文件缺失或损坏时在首次写入前从文件系统重建；崩溃/恢复后可用 `reconcile_usage.php` 校准。
- `MAX_OBJECTS` 统计已存对象和分片。它是逻辑 inode 上限，不是文件系统剩余 inode 数（PHP 不暴露 `statvfs`）；目录和临时文件也会消耗 inode，请留余量。
- 并发下配额是软限制：每个请求按当前用量检查，N 个并发请求最多可短暂超出 `N × MAX_UPLOAD_SIZE`。

错误：`QuotaExceeded` (403) 和 `InsufficientStorage` (507)。这两个错误码在 AWS S3 和 Cloudflare R2 中都不存在。

## 7. 存储布局

| 类型 | 路径 |
| --- | --- |
| 数据根目录 | `{project}/data/` （可由 `DATA_DIR` 配置，相对路径基于项目根） |
| Bucket | `{dataDir}/{bucket}` |
| Object | `{dataDir}/{bucket}/{key}` （key 中的 `/` 映射为目录层级） |
| Multipart Parts | `{dataDir}/{bucket}/.multipart/{uploadId}/{partNumber}` |
| 用量计数（配额） | `{dataDir}/.usage.json` + `{dataDir}/.usage.lock`（每桶 bytes、objects、pending parts） |
| List 扫描结果缓存 | `{TMP_DIR}/listbuckets/{bucket}.json`（JSON 数组，每元素 `[key, size, mtime, etag]`）；`TMP_DIR` 配置，默认 `{projectParent}/tmp` |
| 错误日志 | `LOG_FILE` 配置，默认 `{projectParent}/error_log`（位于 Web 根之外） |

约定：

- `.multipart` 为保留目录名，Object key 的任意段不得为 `.multipart`。
- Bucket 名校验：3-63 字符、小写字母/数字/`-`/`.`、首尾为字母数字、不含连续 `.`、非 IP 地址、非 `xn--` 前缀、非 Windows 保留设备名。
- Key 清洗：长度 ≤ 1024；URL 解码；丢弃空 / `.` / `..` 段；拒绝控制字符与 Windows 非法字符（`: * ? " < > |`）。
- `uploadId` 校验：32 位 hex，防止路径遍历。
- 原子写入：整体上传与多段组装均先写入临时文件再原子替换目标文件，失败回滚不污染原对象。

## 8. 元数据策略

无独立元数据存储，全部由存储层实时读取：

| 字段 | 来源 |
| --- | --- |
| size | 读取文件大小 |
| mtime | 读取文件修改时间（UTC 输出） |
| mime | 通过 MIME 检测推断，失败回退 `application/octet-stream` |
| etag | 内容 MD5（AWS 语义）：恒为 `md5(content)`，PUT / Copy / HEAD / GET / ListObjects / CompleteMultipartUpload 全端点一致 |

> ETag 从磁盘按需重算（`md5_file`，进程内按 path+size+mtime 记忆化），即使绕过 API 直接写文件也能保持一致；列表缓存（默认 60s TTL）摊薄该开销。代价是 HEAD/GET/Range 请求以及 ListObjects/ListParts 缓存未命中时需完整读盘。AWS 的组合分片 ETag（`md5(md5(part1)..md5(partN))-N`）有意不输出，因为那需要持久化逐对象元数据。

## 9. 错误处理

- 所有业务异常携带 S3 错误码、消息、HTTP 状态码与资源标识。
- 响应体为 XML（`Content-Type: application/xml`），包含 `Code` / `Message` / `Resource` / `RequestId`（随机标识）。
- 错误码清单：

| S3 Code | HTTP | 触发场景 |
| --- | --- | --- |
| AccessDenied | 401 | 缺失/无效认证 |
| InvalidAccessKeyId | 403 | access key 不存在 |
| SignatureDoesNotMatch | 403 | 签名校验失败 |
| NoSuchBucket | 404 | bucket 目录不存在 |
| NoSuchKey | 404 | object 文件不存在 |
| NoSuchUpload | 404 | multipart uploadId 不存在 |
| BucketAlreadyExists | 409 | createBucket 冲突 |
| BucketNotEmpty | 409 | deleteBucket 时非空 |
| InvalidBucketName | 400 | bucket 名校验失败 |
| InvalidRequest | 400 | 参数错误 / `InvalidArgumentException` |
| MalformedXML | 400 | 请求 XML 解析失败 |
| InvalidPart | 400 | part 文件缺失或 ETag 不匹配 |
| InvalidRange | 416 | Range 不可满足 |
| EntityTooLarge | 400 | 超出 `MAX_UPLOAD_SIZE`、`MAX_OBJECT_SIZE` 或 `file_max_size` |
| QuotaExceeded | 403 | 按密钥的字节或对象配额已用尽（非标准） |
| InsufficientStorage | 507 | 将突破 `MIN_FREE_SPACE` 保留空间（非标准） |
| XAmzContentSHA256Mismatch | 400 | 签名 payload 哈希与实际 body 不符 |
| BadDigest | 400 | `Content-MD5` 与实际 body 不符 |
| InvalidDigest | 400 | `Content-MD5` 不是合法的 16 字节 base64 |
| IncompleteBody | 400 | body 短于 `Content-Length` / `x-amz-decoded-content-length`，或 aws-chunked 帧被截断/格式错误 |
| ExpiredToken | 400 | 时间偏移过大或 presigned URL 过期 |
| MethodNotAllowed | 405 | 不支持的 HTTP 方法 |
| InternalError | 500 | 未预期异常 |

## 10. 配置

配置文件位于 `../config.ini`（项目上级目录），应设置文件权限 `600` 防止其他用户读取密钥。INI 格式，分 `general` 与若干 `keys.{accessKeyId}` section。

**通用配置（`[general]`）**

| 配置项 | 必填 | 默认值 | 说明 |
| --- | --- | --- | --- |
| DATA_DIR | 否 | `../data` | 数据根目录，相对路径基于项目根 |
| APP_DEBUG | 否 | `false` | 是否开启调试日志 |
| MAX_KEYS | 否 | `100000` | 最大返回对象数 |
| MAX_TIMESTAMP_SKEW | 否 | `300` | 时间偏移最大秒数 |
| MAX_UPLOAD_SIZE | 否 | `8192` | 单次请求 body 与单分片大小上限，单位 KB（默认 8MB） |
| MAX_OBJECT_SIZE | 否 | `0` | 整个对象上限（含分片合并），单位 KB；`0` = 不限制 |
| STORAGE_QUOTA | 否 | `0` | 每个密钥的默认存储配额，单位 KB；`0` = 不限制 |
| MAX_OBJECTS | 否 | `0` | 每个密钥的默认对象/inode 上限；`0` = 不限制 |
| MIN_FREE_SPACE | 否 | `0` | 数据所在文件系统必须保留的可用空间，单位 KB；`0` = 关闭 |
| MULTIPART_UPLOAD_TTL | 否 | `86400` | 分片上传残留超时秒数，超时由清理脚本删除 |
| LIST_BUCKETS_CACHE_TIMEOUT | 否 | `60` | ListObjects 结果缓存有效期，单位秒 |
| TRUST_PROXY_HEADERS | 否 | `false` | 是否信任 X-Forwarded-*（反向代理后开启） |
| LOG_FILE | 否 | `../error_log` | 错误日志文件；相对路径基于项目根解析，默认位于项目上级目录 |
| TMP_DIR | 否 | `../tmp` | 列表缓存目录；相对路径基于项目根解析，默认位于项目上级目录 |

**按键配置（`[keys.{accessKeyId}]`）**

| 配置项 | 必填 | 默认值 | 说明 |
| --- | --- | --- | --- |
| secret_key | 是 | - | 密钥 |
| allowed_buckets | 否 | `*`（不限制） | 允许访问的 bucket，逗号分隔 |
| file_max_size | 否 | `0`（不限制） | 整个对象大小上限，单位整数 KB |
| storage_quota | 否 | 继承 `STORAGE_QUOTA` | 该密钥的字节配额（KB）；显式 `0` = 不限制 |
| max_objects | 否 | 继承 `MAX_OBJECTS` | 该密钥的对象/inode 上限；显式 `0` = 不限制 |

## 11. 依赖与运行环境

- PHP ≥ 8.5（固定 `~8.5.0`；`config.platform.php` = `8.5.99`）
- `spatie/array-to-xml` ^3.4 —— XML 响应生成
- `symfony/filesystem` ^7.4（LTS）—— 路径规范化（`Path` 工具类）
- 开发依赖：`phpunit/phpunit` ^13、`phpstan/phpstan` ^2、`rector/rector` ^2
- 入口：`backend-s3/index.php`，建议置于 PHP-FPM / Apache + mod_php 之后；如置于反向代理后，按需开启 `TRUST_PROXY_HEADERS`。
- 维护脚本：`backend-s3/cleanup_multipart.php`，建议通过 crontab 定期执行，清理超时的分片上传残留。
- CI：PHP 8.5（必需）+ 实验性的 PHP 8.6 job。运行时没有自带 PHP 支持矩阵的框架，升级 8.6 只是排期问题。

## 12. 明确不做（Out of Scope）

- ACL / Bucket Policy / IAM 策略
- Versioning / Object Lock / Lifecycle
- 服务端加密（SSE-S3 / SSE-KMS / SSE-C）
- 跨区域复制、传输加速
- 完整的 Presigned URL（POST / PUT 不支持）
- 多段上传的 `x-amz-server-side-encryption`、`x-amz-storage-class` 等扩展头
- aws-chunked 分片签名与 checksum trailers 的密码学校验（`STREAMING-*-TRAILER` 请求被接受，trailers 被忽略）
- 虚拟主机风格寻址（host-style bucket），仅支持 path-style
- SigV2 与 Bearer Token 认证（已弃用）
