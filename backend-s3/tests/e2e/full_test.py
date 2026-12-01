#!/usr/bin/env python3
"""
full_test.py — PHP S3 兼容网关全 API 实测脚本

自动完成：
  1. 生成临时 config.ini 与临时数据目录（通过 S3_* 环境变量隔离）
  2. 启动 PHP 内置服务器
  3. 用 boto3 逐一测试 Bucket / Object / Multipart 全部 API（含错误路径）
  4. 输出彩色通过/失败报告
  5. 无论成功失败，退出时清理临时数据与配置

也可指向已运行的服务器：
  S3GW_ENDPOINT=http://localhost:8080 python backend-s3/tests/e2e/full_test.py

依赖：boto3
"""

import os
import sys
import time
import shutil
import tempfile
import subprocess
import base64
import hashlib
import urllib.request
from pathlib import Path

try:
    import boto3
    from botocore.exceptions import ClientError
    from botocore.config import Config as BotoConfig
except ImportError:
    print("缺少 boto3 依赖，请执行: pip install boto3")
    sys.exit(1)

# ─── 配置 ────────────────────────────────────────────────────────────

PROJECT_ROOT = Path(__file__).resolve().parents[2]
ACCESS_KEY_ID = "test-full-access-key"
SECRET_KEY = "test-full-secret-key"
QUOTA_ACCESS_KEY_ID = "test-quota-key"
QUOTA_SECRET_KEY = "test-quota-secret-key"
INODE_ACCESS_KEY_ID = "test-inode-key"
INODE_SECRET_KEY = "test-inode-secret-key"
RESTRICTED_ACCESS_KEY_ID = "test-restricted-key"
RESTRICTED_SECRET_KEY = "test-restricted-secret-key"
REGION = "us-east-1"

# 测试用数据
TEST_BUCKET_PREFIX = "full-test-bucket"
TEST_OBJECT_KEY = "test-object.txt"
TEST_OBJECT_CONTENT = b"Hello, S3 Gateway Full Test! " * 10
TEST_COPY_KEY = "copied-object.txt"
TEST_MULTIPART_KEY = "multipart-object.bin"
PART_DATA_1 = b"A" * (1024 * 100)  # 100 KB
PART_DATA_2 = b"B" * (1024 * 100)  # 100 KB
MAX_UPLOAD_KB = 150  # per-request/part limit; multipart must be able to exceed it

# ACL 安全测试：受限 key 只允许访问 restricted-* bucket
RESTRICTED_BUCKET_NAME = f"restricted-{int(time.time())}"
SECRET_BUCKET_NAME = f"secret-{int(time.time())}"
QUOTA_BUCKET_NAME = f"quota-{int(time.time())}"
INODE_BUCKET_NAME = f"inode-{int(time.time())}"

# ─── 颜色输出 ────────────────────────────────────────────────────────

GREEN = "\033[92m"
RED = "\033[91m"
YELLOW = "\033[93m"
CYAN = "\033[96m"
RESET = "\033[0m"

_passed = 0
_failed = 0


def ok(msg):
    global _passed
    _passed += 1
    print(f"  {GREEN}[PASS]{RESET} {msg}")


def fail(msg, detail=""):
    global _failed
    _failed += 1
    print(f"  {RED}[FAIL]{RESET} {msg}")
    if detail:
        print(f"         {detail}")


def section(title):
    print(f"\n{CYAN}━━ {title} ━━{RESET}")


# ─── 服务器管理 ──────────────────────────────────────────────────────

