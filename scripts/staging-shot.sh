#!/usr/bin/env bash
# 以某个种子账号自动登录 staging 并截图（无头 Chromium，playwright docker 镜像）。
#
# 用法：
#   scripts/staging-shot.sh <user> <path> <out.png> [width]
#   scripts/staging-shot.sh gm /apps/reports/overview gm-overview.png          # 桌面 1440
#   scripts/staging-shot.sh am /apps/reports/report   am-report-m.png 390      # 移动 390（触屏 + 2x）
#
# 1.31 页面：overview / report / projects / projects/<id> / team（组织）/ settings（无配置权的岗位会被 303 回概览）。
# 成批截 1.31 的全套（4 视角 × 6 页 × 2 宽度）用 scripts/staging-shots-v131.sh。
#
# - <path> 以 /apps/ 开头时自动补 /index.php；也可写完整路径。
# - <out.png> 为相对名时输出到 $STAGING_DIR/shots/；绝对路径须在 shots/ 之下。
# - width <= 600 视为移动端：is_mobile + has_touch + deviceScaleFactor=2，视口高 844；否则视口高 900。
# - 默认整页截图；FULL=0 只截首屏。WAIT_MS（默认 1200）等待动效结束。
# - 密码取自 $STAGING_DIR/.env：admin 用 NC_ADMIN_PASSWORD，其余用 NC_TEST_PASSWORD（只经环境变量传进容器，不进 argv）。
set -euo pipefail

[ $# -ge 3 ] || { sed -n '2,18p' "$0"; exit 2; }
USER_ID="$1"; URL_PATH="$2"; OUT="$3"; WIDTH="${4:-1440}"

STAGING_DIR="${STAGING_DIR:-$HOME/ncr-staging}"
PW_BASE="${PW_BASE:-mcr.microsoft.com/playwright/python:v1.49.0-jammy}"
PW_IMAGE="${PW_IMAGE:-ncr-staging/playwright:1.49.0}"
PIP_INDEX="${PIP_INDEX:-https://pypi.tuna.tsinghua.edu.cn/simple}"
set -a
# shellcheck disable=SC1091
. "$STAGING_DIR/.env"
# shellcheck disable=SC1091
. "$STAGING_DIR/runtime.env"
set +a

SHOTS="$STAGING_DIR/shots"
mkdir -p "$SHOTS"
case "$OUT" in
	/*) case "$OUT" in "$SHOTS"/*) REL="${OUT#"$SHOTS"/}" ;; *) echo "!! 输出须在 $SHOTS 下" >&2; exit 2 ;; esac ;;
	*) REL="$OUT" ;;
esac
mkdir -p "$(dirname "$SHOTS/$REL")"

if [ "$USER_ID" = "${NC_ADMIN_USER:-admin}" ]; then PASS="$NC_ADMIN_PASSWORD"; else PASS="$NC_TEST_PASSWORD"; fi

# 官方 python 镜像只带浏览器不带 playwright 包：首次本地派生一个装好包的镜像（版本与浏览器一致）
if ! docker image inspect "$PW_IMAGE" >/dev/null 2>&1; then
	docker image inspect "$PW_BASE" >/dev/null 2>&1 || docker pull "$PW_BASE" \
		|| { echo "!! 拉不到 $PW_BASE，可设 PW_BASE=<国内镜像> 重试" >&2; exit 1; }
	printf 'FROM %s\nRUN pip install --no-cache-dir -i %s playwright==1.49.0\n' "$PW_BASE" "$PIP_INDEX" \
		| docker build -t "$PW_IMAGE" -
fi

NC_PASS="$PASS" docker run --rm -i --network host --ipc=host --user "$(id -u):$(id -g)" -e HOME=/tmp \
	-e BASE="http://127.0.0.1:$STAGING_PORT" -e NC_USER="$USER_ID" -e NC_PASS \
	-e URL_PATH="$URL_PATH" -e OUT="/shots/$REL" -e WIDTH="$WIDTH" \
	-e FULL="${FULL:-1}" -e WAIT_MS="${WAIT_MS:-1200}" \
	-v "$SHOTS:/shots" "$PW_IMAGE" python3 - <<'PY'
import os, sys
from playwright.sync_api import sync_playwright

base, user, pw = os.environ["BASE"], os.environ["NC_USER"], os.environ["NC_PASS"]
path, out, width = os.environ["URL_PATH"], os.environ["OUT"], int(os.environ["WIDTH"])
if path.startswith("/apps/"):
    path = "/index.php" + path
mobile = width <= 600
with sync_playwright() as p:
    b = p.chromium.launch()
    ctx = b.new_context(
        viewport={"width": width, "height": 844 if mobile else 900},
        device_scale_factor=2 if mobile else 1,
        is_mobile=mobile, has_touch=mobile,
        locale="zh-CN", timezone_id="Asia/Shanghai",
    )
    pg = ctx.new_page()
    errors = []
    pg.on("pageerror", lambda e: errors.append(str(e)))
    pg.goto(base + "/index.php/login", wait_until="domcontentloaded")
    pg.fill("input[name=user]", user)
    pg.fill("input[name=password]", pw)
    pg.click("button[type=submit]")
    try:
        pg.wait_for_url(lambda u: "/login" not in u, timeout=30000)
    except Exception:
        pg.screenshot(path=out)
        sys.exit(f"!! 登录失败（{user}），已截登录页到 {out}")
    resp = pg.goto(base + path, wait_until="networkidle", timeout=60000)
    pg.wait_for_timeout(int(os.environ["WAIT_MS"]))
    if os.environ["FULL"] != "0":
        # NC 的页面在内部容器（#content-vue / #app-content 等）里滚动，body 不滚，
        # full_page 只能截到首屏：找出溢出最多的滚动容器，把视口加高到能装下它。
        extra = pg.evaluate("""() => {
            let best = 0;
            for (const el of document.querySelectorAll('body, body *')) {
                const oy = getComputedStyle(el).overflowY;
                if ((oy === 'auto' || oy === 'scroll') && el.clientHeight > 200)
                    best = Math.max(best, el.scrollHeight - el.clientHeight);
            }
            return best;
        }""")
        if extra > 0:
            vp = pg.viewport_size
            pg.set_viewport_size({"width": vp["width"], "height": min(vp["height"] + extra, 16000)})
            pg.wait_for_timeout(500)
    pg.screenshot(path=out, full_page=os.environ["FULL"] != "0")
    print(f"{user} {path} -> {out} [{width}px, HTTP {resp.status if resp else '?'}, final {pg.url}]")
    for e in errors:
        print("  JS error:", e)
    b.close()
PY
echo "$SHOTS/$REL"
