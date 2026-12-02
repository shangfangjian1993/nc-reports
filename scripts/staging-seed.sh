#!/usr/bin/env bash
# 给 staging 造 1.32 线的种子数据：组织配置、群组、各岗位账号、岗位表（含兼岗）、项目 / 阶段留痕 / 任务 / 周报。
# 幂等，可反复执行（第二次跑只校正，不重复插入）。
#
#   flock ~/ncr-staging/.lock -c 'scripts/staging-up.sh <wt>/reports && scripts/staging-seed.sh'
#
# - 组织配置（appconfig reports/org_config）= 出厂默认部门树（4 省 9 部）+ 信审排除组「信审经理」
#   （与 reports/tests/Unit/BaseTestCase 一致）；内容一致时不重写。
# - 群组与人员用 occ：部门仍靠 Nextcloud 部门组；账号上**保留 1.31 的旧岗位组**（模拟生产升级前的样子，
#   给 occ reports:roles:import 的 dry-run / 实跑与体检「残留旧岗位组」用），1.32 运行时不再看它们。
#   种子账号的组会被校正为下方清单：清单外的「应用相关组」会被移除，其他组不动。admin 不动。
# - 岗位表（oc_msfl_roles）= 下方 ROLES，走应用接口（admin 登录 POST/DELETE /api/member/role，顺带验证接口与审计）：
#   种子账号的岗位被校正为清单（多的删、少的加，不变不调接口）。与旧岗位组按导入规则算出的结果一致，
#   只有 imp_sup 故意留空（留给导入命令实跑时写入）；兼岗账号：sup_dual / dual_sa / dual_dc。
# - 项目 / 阶段 / 任务 / 周报走应用自己的 HTTP API（各账号登录，带 OCS-APIRequest + requesttoken），
#   顺便验证接口；项目按名称、任务按（项目, 标题）找回后覆盖更新；周报只补缺不覆盖
#   （过了周五 17:00 的周报本人改不了，覆盖会 403）。
# - 种子账号密码 = $STAGING_DIR/.env 的 NC_TEST_PASSWORD（新增账号也用它）；admin 用 NC_ADMIN_PASSWORD。
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
STAGING_DIR="${STAGING_DIR:-$HOME/ncr-staging}"
[ -f "$STAGING_DIR/.env" ] || { echo "!! 先运行 scripts/staging-up.sh" >&2; exit 1; }
set -a
# shellcheck disable=SC1091
. "$STAGING_DIR/.env"
# shellcheck disable=SC1091
. "$STAGING_DIR/runtime.env"
set +a
export STAGING_DIR PYTHONPATH="$HERE${PYTHONPATH:+:$PYTHONPATH}"
export PYTHONDONTWRITEBYTECODE=1   # 不在 scripts/ 下留 __pycache__

exec python3 -u - <<'PY'
import datetime, json, os
from staging_lib import Client, die, esc, occ, sql, today, week_key

PW = os.environ["NC_TEST_PASSWORD"]

# ---------------------------------------------------------------- 组织配置
ORG = {
    "root": "华中业务部",
    "creditDept": "信审经理",
    "staffGroups": ["staff"],
    "tree": [
        {"id": "hb", "name": "湖北业务部", "children": [
            {"id": "hb1", "name": "湖北一部"}, {"id": "hb2", "name": "湖北二部"}, {"id": "hb3", "name": "湖北三部"}]},
        {"id": "he", "name": "河南业务部", "children": [
            {"id": "he1", "name": "河南一部"}, {"id": "he2", "name": "河南二部"}]},
        {"id": "hu", "name": "湖南业务部", "children": [
            {"id": "hu1", "name": "湖南一部"}, {"id": "hu2", "name": "湖南二部"}]},
        {"id": "jx", "name": "江西业务部", "children": [
            {"id": "jx1", "name": "江西一部"}, {"id": "jx2", "name": "江西二部"}]},
    ],
    "targets": {"hb1": 3000, "hb2": 2000, "he1": 2500},
    "roleGroups": {
        "gm": ["总经理"], "gm_assist": ["总经理助理"], "channel": ["渠道经理"], "ops": ["运营经理"],
        "director": ["区域总监"], "supervisor": ["业务主管"], "am": ["客户经理"],
    },
}
print("==> 组织配置")
want = json.dumps(ORG, ensure_ascii=False, separators=(",", ":"))
cur = occ("config:app:get", "reports", "org_config", check=False).stdout.strip()
try:
    same = json.loads(cur) == ORG
