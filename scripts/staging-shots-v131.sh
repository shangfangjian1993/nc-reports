#!/usr/bin/env bash
# 1.31 线成批截图：4 个视角（gm / am / director / supervisor）× 6 个页面 × 2 种宽度（1440 / 390）。
# 每个账号每种宽度只登录一次，一个 playwright 容器跑完全部。
#
#   flock ~/ncr-staging/.lock -c 'scripts/staging-up.sh <wt>/reports && scripts/staging-seed.sh && scripts/staging-shots-v131.sh'
#   SHOT_DIR=v131-mybranch scripts/staging-shots-v131.sh     # 输出到 $STAGING_DIR/shots/<SHOT_DIR>/（默认 v131）
#   SHOT_USERS="gm am" SHOT_WIDTHS=1440 scripts/staging-shots-v131.sh
#   SHOT_USERS="admin dual_sa" SHOT_DIR=v132 scripts/staging-shots-v131.sh   # 1.32：admin（唯一能改岗位）、兼岗账号
# 1.32 起 admin 与 gm 额外截「人员归属」页（settings?tab=members，admin 能看到岗位增删）；admin 用 NC_ADMIN_PASSWORD。
#
# 页面：overview 概览 / report 周报 / projects 项目 / project 项目详情（每个视角取一个它看得见的种子项目）/
#       team 组织 / settings 设置（只有 gm 有配置权；其余岗位会被 303 回概览，截到的就是概览——属预期，manifest 里记 final URL）。
# 文件名：<视角>-<页面>-<宽度>.png；另写 manifest.json（每张图的最终 URL、HTTP 码、JS 报错、是否落在登录页、页面里有没有「加载失败」）。
# 有登录页 / 加载失败 / JS 报错的图，脚本退出码为 1。
# 前提：staging-seed.sh 跑过（项目名固定）。浏览器镜像同 staging-shot.sh（首次会本地派生）。
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
STAGING_DIR="${STAGING_DIR:-$HOME/ncr-staging}"
PW_IMAGE="${PW_IMAGE:-ncr-staging/playwright:1.49.0}"
SHOT_DIR="${SHOT_DIR:-v131}"
SHOT_USERS="${SHOT_USERS:-gm am dir_hb sup_hb1}"
SHOT_WIDTHS="${SHOT_WIDTHS:-1440 390}"
set -a
# shellcheck disable=SC1091
. "$STAGING_DIR/.env"
# shellcheck disable=SC1091
. "$STAGING_DIR/runtime.env"
set +a

docker image inspect "$PW_IMAGE" >/dev/null 2>&1 || {
	echo "==> 首次派生浏览器镜像（借 staging-shot.sh 的逻辑）"
	"$HERE/staging-shot.sh" gm /apps/reports/overview ".warmup.png" >/dev/null
	rm -f "$STAGING_DIR/shots/.warmup.png"
}

OUT="$STAGING_DIR/shots/$SHOT_DIR"
mkdir -p "$OUT"

# 每个视角的「项目详情」用哪个种子项目（按名称在库里找 id）
q() { docker exec -i -e MYSQL_PWD ncr-staging-db-1 mariadb -unextcloud nextcloud -N -B; }
export MYSQL_PWD="$MARIADB_PASSWORD"
pid_of() { echo "SELECT id FROM oc_msflreport_projects WHERE name='$1' AND deleted_at=0 ORDER BY id LIMIT 1" | q; }
P_GM="$(pid_of 黄石冶金设备融资租赁)"; P_AM="$(pid_of 武汉光谷医疗设备直租)"
P_DIR="$(pid_of 荆州水务管网直租)";   P_SUP="$(pid_of 黄石冶金设备融资租赁)"
[ -n "$P_GM" ] && [ -n "$P_AM" ] && [ -n "$P_DIR" ] || { echo "!! 找不到种子项目，先跑 scripts/staging-seed.sh" >&2; exit 1; }
unset MYSQL_PWD