class ServerManager:
    """管理 PHP 内置服务器的启动与清理。"""

    def __init__(self):
        self.endpoint = os.environ.get("S3GW_ENDPOINT")
        self.proc = None
        self.tmp_data_dir = None
        self.tmp_config_dir = None
        self.config_path = None
        self.owns_server = False  # 标记是否由本脚本启动了服务器

        if self.endpoint:
            # 外部服务器模式，不做启动/清理
            return

        self.tmp_data_dir = tempfile.mkdtemp(prefix="s3gateway_test_data_")
        self.tmp_config_dir = tempfile.mkdtemp(prefix="s3gateway_test_config_")
        # The test never touches the real config.ini: it points the gateway at
        # isolated temp paths through the S3_* environment overrides.
        self.config_path = Path(self.tmp_config_dir) / "config.ini"

    def start(self):
        """启动 PHP 服务器，返回 endpoint URL。"""
        if self.endpoint:
            print(f"使用外部服务器: {self.endpoint}")
            return self.endpoint

        # 写入临时 config.ini
        config_content = f"""[general]
DATA_DIR={self.tmp_data_dir}
APP_DEBUG=false
MAX_UPLOAD_SIZE={MAX_UPLOAD_KB}
LIST_BUCKETS_CACHE_TIMEOUT=0

[keys.{ACCESS_KEY_ID}]
secret_key={SECRET_KEY}
allowed_buckets=*

[keys.{RESTRICTED_ACCESS_KEY_ID}]
secret_key={RESTRICTED_SECRET_KEY}
allowed_buckets={RESTRICTED_BUCKET_NAME}

[keys.{QUOTA_ACCESS_KEY_ID}]
secret_key={QUOTA_SECRET_KEY}
allowed_buckets={QUOTA_BUCKET_NAME}
storage_quota=150

[keys.{INODE_ACCESS_KEY_ID}]
secret_key={INODE_SECRET_KEY}
allowed_buckets={INODE_BUCKET_NAME}
max_objects=2
"""
        self.config_path.write_text(config_content, encoding="utf-8")
        print(f"临时配置写入: {self.config_path}")
        print(f"临时数据目录: {self.tmp_data_dir}")

        # 启动 PHP 内置服务器
        port = self._find_free_port()
        self.endpoint = f"http://127.0.0.1:{port}"
        print(f"启动 PHP 服务器: {self.endpoint}")

        env = os.environ.copy()
        env.update({
            "S3_CONFIG_FILE": str(self.config_path),
            "S3_DATA_DIR": str(self.tmp_data_dir),
            "S3_TMP_DIR": str(Path(self.tmp_data_dir) / ".cache"),
            "S3_LOG_FILE": str(Path(self.tmp_data_dir) / "error_log"),
        })

        self.proc = subprocess.Popen(
            ["php", "-S", f"127.0.0.1:{port}", "-t", str(PROJECT_ROOT), "index.php"],
            cwd=str(PROJECT_ROOT),
            env=env,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
            # Windows 下需要用 creationflags 隐藏窗口
            creationflags=subprocess.CREATE_NO_WINDOW if sys.platform == "win32" else 0,
        )
        self.owns_server = True

        # 等待服务器就绪
        self._wait_ready()
        return self.endpoint

    def stop(self):
        """停止服务器并清理临时文件。"""
        if self.proc:
            self.proc.terminate()
            try:
                self.proc.wait(timeout=5)
            except subprocess.TimeoutExpired:
                self.proc.kill()
            print("PHP 服务器已停止")

        if self.tmp_data_dir and os.path.exists(self.tmp_data_dir):
            shutil.rmtree(self.tmp_data_dir, ignore_errors=True)
            print(f"临时数据目录已清理: {self.tmp_data_dir}")

        if self.owns_server and self.tmp_config_dir and os.path.exists(self.tmp_config_dir):
            shutil.rmtree(self.tmp_config_dir, ignore_errors=True)
            print(f"临时配置目录已清理: {self.tmp_config_dir}")

    @staticmethod
    def _find_free_port():
        import socket
        with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
            s.bind(("127.0.0.1", 0))
            return s.getsockname()[1]

    def _wait_ready(self, timeout=10):
        """轮询服务器直到响应或超时。"""
        import urllib.request
        import urllib.error
        deadline = time.time() + timeout
        while time.time() < deadline:
            try:
                req = urllib.request.Request(self.endpoint, method="GET")
                urllib.request.urlopen(req, timeout=2)
                # 200 响应（不太可能，但算就绪）
                return
            except urllib.error.HTTPError:
                # 任何 HTTP 错误码（403/404 等）说明服务器已就绪
                return
            except (urllib.error.URLError, ConnectionError, OSError):
                # 连接被拒绝 → 服务器还没启动，继续等
                time.sleep(0.2)
        raise RuntimeError(f"服务器在 {timeout}s 内未就绪")


# ─── 测试用例 ────────────────────────────────────────────────────────

def make_client(endpoint, access_key=ACCESS_KEY_ID, secret_key=SECRET_KEY):
    """创建 boto3 S3 客户端。"""
    return boto3.client(
        "s3",
        endpoint_url=endpoint,
        aws_access_key_id=access_key,
        aws_secret_access_key=secret_key,
        region_name=REGION,
        config=BotoConfig(
            signature_version="s3v4",
            s3={"addressing_style": "path"},
            retries={"max_attempts": 0},
        ),
    )


def test_bucket_operations(s3, bucket_name):
    """测试 Bucket 相关 API。"""
    section("Bucket 操作")

    # 1. 创建 Bucket
    try:
        s3.create_bucket(Bucket=bucket_name)
        ok(f"create_bucket({bucket_name})")
    except Exception as e:
        fail(f"create_bucket({bucket_name})", str(e))
        return False

    # 2. 重复创建 → BucketAlreadyExists
    try:
        s3.create_bucket(Bucket=bucket_name)
        fail("create_bucket 重复创建应报错")
    except ClientError as e:
        code = e.response["Error"]["Code"]
        if code in ("BucketAlreadyExists", "BucketAlreadyOwnedByYou"):
            ok("create_bucket 重复创建正确返回 409")
        else:
            fail("create_bucket 重复创建错误码不匹配", f"got {code}")

    # 3. 列出 Bucket，应包含刚创建的
    try:
        resp = s3.list_buckets()
        names = [b["Name"] for b in resp["Buckets"]]
        if bucket_name in names:
            ok("list_buckets 包含新建 bucket")
        else:
            fail("list_buckets 未包含新建 bucket", str(names))
    except Exception as e:
        fail("list_buckets", str(e))

    # 4. HeadBucket existente
    try:
        s3.head_bucket(Bucket=bucket_name)
        ok(f"head_bucket({bucket_name})")
    except Exception as e:
        fail("head_bucket existente", str(e))

    # 5. HeadBucket inexistente → 404
    try:
        s3.head_bucket(Bucket=f"{bucket_name}-missing")
        fail("head_bucket 不存在 bucket 应报错")
    except ClientError as e:
        code = e.response["Error"]["Code"]
        if code in ("404", "NoSuchBucket"):
            ok("head_bucket 不存在 bucket 正确返回 404")
        else:
            fail("head_bucket 错误码不匹配", f"got {code}")
    except Exception as e:
        fail("head_bucket 不存在 bucket", str(e))

    # 6. GetBucketLocation
    try:
        loc = s3.get_bucket_location(Bucket=bucket_name).get("LocationConstraint")
        if loc in (None, "", "us-east-1"):
            ok(f"get_bucket_location={loc!r}")
        else:
            fail("get_bucket_location 返回值不匹配", repr(loc))
    except Exception as e:
        fail("get_bucket_location", str(e))

    # 7. 删除非空 Bucket → BucketNotEmpty
    # 先放一个对象
    try:
        s3.put_object(Bucket=bucket_name, Key="blocker.txt", Body=b"x")
        s3.delete_bucket(Bucket=bucket_name)
        fail("delete_bucket 非空 bucket 应报错")
    except ClientError as e:
        code = e.response["Error"]["Code"]
        if code == "BucketNotEmpty":
            ok("delete_bucket 非空 bucket 正确返回 409")
        else:
            fail("delete_bucket 非空 bucket 错误码不匹配", f"got {code}")

    # 清理 blocker
    s3.delete_object(Bucket=bucket_name, Key="blocker.txt")

    return True


