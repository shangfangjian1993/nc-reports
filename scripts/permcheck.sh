#!/usr/bin/env bash
# 接口级权限巡检（1.32 线）：对 reports/appinfo/routes.php 的每条路由，用每个岗位账号各打一遍，
# 与「从 Role::CATALOG + Policy 推导出的期望表」逐格比对，输出 符合 / 不符 统计和不符明细。
# 1.32：岗位来自岗位表（可兼岗，权限取各岗并集），账号的岗位见 staging-seed.sh 的 ROLES；
# 兼岗账号 supD（主管湖北二部+三部）、dualSA（主管湖北一部+客户经理湖北二部）、dualDC（总监河南+渠道经理）。
#
#   flock ~/ncr-staging/.lock -c 'scripts/staging-up.sh <wt>/reports && scripts/staging-seed.sh && scripts/permcheck.sh'
#   VERBOSE=1 scripts/permcheck.sh      # 额外打印每个不符请求的响应体
#
# 前提：staging 已 up、已跑过 staging-seed.sh（账号与组织配置来自种子）。
#
# 期望怎么来的：下方 CATALOG / Policy 是 reports/lib/Service/Role.php 与 Policy.php 的逐行镜像
# （改那两个文件时同步改这里），每个用例按「控制器的判定顺序」组合出期望码：
#   isStaff（成员池且不在信审排除组，或 NC 管理员）→ 参数校验 → Policy 判定。
# 少数「语义上该拒绝、代码先撞上参数校验返回 400 dept-required」的格子按 403 期望、
# 实际 400 记为「符合（拒绝码不同）」，单独列出。
# 已知问题（KNOWN）照样按「应该怎样」写期望，在 main 上显示为不符，归到「已知不符」，不影响退出码。
#
# 只读接口直接打；写接口只做可回滚的事：
# - 只动 permcheck-* 前缀的自建项目 / 任务、2020-W10 的周报；跑完硬删除（连同留痕）。
# - 软删除 / 推进阶段 / 改任务 都在每次请求后用 SQL 复原。
# - /api/v1/settings 保存与 /api/v1/settings/reset 真的会打：开始前快照 org_config(+_at)，每次后、结束时原样写回。
# - /api/v1/member/assign 只对 pc_am 做「原样归属（湖北一部）」的无操作调整。
# - /api/v1/member/role 增删只动 pc_am 的「客户经理·河南一部」这一条（SQL 预置 / 清理，连同审计）。
# 所有请求带 OCS-APIRequest: true + requesttoken（cookie 会话），见 scripts/staging_lib.py。
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
STAGING_DIR="${STAGING_DIR:-$HOME/ncr-staging}"
[ -f "$STAGING_DIR/.env" ] || { echo "!! staging 未就绪：缺 $STAGING_DIR/.env" >&2; exit 2; }
set -a
# shellcheck disable=SC1091
. "$STAGING_DIR/.env"
# shellcheck disable=SC1091
. "$STAGING_DIR/runtime.env"
set +a
export STAGING_DIR PYTHONPATH="$HERE${PYTHONPATH:+:$PYTHONPATH}"
export PYTHONDONTWRITEBYTECODE=1   # 不在 scripts/ 下留 __pycache__
export ROUTES_FILE="${ROUTES_FILE:-$APP_DIR/appinfo/routes.php}"

exec python3 -u - <<'PY'
import datetime, json, os, re, sys
from staging_lib import Client, die, esc, occ, sql, today, week_key

VERBOSE = os.environ.get("VERBOSE") == "1"
TAG = "permcheck-"
ROLE_PROBE = "he1"        # 岗位增删巡检用的那条：pc_am 的「客户经理·河南一部」
OLD_WEEK = "2020-W10"
FUTURE_WEEK = week_key(today() + datetime.timedelta(days=14))

# ======================================================================
# 1. 期望模型：Role::CATALOG + Policy 的镜像
# ======================================================================
CATALOG = {  # reports/lib/Service/Role.php CATALOG（can 字段）
    "sysadmin":   dict(scope="root",  team=True,  create=False, edit="none",  delete=False, configure=True,  manage=True, reports=False),
    "gm":         dict(scope="root",  team=True,  create=True,  edit="all",   delete=True,  configure=True,  manage=True, reports=False),
    "gm_assist":  dict(scope="root",  team=True,  create=True,  edit="all",   delete=True,  configure=True,  manage=True, reports=False),
    "ops":        dict(scope="root",  team=True,  create=True,  edit="all",   delete=False, configure=False, manage=False, reports=False),
    "channel":    dict(scope="root",  team=True,  create=True,  edit="own",   delete=False, configure=False, manage=False, reports=False),
    "director":   dict(scope="dept2", team=True,  create=True,  edit="dept2", delete=True,  configure=False, manage=False, reports=False),
    "supervisor": dict(scope="dept3", team=True,  create=True,  edit="dept3", delete=True,  configure=False, manage=False, reports=True),
    "am":         dict(scope="self",  team=False, create=True,  edit="own",   delete=True,  configure=False, manage=False, reports=True),
    "none":       dict(scope="none",  team=False, create=False, edit="none",  delete=False, configure=False, manage=False, reports=False),
}
L2 = {"hb1": "hb", "hb2": "hb", "hb3": "hb", "he1": "he", "he2": "he", "hu1": "hu", "hu2": "hu", "jx1": "jx", "jx2": "jx"}

