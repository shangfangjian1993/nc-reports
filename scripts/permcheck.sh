#!/usr/bin/env bash
# 接口级权限巡检（1.31 线）：对 reports/appinfo/routes.php 的每条路由，用每个岗位账号各打一遍，
# 与「从 Role::CATALOG + Policy 推导出的期望表」逐格比对，输出 符合 / 不符 统计和不符明细。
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
# - /api/settings 保存与 /api/settings/reset 真的会打：开始前快照 org_config(+_at)，每次后、结束时原样写回。
# - /api/member/assign 只对 pc_am 做「原样归属」的无操作调整。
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
OLD_WEEK = "2020-W10"
FUTURE_WEEK = week_key(today() + datetime.timedelta(days=14))

# ======================================================================
# 1. 期望模型：Role::CATALOG + Policy 的镜像
# ======================================================================
CATALOG = {  # reports/lib/Service/Role.php CATALOG（can 字段）
    "sysadmin":   dict(scope="root",  team=True,  create=False, edit="none",  delete=False, configure=True,  manage=True),
    "gm":         dict(scope="root",  team=True,  create=True,  edit="all",   delete=True,  configure=True,  manage=True),
    "gm_assist":  dict(scope="root",  team=True,  create=True,  edit="all",   delete=True,  configure=True,  manage=True),
    "ops":        dict(scope="root",  team=True,  create=True,  edit="all",   delete=False, configure=False, manage=False),
    "channel":    dict(scope="root",  team=True,  create=True,  edit="own",   delete=False, configure=False, manage=False),
    "director":   dict(scope="dept2", team=True,  create=True,  edit="dept2", delete=True,  configure=False, manage=False),
    "supervisor": dict(scope="dept3", team=True,  create=True,  edit="dept3", delete=True,  configure=False, manage=False),
    "am":         dict(scope="self",  team=False, create=True,  edit="own",   delete=True,  configure=False, manage=False),
    "none":       dict(scope="none",  team=False, create=False, edit="none",  delete=False, configure=False, manage=False),
}
L2 = {"hb1": "hb", "hb2": "hb", "hb3": "hb", "he1": "he", "he2": "he", "hu1": "hu", "hu2": "hu", "jx1": "jx", "jx2": "jx"}

# 巡检账号：列名, uid, 岗位, dept3, dept2, isStaff（能进应用）。组 → 岗位的推导见 staging-seed.sh。
ACCOUNTS = [
    ("admin",   "admin",     "sysadmin",   "",    "",   True),   # NC 管理员 = 系统管理员
    ("gm",      "gm",        "gm",         "",    "",   True),
    ("gma",     "gma",       "gm_assist",  "",    "",   True),
    ("ops",     "ops",       "ops",        "",    "",   True),
    ("chn",     "chn",       "channel",    "",    "",   True),
    ("dirHB",   "dir_hb",    "director",   "",    "hb", True),   # 区域总监-湖北业务部（组合组）
    ("dirHN",   "dir_hn",    "director",   "",    "he", True),   # 区域总监 + 河南业务部
    ("sup1",    "sup_hb1",   "supervisor", "hb1", "hb", True),   # 业务主管-湖北一部 + 湖北一部
    ("sup3",    "sup_hb3",   "supervisor", "hb3", "hb", True),   # 只有 业务主管-湖北三部
    ("am",      "am",        "am",         "hb1", "hb", True),
    ("amX",     "am_cross",  "am",         "he2", "he", True),   # 客户经理-河南二部 + 湖北二部 → 河南二部
    ("am0",     "am_nodept", "am",         "",    "",   True),   # 未归部门（且在 managers 组：不提权）
    ("cm",      "cm",        "am",         "",    "",   False),  # 信审排除组：组上看是「客户经理·未分配」，但进不了应用
    ("out",     "outsider",  "none",       "",    "",   False),  # 不在成员池
]
COLS = [a[0] for a in ACCOUNTS]
ME = {}
for col, uid, role, d3, d2, staff in ACCOUNTS:
    ME[col] = dict(CATALOG[role], id=role, uid=uid, dept3=d3, dept2=d2, staff=staff, col=col)