except ValueError:
    same = False
if same:
    print("   org_config 已是种子配置")
else:
    occ("config:app:set", "reports", "org_config", "--value=" + want)
    occ("config:app:set", "reports", "org_config_at", "--value=" + str(int(datetime.datetime.now().timestamp())))
    print("   org_config 已写入（creditDept=信审经理，4 省 9 部，周目标 hb1/hb2/he1）")

# ---------------------------------------------------------------- 群组与人员
DEPT3 = ["湖北一部", "湖北二部", "湖北三部", "河南一部", "河南二部", "湖南一部", "湖南二部", "江西一部", "江西二部"]
DEPT2 = ["湖北业务部", "河南业务部", "湖南业务部", "江西业务部"]
ROLEG = ["总经理", "总经理助理", "运营经理", "渠道经理", "区域总监", "业务主管", "客户经理"]
COMBO = ["区域总监-湖北业务部", "业务主管-湖北一部", "业务主管-湖北二部", "业务主管-湖北三部",
         "客户经理-湖北一部", "客户经理-河南一部", "客户经理-河南二部",
         "客户经理-湖北二部", "区域总监-河南业务部", "业务主管-湖南一部"]
EXCL = ["信审经理"]
LEGACY = ["managers", "信审主管"]          # 旧线遗留组：1.31 不认，用来验证「不提权」
GROUPS = ["staff"] + ROLEG + DEPT3 + DEPT2 + COMBO + EXCL + LEGACY

# uid, 显示名, 组, 说明（1.32 岗位看下方 ROLES；组里的旧岗位组只给导入 / 体检用。期望值见 scripts/permcheck.sh）
USERS = [
    ("gm",        "张总",       ["staff", "总经理"],                                "gm · 全辖"),
    ("gma",       "李助理",     ["staff", "总经理助理"],                            "gm_assist · 全辖"),
    ("ops",       "王运营",     ["staff", "运营经理"],                              "ops · 全辖"),
    ("chn",       "赵渠道",     ["staff", "渠道经理"],                              "channel · 全辖"),
    ("dir_hb",    "钱总监",     ["staff", "区域总监-湖北业务部"],                   "director · 湖北（组合组）"),
    ("dir_hn",    "孙总监",     ["staff", "区域总监", "河南业务部"],                "director · 河南（纯岗位组 + 省组）"),
    ("sup_hb1",   "周主管",     ["staff", "业务主管-湖北一部", "湖北一部"],         "supervisor · 湖北一部（组合组 + 部门组）"),
    ("sup_hb3",   "吕主管",     ["staff", "业务主管-湖北三部"],                     "supervisor · 湖北三部（只有组合组，同生产）"),
    ("sup_jx1",   "郑主管",     ["staff", "业务主管", "江西一部"],                  "supervisor · 江西一部（纯岗位组 + 部门组）"),
    ("sup_dual",  "吴主管",     ["staff", "业务主管-湖北二部", "业务主管-湖北三部"], "supervisor · 湖北二部 + 湖北三部（兼岗，岗位表两条）"),
    ("am",        "冯经理",     ["staff", "客户经理-湖北一部", "湖北一部"],         "am · 湖北一部（主力）"),
    ("am_hb2",    "陈经理",     ["staff", "客户经理", "湖北二部"],                  "am · 湖北二部"),
    ("am_hn1",    "褚经理",     ["staff", "客户经理-河南一部", "河南一部"],         "am · 河南一部"),
    ("am_hun1",   "卫经理",     ["staff", "客户经理", "湖南一部"],                  "am · 湖南一部"),
    ("am_cross",  "杨经理",     ["staff", "客户经理-河南二部", "湖北二部"],         "am · 跨部门：组合组河南二部优先于部门组湖北二部"),
    ("am_nodept", "蒋经理",     ["staff", "客户经理", "managers"],                  "am · 未归部门（另在 managers 组，验证不提权）"),
    ("pc_am",     "巡检客户经理", ["staff", "客户经理", "湖北一部"],                "am · 湖北一部（permcheck 专用，可被改归属）"),
    ("dual_sa",   "许兼岗",     ["staff", "业务主管-湖北一部", "客户经理-湖北二部", "湖北一部"], "兼岗：supervisor·湖北一部 + am·湖北二部"),
    ("dual_dc",   "何兼岗",     ["staff", "区域总监-河南业务部", "渠道经理"],       "兼岗：director·河南 + channel"),
    ("imp_sup",   "施导入",     ["staff", "业务主管-湖南一部", "湖南一部"],         "岗位表留空：导入命令实跑后成为 supervisor·湖南一部"),
    ("cm",        "韩信审经理", ["staff", "信审经理"],                              "信审排除组：进不了应用"),
    ("cl",        "沈信审主管", ["staff", "信审经理", "信审主管"],                  "信审排除组（另在旧线「信审主管」组）"),
    ("outsider",  "局外人",     [],                                                 "不在成员池：无岗位"),
]
APP_GROUPS = set(GROUPS)