# 巡检账号：列名, uid, 岗位列表 [(岗位, dept3, dept2)]（按岗位表记录顺序）, isStaff（能进应用）。
# 岗位表内容见 staging-seed.sh 的 ROLES；无记录的成员池成员 = 客户经理（部门取部门组）。
ACCOUNTS = [
    ("admin",  "admin",     [("sysadmin", "", "")],                          True),   # NC 管理员 = 系统管理员
    ("gm",     "gm",        [("gm", "", "")],                                True),
    ("gma",    "gma",       [("gm_assist", "", "")],                         True),
    ("ops",    "ops",       [("ops", "", "")],                               True),
    ("chn",    "chn",       [("channel", "", "")],                           True),
    ("dirHB",  "dir_hb",    [("director", "", "hb")],                        True),
    ("dirHN",  "dir_hn",    [("director", "", "he")],                        True),
    ("sup1",   "sup_hb1",   [("supervisor", "hb1", "hb")],                   True),
    ("sup3",   "sup_hb3",   [("supervisor", "hb3", "hb")],                   True),
    ("supD",   "sup_dual",  [("supervisor", "hb2", "hb"), ("supervisor", "hb3", "hb")], True),  # 兼两部主管
    ("dualSA", "dual_sa",   [("supervisor", "hb1", "hb"), ("am", "hb2", "hb")],         True),  # 主管 A 部 + 客户经理 B 部
    ("dualDC", "dual_dc",   [("director", "", "he"), ("channel", "", "")],              True),  # 总监 + 渠道经理
    ("am",     "am",        [("am", "hb1", "hb")],                           True),
    ("amX",    "am_cross",  [("am", "he2", "he")],                           True),   # 岗位记录河南二部（部门组是湖北二部）
    ("am0",    "am_nodept", [("am", "", "")],                                True),   # 无岗位记录、无部门组（且在 managers 组：不提权）
    ("cm",     "cm",        [("am", "", "")],                                False),  # 信审排除组：进不了应用
    ("out",    "outsider",  [("none", "", "")],                              False),  # 不在成员池
]
COLS = [a[0] for a in ACCOUNTS]
RANK = {"sysadmin": 200, "gm": 100, "gm_assist": 90, "ops": 70, "channel": 65, "director": 60, "supervisor": 45, "am": 20, "none": 0}
EDIT_RANK = {"none": 0, "own": 1, "dept3": 2, "dept2": 3, "all": 4}
ME = {}
for col, uid, rows, staff in ACCOUNTS:
    roles = [dict(CATALOG[r], id=r, dept3=d3, dept2=d2, uid=uid) for r, d3, d2 in rows]
    prim = sorted(enumerate(roles), key=lambda x: (-RANK[x[1]["id"]], x[0]))[0][1]
    me = dict(prim, uid=uid, staff=staff, col=col, roles=roles)
    for flag in ("team", "create", "delete", "configure", "manage"):
        me[flag] = any(r[flag] for r in roles)
    me["edit"] = max((r["edit"] for r in roles), key=lambda e: EDIT_RANK[e])
    # 1.32.1 Role::mustReport：任一岗位是客户经理 / 业务主管就要写周报；系统管理员不写
    me["must"] = me["id"] != "sysadmin" and any(r["reports"] for r in roles)
    ME[col] = me

# 业务人员名单（成员池 staff 里、非信审、非管理员）：uid → 所在部门 [(dept3, dept2)]（各岗位范围 + 部门组）
MEMBERS = {
    "gm": [], "gma": [], "ops": [], "chn": [],
    "dir_hb": [("", "hb")], "dir_hn": [("", "he")],
    "sup_hb1": [("hb1", "hb")], "sup_hb3": [("hb3", "hb")], "sup_jx1": [("jx1", "jx")],
    "sup_dual": [("hb2", "hb"), ("hb3", "hb")],
    "dual_sa": [("hb1", "hb"), ("hb2", "hb")], "dual_dc": [("", "he")],
    "am": [("hb1", "hb")], "am_hb2": [("hb2", "hb")], "am_hn1": [("he1", "he")], "am_hun1": [("hu1", "hu")],
    "am_cross": [("he2", "he"), ("hb2", "hb")], "am_nodept": [], "pc_am": [("hb1", "hb")],
}
# 1.32.1：要写周报的人（客户经理、业务主管，含兼岗与无岗位记录的成员池成员），与 staging-seed.sh 的岗位表一致
DUE = {"sup_hb1", "sup_hb3", "sup_jx1", "sup_dual", "dual_sa", "am", "am_hb2", "am_hn1", "am_hun1", "am_cross", "am_nodept", "pc_am"}

# ---- Policy 镜像（1.32：任一岗位允许即允许）-------------------------
def _in_scope1(r, dept):
    if dept == "":
        return False
    if r["scope"] == "root":
        return True
    if r["scope"] == "dept2":
        return L2.get(dept, "") != "" and L2.get(dept) == r["dept2"]
    if r["scope"] == "dept3":
        return dept == r["dept3"]
    return False

def _view1(r, p):
    s = r["scope"]
    if s == "root":
        return True
    if s == "self":
        return p["owner"] != "" and p["owner"] == r["uid"]
    if p["dept"] == "":
        return False
    if s == "dept3":
        return p["dept"] == r["dept3"]
    if s == "dept2":
        return L2.get(p["dept"], "") != "" and L2.get(p["dept"]) == r["dept2"]
    return False

def _edit1(r, p):
    e = r["edit"]
    if e == "all":
        return True
    if e == "own":
        return p["owner"] != "" and p["owner"] == r["uid"]
    if e in ("dept2", "dept3"):
        return _in_scope1(r, p["dept"])
    return False

def _save1(r, dept):
    s = r["scope"]
    if s == "root":
        return True
    if s == "self":
        return dept == "" or dept == r["dept3"]
    if s in ("dept2", "dept3"):
        return dept != "" and _in_scope1(r, dept)
    return False

def in_scope(me, dept):
    return any(_in_scope1(r, dept) for r in me["roles"])

def can_view(me, p):
    return any(_view1(r, p) for r in me["roles"])

def can_edit(me, p):
    return any(_edit1(r, p) for r in me["roles"])

def can_delete(me, p):
    return any(r["delete"] and _edit1(r, p) for r in me["roles"])   # 同一岗位既能删又能改

def can_save_dept(me, dept):
    return any(_save1(r, dept) for r in me["roles"])

def has_self(me):
    return any(r["scope"] == "self" for r in me["roles"])

def self_dept(me):
    return next((r["dept3"] for r in me["roles"] if r["scope"] == "self"), "")

def can_see_member(me, uid, depts):
    for r in me["roles"]:
        s = r["scope"]
        if s == "root":
            return True
        if s == "self" and uid == r["uid"]:
            return True
        for d3, d2 in depts:
            if s == "dept2" and d2 != "" and d2 == r["dept2"]:
                return True
            if s == "dept3" and d3 != "" and d3 == r["dept3"]:
                return True
    return False

def is_sys(me):
    return me["id"] == "sysadmin"

# ---- 1.32.3 显示层并集（Role::areaOf / Target::rateFor 的镜像）-------------
SCOPE_RANK = {"none": 0, "self": 1, "dept3": 2, "dept2": 3, "root": 4}
TARGETS = {"hb1": 3000, "hb2": 2000, "he1": 2500}   # staging-seed.sh 的 org_config.targets

def area(me):
    rs = me["roles"]
    all_ = any(r["scope"] == "root" for r in rs)
    d2 = sorted({r["dept2"] for r in rs if r["scope"] == "dept2" and r["dept2"]})
    d3 = sorted({r["dept3"] for r in rs if r["scope"] == "dept3" and r["dept3"] and L2.get(r["dept3"]) not in d2})
    self_ = any(r["scope"] == "self" for r in rs)
    widest = max((r["scope"] for r in rs), key=lambda x: SCOPE_RANK[x])
    return dict(all=all_, dept2=d2, dept3=d3, self=self_, widest=widest)

def target_depts(me):
    rs = me["roles"]
    if any(r["scope"] == "root" for r in rs):
        return sorted(TARGETS)
    d2 = {r["dept2"] for r in rs if r["scope"] == "dept2" and r["dept2"]}
    d3 = {r["dept3"] for r in rs if r["scope"] in ("dept3", "self") and r["dept3"]}
    return sorted(t for t in TARGETS if L2.get(t) in d2 or t in d3)

