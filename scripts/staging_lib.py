"""staging 脚本共用的小工具：occ、SQL、带会话 + requesttoken 的 HTTP 客户端。

由 staging-seed.sh / permcheck.sh 通过 PYTHONPATH 引入。约定：
- 密码只从环境变量（$STAGING_DIR/.env）读，绝不打印、绝不放进命令行参数
  （docker exec 用 `-e NAME` 只传变量名，值走子进程环境）。
- 所有 HTTP 请求都带 `OCS-APIRequest: true` 与 `requesttoken`（交接文档铁律），
  会话用 cookie 保持，requesttoken 取自 /index.php/csrftoken。
"""
from __future__ import annotations

import base64
import datetime
import http.cookiejar
import json
import os
import subprocess
import sys
import urllib.error
import urllib.request
from zoneinfo import ZoneInfo

APP = os.environ.get("NCR_APP_CONTAINER", "ncr-staging-app-1")
DB = os.environ.get("NCR_DB_CONTAINER", "ncr-staging-db-1")
TZ = ZoneInfo("Asia/Shanghai")


def die(msg: str) -> None:
    sys.exit("!! " + msg)


def _run(args, extra_env=None, check=True, stdin=None):
    env = dict(os.environ)
    env.update(extra_env or {})
    r = subprocess.run(args, capture_output=True, text=True, input=stdin, env=env)
    if check and r.returncode != 0:
        die(f"{' '.join(args[:8])} …\n{r.stdout[-1500:]}{r.stderr[-1500:]}")
    return r


def occ(*a, secret_env=None, check=True):
    """docker exec occ。secret_env 的值只经子进程环境传给 docker，不出现在 argv。"""
    pre = ["docker", "exec"]
    for k in (secret_env or {}):
        pre += ["-e", k]
    return _run(pre + [APP, "php", "/var/www/html/occ", *a], extra_env=secret_env, check=check)


def sql(q: str):
    """在 staging 库执行 SQL（经 stdin，免转义 argv），返回行列表。"""
    r = _run(["docker", "exec", "-i", "-e", "MYSQL_PWD", DB, "mariadb", "-unextcloud", "nextcloud", "-N", "-B"],
             extra_env={"MYSQL_PWD": os.environ["MARIADB_PASSWORD"]}, stdin=q)
    return [line.split("\t") for line in r.stdout.splitlines() if line]


def esc(s: str) -> str:
    return s.replace("\\", "\\\\").replace("'", "\\'")


def today() -> datetime.date:
    return datetime.datetime.now(TZ).date()


def week_key(d: datetime.date) -> str:
    y, w, _ = d.isocalendar()
    return f"{y}-W{w:02d}"


def password_for(uid: str) -> str:
    if uid == os.environ.get("NC_ADMIN_USER", "admin"):
        return os.environ["NC_ADMIN_PASSWORD"]
    return os.environ["NC_TEST_PASSWORD"]


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **kw):  # 交给调用方看 30x
        return None


class Client:
    """一个账号一个会话：basic auth 登录 + cookie 会话 + requesttoken。"""

    def __init__(self, uid: str, port: str | None = None):
        self.uid = uid
        self.host = f"http://127.0.0.1:{port or os.environ['STAGING_PORT']}"
        self.base = self.host + "/index.php/apps/reports"
        self._auth = "Basic " + base64.b64encode(f"{uid}:{password_for(uid)}".encode()).decode()
        self.jar = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), _NoRedirect())
        self.token = ""
        code, js, _ = self._send("GET", self.host + "/index.php/csrftoken")
        if code != 200 or not isinstance(js, dict) or not js.get("token"):
            die(f"{uid} 取 requesttoken 失败（HTTP {code}）——账号不存在或密码不对？")
        self.token = js["token"]

    def _send(self, method, url, body=None, accept="application/json"):
        data = None if body is None else json.dumps(body, ensure_ascii=False).encode()
        req = urllib.request.Request(url, data=data, method=method)
        req.add_header("Authorization", self._auth)
        req.add_header("OCS-APIRequest", "true")
        req.add_header("Accept", accept)
        if self.token:
            req.add_header("requesttoken", self.token)
        if data is not None:
            req.add_header("Content-Type", "application/json")
        try:
            with self.op.open(req, timeout=60) as r:
                code, raw = r.status, r.read().decode(errors="replace")
        except urllib.error.HTTPError as e:
            code, raw = e.code, e.read().decode(errors="replace")
        try:
            js = json.loads(raw) if raw and raw.lstrip()[:1] in "{[" else {}
        except ValueError:
            js = {}
        return code, js, raw

    def api(self, method, path, body=None):
        """→ (HTTP 码, JSON dict)"""
        code, js, _ = self._send(method, self.base + path, body)
        return code, js

    def page(self, path):
        """→ (HTTP 码, 原始 HTML)；不跟随重定向。"""
        code, _, raw = self._send("GET", self.base + path, accept="text/html")
        return code, raw

    def reauth(self):
        """敏感操作要二次认证：用登录密码换一次 15 分钟窗口（1.35.4 起的行为）。

        接口有 10 次/300 秒的限流，所以每个会话成功一次后就复用。
        """
        if getattr(self, "_reauth_ok", False):
            return True
        code, _ = self.api("POST", "/api/v1/reauth", {"password": password_for(self.uid)})
        self._reauth_ok = code == 200
        return self._reauth_ok

    def must(self, method, path, body=None):
        code, js = self.api(method, path, body)
        if code != 200:
            die(f"{self.uid} {method} {path} → {code} {json.dumps(js, ensure_ascii=False)[:300]}")
        return js