# 业务人员名单（成员池 staff 里、非信审、非管理员）的期望岗位 / 部门；sup_dual 两个组合组只取其一，不比对
MEMBERS = {
    "gm": ("gm", "", ""), "gma": ("gm_assist", "", ""), "ops": ("ops", "", ""), "chn": ("channel", "", ""),
    "dir_hb": ("director", "", "hb"), "dir_hn": ("director", "", "he"),
    "sup_hb1": ("supervisor", "hb1", "hb"), "sup_hb3": ("supervisor", "hb3", "hb"), "sup_jx1": ("supervisor", "jx1", "jx"),
    "am": ("am", "hb1", "hb"), "am_hb2": ("am", "hb2", "hb"), "am_hn1": ("am", "he1", "he"), "am_hun1": ("am", "hu1", "hu"),
    "am_cross": ("am", "he2", "he"), "am_nodept": ("am", "", ""), "pc_am": ("am", "hb1", "hb"),
}
FUZZY_MEMBERS = {"sup_dual"}

# ---- Policy 镜像 -------------------------------------------------------
def in_scope(me, dept):
    if dept == "":
        return False
    if me["scope"] == "root":
        return True
    if me["scope"] == "dept2":
        return L2.get(dept) == me["dept2"]
    if me["scope"] == "dept3":
        return dept == me["dept3"]
    return False

def can_view(me, p):
    s = me["scope"]
    if s == "root":
        return True
    if s == "self":
        return p["owner"] == me["uid"]
    if p["dept"] == "":
        return False
    if s == "dept3":
        return p["dept"] == me["dept3"]
    if s == "dept2":
        return L2.get(p["dept"]) == me["dept2"]
    return False

def can_edit(me, p):
    e = me["edit"]
    if e == "all":
        return True
    if e == "own":
        return p["owner"] == me["uid"]
    if e in ("dept2", "dept3"):
        return in_scope(me, p["dept"])
    return False

def can_delete(me, p):
    return me["delete"] and can_edit(me, p)

def can_save_dept(me, dept):
    s = me["scope"]
    if s == "root":
        return True
    if s == "self":
        return dept == "" or dept == me["dept3"]
    if s in ("dept2", "dept3"):
        return dept != "" and in_scope(me, dept)
    return False

def can_see_member(me, m):
    s = me["scope"]
    if s == "root":
        return True
    if s == "dept2":
        return m[2] != "" and m[2] == me["dept2"]
    if s == "dept3":
        return m[1] != "" and m[1] == me["dept3"]
    if s == "self":
        return m[3] == me["uid"]
    return False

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
    restore_cfg()

cleanup()   # 上次异常退出的残留