def gate(me, ok, yes=200):
    """isStaff 不过 → 403；否则 ok 决定 yes / 403。"""
    if not me["staff"]:
        return 403
    return yes if ok else 403

# ======================================================================
# 2. 结果收集
# ======================================================================
RESULTS = []   # dict(case, route, col, got, want, ok, note, known)
KNOWN = {}     # case -> 说明（已知问题，期望按「应该」写）
COVER = set()  # 覆盖到的 (verb, url)

def record(case, route, col, got, want, note="", soft=False):
    ok = got == want or (soft and want == 403 and got == 400)
    RESULTS.append(dict(case=case, route=route, col=col, got=got, want=want, ok=ok,
                        soft=(ok and got != want), note=note))
    COVER.add(route)
    return ok

def run(case, route, want_fn, call, soft=False, after=None):
    """对每个账号：want_fn(me) → 期望码；call(me, client) → (code, js)。after(me, code, js) 用于复原。"""
    for col in COLS:
        me = ME[col]
        want = want_fn(me)
        if want is None:
            continue
        code, js = call(me, C[col])
        # 敏感操作需要二次认证（1.35.4 起）：先验密码，再重试一次
        if code == 403 and isinstance(js, dict) and js.get("error") == "reauth-required" and want != 403:
            C[col].reauth()
            code, js = call(me, C[col])
        note = ""
        if isinstance(js, dict):
            note = str(js.get("error", "") or "")
        if not record(case, route, col, code, want, note, soft) and VERBOSE:
            print(f"   ✗ {case} [{col}] {code}≠{want} {json.dumps(js, ensure_ascii=False)[:300]}")
        if after:
            after(me, code, js)

# ======================================================================
# 3. 准备
# ======================================================================
C = {col: Client(uid) for col, uid, *_ in ACCOUNTS}
gm = C["gm"]

routes = []
for m in re.finditer(r"'url'\s*=>\s*'([^']+)'\s*,\s*'verb'\s*=>\s*'(\w+)'", open(os.environ["ROUTES_FILE"], encoding="utf-8").read()):
    routes.append((m.group(2), m.group(1)))

def snapshot_cfg():
    v = occ("config:app:get", "reports", "org_config", check=False).stdout.rstrip("\n")
    at = occ("config:app:get", "reports", "org_config_at", check=False).stdout.rstrip("\n")
    return v, at
CFG0 = snapshot_cfg()
if not CFG0[0]:
    die("org_config 为空：先跑 scripts/staging-seed.sh")
def restore_cfg():
    if snapshot_cfg() != CFG0:
        occ("config:app:set", "reports", "org_config", "--value=" + CFG0[0])
        if CFG0[1]:
            occ("config:app:set", "reports", "org_config_at", "--value=" + CFG0[1])

def cleanup():
    ids = [r[0] for r in sql(f"SELECT id FROM oc_msflreport_projects WHERE name LIKE '{TAG}%'")]
    if ids:
        il = ",".join(ids)
        sql(f"DELETE FROM oc_msflreport_tasks WHERE project_id IN ({il});"
            f"DELETE FROM oc_msflreport_stage_log WHERE project_id IN ({il});"
            f"DELETE FROM oc_msflreport_audit WHERE entity='project' AND entity_id IN ({il});"
            f"DELETE FROM oc_msflreport_projects WHERE id IN ({il});")
    sql(f"DELETE FROM oc_msflreport_tasks WHERE title LIKE '{TAG}%'")
    rids = [r[0] for r in sql(f"SELECT id FROM oc_msflreport_reports WHERE week_key IN ('{OLD_WEEK}','{FUTURE_WEEK}')")]
    if rids:
        il = ",".join(rids)
        sql(f"DELETE FROM oc_msflreport_audit WHERE entity='report' AND entity_id IN ({il});"
            f"DELETE FROM oc_msflreport_reports WHERE id IN ({il});")
    for (rid,) in sql(f"SELECT id FROM oc_msfl_roles WHERE uid='pc_am' AND role_id='am' AND dept='{ROLE_PROBE}'"):
        sql(f"DELETE FROM oc_msflreport_audit WHERE entity='role' AND entity_id={int(rid)};"
            f"DELETE FROM oc_msfl_roles WHERE id={int(rid)};")
    restore_cfg()

cleanup()   # 上次异常退出的残留

FIX = {}   # 名称 → dict(id, owner, dept, stage)
def fixture(key, owner_col, dept):
    c = C[owner_col]
    p = c.must("POST", "/api/v1/project", {"name": f"{TAG}{key}", "clientName": "巡检客户", "bizType": "direct",
                                        "stage": "reserve", "status": "active", "deptId": dept})["project"]
    if p["deptId"] != dept:
        die(f"夹具 {key} 部门落成 {p['deptId']!r}，期望 {dept!r}")
    FIX[key] = dict(id=p["id"], owner=ME[owner_col]["uid"], dept=dept, stage="reserve", name=p["name"])

fixture("hb1-gm", "gm", "hb1")       # 湖北一部、总经理建
fixture("he1-gm", "gm", "he1")       # 河南一部、总经理建
fixture("hb1-am", "am", "hb1")       # 湖北一部、客户经理本人建
fixture("he2-amX", "amX", "he2")     # 河南二部、跨部门客户经理建
fixture("nodept-am0", "am0", "")     # 无部门、未归部门客户经理建
fixture("deleted", "gm", "hb1")      # 回收站用
sql(f"UPDATE oc_msflreport_projects SET deleted_at=UNIX_TIMESTAMP(), deleted_by='gm' WHERE id={FIX['deleted']['id']}")
FIX_VIEW = [k for k in FIX if k != "deleted"]

def restore_project(key):
    f = FIX[key]
    sql(f"UPDATE oc_msflreport_projects SET deleted_at=0, deleted_by='', stage='reserve', name='{esc(f['name'])}', "
        f"dept_id='{f['dept']}', owner_id='{f['owner']}' WHERE id={f['id']};"
        f"DELETE FROM oc_msflreport_stage_log WHERE project_id={f['id']};")

def new_task_sql(pid, title, assignee):
    a = "NULL" if not assignee else f"'{assignee}'"
    sql(f"INSERT INTO oc_msflreport_tasks (project_id,title,description,assignee_id,status,priority,due_date,created_at,updated_at) "
        f"VALUES ({pid},'{esc(title)}','',{a},'todo',1,NULL,UNIX_TIMESTAMP(),UNIX_TIMESTAMP())")
    return int(sql(f"SELECT MAX(id) FROM oc_msflreport_tasks WHERE title='{esc(title)}'")[0][0])

