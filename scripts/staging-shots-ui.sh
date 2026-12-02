#!/usr/bin/env bash
# 1.33 视觉打磨用的成批截图：多视角 × 多页面 × 多宽度（可选深色模式），每张图另存页面文字（.txt）
# 并自动查「横向溢出 / 文字被截断」，结果写进 manifest.json。
#
#   flock ~/ncr-staging/.lock -c 'scripts/staging-up.sh <wt>/reports && scripts/staging-seed.sh && SHOT_DIR=ui-before scripts/staging-shots-ui.sh'
#   SHOT_USERS="gm am" SHOT_WIDTHS="1920 1280" SHOT_DIR=ui-after scripts/staging-shots-ui.sh
#   SHOT_SCHEME=dark SHOT_PAGES="overview report project" SHOT_DIR=ui-dark scripts/staging-shots-ui.sh
#
# 视角：gm 总经理 / dir_hb 区域总监 / sup_hb1 业务主管 / am 客户经理 / cm 信审经理（排除组，只截无权限页）/ admin 系统管理员 / dual_sa 兼岗。
# 页面：overview / report / projects / project（每视角一个看得见的种子项目）/ team / settings / members（settings?tab=members，仅 gm、admin）。
# 文件名：<视角>-<页面>-<宽度>[-dark].png + .txt；manifest.json 每行带 overflow（越出视口右边的元素数）与 clipped（被省略号截断的文字数）及样例。
# 有登录页 / 加载失败 / JS 报错的图，脚本退出码为 1（溢出/截断只记录，不判失败）。
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
STAGING_DIR="${STAGING_DIR:-$HOME/ncr-staging}"
PW_IMAGE="${PW_IMAGE:-ncr-staging/playwright:1.49.0}"
SHOT_DIR="${SHOT_DIR:-ui}"
SHOT_USERS="${SHOT_USERS:-gm dir_hb sup_hb1 am cm admin}"
SHOT_WIDTHS="${SHOT_WIDTHS:-1440 390}"
SHOT_PAGES="${SHOT_PAGES:-overview report projects project team settings members}"
SHOT_SCHEME="${SHOT_SCHEME:-light}"
set -a
# shellcheck disable=SC1091
. "$STAGING_DIR/.env"
# shellcheck disable=SC1091
. "$STAGING_DIR/runtime.env"
set +a

docker image inspect "$PW_IMAGE" >/dev/null 2>&1 || {
	"$HERE/staging-shot.sh" gm /apps/reports/overview ".warmup.png" >/dev/null
	rm -f "$STAGING_DIR/shots/.warmup.png"
}

OUT="$STAGING_DIR/shots/$SHOT_DIR"
mkdir -p "$OUT"

q() { docker exec -i -e MYSQL_PWD ncr-staging-db-1 mariadb -unextcloud nextcloud -N -B; }
export MYSQL_PWD="$MARIADB_PASSWORD"
pid_of() { echo "SELECT id FROM oc_msflreport_projects WHERE name='$1' AND deleted_at=0 ORDER BY id LIMIT 1" | q; }
P_GM="$(pid_of 黄石冶金设备融资租赁)"; P_AM="$(pid_of 武汉光谷医疗设备直租)"
P_DIR="$(pid_of 荆州水务管网直租)"
[ -n "$P_GM" ] && [ -n "$P_AM" ] && [ -n "$P_DIR" ] || { echo "!! 找不到种子项目，先跑 scripts/staging-seed.sh" >&2; exit 1; }
unset MYSQL_PWD

export SHOT_PASS="$NC_TEST_PASSWORD" SHOT_ADMIN_PASS="$NC_ADMIN_PASSWORD"
docker run --rm -i --network host --ipc=host --user "$(id -u):$(id -g)" -e HOME=/tmp \
	-e BASE="http://127.0.0.1:$STAGING_PORT" -e SHOT_PASS -e SHOT_ADMIN_PASS \
	-e SHOT_USERS="$SHOT_USERS" -e SHOT_WIDTHS="$SHOT_WIDTHS" -e SHOT_PAGES="$SHOT_PAGES" \
	-e SHOT_SCHEME="$SHOT_SCHEME" -e WAIT_MS="${WAIT_MS:-1500}" \
	-e PIDS="gm=$P_GM am=$P_AM dir_hb=$P_DIR sup_hb1=$P_GM admin=$P_GM dual_sa=$P_GM cm=$P_GM" \
	-v "$OUT:/out" "$PW_IMAGE" python3 - <<'PY'
import json, os, sys
from playwright.sync_api import sync_playwright

base, pw = os.environ["BASE"], os.environ["SHOT_PASS"]
users = os.environ["SHOT_USERS"].split()
widths = [int(w) for w in os.environ["SHOT_WIDTHS"].split()]
want = os.environ["SHOT_PAGES"].split()
scheme = os.environ["SHOT_SCHEME"]
pids = dict(x.split("=") for x in os.environ["PIDS"].split())
VIEW = {"gm": "gm", "am": "am", "dir_hb": "director", "sup_hb1": "supervisor", "admin": "sysadmin",
        "dual_sa": "dual", "cm": "credit"}
PAGES = [("overview", "/overview"), ("report", "/report"), ("projects", "/projects"),
         ("project", "/projects/{pid}"), ("team", "/team"), ("settings", "/settings"),
         ("members", "/settings?tab=members")]
MEMBERS_PAGE = {"admin", "gm"}
BAD_TEXT = ["加载失败", "Internal Server Error", "出现了错误", "页面未找到"]
manifest, problems = [], 0