print("==> 群组")
have = set(json.loads(occ("group:list", "--output=json", "--limit=1000").stdout).keys())
for g in GROUPS:
    if g not in have:
        occ("group:add", g)
        print("   + group", g)

print("==> 用户（密码 = NC_TEST_PASSWORD）")
for uid, name, groups, note in USERS:
    info = occ("user:info", uid, "--output=json", check=False).stdout
    if info.strip().startswith("{"):
        js = json.loads(info)
        cur = set(js.get("groups", []))
        occ("user:resetpassword", "--password-from-env", uid, secret_env={"OC_PASS": PW})
        if js.get("display_name") != name:
            occ("user:modify", uid, "displayname", name, check=False)
    else:
        occ("user:add", "--password-from-env", "--display-name", name, uid, secret_env={"OC_PASS": PW})
        cur = set()
        print("   + user", uid, name)
    for g in groups:
        if g not in cur:
            occ("group:adduser", g, uid)
    for g in (cur & APP_GROUPS) - set(groups):
        occ("group:removeuser", g, uid)
    print(f"   {uid:10s} {name:6s} {' / '.join(groups) or '（无组）':40s} {note}")

# ---------------------------------------------------------------- 岗位表（1.32）
# uid -> [(岗位, 范围)]；范围：总监 = 省 id，主管 / 客户经理 = 三级部门 id，全辖岗位 = ""。
# 没列的种子账号岗位表为空（成员池默认客户经理 / 信审排除 / 不在成员池）。
ROLES = {
    "gm": [("gm", "")], "gma": [("gm_assist", "")], "ops": [("ops", "")], "chn": [("channel", "")],
    "dir_hb": [("director", "hb")], "dir_hn": [("director", "he")],
    "sup_hb1": [("supervisor", "hb1")], "sup_hb3": [("supervisor", "hb3")], "sup_jx1": [("supervisor", "jx1")],
    "sup_dual": [("supervisor", "hb2"), ("supervisor", "hb3")],
    "dual_sa": [("supervisor", "hb1"), ("am", "hb2")],
    "dual_dc": [("director", "he"), ("channel", "")],
    "am": [("am", "hb1")], "am_hb2": [("am", "hb2")], "am_hn1": [("am", "he1")], "am_hun1": [("am", "hu1")],
    "am_cross": [("am", "he2")], "pc_am": [("am", "hb1")],
}
print("==> 岗位表（admin 走 /api/member/role）")
adm = None
for uid, _name, _groups, _note in USERS:
    want = ROLES.get(uid, [])
    cur = [(int(r[0]), r[1], r[2]) for r in
           sql(f"SELECT id, role_id, COALESCE(dept,'') FROM oc_msfl_roles WHERE uid='{esc(uid)}' ORDER BY id")]
    have = [(r, d) for _, r, d in cur]
    if have == want:
        print(f"   {uid:10s} 不变 {want}")
        continue
    adm = adm or Client("admin")
    for rid, r, d in cur:
        adm.must("DELETE", f"/api/member/role/{rid}")
    for r, d in want:
        adm.must("POST", "/api/member/role", {"uid": uid, "roleId": r, "dept": d})
    print(f"   {uid:10s} 校正为 {want}")