try:
    # ==================================================================
    # 4. 页面（routes 的 page#*）
    # ==================================================================
    pid0 = FIX["hb1-gm"]["id"]
    for path in ["/", "/overview", "/report", "/projects", f"/projects/{pid0}", "/team", "/settings"]:
        route = ("GET", "/projects/{id}" if path.startswith("/projects/") else path)
        if path == "/":
            want = lambda me: 303
        elif path == "/settings":
            want = lambda me: 200 if me["configure"] else 303
        else:
            want = lambda me: 200   # 未准入 / 信审也渲染外壳（页面内提示），由接口把关
        run(f"页面 GET {path}", route, want, lambda me, c, p=path: (c.page(p)[0], {}))

    # 1.32.3：侧栏按岗位逐条列出（兼岗 n 条，单岗位 0 条 is-multi）
    def nav_roles(me, c):
        code, raw = c.page("/overview")
        if code == 200 and me["staff"]:
            n = raw.count("mrf-nav-role is-multi")
            want_n = len(me["roles"]) if len(me["roles"]) > 1 else 0
            record("侧栏岗位行数（兼岗逐条列出）", ("GET", "/overview"), me["col"],
                   "ok" if n == want_n else "%d≠%d" % (n, want_n), "ok")
        return code, {}
    run("页面 GET /overview（侧栏兼岗）", ("GET", "/overview"), lambda me: 200, nav_roles)

    # ==================================================================
    # 5. 读接口
    # ==================================================================
    vis_ok = {}
    DASH_INV = {}   # 1.32.4：概览本周业绩，与 /api/v1/team 的 weekStats 对照（同一函数、同一成员口径）
    def dash(me, c):
        code, js = c.api("GET", "/api/v1/dashboard")
        if code == 200:
            DASH_INV[me["col"]] = (js.get("weekStats") or {}).get("invest")
            # 1.32.4 项目组合口径：在管 = 起租 + 租后，推进中 = 立项…签约，已结束不计；阶段分布与三项合计相等
            pf = js.get("portfolio") or {}
            live = [p for p in js.get("projects", []) if p.get("status") != "done"]
            exp_pf = (sum(1 for p in live if p.get("stage") in ("fund", "post")),
                      sum(1 for p in live if p.get("stage") not in ("fund", "post", "reserve", "")),
                      sum(1 for p in live if p.get("stage") in ("reserve", "")))
            got_pf = (pf.get("activeCount"), pf.get("pipelineCount"), pf.get("reserveCount"))
            by_n = sum(int(v.get("count", 0)) for v in (pf.get("byStage") or {}).values())
            record("项目组合 在管=起租+租后、阶段分布=三项合计", ("GET", "/api/v1/dashboard"), me["col"],
                   "ok" if got_pf == exp_pf and by_n == sum(exp_pf) else "实际 %s/%d 期望 %s" % (got_pf, by_n, exp_pf), "ok")
            got_ids = {p["id"] for p in js.get("projects", [])}
            want_ids = {FIX[k]["id"] for k in FIX_VIEW if can_view(me, FIX[k])}
            mine = {FIX[k]["id"] for k in FIX_VIEW}
            vis_ok[me["col"]] = ((got_ids & mine) == want_ids,
                                 sorted(k for k in FIX_VIEW if (FIX[k]["id"] in got_ids) != (FIX[k]["id"] in want_ids)))
            m = js.get("me", {})
            idt = (m.get("id"), m.get("dept3", ""), m.get("dept2", ""))
            exp = (me["id"], me["dept3"], me["dept2"])
            record("身份解析 me=(主岗,dept3,dept2)", ("GET", "/api/v1/dashboard"), me["col"],
                   "ok" if idt == exp else "%s/%s/%s" % idt, "ok", note="期望 %s/%s/%s" % exp)
            got_roles = sorted((r.get("id"), r.get("dept3", ""), r.get("dept2", "")) for r in m.get("roles", []))
            exp_roles = sorted((r["id"], r["dept3"], r["dept2"]) for r in me["roles"])
            record("身份解析 me.roles（兼岗全集）", ("GET", "/api/v1/dashboard"), me["col"],
                   "ok" if got_roles == exp_roles else "差", "ok", note="实际 %s 期望 %s" % (got_roles, exp_roles))
            got_must = (bool(m.get("mustReport")), bool(js.get("mustReport")))
            record("应交口径 me.mustReport（仅客户经理/业务主管）", ("GET", "/api/v1/dashboard"), me["col"],
                   "ok" if got_must == (me["must"], me["must"]) else "%s/%s" % got_must, "ok", note="期望 %s" % me["must"])
            # 1.32.3：显示层并集字段与目标达成率口径（兼岗按各岗位范围并集，不只看主岗）
            a = area(me)
            ga = m.get("area") or {}
            got_area = (m.get("scopeAll"), bool(ga.get("all")), sorted(ga.get("dept2") or []), sorted(ga.get("dept3") or []), bool(ga.get("self")))
            exp_area = (a["widest"], a["all"], a["dept2"], a["dept3"], a["self"])
            record("显示层 me.scopeAll/area（各岗位并集）", ("GET", "/api/v1/dashboard"), me["col"],
                   "ok" if got_area == exp_area else "差", "ok", note="实际 %s 期望 %s" % (got_area, exp_area))
            got_t = sorted((js.get("target") or {}).get("depts") or [])
            record("目标达成率 target.depts（并集、各部一次）", ("GET", "/api/v1/dashboard"), me["col"],
                   "ok" if got_t == target_depts(me) else "差", "ok", note="实际 %s 期望 %s" % (got_t, target_depts(me)))
            # 提交进度：应交 = 可见成员里要写周报的人；名单里不出现不需要汇报的人
            t = js.get("team", {})
            vis_due = {u for u, depts in MEMBERS.items() if u in DUE and can_see_member(me, u, depts)}
            pend = {p.get("uid") for p in t.get("pending", [])}
            bad_pend = sorted(pend & (set(MEMBERS) - DUE))
            ok_total = (t.get("total", 0) >= len(vis_due)) and not bad_pend
            record("提交进度 team.total/pending 只算应交", ("GET", "/api/v1/dashboard"), me["col"],
                   "ok" if ok_total else "total=%s 应≥%d 名单含%s" % (t.get("total"), len(vis_due), ",".join(bad_pend)), "ok")
            # 1.32.2：「按部门看」总差额 = 应交 - 已交（省、部两级不相加）
            g = (js.get("submitGaps") or {}).get("gap")
            want_gap = int(t.get("total", 0)) - int(t.get("submitted", 0))
            record("按部门看 submitGaps.gap = 应交-已交", ("GET", "/api/v1/dashboard"), me["col"],
                   "ok" if g == want_gap else "gap=%s 应=%d" % (g, want_gap), "ok")
            # 1.32.2：全辖视角的本周业绩只加正式提交过的周报（草稿投放不计入）
            if any(r["scope"] == "root" for r in me["roles"]):
                wk = week_key(today())
                # 1.32.5 口径：只算要写周报的人（DUE）的周报，总监等不需要汇报的人交过的历史周报不计入
                due_in = ",".join("'%s'" % u for u in sorted(DUE)) or "''"
                exp_inv = int(sql(f"SELECT COALESCE(SUM(invest_amount),0) FROM oc_msflreport_reports WHERE week_key='{wk}' AND submitted_at>0 AND user_id IN ({due_in})")[0][0])
                got_inv = int((js.get("weekStats") or {}).get("invest", -1))
                record("本周业绩 weekStats.invest 不含草稿、只算要写周报的人", ("GET", "/api/v1/dashboard"), me["col"],
                       "ok" if got_inv == exp_inv else "invest=%d 应=%d" % (got_inv, exp_inv), "ok")
        return code, js
    run("GET /api/v1/dashboard", ("GET", "/api/v1/dashboard"), lambda me: gate(me, True), dash)
    for col, (ok, diff) in vis_ok.items():
        record("dashboard.projects 可见范围（夹具）", ("GET", "/api/v1/dashboard"), col,
               "ok" if ok else "差:" + ",".join(diff), "ok")

    run("GET /api/v1/reports", ("GET", "/api/v1/reports"), lambda me: gate(me, True), lambda me, c: c.api("GET", "/api/v1/reports"))

    team_scope = {}
    TEAM_INV = {}
    LABELS = {}   # 周 → 账号 → uid → (label, status, closed)
    THIS_WEEK = week_key(today())
    def team(me, c, q=""):
        code, js = c.api("GET", "/api/v1/team" + q)
        if code == 200:
            wk = q.split("=", 1)[1] if "=" in q else THIS_WEEK
            # 1.32.2：只认正式提交过的（submitted_at>0）；草稿（含封存 / 过截止）不算有周报
            has = {r[0] for r in sql(f"SELECT user_id FROM oc_msflreport_reports WHERE week_key='{wk}' AND submitted_at>0")}
            drafts = {r[0] for r in sql(f"SELECT user_id FROM oc_msflreport_reports WHERE week_key='{wk}' AND submitted_at=0")}
            rows = js.get("rows", [])
            got = {r["uid"] for r in rows}
            # 1.32.1：名单 = 可见成员里要写周报的人 + 不需要写但这周交过的人（due=false，不计入统计）
            want = {u for u, depts in MEMBERS.items() if can_see_member(me, u, depts) and (u in DUE or u in has)}
            known = got & set(MEMBERS)
            msg = "ok" if known == want else \
                "多:" + ",".join(sorted(known - want)) + " 少:" + ",".join(sorted(want - known))
            bad_due = sorted(r["uid"] for r in rows if r["uid"] in MEMBERS and bool(r.get("due")) != (r["uid"] in DUE))
            if bad_due:
                msg = (msg + " " if msg != "ok" else "") + "due错:" + ",".join(bad_due)
            due_rows = [r for r in rows if r.get("due")]
            if js.get("total") != len(due_rows) or js.get("submitted") != sum(1 for r in due_rows if r.get("submitted")):
                msg = (msg + " " if msg != "ok" else "") + "统计≠应交行"
            # 1.32.2：submitted 只认正式提交；草稿行不算已交，作废草稿（封存 / 过截止）显示「未提交」且不给内容
            bad_sub = sorted(r["uid"] for r in rows if r["uid"] in MEMBERS and bool(r.get("submitted")) != (r["uid"] in has))
            if bad_sub:
                msg = (msg + " " if msg != "ok" else "") + "已交错:" + ",".join(bad_sub)
            bad_draft = []
            for r in rows:
                if r["uid"] not in drafts:
                    continue
                lk = r.get("lock") or {}
                if lk.get("discarded"):
                    if lk.get("label") != "未提交" or r.get("report") is not None:
                        bad_draft.append(r["uid"])
                elif lk.get("status") != "draft" or not str(lk.get("label", "")).startswith("草稿"):
                    bad_draft.append(r["uid"])
            if bad_draft:
                msg = (msg + " " if msg != "ok" else "") + "草稿显示错:" + ",".join(bad_draft)
            # 1.32.3 切周：nav.prev / next（未来周不给）/ isCurrent
            nav = js.get("nav") or {}
            cur = THIS_WEEK
            exp_next = "" if wk >= cur else week_key(datetime.date.fromisocalendar(int(wk[:4]), int(wk[6:]), 1) + datetime.timedelta(days=7))
            exp_prev = week_key(datetime.date.fromisocalendar(int(wk[:4]), int(wk[6:]), 1) - datetime.timedelta(days=7))
            if (nav.get("current"), nav.get("next"), nav.get("prev"), bool(nav.get("isCurrent"))) != (cur, exp_next, exp_prev, wk == cur) \
                    or (js.get("week") or {}).get("key") != wk:
                msg = (msg + " " if msg != "ok" else "") + "nav错"
            # 1.32.3 标签口径：同一份周报，谁看都是同一个标签；截止后已提交 =「已提交」+ closed
            LABELS.setdefault(wk, {})[me["col"]] = {
                r["uid"]: ((r.get("lock") or {}).get("label"), (r.get("lock") or {}).get("status"), bool((r.get("lock") or {}).get("closed")))
                for r in rows}
            bad_closed = sorted(r["uid"] for r in rows if r.get("submitted") and wk < cur
                                and int(((r.get("lock") or {}).get("state")) or 0) == 0
                                and ((r.get("lock") or {}).get("label") != "已提交" or not (r.get("lock") or {}).get("closed")))
            if bad_closed:
                msg = (msg + " " if msg != "ok" else "") + "截止后标签错:" + ",".join(bad_closed)
            # 1.32.4：该周业绩由后端给（weekStats），= 已交行的投放之和
            # 1.33.0：只加要写周报的行（due）；总监等交过的历史周报照常列出，但不计入合计（1.32.5 口径）
            ws = (js.get("weekStats") or {}).get("invest")
            exp_ws = sum(int((r.get("report") or {}).get("investAmount") or 0) for r in rows if r.get("submitted") and r.get("due"))
            if ws != exp_ws:
                msg = (msg + " " if msg != "ok" else "") + "weekStats错:%s≠%d" % (ws, exp_ws)
            if wk == THIS_WEEK:
                TEAM_INV[me["col"]] = ws
            team_scope[me["col"]] = msg
        return code, js
    run("GET /api/v1/team", ("GET", "/api/v1/team"), lambda me: gate(me, me["team"]), team)
    for col, v in team_scope.items():
        record("team.rows 成员可见范围", ("GET", "/api/v1/team"), col, v, "ok")
    for col, v in TEAM_INV.items():
        record("本周投放：团队周报 = 概览（同一函数）", ("GET", "/api/v1/team"), col,
               "ok" if v == DASH_INV.get(col) else "team %s ≠ dashboard %s" % (v, DASH_INV.get(col)), "ok")
    # 本周有周报时 /api/v1/team 可能出错，另取一个没有任何周报的周单独核对权限与成员范围
    team_scope.clear()
    run("GET /api/v1/team?weekKey=2019-W01（无周报的周）", ("GET", "/api/v1/team"), lambda me: gate(me, me["team"]),
        lambda me, c: team(me, c, "?weekKey=2019-W01"))
    for col, v in team_scope.items():
        record("team.rows 成员可见范围（2019-W01）", ("GET", "/api/v1/team"), col, v, "ok")
    # 1.32.2：上周（有被封存的作废草稿样本 am_cross）单独核对已交口径与「未提交」显示
    team_scope.clear()
    LAST_WEEK = week_key(today() - datetime.timedelta(days=7))
    run("GET /api/v1/team?weekKey=上周（作废草稿）", ("GET", "/api/v1/team"), lambda me: gate(me, me["team"]),
        lambda me, c: team(me, c, "?weekKey=" + LAST_WEEK))
    for col, v in team_scope.items():
        record("team.rows 已交口径（上周，含封存草稿）", ("GET", "/api/v1/team"), col, v, "ok")
    # 1.32.3：同一份周报，不同视角（总经理 / 主管 / 兼岗账号…）看到的标签一致（以 gm 为基准）
    for wk, by in LABELS.items():
        base = by.get("gm", {})
        for col, rows_ in by.items():
            diff = sorted(u for u, v in rows_.items() if u in base and base[u] != v)
            record(f"周报标签各视角一致（{'本周' if wk == THIS_WEEK else wk}，以 gm 为准）", ("GET", "/api/v1/team"), col,
                   "ok" if not diff else "差:" + ",".join(diff), "ok")
    # 1.32.3 切周：未来周 / 非法周次 400
    NEXT_WEEK = week_key(today() + datetime.timedelta(days=7))
    def team_err(q, err):
        def call(me, c):
            code, js = c.api("GET", "/api/v1/team?weekKey=" + q)
            if code == 400 and not (isinstance(js, dict) and js.get("error") == err):
                return 499, js
            return code, js
        return call
    run(f"GET /api/v1/team?weekKey={NEXT_WEEK}（未来周 → 400 future-week）", ("GET", "/api/v1/team"),
        lambda me: gate(me, me["team"], yes=400), team_err(NEXT_WEEK, "future-week"))
    run("GET /api/v1/team?weekKey=2026W1（非法 → 400 bad-week）", ("GET", "/api/v1/team"),
        lambda me: gate(me, me["team"], yes=400), team_err("2026W1", "bad-week"))

    run("GET /api/v1/org", ("GET", "/api/v1/org"), lambda me: gate(me, True), lambda me, c: c.api("GET", "/api/v1/org"))
    run("GET /api/v1/members", ("GET", "/api/v1/members"), lambda me: gate(me, True), lambda me, c: c.api("GET", "/api/v1/members"))
    run("GET /api/v1/projects/deleted", ("GET", "/api/v1/projects/deleted"), lambda me: gate(me, me["manage"]),
        lambda me, c: c.api("GET", "/api/v1/projects/deleted"))

    for k in FIX_VIEW:
        f = FIX[k]
        run(f"GET /api/v1/project/{{id}} [{k}]", ("GET", "/api/v1/project/{id}"), lambda me, f=f: gate(me, can_view(me, f)),
            lambda me, c, f=f: c.api("GET", f"/api/v1/project/{f['id']}"))
        run(f"GET /api/v1/project/{{id}}/audit [{k}]", ("GET", "/api/v1/project/{id}/audit"),
            lambda me, f=f: gate(me, can_view(me, f) or me["manage"]),
            lambda me, c, f=f: c.api("GET", f"/api/v1/project/{f['id']}/audit"))
        run(f"GET /api/v1/project/{{id}}/mentions [{k}]", ("GET", "/api/v1/project/{id}/mentions"),
            lambda me, f=f: gate(me, can_view(me, f) or me["manage"]),
            lambda me, c, f=f: c.api("GET", f"/api/v1/project/{f['id']}/mentions"))

    # 配置接口不看成员池（SettingsController::canConfigure 只看岗位）
    run("GET /api/v1/settings", ("GET", "/api/v1/settings"), lambda me: 200 if me["configure"] else 403,
        lambda me, c: c.api("GET", "/api/v1/settings"))
    run("GET /api/v1/roster", ("GET", "/api/v1/roster"), lambda me: 200 if me["configure"] else 403,
        lambda me, c: c.api("GET", "/api/v1/roster"))

    # ==================================================================
    # 6. 周报
    # ==================================================================
    # 1.32.1：只有客户经理、业务主管能写自己的周报，其余岗位（含系统管理员）403 no-report-duty
    must = lambda me: me["must"]
    rep = {"weekKey": OLD_WEEK, "doneText": "permcheck", "mood": "正常"}
    run(f"POST /api/v1/report 新建历史周 {OLD_WEEK}", ("POST", "/api/v1/report"), lambda me: gate(me, must(me)),
        lambda me, c: c.api("POST", "/api/v1/report", rep))
    run(f"POST /api/v1/report 改已截止的 {OLD_WEEK}（仅 manage 可改）", ("POST", "/api/v1/report"),
        lambda me: gate(me, must(me) and me["manage"]),
        lambda me, c: c.api("POST", "/api/v1/report", dict(rep, doneText="permcheck-2")))
    run(f"POST /api/v1/report 未来周 {FUTURE_WEEK}", ("POST", "/api/v1/report"),
        lambda me: 400 if me["staff"] and must(me) else 403,
        lambda me, c: c.api("POST", "/api/v1/report", dict(rep, weekKey=FUTURE_WEEK)))
    run("POST /api/v1/report weekKey 非法", ("POST", "/api/v1/report"),
        lambda me: 400 if me["staff"] and must(me) else 403,
        lambda me, c: c.api("POST", "/api/v1/report", dict(rep, weekKey="2026W1")))
    def no_duty_code(me, c):
        code, js = c.api("POST", "/api/v1/report", dict(rep, weekKey=FUTURE_WEEK))
        if code == 403 and me["staff"] and not must(me):
            return (403 if isinstance(js, dict) and js.get("error") == "no-report-duty" else 499), js
        return code, js
    run("POST /api/v1/report 不需要汇报的岗位 → error=no-report-duty", ("POST", "/api/v1/report"),
        lambda me: (403 if not must(me) else 400) if me["staff"] else 403, no_duty_code)
    # pc_am 的历史周报作为退回 / 封存的对象
    C_pc = Client("pc_am")
    C_pc.must("POST", "/api/v1/report", dict(rep, weekKey=OLD_WEEK))
    reset_lock = lambda me, code, js: sql(f"UPDATE oc_msflreport_reports SET lock_state=0 WHERE user_id='pc_am' AND week_key='{OLD_WEEK}'")
    for action in ("return", "lock"):
        run(f"POST /api/v1/report/{action}（pc_am 的 {OLD_WEEK}）", ("POST", f"/api/v1/report/{action}"),
            lambda me: gate(me, me["manage"]),
            lambda me, c, a=action: c.api("POST", f"/api/v1/report/{a}", {"uid": "pc_am", "weekKey": OLD_WEEK}), after=reset_lock)

    # ==================================================================
    # 7. 项目
    # ==================================================================
    created = {}
    def create_case(dept):
        def want(me):
            if not me["staff"]:
                return 403
            if not can_save_dept(me, dept) and not has_self(me):
                return 400          # dept-required：总监 / 主管只能建在自己管辖的部门（有客户经理岗的会被收回本人部门）
            return 200 if me["create"] else 403
        def call(me, c):
            code, js = c.api("POST", "/api/v1/project", {"name": f"{TAG}new-{me['col']}-{dept or 'none'}", "deptId": dept,
                                                      "stage": "reserve", "clientName": "巡检"})
            if code == 200:
                created[(me["col"], dept)] = js["project"]["deptId"]
            return code, js
        run(f"POST /api/v1/project 新建 deptId={dept or '（空）'}", ("POST", "/api/v1/project"), want, call)
    create_case("hb1")
    create_case("")
    # 新建落到的部门：能放就按传入；放不了且有客户经理岗 → 本人岗位的三级部门；没传 → 主岗部门，再退到本人岗位部门
    for (col, dept), got in created.items():
        me = ME[col]
        want_dept = dept
        if not can_save_dept(me, want_dept) and has_self(me):
            want_dept = self_dept(me)
        if want_dept == "":
            want_dept = me["dept3"] or self_dept(me)
        record(f"新建项目落到的部门 deptId={dept or '（空）'}", ("POST", "/api/v1/project"), col, got or "（空）", want_dept or "（空）")

    for k in FIX_VIEW:
        f = FIX[k]
        def edit(me, c, f=f, k=k):
            r = c.api("POST", "/api/v1/project", {"id": f["id"], "name": f["name"], "deptId": f["dept"], "stage": "reserve",
                                               "clientName": "巡检客户", "status": "active"})
            restore_project(k)
            return r
        run(f"POST /api/v1/project 编辑 [{k}]", ("POST", "/api/v1/project"), lambda me, f=f: gate(me, can_edit(me, f)), edit, soft=True)
        def stage(me, c, f=f, k=k):
            r = c.api("POST", f"/api/v1/project/{f['id']}/stage", {"stage": "initiate"})
            restore_project(k)
            return r
        run(f"POST /api/v1/project/{{id}}/stage [{k}]", ("POST", "/api/v1/project/{id}/stage"),
            lambda me, f=f: gate(me, can_edit(me, f)), stage)
        def delete(me, c, f=f, k=k):
            r = c.api("DELETE", f"/api/v1/project/{f['id']}")
            restore_project(k)
            return r
        run(f"DELETE /api/v1/project/{{id}} [{k}]", ("DELETE", "/api/v1/project/{id}"),
            lambda me, f=f: gate(me, can_delete(me, f)), delete)

    fd = FIX["deleted"]
    def restore(me, c):
        r = c.api("POST", f"/api/v1/project/{fd['id']}/restore")
        sql(f"UPDATE oc_msflreport_projects SET deleted_at=UNIX_TIMESTAMP(), deleted_by='gm' WHERE id={fd['id']}")
        return r
    run("POST /api/v1/project/{id}/restore [deleted]", ("POST", "/api/v1/project/{id}/restore"), lambda me: gate(me, me["manage"]), restore)

    # ==================================================================
    # 8. 任务
    # ==================================================================
    for k in FIX_VIEW:
        f = FIX[k]
        run(f"POST /api/v1/task 新建 [{k}]", ("POST", "/api/v1/task"), lambda me, f=f: gate(me, can_edit(me, f)),
            lambda me, c, f=f: c.api("POST", "/api/v1/task", {"projectId": f["id"], "title": f"{TAG}t-{me['col']}"}))

    # 1.31.7 起的任务规则：被指派人须在成员池且能看到项目；没有编辑权的被指派人只能用 /status 改状态，
    # saveTask 一律 403。夹具：总经理建在湖北一部的项目，指派给渠道经理 chn（全辖可见、只改自己的 → 看得到改不了）
    fg = FIX["hb1-gm"]
    T_TITLE = f"{TAG}assigned-to-chn"
    tid = new_task_sql(fg["id"], T_TITLE, "chn")
    def reset_task(*_):
        sql(f"UPDATE oc_msflreport_tasks SET title='{T_TITLE}', description='', assignee_id='chn', status='todo', "
            f"priority=1, due_date=NULL WHERE id={tid}")
    base = {"id": tid, "title": T_TITLE, "description": "", "assigneeId": "chn", "priority": 1, "dueDate": "", "status": "todo"}
    is_assignee = lambda me: me["uid"] == "chn"
    run("POST /api/v1/task/{id}/status（指派给 chn，被指派人可以）", ("POST", "/api/v1/task/{id}/status"),
        lambda me: gate(me, can_edit(me, fg) or is_assignee(me)),
        lambda me, c: c.api("POST", f"/api/v1/task/{tid}/status", {"status": "doing"}), after=reset_task)
    run("POST /api/v1/task 编辑：只改状态（被指派人应走 /status，saveTask 403）", ("POST", "/api/v1/task"),
        lambda me: gate(me, can_edit(me, fg)),
        lambda me, c: c.api("POST", "/api/v1/task", dict(base, status="doing")), after=reset_task)
    run("POST /api/v1/task 编辑：改标题（被指派人应 403）", ("POST", "/api/v1/task"),
        lambda me: gate(me, can_edit(me, fg)),
        lambda me, c: c.api("POST", "/api/v1/task", dict(base, title=T_TITLE + "-x")), after=reset_task)
    run("POST /api/v1/task 编辑：转派给 sup_hb1（被指派人应 403）", ("POST", "/api/v1/task"),
        lambda me: gate(me, can_edit(me, fg)),
        lambda me, c: c.api("POST", "/api/v1/task", dict(base, assigneeId="sup_hb1")), after=reset_task)
    run("POST /api/v1/task 编辑：转派给看不到项目的 pc_am（应 400 bad-assignee）", ("POST", "/api/v1/task"),
        lambda me: gate(me, can_edit(me, fg), yes=400),
        lambda me, c: c.api("POST", "/api/v1/task", dict(base, assigneeId="pc_am")), after=reset_task)
    def del_task(me, c):
        t = new_task_sql(fg["id"], f"{TAG}del-{me['col']}", "am")
        r = c.api("DELETE", f"/api/v1/task/{t}")
        sql(f"DELETE FROM oc_msflreport_tasks WHERE id={t}")
        return r
    run("DELETE /api/v1/task/{id}（指派给 am）", ("DELETE", "/api/v1/task/{id}"), lambda me: gate(me, can_edit(me, fg)), del_task)

    # ==================================================================
    # 9. 配置与人员归属
    # ==================================================================
    cfg = gm.must("GET", "/api/v1/settings")["config"]
    run("POST /api/v1/settings（原样保存）", ("POST", "/api/v1/settings"), lambda me: 200 if me["configure"] else 403,
        lambda me, c: c.api("POST", "/api/v1/settings", cfg), after=lambda *a: restore_cfg())
    run("POST /api/v1/settings/reset（随即写回）", ("POST", "/api/v1/settings/reset"), lambda me: 200 if me["configure"] else 403,
        lambda me, c: c.api("POST", "/api/v1/settings/reset"), after=lambda *a: restore_cfg())
    def assign(me, c):
        code, js = c.api("POST", "/api/v1/member/assign", {"uids": ["pc_am"], "dept": "hb1"})
        if code == 200 and not js.get("ok"):
            return 299, {"error": "ok=false " + str((js.get("results") or [{}])[0].get("error", ""))}
        return code, js
    run("POST /api/v1/member/assign pc_am→湖北一部（原样，只调部门）", ("POST", "/api/v1/member/assign"),
        lambda me: 200 if me["configure"] else 403, assign)
    run("POST /api/v1/member/assign 带 roleId（1.32 起 400 role-moved）", ("POST", "/api/v1/member/assign"),
        lambda me: 400 if me["configure"] else 403,
        lambda me, c: c.api("POST", "/api/v1/member/assign", {"uids": ["pc_am"], "roleId": "supervisor", "dept": "hb1"}))
    run("GET /api/v1/settings/health（体检）", ("GET", "/api/v1/settings/health"), lambda me: 200 if me["configure"] else 403,
        lambda me, c: c.api("GET", "/api/v1/settings/health"))

    # 岗位增删：只有系统管理员（NC admin）；总经理等 configure 岗位也 403
    def role_rows_sql():
        return sql(f"SELECT id FROM oc_msfl_roles WHERE uid='pc_am' AND role_id='am' AND dept='{ROLE_PROBE}'")
    def drop_probe(*_):
        for (rid,) in role_rows_sql():
            sql(f"DELETE FROM oc_msflreport_audit WHERE entity='role' AND entity_id={int(rid)};"
                f"DELETE FROM oc_msfl_roles WHERE id={int(rid)};")
    def add_role(me, c):
        drop_probe()
        return c.api("POST", "/api/v1/member/role", {"uid": "pc_am", "roleId": "am", "dept": ROLE_PROBE})
    run(f"POST /api/v1/member/role pc_am+客户经理·{ROLE_PROBE}（仅系统管理员）", ("POST", "/api/v1/member/role"),
        lambda me: 200 if is_sys(me) else 403, add_role, after=drop_probe)
    run("POST /api/v1/member/role 范围不合规（主管·省）", ("POST", "/api/v1/member/role"),
        lambda me: 400 if is_sys(me) else 403,
        lambda me, c: c.api("POST", "/api/v1/member/role", {"uid": "pc_am", "roleId": "supervisor", "dept": "hb"}), after=drop_probe)
    def del_role(me, c):
        drop_probe()
        sql(f"INSERT INTO oc_msfl_roles (uid, role_id, dept, created_by, created_at) VALUES ('pc_am','am','{ROLE_PROBE}','permcheck',UNIX_TIMESTAMP())")
        rid = int(role_rows_sql()[0][0])
        return c.api("DELETE", f"/api/v1/member/role/{rid}")
    run(f"DELETE /api/v1/member/role/{{id}}（pc_am 的 客户经理·{ROLE_PROBE}，仅系统管理员）", ("DELETE", "/api/v1/member/role/{id}"),
        lambda me: 200 if is_sys(me) else 403, del_role, after=drop_probe)