FULL_JS = """() => {
    let best = 0;
    for (const el of document.querySelectorAll('body, body *')) {
        const oy = getComputedStyle(el).overflowY;
        if ((oy === 'auto' || oy === 'scroll') && el.clientHeight > 200)
            best = Math.max(best, el.scrollHeight - el.clientHeight);
    }
    return best;
}"""
# 应用内容区里：越出视口右边（且不在可横向滚动的容器里）的元素；用省略号截断了文字的元素
CHECK_JS = """() => {
    const root = document.getElementById('mrf') || document.body;
    const vw = document.documentElement.clientWidth;
    const inXScroll = (el) => { for (let p = el.parentElement; p && p !== root; p = p.parentElement) {
        const ox = getComputedStyle(p).overflowX; if (ox === 'auto' || ox === 'scroll' || ox === 'hidden') return true; } return false; };
    const name = (el) => el.tagName.toLowerCase() + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\\s+/).join('.') : '');
    const over = [], clip = [];
    for (const el of root.querySelectorAll('*')) {
        const r = el.getBoundingClientRect();
        if (!r.width || !r.height) continue;
        if (r.right > vw + 1 && !inXScroll(el)) over.push(name(el) + ' →' + Math.round(r.right));
        const cs = getComputedStyle(el);
        if (cs.textOverflow === 'ellipsis' && el.scrollWidth > el.clientWidth + 1 && el.textContent.trim())
            clip.push(name(el) + ' 「' + el.textContent.trim().slice(0, 24) + '」');
    }
    return {over: over.length, overSample: over.slice(0, 6), clip: clip.length, clipSample: clip.slice(0, 8)};
}"""

with sync_playwright() as p:
    b = p.chromium.launch()
    for user in users:
        view = VIEW.get(user, user)
        for width in widths:
            mobile = width <= 600
            h = 844 if mobile else 900
            ctx = b.new_context(viewport={"width": width, "height": h},
                                device_scale_factor=2 if mobile else 1, is_mobile=mobile, has_touch=mobile,
                                locale="zh-CN", timezone_id="Asia/Shanghai", color_scheme=scheme)
            pg = ctx.new_page()
            errors = []
            pg.on("pageerror", lambda e: errors.append(str(e)))
            pg.goto(base + "/index.php/login", wait_until="domcontentloaded")
            pg.fill("input[name=user]", user)
            pg.fill("input[name=password]", os.environ["SHOT_ADMIN_PASS"] if user == "admin" else pw)
            pg.click("button[type=submit]")
            try:
                pg.wait_for_url(lambda u: "/login" not in u, timeout=30000)
            except Exception:
                sys.exit(f"!! 登录失败（{user}）")
            for key, path in PAGES:
                if key not in want:
                    continue
                if key == "members" and user not in MEMBERS_PAGE:
                    continue
                if user == "cm" and key != "overview":
                    continue
                path = path.format(pid=pids.get(user, ""))
                stem = f"{view}-{key}-{width}" + ("-dark" if scheme == "dark" else "")
                errors.clear()
                pg.set_viewport_size({"width": width, "height": h})
                try:
                    resp = pg.goto(base + "/index.php/apps/reports" + path, wait_until="networkidle", timeout=45000)
                except Exception:
                    # NC 偶尔有长轮询让 networkidle 等不到：退回 load + 多等一会儿
                    resp = pg.goto(base + "/index.php/apps/reports" + path, wait_until="load", timeout=60000)
                    pg.wait_for_timeout(4000)
                pg.wait_for_timeout(int(os.environ["WAIT_MS"]))
                chk = pg.evaluate(CHECK_JS)
                extra = pg.evaluate(FULL_JS)
                if extra > 0:
                    pg.set_viewport_size({"width": width, "height": min(h + extra, 16000)})
                    pg.wait_for_timeout(400)
                pg.screenshot(path=f"/out/{stem}.png", full_page=True)
                text = pg.evaluate("() => { const m = document.querySelector('.mrf-main') || document.body; return m.innerText; }")
                open(f"/out/{stem}.txt", "w", encoding="utf-8").write(text)
                bad = [t for t in BAD_TEXT if t in text]
                login = "/login" in pg.url
                row = dict(file=stem + ".png", user=user, view=view, page=key, width=width, scheme=scheme, path=path,
                           final=pg.url.replace(base, ""), status=resp.status if resp else None,
                           login_page=login, bad_text=bad, js_errors=list(errors), **chk)
                manifest.append(row)
                flag = login or bad or errors
                problems += 1 if flag else 0
                print(f"{'!!' if flag else 'ok'} {stem:34s} HTTP {row['status']} 溢出 {chk['over']} 截断 {chk['clip']}"
                      + (f"  登录页" if login else "") + (f"  文本:{bad}" if bad else "")
                      + (f"  JS:{errors[:2]}" if errors else ""))
            ctx.close()
    b.close()
old = []
try:
    old = json.load(open("/out/manifest.json", encoding="utf-8"))
except Exception:
    pass
keep = {r["file"] for r in manifest}
manifest = [r for r in old if r.get("file") not in keep] + manifest
json.dump(manifest, open("/out/manifest.json", "w", encoding="utf-8"), ensure_ascii=False, indent=1)
print(f"==> 本轮 {len(keep)} 张，异常 {problems} 张")
sys.exit(1 if problems else 0)
PY
echo "==> 输出：$OUT"
