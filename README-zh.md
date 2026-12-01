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
- 按密钥限制存储桶访问（List/Copy/Read/Write 全覆盖）
- ListObjects 结果缓存（写入后自动失效），优化大桶性能
- CORS 预检，显式声明允许/暴露的 header（不依赖 .htaccess）

## 设计文档

完整设计规范见 [design-v2.md](./design-v2.md)。


## 快速开始

1. **上传到网站**

将所有文件上传到网站根目录。

2. **配置**

创建 `../config.ini`（项目上级目录，权限设为 `600`）。若项目根存在旧版 `.config.ini`，首次运行时自动迁移：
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

## 配置

配置存储在 `../config.ini`（INI 格式，位于项目上级目录，避免 Web 暴露），文件权限设为 `600`。

**通用配置（`[general]`）**

| 变量 | 说明 | 默认值 |
|------|------|--------|
| `DATA_DIR` | 数据存储目录 | `../data` |
| `APP_DEBUG` | 应用调试模式 | `false` |
| `MAX_KEYS` | 单次列举最大返回对象数 | `100000` |
| `MAX_TIMESTAMP_SKEW` | 认证时间偏移最大秒数 | `300` |
| `MAX_UPLOAD_SIZE` | 单次请求 body 与单分片大小上限（KB） | `8192`（8MB） |
| `MULTIPART_UPLOAD_TTL` | 分片上传残留超时秒数，超时由清理脚本删除 | `86400` |
| `LIST_BUCKETS_CACHE_TIMEOUT` | ListObjects 结果缓存有效期（秒） | `60` |
| `TRUST_PROXY_HEADERS` | 是否信任 X-Forwarded-* 头（反向代理后开启） | `false` |
| `LOG_FILE` | 错误日志文件（默认在项目上级目录） | `../error_log` |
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
| `file_max_size` | 否 | 最大上传大小（单位 KB），未设置则不限制 |

## 支持的操作

- 存储桶：列出、创建、删除、HeadBucket、GetBucketLocation
- 对象：上传、下载、获取元数据、删除、复制、列表、批量删除（DeleteObjects）
- 分片：创建、上传、完成、取消、列表

`DeleteObjects` 支持 S3 的 `Quiet` 模式：发送 `<Quiet>true</Quiet>` 时只返回错误。
当客户端发送 `Content-MD5` 时，PUT 和 UploadPart 会校验摘要。

## 存储

对象存储在：`../data/{bucket}/{key}`

## 维护

定期运行 `php cleanup_multipart.php`（如通过 crontab）清理放弃的分片上传残留：

```
0 3 * * * /usr/bin/php /path/to/simple-php-s3-server/cleanup_multipart.php
```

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

## 许可证

MIT