finally:
    cleanup()

# ======================================================================
# 10. 输出
# ======================================================================
cases = []
for r in RESULTS:
    if r["case"] not in cases:
        cases.append(r["case"])
cell = {(r["case"], r["col"]): r for r in RESULTS}
def w(s):
    return sum(2 if ord(ch) > 0x2E80 else 1 for ch in s)
W0 = max(w(c) for c in cases) + 2
CW = 9
print("\n用例" + " " * (W0 - 4) + "".join(f"{c:>{CW}}" for c in COLS))
for case in cases:
    line = case + " " * (W0 - w(case))
    for col in COLS:
        r = cell.get((case, col))
        if r is None:
            s = "·"
        elif r["ok"]:
            s = str(r["got"]) if not r["soft"] else f"{r['got']}~"
        else:
            s = f"{r['got']}✗{r['want']}"
        s = s if w(s) <= CW - 1 else s[:CW - 2] + "…"
        line += " " * (CW - w(s)) + s
    print(line)

bad = [r for r in RESULTS if not r["ok"]]
known = [r for r in bad if r["case"] in KNOWN]
unknown = [r for r in bad if r["case"] not in KNOWN]
soft = [r for r in RESULTS if r["soft"]]
print(f"\n共 {len(RESULTS)} 格：符合 {len(RESULTS) - len(bad)}（其中「拒绝但码为 400」{len(soft)}），"
      f"不符 {len(bad)}（已知 {len(known)}，新发现 {len(unknown)}）")