def test_object_operations(s3, bucket_name):
    """测试 Object 相关 API。"""
    section("Object 操作")

    # 1. PUT 对象
    try:
        resp = s3.put_object(Bucket=bucket_name, Key=TEST_OBJECT_KEY, Body=TEST_OBJECT_CONTENT)
        etag = resp.get("ETag", "").strip('"')
        if etag:
            ok(f"put_object({TEST_OBJECT_KEY})  etag={etag}")
        else:
            fail("put_object 缺少 ETag")
    except Exception as e:
        fail("put_object", str(e))
        return

    # 2. GET 对象
    try:
        resp = s3.get_object(Bucket=bucket_name, Key=TEST_OBJECT_KEY)
        body = resp["Body"].read()
        if body == TEST_OBJECT_CONTENT:
            ok("get_object 内容一致")
        else:
            fail("get_object 内容不一致", f"len={len(body)} expected={len(TEST_OBJECT_CONTENT)}")
    except Exception as e:
        fail("get_object", str(e))

    # 3. HEAD 对象
    try:
        resp = s3.head_object(Bucket=bucket_name, Key=TEST_OBJECT_KEY)
        if resp["ContentLength"] == len(TEST_OBJECT_CONTENT):
            ok(f"head_object ContentLength={resp['ContentLength']}")
        else:
            fail("head_object ContentLength 不匹配", str(resp.get("ContentLength")))
    except Exception as e:
        fail("head_object", str(e))

    # 4. GET 不存在的对象 → NoSuchKey
    try:
        s3.get_object(Bucket=bucket_name, Key="no-such-key.txt")
        fail("get_object 不存在的 key 应报错")
    except ClientError as e:
        code = e.response["Error"]["Code"]
        if code == "NoSuchKey":
            ok("get_object 不存在 key 正确返回 404")
        else:
            fail("get_object 不存在 key 错误码不匹配", f"got {code}")

    # 5. HEAD 不存在的对象 → 404
    try:
        s3.head_object(Bucket=bucket_name, Key="no-such-key.txt")
        fail("head_object 不存在的 key 应报错")
    except ClientError as e:
        status = e.response["ResponseMetadata"]["HTTPStatusCode"]
        if status == 404:
            ok("head_object 不存在 key 正确返回 404")
        else:
            fail("head_object 不存在 key 状态码不匹配", f"got {status}")

    # 6. Copy 对象
    try:
        s3.copy_object(
            Bucket=bucket_name,
            Key=TEST_COPY_KEY,
            CopySource={"Bucket": bucket_name, "Key": TEST_OBJECT_KEY},
        )
        # 验证副本内容
        resp = s3.get_object(Bucket=bucket_name, Key=TEST_COPY_KEY)
        if resp["Body"].read() == TEST_OBJECT_CONTENT:
            ok(f"copy_object({TEST_COPY_KEY}) 内容一致")
        else:
            fail("copy_object 副本内容不一致")
    except Exception as e:
        fail("copy_object", str(e))

    # 7. Copy 不存在的源 → NoSuchKey
    try:
        s3.copy_object(
            Bucket=bucket_name,
            Key="fail-copy.txt",
            CopySource={"Bucket": bucket_name, "Key": "no-such-source.txt"},
        )
        fail("copy_object 不存在源应报错")
    except ClientError as e:
        code = e.response["Error"]["Code"]
        if code in ("NoSuchKey", "NoSuchBucket"):
            ok("copy_object 不存在源正确返回错误")
        else:
            fail("copy_object 不存在源错误码不匹配", f"got {code}")

    # 8. Range GET
    try:
        resp = s3.get_object(Bucket=bucket_name, Key=TEST_OBJECT_KEY, Range="bytes=0-9")
        body = resp["Body"].read()
        if body == TEST_OBJECT_CONTENT[:10]:
            ok(f"get_object Range bytes=0-9  返回 {len(body)} 字节")
        else:
            fail("get_object Range 内容不匹配")
    except Exception as e:
        fail("get_object Range", str(e))

    # 9. DELETE 对象
    try:
        s3.delete_object(Bucket=bucket_name, Key=TEST_COPY_KEY)
        ok("delete_object 成功")
    except Exception as e:
        fail("delete_object", str(e))

    # 10. DELETE 不存在的对象（S3 语义：幂等，返回 204）
    try:
        s3.delete_object(Bucket=bucket_name, Key="already-deleted.txt")
        ok("delete_object 不存在 key 幂等成功")
    except Exception as e:
        fail("delete_object 不存在 key 应幂等", str(e))