FIX = {}   # 名称 → dict(id, owner, dept, stage)
def fixture(key, owner_col, dept):
    c = C[owner_col]
    p = c.must("POST", "/api/project", {"name": f"{TAG}{key}", "clientName": "巡检客户", "bizType": "direct",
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

    # ==================================================================
    # 5. 读接口
    # ==================================================================
    vis_ok = {}
    def dash(me, c):
        code, js = c.api("GET", "/api/dashboard")
        if code == 200:
            got_ids = {p["id"] for p in js.get("projects", [])}
            want_ids = {FIX[k]["id"] for k in FIX_VIEW if can_view(me, FIX[k])}
            mine = {FIX[k]["id"] for k in FIX_VIEW}
            vis_ok[me["col"]] = ((got_ids & mine) == want_ids,
                                 sorted(k for k in FIX_VIEW if (FIX[k]["id"] in got_ids) != (FIX[k]["id"] in want_ids)))
            m = js.get("me", {})
            idt = (m.get("id"), m.get("dept3", ""), m.get("dept2", ""))
            exp = (me["id"], me["dept3"], me["dept2"])
            record("身份解析 me=(岗位,dept3,dept2)", ("GET", "/api/dashboard"), me["col"],
                   "ok" if idt == exp else "%s/%s/%s" % idt, "ok", note="期望 %s/%s/%s" % exp)
        return code, js
    run("GET /api/dashboard", ("GET", "/api/dashboard"), lambda me: gate(me, True), dash)
    for col, (ok, diff) in vis_ok.items():
        record("dashboard.projects 可见范围（夹具）", ("GET", "/api/dashboard"), col,
               "ok" if ok else "差:" + ",".join(diff), "ok")

    run("GET /api/reports", ("GET", "/api/reports"), lambda me: gate(me, True), lambda me, c: c.api("GET", "/api/reports"))

    team_scope = {}
    def team(me, c, q=""):
        code, js = c.api("GET", "/api/team" + q)
        if code == 200:
            got = {r["uid"] for r in js.get("rows", [])} - FUZZY_MEMBERS
            want = {u for u, m in MEMBERS.items() if can_see_member(me, (m[0], m[1], m[2], u))}
            known = got & set(MEMBERS)
            team_scope[me["col"]] = "ok" if known == want else \
                "多:" + ",".join(sorted(known - want)) + " 少:" + ",".join(sorted(want - known))
        return code, js
    run("GET /api/team", ("GET", "/api/team"), lambda me: gate(me, me["team"]), team)
    for col, v in team_scope.items():
        record("team.rows 成员可见范围", ("GET", "/api/team"), col, v, "ok")
    # 本周有周报时 /api/team 可能出错，另取一个没有任何周报的周单独核对权限与成员范围
    team_scope.clear()
    run("GET /api/team?weekKey=2019-W01（无周报的周）", ("GET", "/api/team"), lambda me: gate(me, me["team"]),
        lambda me, c: team(me, c, "?weekKey=2019-W01"))
    for col, v in team_scope.items():
        record("team.rows 成员可见范围（2019-W01）", ("GET", "/api/team"), col, v, "ok")

    run("GET /api/org", ("GET", "/api/org"), lambda me: gate(me, True), lambda me, c: c.api("GET", "/api/org"))
    run("GET /api/members", ("GET", "/api/members"), lambda me: gate(me, True), lambda me, c: c.api("GET", "/api/members"))
    run("GET /api/projects/deleted", ("GET", "/api/projects/deleted"), lambda me: gate(me, me["manage"]),
        lambda me, c: c.api("GET", "/api/projects/deleted"))

    for k in FIX_VIEW:
        f = FIX[k]
        run(f"GET /api/project/{{id}} [{k}]", ("GET", "/api/project/{id}"), lambda me, f=f: gate(me, can_view(me, f)),
            lambda me, c, f=f: c.api("GET", f"/api/project/{f['id']}"))
        run(f"GET /api/project/{{id}}/audit [{k}]", ("GET", "/api/project/{id}/audit"),
            lambda me, f=f: gate(me, can_view(me, f) or me["manage"]),
            lambda me, c, f=f: c.api("GET", f"/api/project/{f['id']}/audit"))
        run(f"GET /api/project/{{id}}/mentions [{k}]", ("GET", "/api/project/{id}/mentions"),
            lambda me, f=f: gate(me, can_view(me, f) or me["manage"]),
            lambda me, c, f=f: c.api("GET", f"/api/project/{f['id']}/mentions"))

    # 配置接口不看成员池（SettingsController::canConfigure 只看岗位）
    run("GET /api/settings", ("GET", "/api/settings"), lambda me: 200 if me["configure"] else 403,
        lambda me, c: c.api("GET", "/api/settings"))
    run("GET /api/roster", ("GET", "/api/roster"), lambda me: 200 if me["configure"] else 403,
        lambda me, c: c.api("GET", "/api/roster"))

    # ==================================================================
    # 6. 周报
    # ==================================================================
    not_sys = lambda me: me["id"] != "sysadmin"
    rep = {"weekKey": OLD_WEEK, "doneText": "permcheck", "mood": "正常"}
    run(f"POST /api/report 新建历史周 {OLD_WEEK}", ("POST", "/api/report"), lambda me: gate(me, not_sys(me)),
        lambda me, c: c.api("POST", "/api/report", rep))
    run(f"POST /api/report 改已截止的 {OLD_WEEK}（仅 manage 可改）", ("POST", "/api/report"),
        lambda me: gate(me, not_sys(me) and me["manage"]),
        lambda me, c: c.api("POST", "/api/report", dict(rep, doneText="permcheck-2")))
    run(f"POST /api/report 未来周 {FUTURE_WEEK}", ("POST", "/api/report"),
        lambda me: 400 if me["staff"] and not_sys(me) else 403,
        lambda me, c: c.api("POST", "/api/report", dict(rep, weekKey=FUTURE_WEEK)))
    run("POST /api/report weekKey 非法", ("POST", "/api/report"),
        lambda me: 400 if me["staff"] and not_sys(me) else 403,
        lambda me, c: c.api("POST", "/api/report", dict(rep, weekKey="2026W1")))
    # pc_am 的历史周报作为退回 / 封存的对象
    C_pc = Client("pc_am")
    C_pc.must("POST", "/api/report", dict(rep, weekKey=OLD_WEEK))
    reset_lock = lambda me, code, js: sql(f"UPDATE oc_msflreport_reports SET lock_state=0 WHERE user_id='pc_am' AND week_key='{OLD_WEEK}'")
    for action in ("return", "lock"):
        run(f"POST /api/report/{action}（pc_am 的 {OLD_WEEK}）", ("POST", f"/api/report/{action}"),
            lambda me: gate(me, me["manage"]),
            lambda me, c, a=action: c.api("POST", f"/api/report/{a}", {"uid": "pc_am", "weekKey": OLD_WEEK}), after=reset_lock)

    # ==================================================================
    # 7. 项目
    # ==================================================================
    created = {}
    def create_case(dept):
        def want(me):
            if not me["staff"]:
                return 403
            if not can_save_dept(me, dept) and me["scope"] != "self":
                return 400          # dept-required：总监 / 主管只能建在自己管辖的部门
            return 200 if me["create"] else 403
        def call(me, c):
            code, js = c.api("POST", "/api/project", {"name": f"{TAG}new-{me['col']}-{dept or 'none'}", "deptId": dept,
                                                      "stage": "reserve", "clientName": "巡检"})
            if code == 200:
                created[(me["col"], dept)] = js["project"]["deptId"]
            return code, js
        run(f"POST /api/project 新建 deptId={dept or '（空）'}", ("POST", "/api/project"), want, call)
    create_case("hb1")
    create_case("")
    # 新建落到的部门：root 按传入（空则空）；客户经理一律落本人三级部门
    for (col, dept), got in created.items():
        me = ME[col]
        want_dept = me["dept3"] if me["scope"] == "self" else (dept if dept else me["dept3"])
        record(f"新建项目落到的部门 deptId={dept or '（空）'}", ("POST", "/api/project"), col, got or "（空）", want_dept or "（空）")

    for k in FIX_VIEW:
        f = FIX[k]
        def edit(me, c, f=f, k=k):
            r = c.api("POST", "/api/project", {"id": f["id"], "name": f["name"], "deptId": f["dept"], "stage": "reserve",
                                               "clientName": "巡检客户", "status": "active"})
            restore_project(k)
            return r
        run(f"POST /api/project 编辑 [{k}]", ("POST", "/api/project"), lambda me, f=f: gate(me, can_edit(me, f)), edit, soft=True)
        def stage(me, c, f=f, k=k):
            r = c.api("POST", f"/api/project/{f['id']}/stage", {"stage": "initiate"})
            restore_project(k)
            return r
        run(f"POST /api/project/{{id}}/stage [{k}]", ("POST", "/api/project/{id}/stage"),
            lambda me, f=f: gate(me, can_edit(me, f)), stage)
        def delete(me, c, f=f, k=k):
            r = c.api("DELETE", f"/api/project/{f['id']}")
            restore_project(k)
            return r
        run(f"DELETE /api/project/{{id}} [{k}]", ("DELETE", "/api/project/{id}"),
            lambda me, f=f: gate(me, can_delete(me, f)), delete)

    fd = FIX["deleted"]
    def restore(me, c):
        r = c.api("POST", f"/api/project/{fd['id']}/restore")
        sql(f"UPDATE oc_msflreport_projects SET deleted_at=UNIX_TIMESTAMP(), deleted_by='gm' WHERE id={fd['id']}")
        return r
    run("POST /api/project/{id}/restore [deleted]", ("POST", "/api/project/{id}/restore"), lambda me: gate(me, me["manage"]), restore)

    # ==================================================================
    # 8. 任务
    # ==================================================================
    for k in FIX_VIEW:
        f = FIX[k]
        run(f"POST /api/task 新建 [{k}]", ("POST", "/api/task"), lambda me, f=f: gate(me, can_edit(me, f)),
            lambda me, c, f=f: c.api("POST", "/api/task", {"projectId": f["id"], "title": f"{TAG}t-{me['col']}"}))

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
    run("POST /api/task/{id}/status（指派给 chn，被指派人可以）", ("POST", "/api/task/{id}/status"),
        lambda me: gate(me, can_edit(me, fg) or is_assignee(me)),
        lambda me, c: c.api("POST", f"/api/task/{tid}/status", {"status": "doing"}), after=reset_task)
    run("POST /api/task 编辑：只改状态（被指派人应走 /status，saveTask 403）", ("POST", "/api/task"),
        lambda me: gate(me, can_edit(me, fg)),
        lambda me, c: c.api("POST", "/api/task", dict(base, status="doing")), after=reset_task)
    run("POST /api/task 编辑：改标题（被指派人应 403）", ("POST", "/api/task"),
        lambda me: gate(me, can_edit(me, fg)),
        lambda me, c: c.api("POST", "/api/task", dict(base, title=T_TITLE + "-x")), after=reset_task)
    run("POST /api/task 编辑：转派给 sup_hb1（被指派人应 403）", ("POST", "/api/task"),
        lambda me: gate(me, can_edit(me, fg)),
        lambda me, c: c.api("POST", "/api/task", dict(base, assigneeId="sup_hb1")), after=reset_task)
    run("POST /api/task 编辑：转派给看不到项目的 pc_am（应 400 bad-assignee）", ("POST", "/api/task"),
        lambda me: gate(me, can_edit(me, fg), yes=400),
        lambda me, c: c.api("POST", "/api/task", dict(base, assigneeId="pc_am")), after=reset_task)
    def del_task(me, c):
        t = new_task_sql(fg["id"], f"{TAG}del-{me['col']}", "am")
        r = c.api("DELETE", f"/api/task/{t}")
        sql(f"DELETE FROM oc_msflreport_tasks WHERE id={t}")
        return r
    run("DELETE /api/task/{id}（指派给 am）", ("DELETE", "/api/task/{id}"), lambda me: gate(me, can_edit(me, fg)), del_task)

    # ==================================================================
    # 9. 配置与人员归属
    # ==================================================================
    cfg = gm.must("GET", "/api/settings")["config"]
    run("POST /api/settings（原样保存）", ("POST", "/api/settings"), lambda me: 200 if me["configure"] else 403,
        lambda me, c: c.api("POST", "/api/settings", cfg), after=lambda *a: restore_cfg())
    run("POST /api/settings/reset（随即写回）", ("POST", "/api/settings/reset"), lambda me: 200 if me["configure"] else 403,
        lambda me, c: c.api("POST", "/api/settings/reset"), after=lambda *a: restore_cfg())
    def assign(me, c):
        code, js = c.api("POST", "/api/member/assign", {"uids": ["pc_am"], "roleId": "am", "dept": "hb1"})
        if code == 200 and not js.get("ok"):
            return 299, {"error": "ok=false " + str((js.get("results") or [{}])[0].get("error", ""))}
        return code, js
    run("POST /api/member/assign pc_am→客户经理·湖北一部（原样）", ("POST", "/api/member/assign"),
        lambda me: 200 if me["configure"] else 403, assign)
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