# ---------------------------------------------------------------- 业务数据
T = today()
def d(n):
    return (T + datetime.timedelta(days=n)).isoformat()
THIS, LAST = week_key(T), week_key(T - datetime.timedelta(days=7))
STAGES = ["reserve", "initiate", "dd", "risk", "approve", "sign", "fund", "post"]

clients = {}
def cli(uid):
    if uid not in clients:
        clients[uid] = Client(uid)
    return clients[uid]

# owner, 名称, 客户, 业务类型, 金额(万), 期限(月), 利率, 阶段, 部门, 下一步, 下一步日期
PROJECTS = [
    ("am",        "武汉光谷医疗设备直租",   "武汉光谷某三甲医院", "direct",    3200, 36, 5.2, "dd",       "hb1", "补充三年审计报告", d(3)),
    ("am",        "鄂州物流车辆售后回租",   "鄂州顺达物流",       "saleback",  1800, 24, 5.8, "risk",     "hb1", "上会材料定稿",     d(5)),
    ("am",        "孝感光伏电站储备",       "孝感新能源公司",     "saleback",  5000, 60, 4.9, "reserve",  "hb1", "首次拜访",         d(7)),
    ("sup_hb1",   "黄石冶金设备融资租赁",   "黄石某钢铁集团",     "direct",    8800, 48, 4.6, "approve",  "hb1", "出具批复",         d(2)),
    ("am_hb2",    "宜昌港口机械经营租赁",   "宜昌港务集团",       "operating", 4200, 36, 5.5, "initiate", "hb2", "立项会",           d(4)),
    ("dir_hb",    "荆州水务管网直租",       "荆州水务公司",       "direct",    6500, 60, 4.5, "fund",     "hb2", "放款审批",         d(2)),
    ("sup_hb3",   "襄阳汽车零部件回租",     "襄阳精工汽配",       "saleback",  2600, 36, 5.6, "sign",     "hb3", "合同用印",         d(1)),
    ("am_hn1",    "郑州数据中心设备回租",   "郑州云算科技",       "saleback",  7200, 48, 5.1, "risk",     "he1", "补充担保材料",     d(6)),
    ("dir_hn",    "洛阳农机直租",           "洛阳农机合作社",     "direct",     900, 24, 6.2, "post",     "he2", "投后回访",         d(14)),
    ("am_cross",  "新乡食品产线回租",       "新乡某食品公司",     "saleback",  1500, 36, 5.7, "initiate", "he2", "立项材料",         d(5)),
    ("am_hun1",   "长沙工程机械回租",       "长沙重工租赁客户",   "saleback",  3500, 36, 5.4, "dd",       "hu1", "现场尽调",         d(3)),
    ("chn",       "株洲轨交设备渠道合作",   "株洲某轨交公司",     "sublease",  4000, 48, 5.0, "dd",       "hu2", "渠道方尽调对接",   d(6)),
    ("sup_jx1",   "南昌电子产线直租",       "南昌光电科技",       "direct",    2800, 36, 5.3, "approve",  "jx1", "批复条件落实",     d(5)),
    ("ops",       "九江港口设备回租",       "九江港务公司",       "saleback",  3000, 36, 5.2, "fund",     "jx2", "起租台账登记",     d(2)),
    ("am_nodept", "未归部门测试项目",       "某测试客户",         "direct",     500, 12, 6.0, "reserve",  "",    "确认归属部门",     d(10)),
]