def test_list_objects(s3, bucket_name):
    """测试 ListObjects V1/V2。"""
    section("ListObjects")

    # 准备多个对象
    keys = ["list/a.txt", "list/b.txt", "list/c.txt", "list/d.txt", "other.txt"]
    for k in keys:
        s3.put_object(Bucket=bucket_name, Key=k, Body=k.encode())

    # 1. ListObjectsV2 基本列举
    try:
        resp = s3.list_objects_v2(Bucket=bucket_name)
        returned = sorted(obj["Key"] for obj in resp.get("Contents", []))
        # 包含之前创建的 TEST_OBJECT_KEY
        if "list/a.txt" in returned and "other.txt" in returned:
            ok(f"list_objects_v2 返回 {len(returned)} 个对象")
        else:
            fail("list_objects_v2 结果不完整", str(returned))
    except Exception as e:
        fail("list_objects_v2", str(e))

    # 2. ListObjectsV2 prefix 过滤
    try:
        resp = s3.list_objects_v2(Bucket=bucket_name, Prefix="list/")
        returned = [obj["Key"] for obj in resp.get("Contents", [])]
        if len(returned) == 4 and all(k.startswith("list/") for k in returned):
            ok(f"list_objects_v2 prefix='list/' 返回 {len(returned)} 个")
        else:
            fail("list_objects_v2 prefix 过滤不正确", str(returned))
    except Exception as e:
        fail("list_objects_v2 prefix", str(e))

    # 3. ListObjectsV2 分页 (max-keys=2)
    try:
        resp = s3.list_objects_v2(Bucket=bucket_name, MaxKeys=2)
        if resp.get("IsTruncated") and len(resp.get("Contents", [])) == 2:
            next_token = resp.get("NextContinuationToken")
            # 续页
            resp2 = s3.list_objects_v2(
                Bucket=bucket_name, MaxKeys=2, ContinuationToken=next_token
            )
            total = len(resp["Contents"]) + len(resp2.get("Contents", []))
            ok(f"list_objects_v2 分页：page1={len(resp['Contents'])} page2={len(resp2.get('Contents', []))}")
        else:
            fail("list_objects_v2 分页未截断", str(resp.get("IsTruncated")))
    except Exception as e:
        fail("list_objects_v2 分页", str(e))

    # 4. ListObjectsV2 delimiter
    try:
        resp = s3.list_objects_v2(Bucket=bucket_name, Delimiter="/")
        prefixes = [p["Prefix"] for p in resp.get("CommonPrefixes", [])]
        if "list/" in prefixes:
            ok(f"list_objects_v2 delimiter='/'  common_prefixes={prefixes}")
        else:
            fail("list_objects_v2 delimiter 未分组", str(prefixes))
    except Exception as e:
        fail("list_objects_v2 delimiter", str(e))

    # 5. ListObjects V1
    try:
        resp = s3.list_objects(Bucket=bucket_name, Prefix="list/")
        returned = [obj["Key"] for obj in resp.get("Contents", [])]
        if len(returned) == 4:
            ok(f"list_objects (V1) prefix='list/' 返回 {len(returned)} 个")
        else:
            fail("list_objects V1 结果不完整", str(returned))
    except Exception as e:
        fail("list_objects V1", str(e))

    # 清理
    for k in keys:
        s3.delete_object(Bucket=bucket_name, Key=k)


def test_multipart_upload(s3, bucket_name):
    """测试分片上传全流程。"""
    section("Multipart Upload")

    # 1. 创建分片上传
    try:
        resp = s3.create_multipart_upload(Bucket=bucket_name, Key=TEST_MULTIPART_KEY)
        upload_id = resp["UploadId"]
        ok(f"create_multipart_upload  upload_id={upload_id[:12]}...")
    except Exception as e:
        fail("create_multipart_upload", str(e))
        return

    # 2. 上传分片
    parts = []
    try:
        for i, data in enumerate([PART_DATA_1, PART_DATA_2], 1):
            resp = s3.upload_part(
                Bucket=bucket_name,
                Key=TEST_MULTIPART_KEY,
                PartNumber=i,
                UploadId=upload_id,
                Body=data,
            )
            parts.append({"PartNumber": i, "ETag": resp["ETag"]})
        ok(f"upload_part x2  parts={[p['PartNumber'] for p in parts]}")
    except Exception as e:
        fail("upload_part", str(e))
        # 清理未完成的分片
        s3.abort_multipart_upload(Bucket=bucket_name, Key=TEST_MULTIPART_KEY, UploadId=upload_id)
        return

    # 3. ListParts
    try:
        resp = s3.list_parts(Bucket=bucket_name, Key=TEST_MULTIPART_KEY, UploadId=upload_id)
        listed_parts = resp.get("Parts", [])
        if len(listed_parts) == 2:
            ok(f"list_parts 返回 {len(listed_parts)} 个分片")
        else:
            fail("list_parts 数量不匹配", f"got {len(listed_parts)}")
    except Exception as e:
        fail("list_parts", str(e))

    # 4. 完成分片上传
    try:
        resp = s3.complete_multipart_upload(
            Bucket=bucket_name,
            Key=TEST_MULTIPART_KEY,
            UploadId=upload_id,
            MultipartUpload={"Parts": parts},
        )
        ok(f"complete_multipart_upload  etag={resp.get('ETag', '')}")
    except Exception as e:
        fail("complete_multipart_upload", str(e))
        return

    # 4b. Completion ETag 必须与后续 HEAD 一致（ETag 全端点一致）
    try:
        head = s3.head_object(Bucket=bucket_name, Key=TEST_MULTIPART_KEY)
        if resp.get("ETag", "").strip('"') == head.get("ETag", "").strip('"'):
            ok("multipart ETag 与 HEAD 一致")
        else:
            fail("multipart ETag 与 HEAD 不一致", f"{resp.get('ETag')} vs {head.get('ETag')}")
    except Exception as e:
        fail("multipart ETag 一致性", str(e))

    # 5. 验证合并后的对象
    try:
        resp = s3.get_object(Bucket=bucket_name, Key=TEST_MULTIPART_KEY)
        body = resp["Body"].read()
        expected = PART_DATA_1 + PART_DATA_2
        if body == expected:
            ok(f"get_object(multipart) 内容一致  size={len(body)}")
        else:
            fail("get_object(multipart) 内容不一致", f"got {len(body)} expected {len(expected)}")

        if len(expected) > MAX_UPLOAD_KB * 1024:
            ok(f"multipart 最终对象超过 MAX_UPLOAD_SIZE ({len(expected)} > {MAX_UPLOAD_KB * 1024})")
        else:
            fail("multipart 测试未覆盖 MAX_UPLOAD_SIZE 超限场景")
    except Exception as e:
        fail("get_object(multipart)", str(e))

    # 6. Abort multipart upload
    # 创建一个新的分片上传然后取消
    try:
        resp = s3.create_multipart_upload(Bucket=bucket_name, Key="abort-test.bin")
        abort_id = resp["UploadId"]
        s3.upload_part(
            Bucket=bucket_name,
            Key="abort-test.bin",
            PartNumber=1,
            UploadId=abort_id,
            Body=b"partial data",
        )
        s3.abort_multipart_upload(Bucket=bucket_name, Key="abort-test.bin", UploadId=abort_id)
        ok("abort_multipart_upload 成功")
    except Exception as e:
        fail("abort_multipart_upload", str(e))