# 密码只经环境变量进容器（-e 只写变量名）
export SHOT_PASS="$NC_TEST_PASSWORD" SHOT_ADMIN_PASS="$NC_ADMIN_PASSWORD"
docker run --rm -i --network host --ipc=host --user "$(id -u):$(id -g)" -e HOME=/tmp \
	-e BASE="http://127.0.0.1:$STAGING_PORT" -e SHOT_PASS -e SHOT_ADMIN_PASS \
	-e SHOT_USERS="$SHOT_USERS" -e SHOT_WIDTHS="$SHOT_WIDTHS" -e WAIT_MS="${WAIT_MS:-1500}" \
	-e PIDS="gm=$P_GM am=$P_AM dir_hb=$P_DIR sup_hb1=$P_SUP admin=$P_GM dual_sa=$P_SUP" \
	-v "$OUT:/out" "$PW_IMAGE" python3 - <<'PY'
import json, os, sys
from playwright.sync_api import sync_playwright

base, pw = os.environ["BASE"], os.environ["SHOT_PASS"]
users = os.environ["SHOT_USERS"].split()
widths = [int(w) for w in os.environ["SHOT_WIDTHS"].split()]
pids = dict(x.split("=") for x in os.environ["PIDS"].split())
VIEW = {"gm": "gm", "am": "am", "dir_hb": "director", "sup_hb1": "supervisor", "admin": "sysadmin", "dual_sa": "dual"}
PAGES = [("overview", "/overview"), ("report", "/report"), ("projects", "/projects"),
         ("project", "/projects/{pid}"), ("team", "/team"), ("settings", "/settings"),
         ("members", "/settings?tab=members")]
MEMBERS_PAGE = {"admin", "gm"}   # 只有配置岗位看得到人员归属，其余会被 303 回概览，不重复截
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

with sync_playwright() as p:
    b = p.chromium.launch()
    for user in users:
        view = VIEW.get(user, user)
        for width in widths:
            mobile = width <= 600
            ctx = b.new_context(viewport={"width": width, "height": 844 if mobile else 900},
                                device_scale_factor=2 if mobile else 1, is_mobile=mobile, has_touch=mobile,
                                locale="zh-CN", timezone_id="Asia/Shanghai")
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
                if key == "members" and user not in MEMBERS_PAGE:
                    continue
                path = path.format(pid=pids.get(user, ""))
                name = f"{view}-{key}-{width}.png"
                errors.clear()
                pg.set_viewport_size({"width": width, "height": 844 if mobile else 900})
                resp = pg.goto(base + "/index.php/apps/reports" + path, wait_until="networkidle", timeout=60000)
                pg.wait_for_timeout(int(os.environ["WAIT_MS"]))
                extra = pg.evaluate(FULL_JS)
                if extra > 0:
                    pg.set_viewport_size({"width": width, "height": min((844 if mobile else 900) + extra, 16000)})
                    pg.wait_for_timeout(400)
                pg.screenshot(path="/out/" + name, full_page=True)
                text = pg.evaluate("() => document.body ? document.body.innerText : ''")
                bad = [t for t in BAD_TEXT if t in text]
                login = "/login" in pg.url
                row = dict(file=name, user=user, view=view, page=key, width=width, path=path,
                           final=pg.url.replace(base, ""), status=resp.status if resp else None,
                           login_page=login, bad_text=bad, js_errors=list(errors))
                manifest.append(row)
                flag = login or bad or errors
                problems += 1 if flag else 0
                print(f"{'!!' if flag else 'ok'} {name:32s} HTTP {row['status']} → {row['final']}"
                      + (f"  登录页" if login else "") + (f"  文本:{bad}" if bad else "")
                      + (f"  JS:{errors[:2]}" if errors else ""))
            ctx.close()
    b.close()
json.dump(manifest, open("/out/manifest.json", "w", encoding="utf-8"), ensure_ascii=False, indent=1)
print(f"==> {len(manifest)} 张，异常 {problems} 张")
sys.exit(1 if problems else 0)
PY
echo "==> 输出：$OUT"