def find_project(name):
    r = sql(f"SELECT id, deleted_at FROM oc_msflreport_projects WHERE name='{esc(name)}' ORDER BY id LIMIT 1")
    if not r:
        return 0
    if r[0][1] not in ("0", "NULL"):
        sql(f"UPDATE oc_msflreport_projects SET deleted_at=0, deleted_by='' WHERE id={int(r[0][0])}")
    return int(r[0][0])

print("==> 项目（新建的逐阶段推进，留下阶段时间线）")
pid = {}
for owner, name, client, biz, amt, term, rate, stage, dept, nxt, nxtd in PROJECTS:
    old = find_project(name)
    c = cli(owner)
    body = dict(id=old, name=name, description=f"{client}·{name}（staging 种子）", status="active",
                startDate=d(-30), dueDate=d(90), clientName=client, bizType=biz, assetDesc="设备类资产",
                amount=amt, termMonths=term, rate=rate, stage=stage if old else "reserve",
                nextAction=nxt, nextDate=nxtd, deptId=dept)
    if old:
        r = sql("SELECT name,description,status,start_date,due_date,client_name,biz_type,asset_desc,amount,term_months,"
                f"rate,stage,next_action,next_date,dept_id,owner_id FROM oc_msflreport_projects WHERE id={old}")[0]
        cur = dict(zip(["name", "description", "status", "startDate", "dueDate", "clientName", "bizType", "assetDesc",
                        "amount", "termMonths", "rate", "stage", "nextAction", "nextDate", "deptId", "ownerId"], r))
        same = all(str(cur[k]) == str(body[k]) for k in ("name", "description", "status", "startDate", "dueDate",
                   "clientName", "bizType", "assetDesc", "amount", "termMonths", "stage", "nextAction", "nextDate", "deptId")) \
            and abs(float(cur["rate"]) - rate) < 1e-6 and cur["ownerId"] == owner
        if same:   # 不变就不调接口，免得每跑一次多一条「更新」留痕
            pid[name] = old
            print(f"   #{old:<3} {owner:10s} {dept or '-':4s} {stage:8s} 不变 {name}")
            continue
    p = c.must("POST", "/api/project", body)["project"]
    pid[name] = p["id"]
    if not old:
        for st in STAGES[1:STAGES.index(stage) + 1]:
            c.must("POST", f"/api/project/{p['id']}/stage", {"stage": st, "note": "种子推进"})
    if p["deptId"] != dept:
        die(f"{name} 部门落成了 {p['deptId']!r}，期望 {dept!r}")
    print(f"   #{p['id']:<3} {owner:10s} {dept or '-':4s} {stage:8s} {'新建' if not old else '更新'} {name}")

# 项目名, 操作人, 标题, 负责人, 状态, 优先级, 截止
TASKS = [
    ("武汉光谷医疗设备直租", "am",       "收集近三年财报",     "am",       "doing", 2, d(2)),
    ("武汉光谷医疗设备直租", "am",       "设备清单与发票核对", "am",       "todo",  1, d(5)),
    ("鄂州物流车辆售后回租", "am",       "车辆登记证明扫描件", "am",       "todo",  2, d(1)),
    ("黄石冶金设备融资租赁", "sup_hb1",  "批复条件逐条落实",   "chn",      "todo",  1, d(4)),   # 渠道经理：看得到（全辖）但改不了该项目（1.31.7 起被指派人须看得到项目）
    ("黄石冶金设备融资租赁", "sup_hb1",  "上会纪要归档",       "sup_hb1",  "done",  0, d(-2)),
    ("宜昌港口机械经营租赁", "am_hb2",   "立项报告",           "am_hb2",   "doing", 1, d(3)),
    ("荆州水务管网直租",     "dir_hb",   "放款前检查清单",     "sup_dual", "todo",  2, d(2)),   # 兼岗主管（湖北二部）
    ("襄阳汽车零部件回租",   "sup_hb3",  "合同用印流程",       "sup_hb3",  "doing", 2, d(1)),
    ("郑州数据中心设备回租", "am_hn1",   "担保人资料",         "am_hn1",   "todo",  2, d(3)),
    ("洛阳农机直租",         "dir_hn",   "投后回访纪要",       "dir_hn",   "done",  0, d(-1)),
    ("长沙工程机械回租",     "am_hun1",  "尽调报告初稿",       "am_hun1",  "doing", 1, d(4)),
    ("南昌电子产线直租",     "sup_jx1",  "条件落实回函",       "sup_jx1",  "todo",  1, d(4)),
    ("九江港口设备回租",     "gm",       "起租资料复核",       "ops",      "todo",  2, d(1)),
]
print("==> 任务")
for pname, who, title, assignee, st, prio, due in TASKS:
    r = sql(f"SELECT id FROM oc_msflreport_tasks WHERE project_id={pid[pname]} AND title='{esc(title)}' LIMIT 1")
    body = dict(id=int(r[0][0]) if r else 0, projectId=pid[pname], title=title, description="",
                assigneeId=assignee, status=st, priority=prio, dueDate=due)
    t = cli(who).must("POST", "/api/task", body)["task"]
    print(f"   #{t['id']:<3} {assignee:9s} {st:5s} {'更新' if r else '新建'} {title}")