def test_delete_batch(s3, bucket_name):
    """测试批量删除 (DeleteObjects)。"""
    section("DeleteObjects")

    # 准备多个对象
    keys = ["batch/a.txt", "batch/b.txt", "batch/c.txt"]
    for k in keys:
        s3.put_object(Bucket=bucket_name, Key=k, Body=b"x")

    # 批量删除
    try:
        resp = s3.delete_objects(
            Bucket=bucket_name,
            Delete={
                "Objects": [{"Key": k} for k in keys],
                "Quiet": False,
            },
        )
        deleted = resp.get("Deleted", [])
        if len(deleted) == 3:
            ok(f"delete_objects 删除 {len(deleted)} 个对象")
        else:
            fail("delete_objects 数量不匹配", str(resp))
    except Exception as e:
        fail("delete_objects", str(e))

    # 验证确实删了
    try:
        resp = s3.list_objects_v2(Bucket=bucket_name, Prefix="batch/")
        if len(resp.get("Contents", [])) == 0:
            ok("delete_objects 验证已删除")
        else:
            fail("delete_objects 后仍存在对象")
    except Exception as e:
        fail("delete_objects 验证", str(e))

    # Quiet=true: a resposta não deve conter <Deleted>
    quiet_keys = ["batch/quiet-a.txt", "batch/quiet-b.txt"]
    for k in quiet_keys:
        s3.put_object(Bucket=bucket_name, Key=k, Body=b"x")

    try:
        resp = s3.delete_objects(
            Bucket=bucket_name,
            Delete={
                "Objects": [{"Key": k} for k in quiet_keys],
                "Quiet": True,
            },
        )
        if not resp.get("Deleted"):
            ok("delete_objects Quiet=true 不返回 Deleted")
        else:
            fail("delete_objects Quiet=true 返回了 Deleted", str(resp.get("Deleted")))
    except Exception as e:
        fail("delete_objects Quiet=true", str(e))

    try:
        resp = s3.list_objects_v2(Bucket=bucket_name, Prefix="batch/")
        if len(resp.get("Contents", [])) == 0:
            ok("delete_objects Quiet=true 验证已删除")
        else:
            fail("delete_objects Quiet=true 后仍存在对象")
    except Exception as e:
        fail("delete_objects Quiet=true 验证", str(e))


def test_content_md5(s3, bucket_name):
    """测试 Content-MD5: aceita digest correto e rejeita divergente."""
    section("Content-MD5")

    body = b"content-md5-body"
    correct = base64.b64encode(hashlib.md5(body).digest()).decode()
    expected_etag = hashlib.md5(body).hexdigest()

    try:
        resp = s3.put_object(
            Bucket=bucket_name, Key="md5/ok.txt", Body=body, ContentMD5=correct
        )
        if resp.get("ETag", "").strip('"') == expected_etag:
            ok("put_object com Content-MD5 correto")
        else:
            fail("put_object Content-MD5 ETag inesperado", str(resp.get("ETag")))

        got = s3.get_object(Bucket=bucket_name, Key="md5/ok.txt")["Body"].read()
        if got == body:
            ok("get_object após Content-MD5 correto")
        else:
            fail("get_object após Content-MD5 conteúdo divergente")
    except Exception as e:
        fail("Content-MD5 correto", str(e))

    wrong = base64.b64encode(hashlib.md5(b"different-body").digest()).decode()
    try:
        s3.put_object(
            Bucket=bucket_name, Key="md5/bad.txt", Body=body, ContentMD5=wrong
        )
        fail("put_object com Content-MD5 divergente deveria falhar")
    except ClientError as e:
        code = e.response["Error"]["Code"]
        if code in ("BadDigest", "InvalidDigest"):
            ok(f"put_object Content-MD5 divergente → {code}")
        else:
            fail("Content-MD5 divergente código inesperado", f"got {code}")
    except Exception as e:
        fail("Content-MD5 divergente", str(e))

    # O objeto inválido não pode ter sido persistido.
    try:
        s3.head_object(Bucket=bucket_name, Key="md5/bad.txt")
        fail("objeto com Content-MD5 inválido foi persistido")
    except ClientError as e:
        if e.response["Error"]["Code"] in ("404", "NoSuchKey"):
            ok("objeto com Content-MD5 inválido não foi persistido")
        else:
            fail("verificação do objeto inválido", e.response["Error"]["Code"])

    try:
        s3.delete_object(Bucket=bucket_name, Key="md5/ok.txt")
    except Exception:
        pass