print("格式：实际✗期望；~ = 期望 403、实际 400 dept-required（拒绝，码不同）；· = 不适用")

missing = [rt for rt in routes if rt not in COVER]
print(f"路由覆盖：{len(routes) - len(missing)}/{len(routes)}" + ("；未覆盖：" + ", ".join(f"{v} {u}" for v, u in missing) if missing else ""))

def dump(title, rows):
    if not rows:
        return
    print(f"\n{title}")
    for r in rows:
        extra = f"（{r['note']}）" if r["note"] else ""
        print(f"  - {r['case']} [{r['col']}={ME[r['col']]['uid']}] 实际 {r['got']}，期望 {r['want']}{extra}")
dump("已知不符（按「应该」写的期望，main 上预期不符）：", known)
for c, why in KNOWN.items():
    if any(r["case"] == c for r in known):
        print(f"    · {c}：{why}")
dump("新发现的不符：", unknown)
dump("拒绝但码不同（期望 403，实际 400 dept-required；未计入不符）：", soft)

out = os.path.join(os.environ["STAGING_DIR"], "permcheck-last.json")
with open(out, "w", encoding="utf-8") as fh:
    json.dump(dict(at=datetime.datetime.now().isoformat(timespec="seconds"), app_dir=os.environ.get("APP_DIR"),
                   results=RESULTS, known=KNOWN), fh, ensure_ascii=False, indent=1)
print(f"\n明细 JSON：{out}")
sys.exit(1 if unknown else 0)
PY