TAB = "\t"
def rows(lines):
    return "\n".join(TAB.join(str(c) for c in l) for l in lines)
P = pid
# uid -> [(周, 心情, 投放, 起租笔数, 批复, 拜访, 拜访行, 起租行, 下周笔数, 下周金额, 下周行, 完成, 计划)]
REPORTS = {
    "am": [
        (LAST, "顺利", 1800, 1, 1, 3,
         [["鄂州顺达物流", "刘总", "同意回租方案", P["鄂州物流车辆售后回租"]], ["孝感新能源公司", "王财务", "约下周看现场", P["孝感光伏电站储备"]],
          ["武汉光谷某三甲医院", "设备科", "补资料", P["武汉光谷医疗设备直租"]]],
         [["鄂州顺达物流", "1800", d(-5), P["鄂州物流车辆售后回租"]]], 1, 3200,
         [["武汉光谷某三甲医院", "3200", d(9), P["武汉光谷医疗设备直租"]]], "完成鄂州项目起租", "推进光谷医疗尽调"),
        (THIS, "正常", 0, 0, 0, 2,
         [["武汉光谷某三甲医院", "院办", "尽调排期", P["武汉光谷医疗设备直租"]], ["孝感新能源公司", "李总", "储备", P["孝感光伏电站储备"]]],
         [], 1, 3200, [["武汉光谷某三甲医院", "3200", d(9), P["武汉光谷医疗设备直租"]]], "光谷医疗尽调启动", "上会材料"),
    ],
    "am_hb2":    [(LAST, "正常", 0, 0, 1, 2, [["宜昌港务集团", "设备部", "立项", P["宜昌港口机械经营租赁"]]], [], 0, 0, [], "宜昌立项准备", "立项会")],
    "am_hn1":    [(LAST, "有风险", 0, 0, 0, 1, [["郑州云算科技", "CFO", "担保待补", P["郑州数据中心设备回租"]]], [], 1, 7200,
                   [["郑州云算科技", "7200", d(20), P["郑州数据中心设备回租"]]], "郑州项目上会", "补担保"),
                  (THIS, "有风险", 0, 0, 0, 1, [["郑州云算科技", "董事长", "担保人面谈", P["郑州数据中心设备回租"]]], [], 0, 0, [], "担保人面谈", "补担保")],
    "am_hun1":   [(LAST, "正常", 0, 0, 0, 2, [["长沙重工租赁客户", "财务", "尽调", P["长沙工程机械回租"]]], [], 0, 0, [], "长沙尽调", "出尽调报告")],
    "am_cross":  [(THIS, "正常", 0, 0, 0, 1, [["新乡某食品公司", "总经理", "立项沟通", P["新乡食品产线回租"]]], [], 0, 0, [], "新乡立项沟通", "立项会")],
    "am_nodept": [(LAST, "受阻", 0, 0, 0, 1, [["某测试客户", "张三", "待定", P["未归部门测试项目"]]], [], 0, 0, [], "无", "确认部门归属")],
    "sup_hb1":   [(LAST, "顺利", 8800, 0, 1, 1, [["黄石某钢铁集团", "董事长", "批复沟通", P["黄石冶金设备融资租赁"]]], [], 0, 0, [], "黄石项目获批", "督导湖北一部"),
                  (THIS, "正常", 0, 0, 0, 1, [["黄石某钢铁集团", "财务总监", "落实条件", P["黄石冶金设备融资租赁"]]], [], 0, 0, [], "条件落实", "放款准备")],
    "sup_hb3":   [(LAST, "正常", 2600, 1, 0, 2, [["襄阳精工汽配", "总经理", "签约", P["襄阳汽车零部件回租"]]],
                   [["襄阳精工汽配", "2600", d(-3), P["襄阳汽车零部件回租"]]], 0, 0, [], "襄阳签约", "三部周会")],
    "sup_jx1":   [(THIS, "正常", 0, 0, 1, 1, [["南昌光电科技", "财务", "批复条件", P["南昌电子产线直租"]]], [], 0, 0, [], "批复条件沟通", "落实回函")],
    "dir_hb":    [(LAST, "顺利", 6500, 1, 1, 2, [["荆州水务公司", "局长", "放款前沟通", P["荆州水务管网直租"]]],
                   [["荆州水务公司", "6500", d(-2), P["荆州水务管网直租"]]], 0, 0, [], "荆州放款", "全省复盘")],
    "dir_hn":    [(THIS, "正常", 900, 0, 0, 1, [["洛阳农机合作社", "社长", "投后回访", P["洛阳农机直租"]]], [], 0, 0, [], "洛阳回访", "河南二部督导")],
    "chn":       [(LAST, "正常", 0, 0, 0, 1, [["株洲某轨交公司", "渠道方", "合作框架", P["株洲轨交设备渠道合作"]]], [], 0, 0, [], "渠道框架", "尽调对接")],
    "gm":        [(LAST, "正常", 0, 0, 0, 0, [], [], 0, 0, [], "全辖周会", "季度目标拆解")],
}
# 需要写周报的人（客户经理、业务主管，含兼岗与无岗位记录的成员池成员），与 Role::mustReport 一致
MUST_REPORT = {u for u, rs in ROLES.items() if any(r in ("am", "supervisor") for r, _ in rs)} | {"am_nodept"}
print(f"==> 周报（上周 {LAST} / 本周 {THIS}；只补缺）")
for uid, items in REPORTS.items():
    for wkey, mood, inv, lc, ac, vc, visit, lease, nlc, nla, nlease, done, plan in items:
        if sql(f"SELECT id FROM oc_msflreport_reports WHERE user_id='{esc(uid)}' AND week_key='{wkey}'"):
            print(f"   {uid:10s} {wkey} 已存在")
            continue
        if uid not in MUST_REPORT:
            # 1.32.1 起只有客户经理、业务主管能写周报：总监 / 渠道 / 总经理的周报当作「历史数据」直接入库，
            # 用来验证不需要汇报的人以前交过的周报照常显示、但不计入应交 / 已交
            sql("INSERT INTO oc_msflreport_reports (user_id, week_key, done_text, plan_text, risk_text, need_text, mood, "
                "invest_amount, lease_count, approve_count, visit_count, visit_text, lease_text, next_lease_count, "
                "next_lease_amount, next_lease_text, created_at, updated_at, submitted_at, lock_state) VALUES ("
                f"'{esc(uid)}','{wkey}','{esc(done)}','{esc(plan)}','','','{esc(mood)}',{int(inv)},{int(lc)},{int(ac)},{int(vc)},"
                f"'{esc(rows(visit))}','{esc(rows(lease))}',{int(nlc)},{int(nla)},'{esc(rows(nlease))}',"
                "UNIX_TIMESTAMP(),UNIX_TIMESTAMP(),UNIX_TIMESTAMP(),0)")
            print(f"   {uid:10s} {wkey} 历史周报直接入库（该岗位不需要写周报）")
            continue
        cli(uid).must("POST", "/api/report", dict(
            weekKey=wkey, doneText=done, planText=plan, riskText="", needText="", mood=mood,
            investAmount=inv, leaseCount=lc, approveCount=ac, visitCount=vc,
            visitText=rows(visit), leaseText=rows(lease),
            nextLeaseCount=nlc, nextLeaseAmount=nla, nextLeaseText=rows(nlease), submit=True))
        print(f"   {uid:10s} {wkey} 新建并提交")

