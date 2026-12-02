#!/usr/bin/env python3
"""End-to-end checks for the admin panel.

Starts the gateway with a temporary config/database, provisions a user through
the CLI, then exercises login, buckets, uploads, quotas, keys, settings and the
presigned-link flow over real HTTP.

Run from the repository root:
    python3 backend-s3/tests/e2e/admin_test.py
"""

import binascii
import http.cookiejar
import os
import re
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from html import unescape
from pathlib import Path

PROJECT_ROOT = Path(__file__).resolve().parents[2]
PASSWORD = "E2ePassword123!"
USERNAME = "admin"
UPLOAD_KEY = "e2e-key"


def free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as sock:
        sock.bind(("127.0.0.1", 0))
        return int(sock.getsockname()[1])


class Client:
    def __init__(self, base: str):
        self.base = base
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))

    def request(self, method: str, path: str, data=None, headers=None):
        request = urllib.request.Request(self.base + path, data=data, method=method)
        for name, value in (headers or {}).items():
            request.add_header(name, value)
        try:
            with self.opener.open(request, timeout=30) as response:
                return response.status, response.headers, response.read()
        except urllib.error.HTTPError as error:
            return error.code, error.headers, error.read()


def header(headers, name: str) -> str:
    for key, value in headers.items():
        if key.lower() == name.lower():
            return value
    return ""


def csrf(body: bytes) -> str:
    match = re.search(rb'name="_csrf" value="([^"]+)"', body)
    if not match:
        raise AssertionError("CSRF token not found in page")
    return match.group(1).decode()


def post_form(client: Client, path: str, fields: dict):
    body = urllib.parse.urlencode(fields).encode()
    return client.request("POST", path, body, {"Content-Type": "application/x-www-form-urlencoded"})


def post_multipart(client: Client, path: str, fields: dict, filename: str, content: bytes):
    boundary = "----s3gw" + binascii.hexlify(os.urandom(8)).decode()
    chunks = []
    for name, value in fields.items():
        chunks.append(
            f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode()
        )
    chunks.append(
        f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{filename}"\r\n'
        f"Content-Type: application/octet-stream\r\n\r\n".encode()
    )
    chunks.append(content)
    chunks.append(f"\r\n--{boundary}--\r\n".encode())

    return client.request(
        "POST",
        path,
        b"".join(chunks),
        {"Content-Type": f"multipart/form-data; boundary={boundary}"},
    )


class Checks:
    def __init__(self):
        self.passed = 0
        self.failed = 0

    def check(self, name: str, condition: bool, detail: str = "") -> None:
        if condition:
            self.passed += 1
            print(f"  ok   {name}")
        else:
            self.failed += 1
            print(f"  FAIL {name} {detail}")


def build_config(path: Path, data_dir: Path, quota_kb: int = 0) -> None:
    path.write_text(
        "[general]\n"
        f'DATA_DIR="{data_dir}"\n'
        'APP_DEBUG="true"\n'
        "MAX_UPLOAD_SIZE=8192\n"
        "MAX_OBJECT_SIZE=0\n"
        'ADMIN_ENABLED="true"\n'
        "ADMIN_PATH=/admin\n"
        'ADMIN_HOST=""\n'
        f'ADMIN_UPLOAD_KEY="{UPLOAD_KEY}"\n'
        "\n"
        f"[keys.{UPLOAD_KEY}]\n"
        f'secret_key="{binascii.hexlify(os.urandom(24)).decode()}"\n'
        "allowed_buckets=*\n"
        "file_max_size=0\n"
        f"storage_quota={quota_kb}\n"
        "max_objects=0\n",
        encoding="utf-8",
    )