def test_cors_preflight(s3, endpoint, bucket_name):
    """Testa o preflight CORS e os headers em respostas de objeto."""
    section("CORS")

    key = "cors/object.txt"
    s3.put_object(Bucket=bucket_name, Key=key, Body=b"cors-body")
    url = f"{endpoint.rstrip('/')}/{bucket_name}/{key}"
    req = urllib.request.Request(url, method="OPTIONS")
    req.add_header("Origin", "https://example.com")
    req.add_header("Access-Control-Request-Method", "PUT")
    req.add_header("Access-Control-Request-Headers", "authorization,content-type,x-amz-date")

    try:
        with urllib.request.urlopen(req, timeout=5) as resp:
            headers = {k.lower(): v for k, v in resp.headers.items()}
            allow_headers = headers.get("access-control-allow-headers", "").lower()
            expose_headers = headers.get("access-control-expose-headers", "").lower()
            allow_methods = headers.get("access-control-allow-methods", "")

            checks = [
                (resp.status == 200, "OPTIONS responde 200"),
                (headers.get("access-control-allow-origin") == "*", "Allow-Origin *"),
                ("PUT" in allow_methods, "Allow-Methods inclui PUT"),
                ("authorization" in allow_headers, "Allow-Headers inclui authorization"),
                ("etag" in expose_headers, "Expose-Headers inclui ETag"),
                ("content-range" in expose_headers, "Expose-Headers inclui Content-Range"),
            ]
            for condition, message in checks:
                if condition:
                    ok(message)
                else:
                    fail(message, str(headers))
    except Exception as e:
        fail("CORS preflight", str(e))

    # GET de objeto também precisa carregar CORS (sendFile não usa send()).
    try:
        get_url = s3.generate_presigned_url(
            "get_object",
            Params={"Bucket": bucket_name, "Key": key},
            ExpiresIn=60,
        )
        get_req = urllib.request.Request(get_url, headers={"Origin": "https://example.com"})
        with urllib.request.urlopen(get_req, timeout=5) as resp:
            headers = {k.lower(): v for k, v in resp.headers.items()}
            if headers.get("access-control-allow-origin") == "*":
                ok("GET de objeto inclui Allow-Origin")
            else:
                fail("GET de objeto sem Allow-Origin", str(headers))
    except Exception as e:
        fail("CORS em GET de objeto", str(e))

    try:
        s3.delete_object(Bucket=bucket_name, Key=key)
    except Exception:
        pass


def test_error_cases(s3):
    """测试错误路径。"""
    section("错误路径")

    # 1. 操作不存在的 bucket
    try:
        s3.list_objects_v2(Bucket="no-such-bucket-xyz")
        fail("list_objects_v2 不存在 bucket 应报错")
    except ClientError as e:
        code = e.response["Error"]["Code"]
        if code == "NoSuchBucket":
            ok("list_objects_v2 不存在 bucket 正确返回 404")
        else:
            fail("list_objects_v2 不存在 bucket 错误码", f"got {code}")

    # 2. 向不存在的 bucket PUT 对象
    try:
        s3.put_object(Bucket="no-such-bucket-xyz", Key="test.txt", Body=b"data")
        fail("put_object 不存在 bucket 应报错")
    except ClientError as e:
        code = e.response["Error"]["Code"]
        if code == "NoSuchBucket":
            ok("put_object 不存在 bucket 正确返回 404")
        else:
            fail("put_object 不存在 bucket 错误码", f"got {code}")

    # 3. 删除不存在的 bucket
    try:
        s3.delete_bucket(Bucket="no-such-bucket-xyz")
        fail("delete_bucket 不存在 bucket 应报错")
    except ClientError as e:
        code = e.response["Error"]["Code"]
        if code == "NoSuchBucket":
            ok("delete_bucket 不存在 bucket 正确返回 404")
        else:
            fail("delete_bucket 不存在 bucket 错误码", f"got {code}")

    # 4. 无效认证
    bad_client = boto3.client(
        "s3",
        endpoint_url=s3.meta.endpoint_url,
        aws_access_key_id="invalid-key",
        aws_secret_access_key="invalid-secret",
        region_name=REGION,
        config=BotoConfig(
            signature_version="s3v4",
            s3={"addressing_style": "path"},
            retries={"max_attempts": 0},
        ),
    )
    try:
        bad_client.list_buckets()
        fail("无效凭证应被拒绝")
    except ClientError as e:
        code = e.response["Error"]["Code"]
        if code in ("AccessDenied", "InvalidAccessKeyId"):
            ok("无效凭证正确返回 401/403")
        else:
            fail("无效凭证错误码不匹配", f"got {code}")

    # 5. OPTIONS 预检
    try:
        import urllib.request
        req = urllib.request.Request(s3.meta.endpoint_url, method="OPTIONS")
        resp = urllib.request.urlopen(req, timeout=5)
        cors_origin = resp.headers.get("Access-Control-Allow-Origin", "")
        if cors_origin == "*":
            ok("OPTIONS 预检返回 200 + CORS *")
        else:
            fail("OPTIONS 预检 CORS 头缺失", f"origin={cors_origin}")
    except Exception as e:
        fail("OPTIONS 预检", str(e))


def test_presigned_url(s3, bucket_name):
    """测试预签名 URL。"""
    section("Presigned URL")

    # 先放一个对象
    s3.put_object(Bucket=bucket_name, Key="presigned.txt", Body=b"presigned content")

    # 生成预签名 URL 并用 requests 下载
    try:
        url = s3.generate_presigned_url(
            "get_object",
            Params={"Bucket": bucket_name, "Key": "presigned.txt"},
            ExpiresIn=60,
        )

        import urllib.request
        resp = urllib.request.urlopen(url, timeout=5)
        body = resp.read()
        if body == b"presigned content":
            ok("presigned URL 下载成功")
        else:
            fail("presigned URL 内容不匹配")
    except Exception as e:
        fail("presigned URL", str(e))

    # 清理
    s3.delete_object(Bucket=bucket_name, Key="presigned.txt")