# 周报锁定状态的样本：总经理封存一份、退回一份（幂等：状态已对就不再操作）
for target, action, state in (("am_hn1", "lock", 1), ("am_hun1", "return", 2)):
    r = sql(f"SELECT lock_state FROM oc_msflreport_reports WHERE user_id='{target}' AND week_key='{LAST}'")
    if r and int(r[0][0]) != state:
        cli("gm").must("POST", f"/api/report/{action}", {"uid": target, "weekKey": LAST})
    print(f"   {target:10s} {LAST} lock_state={state}（{'封存' if state == 1 else '退回'}）")

# 1.32.2 草稿样本（从没正式提交，只是口径上忽略，记录保留）：
#   - am_hb2 本周只存草稿（投放 300）：团队页「草稿（未提交）」，不算已交，投放不进本周业绩 / 部门看板 / 达成率；
#   - am_cross 上周只存草稿（投放 500）后被总经理封存：团队页（上周）显示「未提交」，同样不计入任何合计。
for uid, wkey, inv, lock in (("am_hb2", THIS, 300, False), ("am_cross", LAST, 500, True)):
    r = sql(f"SELECT submitted_at, lock_state FROM oc_msflreport_reports WHERE user_id='{uid}' AND week_key='{wkey}'")
    if not r:
        if wkey == THIS:
            cli(uid).must("POST", "/api/report", dict(
                weekKey=wkey, doneText="草稿样本（未提交）", planText="", riskText="", needText="", mood="正常",
                investAmount=inv, leaseCount=1, approveCount=0, visitCount=0, visitText="", leaseText="",
                nextLeaseCount=0, nextLeaseAmount=0, nextLeaseText="", submit=False))
        else:
            # 上周已过截止，本人接口写不进去：直接入库一份 submitted_at=0 的草稿
            sql("INSERT INTO oc_msflreport_reports (user_id, week_key, done_text, plan_text, risk_text, need_text, mood, "
                "invest_amount, lease_count, approve_count, visit_count, visit_text, lease_text, next_lease_count, "
                "next_lease_amount, next_lease_text, created_at, updated_at, submitted_at, lock_state) VALUES ("
                f"'{uid}','{wkey}','草稿样本（未提交，已封存）','','','','正常',{int(inv)},1,0,0,'','',0,0,'',"
                "UNIX_TIMESTAMP(),UNIX_TIMESTAMP(),0,0)")
        r = sql(f"SELECT submitted_at, lock_state FROM oc_msflreport_reports WHERE user_id='{uid}' AND week_key='{wkey}'")
    if int(r[0][0] or 0) > 0:
        print(f"   {uid:10s} {wkey} 已正式提交，不作草稿样本")
        continue
    if lock and int(r[0][1]) != 1:
        cli("gm").must("POST", "/api/report/lock", {"uid": uid, "weekKey": wkey})
    print(f"   {uid:10s} {wkey} 草稿样本（投放 {inv}{'，已封存' if lock else ''}）")

cnt = sql("SELECT (SELECT COUNT(*) FROM oc_msflreport_projects WHERE deleted_at=0),"
          "(SELECT COUNT(*) FROM oc_msflreport_tasks),(SELECT COUNT(*) FROM oc_msflreport_reports),"
          "(SELECT COUNT(*) FROM oc_msflreport_stage_log)")[0]
print(f"==> 完成：项目 {cnt[0]} / 任务 {cnt[1]} / 周报 {cnt[2]} / 阶段留痕 {cnt[3]}")
PY
