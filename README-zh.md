# PHP S3 兼容网关

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](https://opensource.org/licenses/MIT)
[![English](https://img.shields.io/badge/English-en-red)](./README.md)

一个轻量级的 PHP 实现的 S3 兼容对象存储服务器，使用本地文件系统作为存储后端。

## 功能特性

- S3 对象 API 兼容（PUT/GET/DELETE/HEAD）
- 存储桶 API：列出、创建、删除、HeadBucket、GetBucketLocation
- 批量 DeleteObjects（支持 `Quiet` 模式）
- 分片上传支持（create/UploadPart/complete/abort）
- AWS Signature V4 签名认证（已弃用 SigV2 / Bearer Token）
- 负载完整性校验（`x-amz-content-sha256` 及可选的 `Content-MD5`）
- 基于内容的 ETag（对象内容 MD5，PUT/HEAD/GET/List 全端点一致）
- 纯文件系统存储（无需数据库）
- 流式上传并限制大小（整数 KB，边写边限流）
- 可选的按密钥存储/对象配额与磁盘保留空间（非 S3 标准）
- 按密钥限制存储桶访问（List/Copy/Read/Write 全覆盖）
- ListObjects 结果缓存（写入后自动失效），优化大桶性能
- CORS 预检，显式声明允许/暴露的 header（不依赖 .htaccess）
- PHP 8.5 基线（类型化常量、`#[\SensitiveParameter]`、`json_validate`、
  `array_any`、`#[\NoDiscard]`）

## 仓库结构

```
backend-s3/          S3 数据平面和管理面板（PHP 8.5）
  src/               网关（SigV4、存储、配额）
  src/Admin/         控制平面（Twig + Basecoat Luma + SQLite）
  assets/admin/      编译后的面板 CSS/JS（已提交，运行时不需要 Node）
  admin-ui/          Tailwind/Basecoat 构建源（仅开发用）
  admin.php          面板 CLI：迁移、用户、TOTP、审计清理
data/                默认对象存储目录（位于 backend-s3/ 之外，已 gitignore）
config.ini           运行时配置（位于 Web 根目录之外，已 gitignore）
admin.sqlite         面板状态（位于 Web 根目录之外，已 gitignore）
```

所有代码运行在 **PHP 8.5**。面板是网关的一个模块，不是第二个框架：它与网关
共享运行时，并直接调用 `FileStorage`、`UsageStore` 和 `Config`。只有管理状态
（用户、会话、审计、登录尝试、配置变更历史）存放在 SQLite；对象和用量计数仍
以文件系统为唯一来源，因此面板关闭或缺少 `pdo_sqlite` 时，S3 数据平面仍可
正常工作。

## 设计文档

完整设计规范见 [design-v2.md](./design-v2.md)。


## 快速开始

1. **上传到网站**

需要 PHP **8.5+**。将 `backend-s3/` 的内容作为 S3 站点根目录上传（或使用
独立发布包，包内已把网关放在根目录）。不要把 `data/`、`config.ini`、`tmp/`
或仓库根目录暴露到 Web 服务器。

2. **配置**

创建 `../config.ini`（项目根目录的上级目录；在 monorepo 中即仓库的上级目录，
权限设为 `600`）。若项目根存在旧版 `.config.ini`，首次运行时自动迁移：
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

3. **开始使用**

使用任何 S3 兼容客户端连接：

```python
import boto3

s3 = boto3.client(
    's3',
    endpoint_url='https://your-domain.com',
    aws_access_key_id='key1',
    aws_secret_access_key='your-secret-key1',
    region_name='us-east-1',  # 可以填任意值
    verify=True
)

# 上传文件
s3.upload_file('local.txt', 'bucket', 'remote.txt')

# 下载文件
s3.download_file('bucket', 'remote.txt', 'local.txt')
```

## 部署拓扑

推荐使用同一份代码和同一个文档根目录，但配置两个主机名：

```
s3.example.com     -> 文档根: backend-s3/
admin.example.com  -> 文档根: backend-s3/   + ADMIN_HOST=admin.example.com
```

面板路径为 `/admin`。生产环境必须设置 `ADMIN_HOST`，这样才能把面板来源与
对象下载来源隔离（客户端上传的 HTML 对象不能在面板来源执行脚本）。开发环境
可留空以接受任意主机。

不要把仓库根目录设为文档根：`data/`、`config.ini`、`admin.sqlite`、`tmp/`、
`error_log` 必须位于 Web 根目录之外。如果主机不允许修改文档根，可将
`backend-s3/` 的内容作为 S3 站点根目录发布（独立发布包已是这种结构）。可
直接参考 [`deploy/`](./deploy/README.md) 中的 Apache、nginx 和共享主机示例。

## 配置

配置存储在 `../config.ini`（INI 格式，位于项目根目录的上级目录，避免 Web
暴露），文件权限设为 `600`。

运行时路径可以通过环境变量覆盖，无需修改项目：

| 环境变量 | 覆盖内容 |
|---|---|
| `S3_PROJECT_ROOT` | 相对路径使用的项目根目录 |
| `S3_CONFIG_FILE` | `config.ini` 的绝对路径 |
| `S3_DATA_DIR` | 对象存储目录 |
| `S3_TMP_DIR` | 列表缓存目录 |
| `S3_LOG_FILE` | 错误日志文件 |
| `S3_ADMIN_DB` | 面板 SQLite 数据库文件 |

`S3_*` 变量优先于同名 INI 配置。共享主机、容器和 E2E 测试套件可使用这些变量；
E2E 测试不会触碰真实的 `config.ini`。

**通用配置（`[general]`）**

| 变量 | 说明 | 默认值 |
|------|------|--------|
| `DATA_DIR` | 数据存储目录 | `<项目根>/data`（示例中为 `../data`） |
| `APP_DEBUG` | 应用调试模式 | `false` |
| `MAX_KEYS` | 单次列举最大返回对象数 | `100000` |
| `MAX_TIMESTAMP_SKEW` | 认证时间偏移最大秒数 | `300` |
| `MAX_UPLOAD_SIZE` | 单次请求 body 与单分片大小上限（KB） | `8192`（8MB） |
| `MAX_OBJECT_SIZE` | 整个对象大小上限（含分片合并，KB；`0` = 不限制） | `0` |
| `STORAGE_QUOTA` | 每个密钥的默认存储配额（KB；`0` = 不限制） | `0` |
| `MAX_OBJECTS` | 每个密钥的默认对象/inode 上限（`0` = 不限制） | `0` |
| `MIN_FREE_SPACE` | `DATA_DIR` 所在文件系统必须保留的可用空间（KB；`0` = 关闭） | `0` |
| `MULTIPART_UPLOAD_TTL` | 分片上传残留超时秒数，超时由清理脚本删除 | `86400` |
| `LIST_BUCKETS_CACHE_TIMEOUT` | ListObjects 结果缓存有效期（秒） | `60` |
| `TRUST_PROXY_HEADERS` | 是否信任 X-Forwarded-* 头（反向代理后开启） | `false` |
| `LOG_FILE` | 错误日志文件（默认在项目上级目录） | `../error_log` |
| `ADMIN_ENABLED` | 是否启用 `/admin` 面板 | `false` |
| `ADMIN_PATH` | 面板 URL 前缀（保留；会遮蔽同名 bucket） | `/admin` |
| `ADMIN_HOST` | 允许访问面板的主机名；留空表示任意主机 | 空 |
| `ADMIN_UPLOAD_KEY` | 面板上传使用的访问密钥；留空表示禁用上传 | 空 |
| `S3_PUBLIC_HOST` | 面板与 S3 不同主机时，预签名链接使用的公开主机名 | 空 |
| `ADMIN_DB` | 面板状态 SQLite 文件（默认在运行时根目录） | `../admin.sqlite` |
| `TMP_DIR` | 列表缓存目录（默认在项目上级目录） | `../tmp` |

**注意**：`DATA_DIR` 目录**不能**与网关文件在同一目录下。建议将其放在父目录下，避免暴露存储目录。

### 访问密钥配置

访问密钥使用 `keys.{access_key_id}` 格式配置：

```ini
[keys.my_access_key]
secret_key=your-secret-key
allowed_buckets=bucket1,bucket2
file_max_size=10240
```

| 字段 | 必填 | 说明 |
|------|------|------|
| `secret_key` | 是 | 认证密钥 |
| `allowed_buckets` | 否 | 可访问的存储桶列表（逗号分隔），或 `*` 表示所有（默认：`*`） |
| `file_max_size` | 否 | 单个**对象**最大大小（单位 KB），未设置则不限制 |
| `storage_quota` | 否 | 该密钥的总字节配额（KB），覆盖 `STORAGE_QUOTA`；`0` = 不限制 |
| `max_objects` | 否 | 该密钥的对象上限，覆盖 `MAX_OBJECTS`；`0` = 不限制 |

省略某个密钥的限制时继承全局默认值；显式写 `0` 表示该密钥不限制。

### 管理面板

面板是网关的可选模块，默认关闭；`ADMIN_ENABLED=false` 时不会改变任何 S3
行为（名为 `admin` 的 bucket 仍可正常使用）。

要求与初始化：

1. PHP `pdo_sqlite`（网关本身不需要）。
2. 启用并指定面板上传使用的密钥：
   ```ini
   [general]
   ADMIN_ENABLED="true"
   ADMIN_PATH=/admin
   ADMIN_HOST=             # 开发环境留空；生产设为 admin.example.com
   ADMIN_UPLOAD_KEY=tenant-a
   ```
3. 创建第一个用户（故意不提供远程初始化页面）：
   ```bash
   php backend-s3/admin.php migrate
   php backend-s3/admin.php user:create admin
   ```
4. 构建一次前端资源（仓库中已提交构建结果）：
   ```bash
   cd backend-s3
   npm ci && npm run build:admin
   ```

界面使用 Basecoat 1.3（Luma）并套用 shadcn preset `b6tOz1yIk`：olive 配色、
自托管 Inter 可变字体和默认 `0.625rem` 圆角。布局参考 shadcn 的
`dashboard-01` block（inset 侧边栏、渐变 KPI 卡片、SVG 面积图和审计表格），
但用 Twig + Basecoat 复刻，因为 `dashboard-01` 本身仅支持 React。内容宽度限制为
`max-w-7xl`，并使用独立的页面标题栏。登录和 TOTP 使用带自托管插图面板的分栏卡片。
编译后的资源位于 `assets/admin/`，由 PHP 直接提供，运行时不需要 Node。

功能：仪表盘（KPI 卡片、按 bucket 的 SVG 图表、可筛选审计表格）、bucket 创建/删除、对象
浏览/下载/删除、按 `ADMIN_UPLOAD_KEY` 计量并遵守该密钥配额（`file_max_size`、
`MAX_OBJECT_SIZE`、`MIN_FREE_SPACE`）的上传、访问密钥增删改与轮换、全局配置
（限制、admin host、上传密钥、错误日志）、multipart 清理、用量重建、审计日志
和可选 TOTP。

所有 CRUD 列表都是 Basecoat 表格；新建/编辑表单在 Basecoat Dialog 模态框中打开。
删除等破坏性操作使用 shadcn 风格的 Alert Dialog（Cancel + destructive 按钮，不要求
输入名称，Esc 和点击遮罩不会关闭）。列表模式和审计操作筛选使用 Basecoat Combobox，
行操作使用 Dropdown Menu。表单采用响应式校验，错误显示在字段下方（`data-invalid`、
`aria-invalid`、`role="alert"`），服务端校验失败后也会按字段回显。

安全要点：

- 密码使用 Argon2id；会话存放在 SQLite，可撤销（`user:disable` + 退出登录），
  HTTPS 下使用 `__Host-` Cookie。
- 所有写操作均为 POST + CSRF、带限流并写入审计表。
- 面板下载始终使用 `Content-Disposition: attachment` 和
  `application/octet-stream`，确保存储的 HTML 对象不会在面板来源执行。
- `config.ini` 写入是原子操作（临时文件 + rename），带校验、`flock`、
  `config.ini.bak-*` 备份和 `0600` 权限；保存时 INI 注释会重新生成。
- 生产环境务必设置 `ADMIN_HOST`。留空时面板与网关同源，任何客户端上传的
  HTML 对象都可能在该来源执行脚本。
- 2FA 通过 CLI 管理：`totp:enable`、`totp:confirm`、`totp:disable`；
  `audit:purge` 用于执行审计保留策略。

### 存储限制（非 S3 标准扩展）

以下能力**不存在于** AWS S3 或 Cloudflare R2。S3/R2 没有按桶或按密钥的存储上限：
容量由计费/账户限制控制，磁盘或 inode 耗尽对客户端不可见。依赖
`QuotaExceeded`、`InsufficientStorage`、`storage_quota` 或 `max_objects`
的代码在其它 S3 服务上不会得到相同行为。

```ini
[general]
# 已存储字节上限（对象 + 上传中的分片），1 GB；0 = 不限制
STORAGE_QUOTA=1048576
# 对象/inode 上限，0 = 不限制
MAX_OBJECTS=50000
# DATA_DIR 文件系统至少保留 1 GB 可用空间，0 = 关闭
MIN_FREE_SPACE=1048576
# 整个对象上限（含分片合并），0 = 不限制
MAX_OBJECT_SIZE=0

[keys.tenant-a]
secret_key=...
allowed_buckets=tenant-a
# 可选的按密钥覆盖（KB / 对象数）
storage_quota=524288
max_objects=25000
```

执行规则：

- **按密钥，不按桶。** 密钥的用量等于其 `allowed_buckets` 中所列桶的用量之和
  （`*` 表示所有桶）。多个密钥共享同一个桶时共享同一份用量；需要隔离时请为
  每个租户分配独立桶。
- **上传中的分片计入用量。** 分片在完成、取消或被 `cleanup_multipart.php`
  按 TTL 清理前，一直占用配额和 inode 名额。
- **并发下配额是软限制。** 每个请求都会按当前用量检查，但并发请求可能短暂
  超出，最多约为 `并发数 × MAX_UPLOAD_SIZE`。
- **计数保存在 `data/.usage.json`**，在锁保护下原子更新；文件缺失或损坏时会
  自动重建。崩溃或恢复备份后运行 `php backend-s3/reconcile_usage.php` 校准。
- **`MAX_OBJECTS` 是逻辑 inode 上限**，不是文件系统剩余 inode 数（PHP 不暴露
  `statvfs`）。目录和临时文件也会消耗 inode，请留出余量并用 `df -i` 监控。
- **`MIN_FREE_SPACE`** 在写入前和写入过程中检查文件系统。默认关闭；生产环境
  建议设置为 1 GB（`1048576`）。

错误响应：

| 代码 | HTTP | 含义 |
|---|---|---|
| `QuotaExceeded` | 403 | 按密钥的字节或对象配额已用尽 |
| `InsufficientStorage` | 507 | 将突破 `MIN_FREE_SPACE` 保留空间 |

> **行为变更（分片上传）：** 在这些限制加入前，`MAX_UPLOAD_SIZE` 也会校验
> 合并后的对象，因此分片上传无法超过该值。现在 `MAX_UPLOAD_SIZE` 只限制单次
> 请求/单个分片；请使用 `MAX_OBJECT_SIZE`（或 `file_max_size`）限制整个对象。
> 同时，`file_max_size` 现在在 `CompleteMultipartUpload` 时按**总大小**校验，
> 而不是按分片校验。

## 支持的操作

- 存储桶：列出、创建、删除、HeadBucket、GetBucketLocation
- 对象：上传、下载、获取元数据、删除、复制、列表、批量删除（DeleteObjects）
- 分片：创建、上传、完成、取消、列表

`DeleteObjects` 支持 S3 的 `Quiet` 模式：发送 `<Quiet>true</Quiet>` 时只返回错误。
当客户端发送 `Content-MD5` 时，PUT 和 UploadPart 会校验摘要。

## 存储

对象存储在：`{DATA_DIR}/{bucket}/{key}`。默认是 `<项目根>/data`；生产环境通常
配置 `DATA_DIR=../data`（位于 Web 根目录之外）。

## 维护

定期运行 `php backend-s3/cleanup_multipart.php`（如通过 crontab）清理放弃的
分片上传残留：

```
0 3 * * * /usr/bin/php /path/to/simple-php-s3-server/backend-s3/cleanup_multipart.php
```

启用配额后，在崩溃、恢复备份或手动修改 `data/` 后重建用量计数：

```bash
php backend-s3/reconcile_usage.php           # 重建并打印汇总
php backend-s3/reconcile_usage.php --check   # 只打印当前计数
```

该脚本与网关使用相同的 `config.ini` 和 `S3_*` 覆盖规则。

## 已知限制

### 包含 `..`、`//` 或 `./` 片段的 Key 会被拒绝

磁盘上规范形式会与其它 Key 冲突的 Key（如 `a//b`、`a/./b`、`a/../b` 会坍缩为 `a/b`）会返回 `InvalidRequest`（400），而不是被静默合并（那会导致数据被覆盖）。Key 中的 `+` 是字面字符（S3 语义）；真正的加号请编码为 `%2B`。

### ETag 为内容摘要

ETag 是对象内容的 MD5（按需从磁盘计算），并且在**所有端点间保持一致**（PUT、Copy、HEAD、GET、ListObjects 以及分片 `CompleteMultipartUpload`）。AWS 的组合分片格式（`md5(md5(part1)..md5(partN))-N`）**有意不输出**：那需要持久化逐对象元数据，而纯文件系统设计刻意避免。依赖 AWS 组合分片 ETag 的工具（如 rclone/s3cmd/s5cmd）应针对本网关关闭该校验。

由于 ETag 从磁盘实时计算，即使绕过 API 直接写文件也能保持一致，代价是 HEAD/GET/Range 请求以及 ListObjects/ListParts 缓存未命中时需要完整读盘。

### aws-chunked 分片签名不校验

`aws-chunked` 帧格式（`STREAMING-AWS4-HMAC-SHA256-PAYLOAD`）会被解码，但每个分片的签名和尾部校验（`x-amz-checksum-*`）不做密码学校验。解码后的长度受上传大小限制，并与 `x-amz-decoded-content-length`（普通 body 则与 `Content-Length`）比对，因此被截断或格式错误的 body 会返回 `IncompleteBody`（400）而不是被静默存储。使用 `STREAMING-UNSIGNED-PAYLOAD-TRAILER` 的请求同样被接受（忽略 trailers）。

### 不支持 MinIO 客户端

本网关**不支持 Python 版本** MinIO 客户端。其会在 `Authorization` 头中插入换行符（`\n`），这违反了 HTTP 规范：

```
Authorization: AWS4-HMAC-SHA256 Credential=key/date/\n /s3/aws4_request, ...
```

这会导致 Apache 无法正常解析请求。LiteSpeed 可以正常处理。Nginx 未测试。

请使用 AWS CLI、boto3 或其他标准 S3 客户端。

### PHP 8.6 仍为实验性

生产目标为 PHP 8.5。PHP 8.6（2026-11-19 发布）已稳定，PHPUnit/PHPStan/Rector
套件通过实验性 CI job 在 8.6 上运行，但 composer 平台固定为 `8.5.99`，等到
下一次计划内的运行时升级再切换。运行时路径中没有自带 PHP 支持矩阵的框架，
因此升级 8.6 只是排期问题。

## 开发

要求：PHP 8.5、Composer 2、Node 22（仅用于重建面板资源），以及带 `boto3`
的 Python 3（用于 S3 E2E）。

```bash
cd backend-s3
composer install
composer test             # PHPUnit 13（网关 + 面板）
composer analyse          # PHPStan（level 5）
composer rector           # Rector dry-run（PHP 8.5 set）
composer check            # test + analyse + rector
composer test:e2e         # 基于 boto3 的 E2E（PHP 内置服务器）
composer test:e2e:admin   # 面板 HTTP E2E
npm ci && npm run build:admin   # 重建 assets/admin/*
php admin.php user:create admin # 创建面板用户
```

`composer.json` 固定 `"php": "~8.5.0"`，并将 `config.platform.php` 设为
`8.5.99`，确保依赖解析与共享运行时一致。

## 许可证

MIT