def test_content_etag(s3, bucket_name):
    """ETag 必须是内容 MD5：同尺寸不同内容 → 不同 ETag。"""
    section("Content ETag")

    try:
        resp_a = s3.put_object(Bucket=bucket_name, Key="etag-aaaa", Body=b"aaaa")
        resp_b = s3.put_object(Bucket=bucket_name, Key="etag-bbbb", Body=b"bbbb")

        etag_a = resp_a["ETag"].strip('"')
        etag_b = resp_b["ETag"].strip('"')

        if etag_a != etag_b:
            ok("同尺寸不同内容 ETag 不同")
        else:
            fail("同尺寸不同内容 ETag 应不同", f"etag={etag_a}")

        import hashlib
        if etag_a == hashlib.md5(b"aaaa").hexdigest() and etag_b == hashlib.md5(b"bbbb").hexdigest():
            ok("ETag 等于内容 MD5")
        else:
            fail("ETag 不是内容 MD5", f"{etag_a} / {etag_b}")

        # HEAD 与 LIST 的 ETag 必须一致
        head = s3.head_object(Bucket=bucket_name, Key="etag-aaaa")
        listing = s3.list_objects_v2(Bucket=bucket_name, Prefix="etag-aaaa")
        listed_etag = listing["Contents"][0]["ETag"].strip('"')
        if head["ETag"].strip('"') == listed_etag == etag_a:
            ok("HEAD/LIST ETag 与 PUT 一致")
        else:
            fail("HEAD/LIST ETag 不一致")
    except Exception as e:
        fail("content ETag", str(e))

    for k in ("etag-aaaa", "etag-bbbb"):
        s3.delete_object(Bucket=bucket_name, Key=k)


def test_acl_security(s3, endpoint):
    """Bucket ACL：受限 key 不能跨 bucket 复制或列举。"""
    section("Security: Bucket ACL")

    restricted = make_client(endpoint, RESTRICTED_ACCESS_KEY_ID, RESTRICTED_SECRET_KEY)

    # 全权限 key 创建两个 bucket 并放入机密对象
    try:
        s3.create_bucket(Bucket=RESTRICTED_BUCKET_NAME)
        s3.create_bucket(Bucket=SECRET_BUCKET_NAME)
        s3.put_object(Bucket=SECRET_BUCKET_NAME, Key="secret.txt", Body=b"top secret")
    except Exception as e:
        fail("ACL 准备环境", str(e))
        return

    try:
        # 1. 受限 key 的 list_buckets 只显示允许的 bucket
        names = [b["Name"] for b in restricted.list_buckets()["Buckets"]]
        if RESTRICTED_BUCKET_NAME in names and SECRET_BUCKET_NAME not in names:
            ok("受限 key list_buckets 仅见允许的 bucket")
        else:
            fail("受限 key list_buckets 泄露了其他 bucket", str(names))
    except ClientError as e:
        fail("受限 key list_buckets 报错", e.response["Error"]["Code"])

    try:
        # 2. 受限 key 复制机密 bucket 的对象 → AccessDenied
        restricted.copy_object(
            Bucket=RESTRICTED_BUCKET_NAME,
            Key="stolen.txt",
            CopySource={"Bucket": SECRET_BUCKET_NAME, "Key": "secret.txt"},
        )
        fail("受限 key 跨 bucket copy 应被拒绝")
    except ClientError as e:
        code = e.response["Error"]["Code"]
        if code == "AccessDenied":
            ok("受限 key 跨 bucket copy 正确返回 403")
        else:
            fail("受限 key 跨 bucket copy 错误码不匹配", f"got {code}")

    try:
        # 3. 受限 key 访问机密 bucket 的对象 → AccessDenied
        restricted.get_object(Bucket=SECRET_BUCKET_NAME, Key="secret.txt")
        fail("受限 key 读取机密 bucket 应被拒绝")
    except ClientError as e:
        code = e.response["Error"]["Code"]
        if code == "AccessDenied":
            ok("受限 key 读取机密 bucket 正确返回 403")
        else:
            fail("受限 key 读取机密 bucket 错误码不匹配", f"got {code}")

    try:
        # 4. 受限 key 在允许的 bucket 内正常读写
        restricted.put_object(Bucket=RESTRICTED_BUCKET_NAME, Key="ok.txt", Body=b"fine")
        body = restricted.get_object(Bucket=RESTRICTED_BUCKET_NAME, Key="ok.txt")["Body"].read()
        if body == b"fine":
            ok("受限 key 在允许的 bucket 内正常读写")
        else:
            fail("受限 key 允许 bucket 内读写内容不匹配")
    except Exception as e:
        fail("受限 key 允许 bucket 内读写", str(e))

    # 清理
    try:
        s3.delete_object(Bucket=SECRET_BUCKET_NAME, Key="secret.txt")
        s3.delete_object(Bucket=RESTRICTED_BUCKET_NAME, Key="ok.txt")
        s3.delete_bucket(Bucket=SECRET_BUCKET_NAME)
        s3.delete_bucket(Bucket=RESTRICTED_BUCKET_NAME)
    except Exception:
        pass