def main() -> int:
    checks = Checks()
    work = Path(tempfile.mkdtemp(prefix="s3gw-admin-e2e-"))
    config = work / "config.ini"
    data_dir = work / "data"
    db_file = work / "admin.sqlite"
    data_dir.mkdir(parents=True)

    build_config(config, data_dir)

    env = os.environ.copy()
    env["S3_CONFIG_FILE"] = str(config)
    env["S3_ADMIN_DB"] = str(db_file)
    env["S3_DATA_DIR"] = str(data_dir)
    env["S3_TMP_DIR"] = str(work / "tmp")

    print("Provisioning admin user")
    provision = subprocess.run(
        ["php", str(PROJECT_ROOT / "admin.php"), "user:create", USERNAME, f"--password={PASSWORD}"],
        cwd=str(PROJECT_ROOT),
        env=env,
        capture_output=True,
        text=True,
    )
    if provision.returncode != 0:
        print(provision.stdout)
        print(provision.stderr)
        return 1

    port = free_port()
    base = f"http://127.0.0.1:{port}"
    server = subprocess.Popen(
        ["php", "-S", f"127.0.0.1:{port}", "-t", str(PROJECT_ROOT), "index.php"],
        cwd=str(PROJECT_ROOT),
        env=env,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )

    try:
        deadline = time.time() + 20
        ready = False
        while time.time() < deadline:
            try:
                with urllib.request.urlopen(base + "/admin/login", timeout=2) as response:
                    ready = response.status == 200
                    break
            except Exception:
                time.sleep(0.2)

        if not ready:
            print("Server did not become ready")
            return 1

        client = Client(base)

        print("Anonymous access")
        status, headers, body = client.request("GET", "/admin")
        checks.check("dashboard redirects to login", b"Sign in" in body)
        checks.check("login page sets CSP", "Content-Security-Policy" in {k for k in headers.keys()})

        print("Authentication")
        status, headers, body = client.request("GET", "/admin/login")
        token = csrf(body)

        anonymous = Client(base)
        status, _, body = post_form(anonymous, "/admin/login", {"username": USERNAME, "password": PASSWORD})
        checks.check("login without CSRF is rejected", status == 419, f"got {status}")

        status, headers, body = post_form(
            client, "/admin/login", {"_csrf": token, "username": USERNAME, "password": PASSWORD}
        )
        checks.check("valid login reaches dashboard", b"Dashboard" in body, f"status {status}")
        checks.check("session cookie set", len(client.jar) > 0)

        print("Assets")
        status, headers, body = client.request("GET", "/admin/assets/app.css")
        checks.check("asset served", status == 200 and b"--" in body)
        checks.check("asset content type", "text/css" in header(headers, "Content-Type"))

        print("Buckets and objects")
        status, _, body = client.request("GET", "/admin/buckets")
        checks.check(
            "bucket page uses dialogs",
            b'data-dialog-open="bucket-create"' in body and b'id="bucket-delete"' in body,
        )
        token = csrf(body)

        status, _, body = post_form(client, "/admin/buckets/create", {"_csrf": token, "bucket": "Bad_Name"})
        checks.check(
            "invalid bucket renders an inline error",
            status == 200 and b'id="bucket-name-error"' in body and b'data-dialog-auto' in body,
            f"status {status}",
        )

        status, _, body = client.request("GET", "/admin/buckets?dialog=create")
        token = csrf(body)
        status, _, body = post_form(client, "/admin/buckets/create", {"_csrf": token, "bucket": "e2e-bucket"})
        checks.check("bucket created", status == 200 and b"e2e-bucket" in body, f"status {status}")
        checks.check("bucket list is a table", b'<table class="table"' in body)
        checks.check("bucket exists on disk", (data_dir / "e2e-bucket").is_dir())

        status, _, body = client.request("GET", "/admin/objects/upload?bucket=e2e-bucket")
        token = csrf(body)

        status, _, body = post_multipart(
            client,
            "/admin/objects/upload",
            {"_csrf": token, "bucket": "e2e-bucket", "key": "hello.txt"},
            "hello.txt",
            b"hello admin",
        )
        checks.check("object uploaded", status == 200 and b"hello.txt" in body, f"status {status}")
        checks.check(
            "object on disk",
            (data_dir / "e2e-bucket" / "hello.txt").read_bytes() == b"hello admin",
        )

        status, headers, body = client.request(
            "GET", "/admin/objects/download?bucket=e2e-bucket&key=hello.txt"
        )
        checks.check("download content", body == b"hello admin")
        checks.check("download is attachment", "attachment" in header(headers, "Content-Disposition"))

        status, _, body = client.request("GET", "/admin/objects?bucket=e2e-bucket")
        checks.check("listing shows object", b"hello.txt" in body)
        checks.check("listing shows a real modified date", b"1970-01-01" not in body)

        print("Presigned link")
        status, _, body = client.request(
            "GET", "/admin/objects/link?bucket=e2e-bucket&key=hello.txt"
        )
        match = re.search(rb"http://[^<\s]+X-Amz-Signature=[a-f0-9]+", body)
        if match:
            url = unescape(match.group(0).decode())
            with urllib.request.urlopen(url, timeout=10) as response:
                checks.check("presigned URL serves object", response.read() == b"hello admin")
        else:
            checks.check("presigned URL rendered", False)

        print("Quota enforcement")
        config.write_text(
            config.read_text(encoding="utf-8").replace("storage_quota=0", "storage_quota=1"),
            encoding="utf-8",
        )
        status, _, body = client.request("GET", "/admin/objects/upload?bucket=e2e-bucket")
        token = csrf(body)
        status, _, body = post_multipart(
            client,
            "/admin/objects/upload",
            {"_csrf": token, "bucket": "e2e-bucket", "key": "too-big.bin"},
            "too-big.bin",
            b"x" * 4096,
        )
        checks.check(
            "quota blocks oversized upload with an inline error",
            status == 200 and b'id="object-file-error"' in body and b"too-big.bin" in body,
            f"status {status}",
        )
        checks.check("no partial object written", not (data_dir / "e2e-bucket" / "too-big.bin").exists())

        build_config(config, data_dir)

        print("Access keys")
        status, _, body = client.request("GET", "/admin/keys")
        checks.check(
            "keys page is a table with dialogs",
            b'<table class="table"' in body
            and b'data-dialog-open="key-create"' in body
            and b'id="key-edit"' in body,
        )
        token = csrf(body)
        status, _, body = post_form(
            client,
            "/admin/keys/create",
            {
                "_csrf": token,
                "id": "tenant-a",
                "allowed_buckets": "e2e-bucket",
                "file_max_size": "1024",
                "storage_quota": "2048",
                "max_objects": "50",
            },
        )
        checks.check("key created", status == 200 and b"tenant-a" in body, f"status {status}")
        saved = config.read_text(encoding="utf-8")
        checks.check("key persisted", "[keys.tenant-a]" in saved and "storage_quota=2048" in saved)

        print("Settings")
        status, _, body = client.request("GET", "/admin/settings")
        token = csrf(body)

        status, _, body = post_form(
            client,
            "/admin/settings",
            {
                "_csrf": token,
                "MAX_UPLOAD_SIZE": "not-a-number",
                "MAX_OBJECT_SIZE": "0",
                "STORAGE_QUOTA": "0",
                "MAX_OBJECTS": "0",
                "MIN_FREE_SPACE": "0",
                "MULTIPART_UPLOAD_TTL": "86400",
                "LIST_BUCKETS_CACHE_TIMEOUT": "60",
                "ADMIN_HOST": "",
                "ADMIN_UPLOAD_KEY": UPLOAD_KEY,
                "S3_PUBLIC_HOST": "",
            },
        )
        checks.check(
            "invalid settings render a field error",
            status == 200 and b'id="MAX_UPLOAD_SIZE-error"' in body,
            f"status {status}",
        )

        status, _, body = client.request("GET", "/admin/settings")
        token = csrf(body)
        status, _, body = post_form(
            client,
            "/admin/settings",
            {
                "_csrf": token,
                "MAX_UPLOAD_SIZE": "8192",
                "MAX_OBJECT_SIZE": "4096",
                "STORAGE_QUOTA": "0",
                "MAX_OBJECTS": "0",
                "MIN_FREE_SPACE": "0",
                "MULTIPART_UPLOAD_TTL": "86400",
                "LIST_BUCKETS_CACHE_TIMEOUT": "60",
                "ADMIN_HOST": "",
                "ADMIN_UPLOAD_KEY": UPLOAD_KEY,
                "S3_PUBLIC_HOST": "",
            },
        )
        checks.check("settings saved", status == 200 and b"Settings saved" in body)
        checks.check("settings persisted", "MAX_OBJECT_SIZE=4096" in config.read_text(encoding="utf-8"))

        status, _, body = client.request("GET", "/admin/audit")
        checks.check("audit page renders", status == 200 and b"Audit log" in body)
        checks.check("audit recorded the key creation", b"key.create" in body)
        checks.check(
            "audit action uses a combobox",
            b'role="combobox"' in body and b'id="audit-action-listbox"' in body,
        )

        status, _, body = client.request("GET", "/admin/settings")
        token = csrf(body)
        status, _, body = post_form(client, "/admin/maintenance/reconcile", {"_csrf": token})
        checks.check("usage reconcile runs", status == 200 and b"rebuilt" in body)

        upload_id = binascii.hexlify(os.urandom(16)).decode()
        abandoned = data_dir / "e2e-bucket" / ".multipart" / upload_id
        abandoned.mkdir(parents=True)
        old = time.time() - 172800
        part = abandoned / "part1"
        part.write_bytes(b"x" * 16)
        os.utime(part, (old, old))
        os.utime(abandoned, (old, old))

        status, _, body = client.request("GET", "/admin/settings")
        token = csrf(body)
        status, _, body = post_form(client, "/admin/maintenance/multipart", {"_csrf": token})
        checks.check("multipart cleanup runs", status == 200 and b"Multipart cleanup" in body)
        checks.check("expired multipart removed", not abandoned.exists())

        print("Logout")
        status, _, body = client.request("GET", "/admin")
        token = csrf(body)
        status, _, body = post_form(client, "/admin/logout", {"_csrf": token})
        checks.check("logout returns to login", b"Sign in" in body)

        print("Panel disabled")
        text = config.read_text(encoding="utf-8").replace('ADMIN_ENABLED="true"', 'ADMIN_ENABLED="false"')
        config.write_text(text, encoding="utf-8")
        status, _, body = client.request("GET", "/admin")
        checks.check(
            "disabled panel falls back to the S3 API",
            status != 200 and b"<Error>" in body,
            f"status {status}",
        )

        print(f"\n{checks.passed} passed, {checks.failed} failed")
        return 0 if checks.failed == 0 else 1

    finally:
        server.terminate()
        try:
            server.wait(timeout=5)
        except subprocess.TimeoutExpired:
            server.kill()
        shutil.rmtree(work, ignore_errors=True)


if __name__ == "__main__":
    sys.exit(main())