def test_storage_limits(s3, endpoint):
    """Per-key byte/object quotas (non-standard extensions)."""
    section("Storage limits")

    quota = make_client(endpoint, QUOTA_ACCESS_KEY_ID, QUOTA_SECRET_KEY)
    inode = make_client(endpoint, INODE_ACCESS_KEY_ID, INODE_SECRET_KEY)

    try:
        s3.create_bucket(Bucket=QUOTA_BUCKET_NAME)
        s3.create_bucket(Bucket=INODE_BUCKET_NAME)
    except Exception as e:
        fail("storage limits setup", str(e))
        return

    # Byte quota: 150 KB.
    try:
        body = b"Q" * (100 * 1024)
        quota.put_object(Bucket=QUOTA_BUCKET_NAME, Key="first.bin", Body=body)
        ok("quota: first 100 KB object accepted")

        try:
            quota.put_object(Bucket=QUOTA_BUCKET_NAME, Key="second.bin", Body=body)
            fail("quota: second 100 KB object should be rejected")
        except ClientError as e:
            if e.response["Error"]["Code"] == "QuotaExceeded":
                ok("quota: second object → QuotaExceeded (403)")
            else:
                fail("quota: wrong error", e.response["Error"]["Code"])

        # Overwrite credits the replaced bytes: 140 KB still fits in 150 KB.
        quota.put_object(Bucket=QUOTA_BUCKET_NAME, Key="first.bin", Body=b"Q" * (140 * 1024))
        ok("quota: overwrite credits the replaced object")

        quota.delete_object(Bucket=QUOTA_BUCKET_NAME, Key="first.bin")
        quota.put_object(Bucket=QUOTA_BUCKET_NAME, Key="third.bin", Body=body)
        ok("quota: delete releases bytes")
    except Exception as e:
        fail("quota enforcement", str(e))

    # Object/inode cap: 2 objects.
    try:
        inode.put_object(Bucket=INODE_BUCKET_NAME, Key="a.txt", Body=b"a")
        inode.put_object(Bucket=INODE_BUCKET_NAME, Key="b.txt", Body=b"b")
        ok("inode: two objects accepted")

        try:
            inode.put_object(Bucket=INODE_BUCKET_NAME, Key="c.txt", Body=b"c")
            fail("inode: third object should be rejected")
        except ClientError as e:
            if e.response["Error"]["Code"] == "QuotaExceeded":
                ok("inode: third object → QuotaExceeded (403)")
            else:
                fail("inode: wrong error", e.response["Error"]["Code"])

        inode.put_object(Bucket=INODE_BUCKET_NAME, Key="a.txt", Body=b"replaced")
        inode.delete_object(Bucket=INODE_BUCKET_NAME, Key="a.txt")
        inode.put_object(Bucket=INODE_BUCKET_NAME, Key="c.txt", Body=b"c")
        ok("inode: overwrite/delete release slots")
    except Exception as e:
        fail("inode enforcement", str(e))

    # Cleanup with the unrestricted key.
    for key in ("first.bin", "second.bin", "third.bin"):
        try:
            s3.delete_object(Bucket=QUOTA_BUCKET_NAME, Key=key)
        except Exception:
            pass
    for key in ("a.txt", "b.txt", "c.txt"):
        try:
            s3.delete_object(Bucket=INODE_BUCKET_NAME, Key=key)
        except Exception:
            pass
    for bucket in (QUOTA_BUCKET_NAME, INODE_BUCKET_NAME):
        try:
            s3.delete_bucket(Bucket=bucket)
        except Exception:
            pass


def main():
    print(f"{CYAN}╔══════════════════════════════════════════╗{RESET}")
    print(f"{CYAN}║   PHP S3 Gateway — 全 API 实测脚本      ║{RESET}")
    print(f"{CYAN}╚══════════════════════════════════════════╝{RESET}")

    manager = ServerManager()
    endpoint = None

    try:
        endpoint = manager.start()
        s3 = make_client(endpoint)

        # 生成唯一 bucket 名
        bucket_name = f"{TEST_BUCKET_PREFIX}-{int(time.time())}"

        # 运行所有测试
        if test_bucket_operations(s3, bucket_name):
            test_object_operations(s3, bucket_name)
            test_list_objects(s3, bucket_name)
            test_multipart_upload(s3, bucket_name)
            test_delete_batch(s3, bucket_name)
            test_content_md5(s3, bucket_name)
            test_cors_preflight(s3, endpoint, bucket_name)
            test_presigned_url(s3, bucket_name)
            test_content_etag(s3, bucket_name)
            test_error_cases(s3)
            test_acl_security(s3, endpoint)
            test_storage_limits(s3, endpoint)

            # 清理：删除测试 bucket 中的所有对象，然后删除 bucket
            section("清理")
            try:
                paginator = s3.get_paginator("list_objects_v2")
                for page in paginator.paginate(Bucket=bucket_name):
                    for obj in page.get("Contents", []):
                        s3.delete_object(Bucket=bucket_name, Key=obj["Key"])
                s3.delete_bucket(Bucket=bucket_name)
                ok(f"测试 bucket 已删除: {bucket_name}")
            except Exception as e:
                fail("清理 bucket 失败", str(e))

    except Exception as e:
        fail("测试执行异常", str(e))
        import traceback
        traceback.print_exc()
    finally:
        manager.stop()

    # 汇总
    print(f"\n{CYAN}━━ 测试汇总 ━━{RESET}")
    total = _passed + _failed
    print(f"  总计: {total}  通过: {GREEN}{_passed}{RESET}  失败: {RED}{_failed}{RESET}")
    if _failed == 0:
        print(f"  {GREEN}✓ 全部通过{RESET}")
        sys.exit(0)
    else:
        print(f"  {RED}✗ 存在失败{RESET}")
        sys.exit(1)


if __name__ == "__main__":
    main()
