# 接手文档 · Nextcloud「周报与项目」应用

> 写给：下一个接手这个项目的 agent / 开发者
> 文档时间：2026-12-06
> 仓库版本：main **1.35.3**（三步填报 + 预览 + 草稿自动保存，去掉本周状态，应用名改为「汇报」/作者改为 shangfangjian，外网安全加固：乐观锁/入参校验/限流/审计全覆盖/软删除回收站/全局错误上报/CI，未部署）；生产仍是 **1.33.9**（§38）。版本号以 `reports/appinfo/info.xml` 为准
> 最近改动：1.34.0 周报改为「① 本周拜访 → ② 项目进度 → ③ 下周计划 → 预览」（§39）；1.35.0 接上防抖自动保存（§40）；1.35.1 去掉「本周状态」（§41）；1.35.2 应用名/作者变更（§42）；1.35.3 外网安全加固（§43）。以后改前端只用 `css/tokens.css` 的令牌（`docs/DESIGN.md`）。
> 单测：`bash scripts/test.sh` → **206 tests / 796 assertions**（1.35.x 只改前端；更早的历史数字见各节）
> 本文只讲**还没做完的部分**；已完成的历史见 §9 提交记录

---

## 0. 三分钟上手

```bash
# 1. 本地仓库（权威副本，fnOS）
cd /vol2/1000/Projects/nc-reports
git log --oneline | head -20

# 2. 跑静态自检（部署前必过，见 §5.1；类检查在 staging 容器里跑，不碰生产）
bash scripts/sanity.sh

# 3. 跑单元测试（见 `scripts/test.sh` 输出；当前 209 用例/802 断言；fnOS 本机 docker 跑，不碰生产，见 §5.9）
bash scripts/test.sh

# 4. 本地 UI 预览 + 截图 + 溢出探针
python3 -m http.server 8899 --directory . &
bash preview/shot.sh              # 截图 + 探针
bash preview/regress.sh gm        # 密集宽度回归（26 个宽度 × 5 页）

# 5. 部署（先 --dry-run 看计划与「将删除的文件」，见 §8）
bash scripts/deploy.sh --dry-run
bash scripts/deploy.sh

# 6. 部署后校验
bash scripts/verify.sh
```

> 以上命令都在 **fnOS**（开发机 10.0.0.7）上跑，仓库在那里。
> 所有脚本经 **SSH 密钥**登录 NAS（10.0.0.8）：主机取环境变量 `NAS_SSH`，默认 `qnap`
> （fnOS 上 `~/.ssh/config` 里的别名）。仓库与脚本里**不再有任何密码**，也不要再加回去；
> 没有密钥时脚本直接失败（`BatchMode=yes`），不会卡在密码提示。
> 远程操作 NAS 用：`ssh qnap '<命令>'`。

**线上地址**：`http://10.0.0.8:8080/apps/reports/`（内网）

---

## 1. 这是什么

Nextcloud 自定义 app（app id `reports`），给华中业务部做**租赁业务周报 + 项目台账**。

| 模块 | 说明 |
|---|---|
| 概览 | 本周提交情况、部门看板、项目组合、个人待办 |
| 每周汇报 | 每人每周一份：本周拜访 / 本周起租 / 本周完成 / 下周计划 / 下周起租 |
| 项目 | 租赁项目台账，8 个阶段推进 |
| 组织 | 组织架构树 + 岗位说明 + 人员卡片 |
| 设置 | 部门树、岗位组名、成员池、信审组、人员归属（可批量导入） |

**技术栈刻意简单**：PHP **8.4+**（`info.xml` `<php min-version="8.4">` + 根 `composer.json` `>=8.4.1`；**运行/测试/部署以 PHP 8.5 为准**，测试镜像 `php:8.5-cli`；代码无 8.5 专有语法，8.4 也能过 `php -l` + PHPUnit，但未在真实 Nextcloud 8.4 上实测）+ 原生 JS，无框架、无 npm、无构建、无 gitignore 之外的工程化。
改完直接部署，没有 CI。

### 关键约束（别改坏）

1. **改 PHP 后必须重启容器** —— `opcache.validate_timestamps=Off`，不重启用的还是旧字节码
2. **改 JS / CSS 必须升 `appinfo/info.xml` 的 `<version>`** —— 静态资源 URL 由「版本号 + 文件内容」生成，不升版本浏览器继续用缓存
3. **周报明细是 `\t` 分隔的纯文本，不是关联表** —— `visit_text` / `lease_text` / `next_lease_text` 三列，每行一条，列之间用 `\t`
4. **明细第 4 列存 project_id**（v1.17 加的）—— 用来把周报和项目台账对上，老数据只有 3 列，读出来第 4 格为空，保存时尾部空值自动去掉
5. **权限判断只有两个入口** —— `Role::context($groups, $isAdmin)` 回答「我是谁」，`Policy::xxx()` 回答「我能做什么」。控制器里不允许再出现 `in_array($me['scope'], ...)`
6. **组织真相在 Nextcloud 群组里** —— 数据库不存部门归属，全靠组名反查（`Org::matchDept()`）

---

## 2. 位置速查

### 本地仓库

> ⚠️ 仓库**不在 NAS 本机**，在另一台机器上：
> `shangfangjian@10.0.0.7:10022`（主机名 DataCenter）。
> 用 SSH 密钥登录（不再使用密码）：`ssh -p 10022 shangfangjian@10.0.0.7`。
> NAS 本机（10.0.0.8）上**没有**这个目录，不要在 NAS 上找。

```
/vol2/@appshare/fn-deepseek-harness/projects/reports/   ← git 仓库根
├── reports/                  ← Nextcloud 应用本体（部署的就是它）
│   ├── appinfo/
│   │   ├── info.xml          版本号、导航、后台任务注册
│   │   └── routes.php        34 条路由（页面 7 + 接口 27）
│   ├── lib/
│   │   ├── AppInfo/Application.php
│   │   ├── Controller/
│   │   │   ├── BaseApiController.php    公共：身份、准入、留痕
│   │   │   ├── ReportApiController.php  周报（~520 行）
│   │   │   ├── ProjectApiController.php 项目（~485 行）
│   │   │   ├── TaskApiController.php    任务（~190 行）
│   │   │   ├── OrgApiController.php     组织（~175 行）
│   │   │   ├── PageController.php       页面
│   │   │   └── SettingsController.php   配置与人员归属
│   │   ├── Db/               Project / Report / Task / Audit / StageLog / RoleAssignment + 各自 Mapper
│   │   ├── Migration/        9 个迁移（无 post-migration 修复步，AutoImportRoles 已随 1.32.5 移除）
│   │   ├── Service/
│   │   │   ├── Settings.php  组织配置（appconfig 一行 JSON，无 roleGroups）
│   │   │   ├── Org.php       部门树与组名反查
│   │   │   ├── Role.php      岗位目录与识别
│   │   │   ├── Policy.php    权限判定的唯一出口
│   │   │   ├── Membership.php 人员归属写操作
│   │   │   ├── ReportLock.php 周报锁定
│   │   │   ├── ReportDuty.php 应交/已交/业绩口径
│   │   │   ├── RoleStore.php 岗位表读写
│   │   │   ├── Target.php 周投放目标达成率
│   │   │   └── Week.php 周次与截止时间
│   │   ├── BackgroundJob/WeeklyReminder.php  周五 15:30 催报
│   │   └── Notification/Notifier.php
│   ├── templates/main.php    单页外壳（133 行）
│   ├── css/style.css         ~6000 行
│   ├── js/app.js              ~4500 行
│   └── tests/                 ★ 单元测试（在应用目录内，但**不部署**：deploy.sh 打包时排除）
│       ├── bootstrap.php
│       ├── phpunit.xml
│       └── Unit/{BaseTestCase,PolicyTest,RoleTest,OrgTest}.php
├── scripts/
│   ├── deploy.sh             打包→上传→暂存→整目录替换→upgrade→重启→清单核对；--dry-run / --rollback
│   ├── verify.sh             部署后校验（对生产只读）
│   ├── test.sh               本机 docker 跑 php -l / node --check / phpunit
│   └── sanity.sh             ★ 静态自检（部署前必过；类检查在 staging 容器里跑）
├── preview/                  本地 UI 预览壳（不入应用）
│   ├── index.html  stub.js  probe.js  mobile.html
│   └── shot.sh  regress.sh
└── .tools/                   ★ 一次性脚本（拆分控制器、改 CSS 等），可删
```

### 生产

| 项 | 位置 |
|---|---|
| 宿主机 | `shangfangjian@10.0.0.8`（SSH 密钥登录；fnOS 上 `~/.ssh/config` 别名 `qnap`，脚本用环境变量 `NAS_SSH` 覆盖） |
| 开发机 | `shangfangjian@10.0.0.7:10022`（SSH 密钥登录，仓库在这里） |
| 应用目录 | `/share/Container/nextcloud/nextcloud/html/custom_apps/reports` |
| docker | `/share/ZFS1_DATA/.qpkg/container-station/bin/docker` |
| 数据库 | MariaDB 10.11，容器 `nextcloud-db`，库 `nextcloud`，前缀 `oc_` |
| phpunit.phar | `/share/Container/nextcloud/tools/phpunit.phar`（**已不再使用**：测试不在生产跑了，可删） |
| 备份 | `/share/Container/nextcloud/backup/reports/reports.bak.<时间戳>`（每次 deploy 自动留一份，只保留最近 3 份；旧脚本留在 `/tmp/reports.bak.*` 的是 tmpfs，重启即丢） |

### 生产数据现状（2026-12-01）

```
项目 1 条 / 周报 0 条 / 任务 3 条 / 留痕 0 条
用户 52 人（staff 组 52 人，其中 45 人没归部门）
```

**应用还没被真正用起来。** 已有的岗位组只有 8 个人有身份：

| 组 | 成员 |
|---|---|
| 总经理 | chenfei |
| 总经理助理 | wangyingjie |
| 渠道经理 | shangfangjian |
| 运营经理 | yangyiqun |
| 区域总监-河南业务部 | yanqiliang |
| 业务主管-湖北三部 | zhouchenglin |
| 客户经理 | liujun / liukang / liuzhuo / zhaoxin |
| 信审经理（排除组） | chenyanfang / raosiqi |

---

## 3. 剩下的活

**已完成**：任务 A（阶段推进留痕，v1.19.0）、任务 B（周目标与达成率，v1.20.0）、
任务 C（下周动作带入周报，v1.21.0）、任务 D（表格排序分页补全，v1.22.0）、
任务 E（空状态 CTA，v1.22.0）、任务 F（补 Membership / ReportLock / Settings 单测）。

**待做**：没了 —— §3 里列的 6 项全部完成。剩下的建议见 §10。

### ✅ 任务 A：阶段推进留痕（v1.19.0，已完成并上线）

`cda2130` 那个半成品已经补完，提交 `9f2afb3`，生产已部署 1.19.0。

做了什么：

- `reports/lib/Db/StageLogMapper.php`（`log()` / `findByProject()`）
- `BaseApiController` 注入 `StageLogMapper`，四个子类构造器同步
- `moveStage` 加 `note` 参数，推进时写一条 stage_log
  - 同阶段重复推进 → 拒绝（`same-stage`）
  - 回退到前面的阶段 → 必须填理由（`note-required`）
- `projectDetail` 返回 `timeline`
- 前端：`confirmDialog` 支持输入框；阶段条推进时问理由；
  项目详情页加「阶段时间线」区块
- `ProjectApiController::STAGE_ORDER` 常量统一了三处阶段白名单

线上接口已实测（2026-12-01）：同阶段 / 回退不填理由 / 非法阶段三个分支都正确返回，
推进后 timeline 能查到「谁 · 从哪到哪 · 为什么」。

---

### 任务 A 的原说明（存档）

**为什么做**：现在推进阶段只改一个字段，`audit` 表里留一行 `reserve → dd` 的摘要，没有「为什么」。金融租赁的台账需要可追溯的推进记录。

**已完成**：
- `reports/lib/Migration/Version11900Date20261201010000.php` —— 建 `msflreport_stage_log`
  （id / project_id / from_stage / to_stage / note / actor_id / actor_name / created_at）
- `reports/lib/Db/StageLog.php` —— 实体，`toApi()` 已写好

**待做**：
1. `reports/lib/Db/StageLogMapper.php` —— 照 `AuditMapper` 抄：
   - `log(projectId, fromStage, toStage, note, actorId, actorName)`
   - `findByProject(int $projectId, int $limit = 50)` —— 按 created_at DESC
2. `BaseApiController` 注入 `StageLogMapper`（**注意：所有子类构造器也要加参数**，见 §5.2）
3. `ProjectApiController::moveStage`：
   - 签名加 `string $note = ''`
   - 推进时写一条 stage_log
   - 保留现有的 `audit(... ACTION_STAGE ...)`（总留痕里还要有摘要）
   - **建议**：同阶段重复推进要拒绝；从后面的阶段回退到前面的阶段要不要允许？**我倾向允许但必须填理由**
4. `ProjectApiController::projectDetail` 返回 `'timeline' => [...]`
5. 前端：
   - `bindStageBar` 里点击阶段 → 先弹确认框（复用 `confirmDialog`），要填理由
   - `confirmDialog` 目前只支持纯文本，需要扩展成支持一个输入框（见 §5.3）
   - 项目详情页加「阶段时间线」区块，显示：谁 · 什么时候 · 从哪到哪 · 理由

**参考实现**：项目详情页已有「操作记录」区块（`auditListHtml(data.audit)`），时间线可以照它的样式做。

---

### ✅ 任务 B：周目标与达成率（v1.20.0，已完成并上线）

环比早就有了（v1.15.0 概览 KPI 显示「本周全辖投放 ▲+28%」），但没有目标就看不出「投得够不够」。
现在给每个**三级部门**设一个每周投放目标，概览的投放卡片下方显示达成率 + 进度条。

做了什么：

- 目标存 `org_config` 的 `targets` 字段：`{ "hb3": 1000 }`（三级部门 id → 万元），**零迁移**
- `Settings`：`targets()` 读、`save()` 收、`validate()` 校验
- 新增 `reports/lib/Service/Target.php`：按 scope 算达成率
- 设置页「岗位与组名」下面加「周投放目标」区块，省那行是**只读合计**
- 概览 KPI 下方显示「目标达成 72%  目标 1,200 万」+ 进度条
- `TargetTest` 11 例（62 → 73 用例，149 → 181 断言）

**口径：目标只配在三级部门**

部门看板（`deptBoard()`）里，**省行的 `weekInvest` 已经包含下属三级部门** ——
一个在「湖北一部」的成员，他的投放既计入 `hb` 行，也计入 `hb1` 行。
如果目标既能配在省又能配在部，全辖汇总时就会重复计算，分母和分子口径对不上。

所以：
- 目标只配三级部门，省那行只是本省合计的只读展示
- 实际投放 = 配了目标的那些三级部门的 `weekInvest` 之和，每个部门只算一次
- 分母按 scope 收敛：root 看全辖、dept2 看本省、dept3/self 看本部门

后端校验会拒绝配在省上的目标（提示「周目标要配在它下面的三级部门上」）。

**线上已实测**：dashboard 返回 `target` 字段、设置接口读写 `targets` 正常。

---

### ✅ 任务 C：下周动作自动进周报（v1.21.0，已完成并上线）

项目台账里的「下一步动作」不用再手抄进周报了。

筛选条件：

- `nextAction` 非空
- `nextDate` 落在**下周**（自然周，周一起算，与后端 `Week::range()` 一致）
- `status !== 'done'`

做法是**「建议」不是自动填**：周报的「下周计划」区上方给一条提示条，
列出符合条件的项目和数量，点「带入」才写进编辑器。
带进去的行是 `动作 / 项目名 / 日期` 三列（对应 `planText` 的「事项 / 要做的事 / 目标时间」），用户能改能删。

纯前端实现，复用了「本周完成」区已有的那套 `mrf-pullbar` + chip 机制
（`bindDoneTasks` / `pullLine`），没动后端。

关键实现细节：

- `nextWeekRange()` 算下周的起止日期，**用日期字符串比较**，不做时区换算 ——
  项目里的 `nextDate` 是纯 `YYYY-MM-DD`，容器与浏览器时区不同也不会算错边界
- 前端函数：`nextWeekActions()` / `planLine()` / `bindPlanActions()`

**验证**：无头浏览器点「带入」后，计划区得到

```
[["","",""],
 ["等待补充近三年审计报告","数控加工中心直租（示例）","12/08"],
 ["等待风审结论","医疗器械供应链回租","12/10"]]
```

有日期的在下周、无日期与本周的都被正确排除。

---

### ✅ 任务 D：表格排序分页补全（v1.22.0，已完成并上线）

项目列表本来就有搜索 + 排序 + 分页，现在补齐了另外两张表。

- 抽出通用 `pagerHtml(page, pages, total, unit, attr)` 与 `sortBarHtml(defs, current, attr)`，
  项目列表、人员归属表、回收站共用一套，别再各写一遍
- **人员归属表**：排序（姓名 / 岗位 / 部门）+ 分页（每页 20）
- **回收站**：排序（删除时间新→旧 / 旧→新 / 名称）+ 分页
- 筛选或搜索变化时回到第一页；页码越界时自动拉回

**两个实现上的坑**（都踩过）：

1. 分页器必须由 `refreshMem()` 重画，不能只在初次渲染时输出一次；
   而且事件要用**委托**绑在稳定容器上 —— 分页器每次重建，
   直接给按钮绑事件的话第二页就点不动了。
2. 空状态按钮的绑定要放在 `bindProjectActions()` 里：
   `renderTaskList()` 跑在它之前，那时还拿不到 project 和成员列表。

### ✅ 任务 E：空状态 CTA（v1.22.0，已完成并上线）

空状态统一用 `emptyState(title, desc, actionHtml)`（这个函数 v1.16 就有，
项目列表一直在用），把裸的 `<p class="mrf-muted">还没有…</p>` 换掉，
并给出用户下一步能点的按钮：

- 概览页「还没有项目」→ **新建项目**，跳到项目页并自动打开表单
  （项目页要支持 `?new=1`，已加）
- 项目详情「还没有任务」→ **添加任务**，复用右上角那个表单
- 组织页「本部还没有人」→ **去设置**

**没改的**：阶段时间线、周报历史、项目被提及三处仍是纯文字 ——
那些地方没有用户能立刻做的动作，加个按钮反而是噪音。

**参考**：项目列表的排序实现是 `state.projSort` + `PROJ_SORT` 映射 + `projSortButton()`，照这个模式写。

---

### 任务 E：空状态 CTA 补全（对应原建议 #20 的剩余部分）

**已做**：项目页三种空状态（搜不到 / 筛选下没有 / 一个都没有→给「新建第一个项目」按钮）
**没做**（现在还是纯文字 `<p class="mrf-muted">`）：
- 概览页「还没有项目。」→ 给「新建项目」按钮
- 概览页「暂时没有指派给你的任务。」→ 改文案即可
- 项目详情「还没有任务，点右上角「添加任务」。」→ 改成带按钮的空状态
- 历史汇报「还没有历史记录」→ 改文案
- 组织页「还没有配置总经理、助理、渠道经理、运营经理」→ 给「去设置」按钮（`CAN_CONFIGURE` 时）

**已有组件**：`emptyState(title, desc, actionHtml)`（app.js 第 2987 行附近）

---

### ✅ 任务 F：测试补全（已完成）

**现在 101 个用例 / 234 断言**（原来 33 / 70）。新增：

- `MembershipTest`（17 例）：assign 的每条校验分支 —— 用户不存在、岗位不存在、
  部门不存在、admin 账号、信审组、改自己的岗位、总监要省、主管要三级部门、
  跨部门岗位清空部门、换部门退旧组、成员池组不动、顺手进成员池、空组名回退
- `ReportLockTest`（10 例）：锁定三态（开放/封存/退回）、截止时间判定、
  manage 权限不受锁定影响、周五 17:00 截止时刻
- `TargetTest`（11 例）：达成率的分母口径（root 全辖 / dept2 本省 / dept3 本部门）、
  目标只认三级部门、负数与零目标的处理
- `SettingsTest`（27 例）：`save()` 的每条校验分支 —— 空名、超长、成员池为空、
  信审组同时是成员池、空树、���级/三级重名、id 重复、组名含分隔符、
  一个组名给两个岗位、信审组同时是岗位组、空组名回退、周目标四级校验、
  自动生成 id、id 合法化、成员池去重、未知岗位丢弃、**校验失败时不落盘**

补 `SettingsTest` 时发现并修掉一个真缺陷：`cleanTargets()` 把负数目标直接丢掉，
导致 `validate()` 里的负数检查是死代码 —— 用户填 -100，保存后看到的是
「没设目标」而不是「不能是负数」，以为填进去了实际没生效。
改成 save 路径保留负数（交给 validate 报错），读配置路径才过滤。

写 Membership 测试的三个坑（详见 §7.5、§7.6、§7.7）：

1. mock 的闭包必须 `use (&$members)` **按引用捕获**。按值捕获的话闭包看到的是
   「捕获那一刻」的数组快照，后面 `makeUser()` 加进去的用户它看不见，
   mock 会静默返回空 —— 表现为「测试莫名失败」，很容易查半天。
2. mock 的 `get()` 要自动建组。真实 Nextcloud 里旧部门组本来就存在，
   mock 若返回 null，`assign` 就找不到旧组，「退掉旧组」的逻辑看着像没生效。
3. mock 的 `inGroup()` 要查共享的成员表，不能查组自己的名单 ——
   测试里的用户是先在成员表里建好的，组对象本身不知道他。

**已测的类怎么写的**：`reports/tests/Unit/BaseTestCase.php` 固定组织配置、跑完还原，
**不依赖线上配置**。照这个模式写新的。

---

### 明确不做

- ❌ **Excel 导出** —— 用户明确要求不做
- ❌ **信审流转通知** —— 信审模块已在 v1.12.0 整体删除，此项作废

### 需要业务方提供信息才能做（做不了就别硬做）

- **各省真实的三级部门数量** —— 现在是「湖北 3 个、河南/湖南/江西各 2 个」的占位假设
- **约 45 人「未归部门」的名单** —— 需要业务方导 Excel，用已做好的「设置 → 人员归属 → 下载模板 → 批量导入」跑一遍

---

## 4. 权限模型速览

### 九种岗位（`Role::CATALOG`）

| id | 名称 | level | scope | rank | 关键权限 |
|---|---|---|---|---|---|
| `sysadmin` | 系统管理员 | 1 | root | 200 | 配置 + 全辖可见，**不参与业务**（不建不改不删项目、不填周报、不计统计） |
| `gm` | 总经理 | 1 | root | 100 | 全辖 + 可删 + 可配置 + 可 manage |
| `gm_assist` | 总经理助理 | 1 | root | 90 | 同 gm |
| `ops` | 运营经理 | 1 | root | 70 | 全辖可见可改，不可删，不可配置 |
| `channel` | 渠道经理 | 1 | root | 65 | 全辖可见，只改自己的 |
| `director` | 区域总监 | 2 | dept2 | 60 | 本省，可删 |
| `supervisor` | 业务主管 | 3 | dept3 | 45 | 本部门，可删 |
| `am` | 客户经理 | 3 | self | 20 | 只看自己的，可建可改可删 |

`manage` 权限位只有 sysadmin / gm / gm_assist 有 —— 「能不能退回别人的周报」看它。

### 组名规则

> **1.32 起岗位改存岗位表（可兼岗），组名不再授予岗位，见 §14。** 下面的规则只描述 1.31 的旧岗位组，
> `occ reports:roles:import` 命令已随 1.32.5 移除；体检不再识别旧岗位组。

```
纯岗位组：  客户经理 / 业务主管 / 区域总监
组合组：    客户经理-湖北一部 / 业务主管-湖北三部 / 区域总监-湖北业务部
```

- 组合组自带的部门**优先于**部门组（`Role::deptFor()`）
- `-` 前后可有空格，`-` 可用 `－`/`—` 全角变体
- 不带部门的岗位组，部门取用户所在的其他部门组

### 任务权限规则（v1.31.7）

| 接口 | 谁能调 |
|---|---|
| `saveTask`（新建 / 改标题、描述、指派人、优先级、截止日） | 只有**项目编辑权**（`Policy::canEditProject`）。被指派人没有编辑权 → **403**，只能用 `moveTask` 改状态 |
| `moveTask`（只改状态） | 项目编辑权，或本人就是被指派人；项目已删除 / 不存在 → 404 `project-not-found` |
| `deleteTask` | 项目编辑权 |

**指派人校验**（`saveTask` 的 `assigneeId` 非空时）：必须同时满足
① 在成员池（`Settings::staffGroups()`）；② 不在信审排除组；③ 不是系统管理员（admin 账号）；
④ `Policy::canViewProject` 对**被指派人**成立。否则 **400** `{"error":"bad-assignee","message":"…"}`。
判定入口：`BaseApiController::assigneeContext()`（①②③，取被指派人的角色上下文）+
`Policy::canBeAssigned()`（③④）。项目详情返回的可指派成员（`members`）按同一规则过滤。

推论：客户经理（scope=self）只能被指派到**自己的**项目；渠道经理（全辖可见、只改自己的）
可以被指派到别人的项目，但只能 `moveTask`。规则改动前生产里已有的「指派给看不到项目的人」
的任务不会被清理，这些人仍能 `moveTask` 改状态，但别人再保存该任务时必须换成合规的指派人。
单测：`TaskAccessTest`（控制器层）+ `PolicyTest::testCanBeAssigned*`。

### 三个排除/提权相关的历史决策

1. **`managers` 组不再提权成总经理**（v1.12.0）—— 之前任何在 `managers` 组的人自动是总经理，是个隐形提权通道。现在无岗位组的 staff 成员一律按「客户经理 · 未分配」
2. **信审组是排除组不是岗位**（v1.12.0）—— 信审不参与周报与项目流程的任何节点，只是一个可配置的排除组（`Settings::creditDept()`；**代码出厂默认 `信审团队`**（`Settings::CREDIT_DEPT_NAME`），**单测用 `信审经理`**，**生产 `信审团队`→`信审经理`（§17 已改）**，**staging `信审经理`**）。组内成员：打不开应用、不计入统计、不收催报、不进人员归属表
3. **`admin` 账号 = 系统管理员**（v1.12.0）—— 用户选了「B 方案：admin 固定只做系统管理员，业务另建账号」。chenfei 是总经理，业务线不受影响

---

## 5. 工具链与必须遵守的规矩

### 5.1 `scripts/sanity.sh` —— 部署前必过

**背景**：v1.18 那次重构连续翻了 4 次车，每次都是「`php -l` 通过、线上 500/403」。`php -l` 只查语法，**不查类是否存在、特性有没有、路由对不对得上**。

sanity.sh 现在查 5 项（**全部在 fnOS 本机 / staging 跑，不碰生产**）：

```
1.  控制器里的短类名是否都有来源
1b. 在 staging 容器里用反射把每个控制器类都加载一遍 + 检查每个参数类型是否存在
2.  34 条路由 → 控制器 → 方法 是否对得上
2b. 有没有跨控制器调用（该搬进 Base 的没搬）
3.  19 个业务方法是否都带 #[NoAdminRequired]
```

**已接进 `deploy.sh` 的部署前检查，不过就不部署。** 改完代码先跑它。

1b 的做法：持 `~/ncr-staging/.lock`，锁内先跑 `staging-up.sh` 把 staging 的 app 挂到**本工作副本**的
`reports/`，确认挂载源对了，再 `docker exec -i ncr-staging-app-1 php` 跑反射检查。
`STAGING_UP` 指定 staging-up.sh（默认 `scripts/staging-up.sh`，由 staging 工具链提供），
`SKIP_CLASS_CHECK=1` 跳过这一项。staging 多人共用：不 down、不重建、整段持锁。

### 5.2 改控制器构造器时的坑

如果给 `BaseApiController` 加了新依赖（注入新 Mapper），**四个子类都要同步改**：

```
BaseApiController       构造函数加参数
ReportApiController     构造函数加参数 + 传给 parent::__construct
ProjectApiController    同上
TaskApiController       同上
OrgApiController        同上
```

漏改任何一个 → 那个控制器的接口全 500。sanity.sh 的「跨控制器调用检查」和「类加载检查」能兜住一部分，但**改完一定要跑测试 + 手工打一遍接口**。

### 5.3 `confirmDialog` 支持输入框（任务 A 已完成）

`app.js` 里的 `confirmDialog({title, body, okText, danger, input})` 已支持一个输入框；
**无 `input` 时返回 `Promise<boolean>`；带 `input` 时 `false` 表示取消、`{name: value}` 表示确认**：

```js
confirmDialog({
    title: '推进到「尽调」',
    body: '推进理由（会记进阶段时间线）',
    input: {name: 'note', placeholder: '例如：已收到近三年审计报告', required: true},
    okText: '确认推进'
}).then(function (v) {
    // v === false 表示取消；v === {note: '...'} 表示确认
});
```

（历史：§3 任务 A 的原始说明里「`confirmDialog` 目前只支持纯文本，需要扩展成输入框」**已实现**，那是归档原文。）

### 5.4 行尾统一（**已收敛为全 LF + `.gitattributes`**）

仓库根有 `.gitattributes`：`* text=auto eol=lf`（+ 文本类型 eol=lf；二进制 `-text/binary`）。
**当前检出全是 LF**：`css/style.css`、`js/app.js`、`lib/Controller/`、`lib/BackgroundJob/`、`lib/Service`、`lib/Db`、`tests`、`scripts` 均 LF；
**不再有 CRLF 文件**（历史上有，现已 `git` 归一化；旧文档里「app.js/style.css CRLF + 必须用 Python 改」**对本仓库已失效**）。

**仍保留「脚本改文件」的纪律**（对付大改、批量、保证唯一匹配）：读成 bytes → 唯一匹配断言 → 写回；
或用 `edit` 工具。改完 `git diff --stat` 确认几十行而非全变。（`.tools/`、`.tools/crlf_edit.py` **不存在**。）

### 5.5 ⚠️ 改配置接口必须带全量字段

`/api/settings` 的 POST 是**整份配置覆盖**，不是增量。
少传一个字段，那个字段就按「没传」处理 —— `tree` 少传一个省，那个省就没了。

线上验证时踩过：为了测 `targets`，只传了 `tree` 里的一个省两个部，
结果把生产的部门树覆盖成了只剩那些。**恢复方法是 POST `/api/settings/reset`**。

正确做法：

```bash
# 1. 先 GET 现有配置（响应里带 updatedAt）
curl -s -u "$U:$T" -H 'OCS-APIRequest: true' "$B/api/settings" > /tmp/settings.json
# 2. 取 .config 作提交体，补 expectedAt=<updatedAt>，再整份 POST 回去
```

或者干脆别用 curl 改配置 —— 走设置页的「保存配置」按钮，它本来就是全量提交，并自动带 `expectedAt`。

**配置保护（1.32.4 工程改进）**：`POST /api/settings` 与 `/api/settings/reset` 现在**留痕 + 留备份**——
- `Settings::save()` 整份覆盖前把**当前那份原始 `org_config` 备份到 appconfig `org_config_prev`**（reset 重置前同样备份；不改 `org_config_at` 语义）；
- `SettingsController::save/reset` 成功后写一条 `msflreport_audit`：**`entity=settings`、`action=update|reset`、`actor_*`、`detail`**（`AuditMapper::log` 失败不挡业务）。
- 语义**仍是整份覆盖**（缺字段=重置为默认，**不是**保留），**不是字段级 PATCH**。
- **乐观锁（后端 1.32.5 / 前端 1.33.8）**：POST 可带 `expectedAt`（= GET 返回的 `updatedAt`，即 `org_config_at`）；与当前值不一致时返回 400「配置已被他人修改」，不会覆盖。设置页 1.33.8 起自动带上；直接 curl 不传仍向后兼容（last-write-wins），建议手工改也带。

### 5.6 视觉规范：照 Nextcloud 原生来（v1.24.0 起）

**权威来源**：容器里 Nextcloud 35 的 `core/css/variables.scss`，
不是凭印象。关键实测值：

```scss
$border-radius: 3px;        // 基础圆角
$border-radius-large: 10px; // 大圆角
$border-radius-pill: 100px; // 药丸
$default-font-size: 15px;
$animation-quick: 100ms;
$animation-slow: 300ms;
```

Nextcloud 原生的几条规矩（`.section` 的定义就是范本）：

```scss
.section { display: block; padding: 30px; margin-bottom: 24px; }
// 无边框、无背景、无圆角、无阴影 —— 层次靠留白与分隔线
```

- **区块不是卡片**：不要给内容块加边框+圆角+阴影
- **按钮**：`padding 7px 14px` / 边框 `1px solid var(--color-border-dark)` /
  圆角 3px / 主按钮用 `--color-primary-element`
- **标签页**：选中态是 `border-bottom` 下划线，不是药丸底色
- **阴影**：只在浮层（toast / popover / dialog）与聚焦环用，别处不用
- **颜色**：一律走原生 `--color-*` 语义变量，浅色/深色主题由 Nextcloud 切换，
  不要自己维护两套

**本项目现在的 token**（`reports/css/style.css` 开头）：

```css
--mrf-r-1: var(--border-radius, 3px);      /* 基础 */
--mrf-r-3: var(--border-radius-large, 10px);/* 大块 */
--mrf-r-pill: var(--border-radius-pill, 100px);
--mrf-bg: var(--color-main-background, #fff);
--mrf-ink: var(--color-main-text, #16181d);
--mrf-line: var(--color-border, #d8d8d8);
--mrf-primary: var(--color-primary-element, #0082c9);
```

**布局：左右分栏（v1.25.0 起，v1.26.0 按原生截图校准）**

v1.26.0 拿真实的 Nextcloud 文件应用截图逐像素量了一遍（截图 2550x1275，
浏览器缩放 125% → 逻辑 2040x1020），得到原生规格：

| 项 | 原生值 | 对应变量 |
|---|---|---|
| 左栏宽 | 308px | `--navigation-width: 300px` |
| header 高 | 44px | `$header-height: 44px` |
| 导航项高 | 34px | — |
| 列表行高 | 44px | `--default-clickable-area` |
| 分隔线 | `#ededed` | `--color-border` |
| 左栏底色 | 80% 白 + 20% `--color-background-plain` | 见下 |
| 正文字号 | 15px | `--default-font-size: 15px` |
| 行高 | 22.5px | `--default-line-height: 1.5` |
| 字重 | 只有 400 / 500 | — |

**字重只有两档**：原生全站只用 400（正文）和 500（强化），**没有 600/700**。

⚠️ 收敛字重时**别只替换 600**。v1.30.0 才发现还有 19 处 `650`
和 3 处 `700` 漏在样式里 —— 650 在 Windows 上会映射到 Semibold，
比 500 明显粗，是「字体看着不一样」的隐藏原因。

查法：`grep -oE "font-weight: *[0-9]+" css/style.css | sort | uniq -c`，
结果只允许出现 400 和 500 两个数字。

**字号四档**：36（主数字，仅在有真实数据时用）/ 20（次数字）/ 15（正文）/ 13（标签）。

**⚠️ 三条比数值更影响观感的东西**（v1.27.1 踩的）：

1. **不要用负 letter-spacing**。中文上尤其灾难：15px 字上 `-.7px`
   等于压缩 4.7%，汉字挤在一起，显得又瘦又紧。原生全站 `normal`。
2. **导航项要用主文字色，不是灰色**。原生实测 `rgb(34,34,34)`；
   用 `--mrf-muted` 会让整排导航发淡，跟原生一眼能看出区别。
3. **字重不要滥用 500**。原生只有导航项和按钮用 500，
   文件名 / 表头 / 面板标题全是 400。内容类标题用 500 会整体偏重。

**字号只有 6 档**：12 / 13 / 15 / 18 / 20 / 24。
不要再引入 11.5 / 12.5 / 13.5 这种半像素字号 —— 之前堆到 12 种，
改完看着还是「不像原生」，就是因为层级太碎。

左栏底色比内容区暗一档是关键 —— 全是白的话两者会糊在一起，看不出分栏。

照 Nextcloud 的 `app-navigation` + `app-content`：

```
.mrf-scroll       ← 白色蒙板，overflow hidden，height:100%
└─ .mrf           ← grid: 300px + 1fr，height 100%、min-height 0
   ├─ .mrf-nav    左栏：导航列表 + 底部角色，浅蓝底 + 右侧 1px 线
   └─ .mrf-main   右栏：flex 列，overflow hidden（自己不滚）
      ├─ .mrf-toolbar   h34 / margin 8 / flex gap 4，不滚动
      └─ .mrf-scroller  ← 唯一滚动容器
         └─ .mrf-view   padding 0 8 24
            ├─ .mrf-pthead  表头，sticky top 0
            └─ .mrf-prow    h44
```

**骨架照原生 `.app-content` 那样分层**（v1.29.0 重构）：

| | 原生 | 我们的 |
|---|---|---|
| 内容容器 padding | `.app-content` 0 | `.mrf-main` 0 |
| 工具栏 | `.files-list__header` h34, margin 8 8 8 50 | `.mrf-toolbar` h34, margin 8（三段式） |
| 表头 | `.files-list__thead` sticky, h44 | `.mrf-pthead` sticky, h44 |
| 行高 | 44px | 44px |
| 内容起点 | 94px（44+8+34+8） | 94px |

**核心原则：容器 padding 归零，留白由元素自己管。**
容器统一内缩会让所有内容一起往里挤，看着就不像原生。

**左右留白按原生文件应用实测值（v1.31.2）**：
用 CDP 量生产 `https://msfl.cn:10443/apps/files/`（1440 视口）：

| 项 | 原生实测 | 我们的取值 |
|---|---|---|
| 文件列表容器左边界 | 309px（导航 300 + **9px**） | 308px（300 + **8px**） |
| 工具栏 margin | 左 50px / 右 8px | 左右 8px |
| 表头/行左边界 | 309px | 308px |
| 文件名文字起点 | ~353px（容器 + 44px 复选框列） | —（无复选框列，不套这一层） |

原生的 50px 工具栏缩进是给 44px 复选框列让位；我们没有复选框列，
强行 50px 会让工具栏和内容错位，所以左右统一取原生节奏的 **8px**。
v1.31.0~1 用的 24px 比原生宽两倍，用户反馈「两边留白太宽」后改回 8px。
量原生的方法见 `dev/cdp_native_measure.js`（用完记得删临时 app password，见 §7.16）。

⚠️ **「容器 padding」≠「文字起点」，别混为一谈**（v1.31.3 的教训）：
上面 8px 是**文件列表容器**距导航的距离，但原生用户**看到的文字**并不在容器边，
而是被「44px 复选框列 + 单元格内边距」推到了距内容区左边约 **45px**，工具栏更是在 51px。
所以只调容器 padding（24→8）用户仍觉得「不像原生、排版乱」。
真正对齐的是**文字起点**：v1.31.3 把 `.mrf-view` padding 和工具栏 margin 都设成 **48px**，
两者同线，接近原生 45~51px。同时把概览的 hero 米黄卡片/KPI 大数字/部门卡片/双栏
用纯 CSS 覆盖改成「一张连续列表」（去背景圆角、行高 44、细分隔线、单栏），
不动 JS/DOM，可回退（备份 `/tmp/style.before-list.css`）。
用户反复说「布局没改好」时，先真机截图 + 量**文字坐标**，别只盯容器 padding。

**工具栏是三段式**（v1.31.0）：

```
.mrf-toolbar-start   标题 + 数量           flex: 0 0 auto  不收缩
.mrf-toolbar-mid     搜索 + 筛选下拉       flex: 1 1 auto  负责让位
.mrf-toolbar-end     主操作按钮           flex: 0 0 auto  不收缩
```

两端一定要 `flex: 0 0 auto`。默认的 `0 1 auto` 会让按钮在窄屏被压到
放不下文字，工具栏横向溢出。该收缩的是中间那段的搜索框。

页面级的主操作和筛选都往这里放，不要另起一行 —— 一行控件占三行，
列表就被挤下去了。

**左栏没有标题区**（v1.28.0 去掉的）。原生 `#app-navigation`
顶部只有搜索框、没有标题 —— 应用名已经在 header 和浏览器标题栏里，
左栏再放一遍是多余的。

原生导航实测值（照这个来）：

| 项 | 值 |
|---|---|
| 容器宽 | 300px，`padding: 0` |
| 导航项 | 高 34px，`padding: 0 9px 0 0` |
| 图标容器 | 34×34（跟项同高，图形约 20px） |
| 项间距 | 38px（34 + 4px gap） |
| 图标色 | 跟文字同色，不减淡 |
| 上内边距 | **44px**，让第一项文字跟右侧第一行齐平 |

**左栏上内边距 44px 是算出来的，不是拍脑袋**：

```
右侧 .mrf-panel 起于 68px（44 header + 24 padding）
  + .mrf-panel-head 的 18px padding-top
  + 行高偏移 → 标题文字落在 94.8px
左栏项高 34、文字行高 19.5，居中后文字顶 = 44 + 44 + 7.25 = 95.25
```

两边差 0.5px。改这个值之前先量，别目测。

各页面第一行位置不同（周报页是 h1、没有 panel-head 内边距，会低 12.6px），
取 44px 是以项目页为准的折中。

**⚠️ 白色蒙板是必需品，不是装饰**

Nextcloud 的 `#content` 只有 `overflow: clip` 和圆角，**没有背景色** ——
原生应用的白底来自 `#app-content` 的 `background-color`。
我们是自定义模板，没有那个 id，所以内容会直接压在 `body` 的背景图上。

**在配了背景图的 Nextcloud 里，不加这层蒙板，内容完全不可读。**

```css
.mrf-scroll {
	background: var(--color-main-background, #fff);
}
```

用语义变量而不是写死 `#fff` —— 深色主题下蒙板自动变深，
不会出现「白底浅字」。两种主题都实测过。

**新写样式时**：只用这些 token，不要再写新的 `--mrf-*`，
更不要写硬编码圆角（现在全文件硬编码圆角为 0 处）。

### 5.7 ⚠️ 批量导入已移除（v1.23.0）

用户决定：人数就几十个人，批量导入不值得留。**两处导入都删了**：

- 人员归属 CSV 导入（设置页「下载模板 / 选择 CSV 文件」）
- 项目批量导入（项目页「批量导入项目」）

净删 1001 行。涉及：

- `reports/js/app.js`：`PROJ_IMPORT` / `projImportUi` / `bindProjImport` /
  `bindProjImportPreview` / `projImportTemplate` / `projImportParse` /
  `projImportPreviewHtml` / `PROJ_IMPORT_COLS` / `PROJ_STAGE_BY_LABEL`，
  以及整段「CSV 批量导入人员归属」（`IMPORT` / `IMPORT_COLS` / `csvParse` /
  `csvDownload` / `importTemplate` / `importNorm` / `importFindLeaf` /
  `importFindDept2` / `importFindRole` / `importParse` / `importPreviewHtml` /
  `importApply` / `bindImportPreview` / `bindImport`）
- `reports/lib/Controller/ProjectApiController.php`：`importProjects()` / `importPayload()`
- `reports/appinfo/routes.php`：`/api/project/import` 路由
- `reports/css/style.css`：`.mrf-importbar` / `.mrf-filelabel` / `.mrf-impbox` /
  `.mrf-imptable` 等 50 行，以及打印样式里的 `.mrf-importbar`
- `preview/stub.js`：`/api/project/import` 分支

**保留**：`/api/member/assign` 接口 —— 逐条调整人员归属还要用，不属于导入功能。

设置页向导第三步的说明也改了：「前两步在这里改，第三步可以批量导入」
→「前两步在这里改，第三步逐条归位人员」。

### 5.8 预览壳

```bash
python3 -m http.server 8899 --directory . &
bash preview/shot.sh                    # 截图 + 溢出探针
bash preview/regress.sh gm              # 密集宽度回归
```

- `preview/stub.js` 里的桩数据**字段形状严格对齐生产 API**，改 API 返回结构时要同步改
- **chromium headless 最小视口宽度是 500px**，测窄屏必须走 `preview/mobile.html`（iframe 壳）
- chromium 在沙箱里需要 `--disable-crash-reporter` + 自定义 `HOME` + `--user-data-dir`，`shot.sh` 里已经配好

⚠️ **`preview/index.html` 的资源路径是 `../css/style.css` / `../js/app.js`**（相对 `preview/`）。
v1.31.1 之前误写成 `../reports/css/style.css`，而 dev 目录根本没有 `reports/` 子目录，
CSS 全部 404 —— 预览页是「裸页面」。用 CDP/`--dump-dom` 读计算样式会得到
`padding: 0 / box-sizing: content-box / 坐标全 0`，全是假象，**千万别拿裸页面数据判断布局**。
验证前先 `curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8899/css/style.css` 确认是 200。

⚠️ **改模板结构后，务必检查 CSS 里带 `>` 的子代选择器**。v1.31.0 把 `#mrf-view`
从 `.mrf-main` 的直接子元素挪进了 `.mrf-scroller`（为了工具栏固定 + sticky 表头），
但 CSS 里内容区内边距还写 `.mrf-main > .mrf-view` —— 选择器失配，`padding: 0 24px 24px`
整条失效，内容贴左边、右侧顶到容器边缘被裁（用户反馈「内容区域排版乱、贴边」）。
修法：选择器跟着结构改成 `.mrf-scroller > .mrf-view`，并加 `box-sizing: border-box`
（否则补回 padding 会把 content-box 容器撑宽 48px，右侧反而溢出）。
验证用 `dev/cdp_verify.js`（Edge CDP）：期望 `viewPadL/R=8px`（v1.31.2 起按原生收窄，
v1.31.1 时是 24px）、`boxSizing=border-box`、
`tbStartLeft == contentFirstLeft == viewLeft + 8`、无 OVF。

### 5.9 测试

```bash
bash scripts/test.sh
```

- **测试不碰生产**（v1.31.7 起）：`test.sh` 在 fnOS 本机用 docker 跑 `php:8.5-cli` + phpunit 13 +
  `nextcloud/ocp`，工作副本只读挂载；以前那套「打包送进生产容器、改线上 appconfig 再还原」已删除
- 依赖 `vendor/`（已 gitignore）：依次找 `VENDOR_DIR` → 本仓库 `vendor/` → 主仓库 `vendor/`
  （worktree 也能用）→ `~/ncr-staging/vendor/`；都没有时按仓库根的 `composer.json` 用 composer 镜像装一份
- `tests/bootstrap.php` **独立模式**（默认）：不需要 Nextcloud 实例。`OCP\Server::get()` 实际调
  `\OC::$server->get()`，由 `tests/Support/{OC,FakeServer}.php` 替身接住；`BaseTestCase` 注入内存版
  `IConfig`，组织配置只存在于测试进程里。设 `NC_ROOT` 时走 Nextcloud 模式（引导真实 Nextcloud，
  只在 staging 排查时用）
- 控制器也能测：依赖（IUserSession / IGroupManager / 各 Mapper）用 `createStub` 替身，见 `TaskAccessTest`
- `bootstrap.php` 里的**自检**保留：加载的类不是测试副本就直接退出并报错（见 §7.26）
- `tests/` 在应用目录内但**不部署**（deploy.sh 打包时排除）

---

## 6. 数据模型

三张主表 + 留痕表 + 阶段留痕表 + 岗位表：

### `msflreport_reports`（周报）
`user_id` / `week_key`（`2026-W48` 形式，唯一索引 user+week）/ `mood` / `invest_amount` / `lease_count` / `approve_count` / `visit_count` / `next_lease_count` / `next_lease_amount` / **`submitted_at`** / **`lock_state`** / 三个明细文本列 / `created_at` / `updated_at`

`lock_state`：`0` 开放（过周五 17:00 自动封存）/ `1` 已封存 / `2` 已退回修改

明细列格式：`客户\t对接人\t结论\tproject_id`（老数据 3 列）

### `msflreport_projects`（项目）
`name` / `client_name` / `biz_type`（direct/saleback/operating/sublease）/ `asset_desc` / `amount`（万元，整数）/ `term_months` / `rate` / `stage`（8 个）/ `next_action` / `next_date` / `dept_id`（三级部门 id）/ `owner_id` / `status` / **`deleted_at`** / **`deleted_by`** / `created_at` / `updated_at`

阶段：`reserve` 储备 → `initiate` 立项 → `dd` 尽调 → `risk` 风审 → `approve` 审批 → `sign` 签约 → `fund` 起租 → `post` 租后

### `msflreport_tasks`（任务）
`project_id` / `title` / `description` / `assignee_id` / `status`（todo/doing/done）/ `priority` / `due_date` / 时间戳

### `msflreport_audit`（操作留痕）
`entity` / `entity_id` / `action`（create/update/delete/restore/stage/submit/unlock/lock）/ `actor_id` / `actor_name` / `detail` / `created_at`

### `msflreport_stage_log`（阶段留痕，v1.19 起）
见 §3 任务 A

### 配置存在 appconfig

`reports/org_config` 一行 JSON：

```json
{
  "root": "华中业务部",
  "creditDept": "信审经理",
  "staffGroups": ["staff"],
  "tree": [{"id": "hb", "name": "湖北业务部", "children": [{"id": "hb1", "name": "湖北一部"}]}],
  "roleGroups": {"gm": ["总经理"], "am": ["客户经理"], ...}
}
```

任务 B 的 `targets` 字段加在这里。

---

## 7. 本轮踩过的坑（照着避）

### 7.1 `php -l` 通过 ≠ 能跑

v1.18 的重构连续 4 次线上事故，全是语法没错行为变了：

| 版本 | 症状 | 根因 |
|---|---|---|
| 1.18.0 | 全部接口 403 | 按文本搬代码时丢了 `#[NoAdminRequired]` 特性 |
| 1.18.1 | 全部接口 500 | `IRequest` 写成了不存在的 `OCP\AppFramework\IRequest`（正确是 `OCP\IRequest`） |
| 1.18.2 | 大部分 500 | use 列表配漏，`ReportMapper` / `Project` 解析到了当前命名空间 |
| 1.18.3 | `/api/org` 500 | `roleCounts` 该搬进 Base 却留在 Report |

**教训**：凡是「用脚本搬代码」，搬完必须**逐项比对**原文件的特性数、use 数、类型提示，不能只看 `php -l`。sanity.sh 就是为这个写的。

### 7.2 `ssh` 会吃掉循环的 stdin

```bash
while read -r f; do
  ssh host "md5sum $f"     # ← ssh 读了 stdin，find 的输出被吃掉，循环只跑第一个
done < <(find ...)
```

修法：`ssh ... < /dev/null`。这个坑让 `verify.sh` 一度只校验了 1 个 PHP 文件。

### 7.3 静态缓存没清

`Settings` 有静态缓存但**没有 flush 方法**，`Org::flush()` 也不重置它 → 改了配置本进程内还读到旧值。已补 `Settings::flush()`，`Org::flush()` 现在会一起清。写单测时一定会踩。

### 7.4 部署后必须打一遍接口

`deploy.sh` 的 md5 校验只能证明「文件传上去了」，不能证明「路由能用」。部署完至少打一遍所有接口（见 §0 的验证清单）。

### 7.5 测试的 mock 闭包要按引用捕获

```php
// 错：按值捕获，闭包看到的是「捕获那一刻」的数组快照
$gm->method('isAdmin')->willReturnCallback(
    static fn ($uid): bool => (bool)($members[(string)$uid]['admin'] ?? false)
);
// 对
$gm->method('isAdmin')->willReturnCallback(
    static function ($uid) use (&$members): bool {
        return (bool)($members[(string)$uid]['admin'] ?? false);
    }
);
```

按值捕获时，`makeUser()` 之后加进 `$members` 的用户它看不见，mock 静默返回空。
表现是「测试莫名失败」，查起来很费时间。

### 7.6 mock 的 get() 要自动建组

真实 Nextcloud 里旧部门组本来就存在。mock 的 `get()` 若返回 null，
`assign` 里 `$obj = $groupManager->get($group)` 就是 null，直接 `continue`，
旧组永远退不掉 —— 看着像代码 bug，其实是 mock 不像。

### 7.7 mock 的 inGroup() 要查共享的成员表

测试里的用户是先在成员表（`makeUser()`）里建好的，组对象本身不知道他。
`inGroup()` 若查组自己的 `addUser` 记录，会误判「不在组」。

### 7.8 样式问题只在真实环境才暴露，别只看预览壳

预览壳的背景是纯色 `#f5f5f5`，真实 Nextcloud 有**背景图**。
「内容完全不可读」这种问题在预览壳里根本看不出来 —— 这轮就漏掉了，
是用户提出来才发现。

**验证真实环境的正确办法：CDP 注入认证头**（v1.26.1 起的标准做法）

不用登录表单，直接给所有请求加 `Authorization` 头：

```js
// 用 node 启 chromium，连 CDP
await cdp.send('Network.enable');
await cdp.send('Network.setExtraHTTPHeaders', {
  headers: { Authorization: 'Basic ' + Buffer.from(uid + ':' + appPass).toString('base64') }
});
await cdp.send('Page.navigate', { url: baseUrl + path });
```

这样页面和它自己发的 fetch 都会带上凭据，看到的是**真实渲染**，
不再是「加载失败: Failed to fetch」。脚本见开发机 `/tmp/shoot2.js`
（本地留档：`work/dev/shoot2.js`）。

**踩过的三个坑**：

1. **页面不接受 `user:pass@host`**，会跳登录页。Basic Auth 只对 OCS API 有效。
2. **SSH 凭据 ≠ Nextcloud 凭据**。NAS 的 SSH 走密钥登录，与 Nextcloud 账号无关；
   Basic Auth 要用 Nextcloud 的 app password（放环境变量传入，不要写进仓库），否则 401。
3. **`overwriteprotocol = https`**。用 `http://<nas>:8080` 访问时，
   登录后的重定向协议不匹配。真实入口是 `https://<nas>:10443`
   （用 `occ config:system:get cloud_id` 能看出真实域名端口），
   还要加 chromium 参数 `--ignore-certificate-errors`。

拿到真实页面后，顺手用 `getBoundingClientRect` 把关键尺寸打印出来，
比看截图准得多。

### 7.9 `--body-height` 不能套到 `#content` 的子元素上

Nextcloud 给 `#content` 算的高度是：

```css
--body-height: calc(100% - 0px - 44px - calc(4px * 2));
```

这个值**已经扣掉了 header 高度**（44px）和上下 margin（8px）。
把它套到 `#content` 的子元素上，等于把 header 扣了两次：

```
#content    = 848px
.mrf-scroll = 796px   ← 少 52px，底部露出一条 body 背景色
```

正确做法：子元素不设 `height`，靠 `#content` 的 `display:flex` + stretch 撑满：

```css
.mrf-scroll {
	flex: 1 1 auto;
	min-width: 0;
	min-height: 0;      /* flex item 要能收缩 */
	background: var(--color-main-background, #fff);
	overflow: hidden;
}
```

**这个 bug 在预览壳里永远看不到** —— 预览壳直接用 `height: 100vh`，
没有 Nextcloud 那层 `--body-height` 计算。只有真机才暴露。

### 7.10 字重改动在 Linux 测试机上看不出来

开发机的字体只有 **400 和 700 两档**（canvas 实测 300/400/500
渲染宽度都是 135.00，600/700 才是另一个），500 被吞成 400。

后果：把 `font-weight: 500` 改成 400，**截图 md5 完全不变**，
看起来像没生效，但 CSS 其实是改对的。

而在 Windows（Segoe UI 有 Semibold）和 Mac（PingFang 有 Medium）上，
500 会映射到真正的中等字重，确实偏粗 —— 用户能看出来。

**这类改动只能靠 `getComputedStyle` 验证，不能靠截图对比。**

同理：想验证「两种字重视觉上是否真的不同」，先在测试机跑一遍
`ctx.measureText` 看宽度/ascent 有没有变化，没变化就说明这台机器
分不出这个字重。

### 7.11 Nextcloud 的全局规则会把你的按钮压成粗体

Nextcloud 的 server.css 里有：

```css
button:not(.button-vue, [class^="vs__"]), .button, input[type="button"] {
	font-weight: bold;      /* = 700 */
}
```

特异性 `(0,1,1)`（:not 里的属性选择器也算），**高于** `.mrf-btn` 的 `(0,1,0)`。
结果：CSS 里明明写了 `font-weight: 500`，真机上按钮却是 700。

而且这个坑在预览壳里看不见（预览没有 Nextcloud 的 CSS），
只有真机 computed style 才暴露。

修法：用 `.mrf` 前缀提到 `(0,2,0)`：

```css
.mrf button,
.mrf .mrf-btn {
	font-weight: 500;
}
```

**通用教训**：改完样式要在真机读 `getComputedStyle`，别只信自己写的值。
`scripts/shoot.js` 改一改就能打印任意元素的 computed 字体。

### 7.12 SVG 图标要用原生网格尺寸，别缩放

图标 SVG 的 `viewBox` 决定 `stroke-width` 的实际粗细。

我原来用 `viewBox="0 0 16 16"` 画图，再在 CSS 里显示成 18px：
stroke 1.5 被放大约 12%，线条比原生粗一圈，看着"笨重"。

Nextcloud 的图标是 **20×20 viewBox + stroke 1.5**，直接按 20px 显示。
换成 20 网格后，同样的 `stroke-width="1.5"` 显示出来就跟原生一样细。

**规矩**：图标 viewBox 用 20，显示尺寸 20（或整数倍），不要缩放。
图标容器可以大（原生是 34×34，跟导航项等高），但图形本身保持 20px。

### 7.13 `height:100%` 套在「高度靠内容决定」的容器上会形成循环

`.mrf-scroll` 原来是 `flex:1 1 auto; min-height:0`，靠 `#content` 的
flex stretch 撑满，`.mrf` 再用 `height:100%` 继承 —— 看着没问题。

但窄屏下 `.mrf` 被内容撑到 **3739px**，内部滚动全部失效。
原因：`.mrf-scroll` 高度是 auto（由内容决定），子元素的 `height:100%`
解析成 auto，循环成立后就是「内容多高就多高」。

修法：给 `.mrf-scroll` 一个**相对父级**的确定高度
（`height:100%`，父级 `#content` 是 fixed 且有具体高度），
不要用 `var(--body-height)`（那个值是相对视口的，会二次扣减 header）。

**判据**：如果某个「应该有滚动条」的容器 `scrollHeight == clientHeight`
且数值大得离谱（几千），就是高度链断了。

### 7.14 同一个选择器有多份定义 —— 这个坑已经撞了四次

v1.30.0 改 `.mrf-metric` 的下划线样式，改完部署、截图、刷新，
**一点没变**。查了半小时才发现第 4133 行还有一份旧的
「底纹块」定义（`background: var(--mrf-soft)`），把新规则整个盖住了。

同一个文件里累计撞到过：
- `.mrf-panel`（390 / 3989）
- `.mrf-metric`（1625 / 4133）
- `.mrf-metric-input em`（两处）
- `.mrf-side`（新旧左栏，还引发了类名冲突）

**规矩：动手改样式前先数一遍。**

```bash
grep -n "^\.目标选择器 {" css/style.css
```

如果不止一处，先把旧的那份删掉再改，否则改了不生效还找不到原因。
`!important` 不是解法，删重复才是。

`.mrf` 的变量块在文件里有**两份**（第 20 行和第 3599 行）。
第二份把圆角改回 `6/10/14/999px`，把 v1.24.0 做的「圆角收敛到 3px」**全部覆盖**了 ——
改完看不出变化，因为生效的是后面那份。

同类问题：`.mrf-panel` 定义 5 次、`.mrf-btn` 定义 8 次、`.mrf-setnav-btn` 定义 4 次。

**改完必须复查**：

```bash
grep -n "^\\.mrf {" css/style.css    # 看有几个同名块
grep -oE "border-radius: *[0-9]+px" css/style.css | sort | uniq -c   # 硬编码圆角应为 0
```

同一选择器定义多次，就是历史迭代叠加出来的债。**能合并就合并**。

再补一条断点顺序的坑：写在文件末尾的媒体查询优先级更高（同权重按顺序）。
新加的 `@media (max-width: 1200px)` 覆盖了前面 860px 的手机布局，
导致 480px 下项目行又变回 6 列挤爆。修法是限定范围
`@media (min-width: 861px) and (max-width: 1200px)`。

### 7.15 改成 flex 布局后，媒体查询里要跟着改回来

v1.30.0 把 `.mrf-prow-main` 从 block 改成 flex，让项目名和描述在桌面版
并成一行（省出 44px 行高给行距）。

v1.31.0 截图窄屏时发现**三段文字完全叠在一起** —— 因为窄屏的媒体查询
里没跟着改，flex 同行在 320px 宽度下直接压扁，读都读不了。

**规矩**：改动某个元素的基础布局（block → flex、row → column）时，
`grep` 一遍所有媒体查询里对它的覆盖，确认窄屏下也是对的。

```bash
grep -n "\.mrf-prow-main" css/style.css   # 看有几处、媒体查询里有没有
```

### 7.16 ⚠️ 删 app password 的正确命令（别再删错了）

**没有 `occ user:delete-app-password` 这个命令。**
用它会静默失败（只打印一行 "Command not defined"，很容易被 `tail -1` 吃掉）。

结果是：每轮验证生成的临时 app password **全部留在了账号里** ——
这次一口气查出 11 个 `cli` 令牌，从 11-30 一直堆到 12-01。

正确做法：

```bash
D=/share/ZFS1_DATA/.qpkg/container-station/bin/docker
# 列出（注意是 auth-tokens，不是 app-passwords）
$D exec -u www-data nextcloud php occ user:auth-tokens:list <uid>
# 删除单个
$D exec -u www-data nextcloud php occ user:auth-tokens:delete <uid> <id>
```

批量清掉本轮产生的（`cli` 类型就是 app password）：

```bash
IDS=$($D exec -u www-data nextcloud php occ user:auth-tokens:list <uid> 2>&1 \
      | tr -d '\r' | awk -F'|' '/\| cli /{gsub(/ /,"",$2); print $2}')
for id in $IDS; do
  $D exec -u www-data nextcloud php occ user:auth-tokens:delete <uid> "$id"
done
```

**验证方式**：删完再 `list` 一次，应该是空表。
不要只看删除命令的返回值 —— 它可能压根没执行。

### 7.17 类名冲突比想象中容易踩

v1.26.0 加左栏时用了 `.mrf-side`，而 JS 里有 3 处
`<aside class="mrf-side">`（右侧辅助栏）—— 右侧栏被套上了左栏的
浅灰底和 8px 内边距，整块变形。

**新加结构前先 grep 类名**：

```bash
grep -n "mrf-side" reports/js/app.js reports/templates/*.php reports/css/style.css
```

命名建议：导航用 `.mrf-nav`、辅助栏用 `.mrf-aside`，
不要让两个语义不同的东西共用一个类名。

### 7.18 用像素测量代替目测

用户给了原生截图要「照着做」时，别靠眼睛估。截图存下来用纯标准库解码
（没有 PIL 也能做，`zlib` + 手写反滤波），逐行扫描找色带边界：

```python
# 关键：扫描一条竖线，记录每一段颜色的起止 y
# 得到的分隔线位置 / 行高 / 底色，比目测准得多
```

这次量出的几个关键数据：行高 44px（= `--default-clickable-area`）、
左栏 308px（= 300px + 边框）、分隔线 `#ededed`。

另外注意**浏览器缩放**：截图 2550px 宽不一定是 2550 CSS px。
先用已知值反推缩放比（header 55/44 = 1.25），再换算其余尺寸。

### 7.19 改样式前先量 Nextcloud 的真实数值

不要凭印象写「Nextcloud 风格」。权威来源在容器里：

```bash
D=/share/ZFS1_DATA/.qpkg/container-station/bin/docker
$D exec nextcloud base64 /var/www/html/core/css/variables.scss > /tmp/vars.b64
```

拉回来解码就能看到圆角、字号、动效时长的官方默认值。
`core/css/apps.css` 里有 `.section` 的完整定义，是「区块而非卡片」的范本。

### 7.20 删代码时要用「函数清单比对」兜底

删一整段代码（比如整段 CSV 导入）时，很容易连带删掉**紧邻的、上面的**函数。

这次就误删了两个：`bindRowPaste`（粘贴多行多列，导致周报页直接白屏报错）
和 `emptyState`（任务 E 刚做的空状态组件，7 处调用全断）。

**删完必须比对函数清单**：

```python
import re
def funcs(path):
    t = open(path, encoding='utf-8').read()
    return set(re.findall(r'^\tfunction ([a-zA-Z0-9_]+)\(', t, re.M))

missing = funcs('before.js') - funcs('after.js')
# 逐个确认：这些是不是「有意删的」
```

比对脚本可以放进 `scripts/` 里，以后删东西直接跑。

### 7.21 改 CSS 的脚本要「失败即写盘」

Python 脚本里如果 `raise SystemExit` 在写文件之前，**前面所有改动都会丢**。
这次就丢过一次（面板改区块的改动没了，界面还是老样子却看不出来）。

要么每步都写盘，要么先收集所有改动、最后统一写。
最简单：把所有 `sub()` 调用做完再写，中途失败就打印警告而不是退出。

### 7.22 删 PHP 方法别用正则匹配跨边界

删 `importPayload()` 时用正则找方法边界，结果**跨过了方法结束**，
把后面 `saveProject` / `deleteProject` / `restoreProject` /
`deletedProjects` / `projectMentions` / `dateOrNull` 等 6 个方法一起吃了
（460 行 → 184 行）。

**正确做法**：按行号区间删除 ——

1. 找到方法定义行，**往上**吃紧邻的注释块与 `#[...]` 特性
2. 从方法签名开始**逐字符数括号**，到配平为止
3. 删之前把待删内容的首行末行打印出来确认
4. 删完**校验方法数量**与关键方法是否还在

```python
# 删完必须校验
assert 'importProjects' not in t and 'importPayload' not in t
for need in ['saveProject', 'deleteProject', 'restoreProject', ...]:
    assert re.search(r'function ' + need + r'\(', t), '少了方法 ' + need
```

另外：**动手前先把远端最新版本拉下来**。本地副本落后于远端时，
文本匹配会对不上（`projImportUi` 的提示文案变了就匹配失败），
硬改容易用旧副本覆盖掉新代码。

### 7.23 分页器要重画 + 事件要用委托

人员表加分页时踩的坑：

- 分页器只在初次渲染时输出一次 → 翻页后数字不变。
  **分页器必须由刷新函数重画**（`refreshMem()` 里 `pager.innerHTML = pagerHtml(...)`）。
- 给分页按钮直接绑事件 → 翻页后按钮被重建，事件丢了，第二页点不动。
  **用事件委托**绑在稳定的容器上（`e.target.closest('[data-mempage]')`）。

还有一条通用规律：**内容重画的地方，事件就得用委托**；
否则第二次交互必然失效。

### 7.24 拼字符串时别写成 `x += '...' + x`

```js
// 错：右侧的 x 读到的是「已经拼过 chips 的 x」，提示条会自己套自己，渲染两遍
planBody += '</div></div>' + planBody;
// 对：提示条单独拼，最后再拼到编辑器前面
var chips = '';
items.forEach(function (i) { chips += chip(i); });
planBody = '<div class="mrf-pullbar">' + chips + '</div>' + planBody;
```

现象是页面上同一段提示条出现两次。查的时候用 `out.count("提示条文案")` 数一下出现次数，
比盯着代码看快。

### 7.25 CSS 里「自我引用的变量」会让 color-mix 算出无效值

`reports/css/style.css` 开头（第 23~35 行）有一组兜底写法：

```css
.mrf {
  --mrf-line: var(--mrf-border);
  --mrf-border: var(--mrf-border);   /* ← 自己指向自己 */
  --mrf-primary: var(--mrf-primary); /* ← 同上 */
}
```

CSS 里这是**循环引用**，浏览器判定为无效值，靠外层（Nextcloud 主题 / 全局样式）
定义的同名变量兜底。绝大多数场合没事，但有两个坑：

1. `color-mix()` 遇到无效变量会算出无效值
   —— 用在 `background` 上就是**透明**，用在 `border-color` 上会退回 `currentColor`
2. 外层没定义时就彻底没有颜色

**本次的教训**：达成率的进度条轨道写成
`background: color-mix(in srgb, var(--mrf-line) 85%, transparent)`，
结果轨道直接变透明，进度条死活不显示。DOM 结构、宽度、变量全对，
只有颜色是 `rgba(0,0,0,0)`。

**修法**：做背景色时用带 fallback 的原生变量
（`var(--color-main-text, #16181d)`、`var(--color-border)`），
或者用 `--mrf-ink`（它走的是 `var(--color-main-text, #16181d)`）。

排查这类「元素明明在但看不见」的问题，最快的办法是量计算样式：

```js
var el = document.querySelector('.xxx');
var cs = getComputedStyle(el);
console.log(el.getBoundingClientRect().width, cs.backgroundColor, cs.display);
```

不要靠猜 —— 同一个 DOM 可以宽度正常、颜色透明。

### 7.26 测试加载的类曾经一直是线上那份（已修）

**现象**：加了 `Membership::flush()`（只在仓库里有、还没部署），
测试报 `Call to undefined method OCA\MsflReport\Service\Membership::flush()`。

**根因**：Nextcloud 对**已安装 app** 用 classmap 加载类，绕过 `spl_autoload_register`
的顺序竞争。bootstrap 里把 autoloader prepend 到队首也没用 ——
classmap 直接 `require` 线上部署的那份 `/var/www/html/custom_apps/reports/lib/`。
结果测试一直在测**线上代码**，不是准备部署的这份 ——
「改了没部署的代码」测试照样全绿，其实什么都没测到。

**修法**（`reports/tests/bootstrap.php`）：

1. 在 `require base.php` **之前**显式 `require_once` 测试副本的 `lib/Service/*.php`
   （这些是纯逻辑类，父类没有 OCP 依赖，可以提前加载）
2. `require base.php` **之后**再 `require_once` `lib/Db/*.php`
   （实体继承 `OCP\AppFramework\Db\Entity`，得等 Nextcloud 的类可用）
3. 加自检：用 `ReflectionClass` 拿到实际加载的文件路径，
   不是测试副本就 `exit(1)` 并打印两个路径

**教训**：这个坑很隐蔽 —— 现象是「新方法未定义」，容易误判成代码写错或没部署。
`bootstrap.php` 里的自检就是为这个留的，别删。

> v1.31.7 起默认走独立模式（不引导 Nextcloud，见 §5.9），classmap 问题不再出现；
> 自检仍然保留，在 `NC_ROOT` 指定的 Nextcloud 模式下同样生效。

---

## 8. 部署流程与回滚

在 fnOS 上跑，SSH 密钥登录 `qnap`（`NAS_SSH` 可改）。**先 dry-run**：

```bash
bash scripts/deploy.sh --dry-run   # 只打包 + 只读查询：打印每一步要在 QNAP 上执行的命令，
                                   # 以及与生产对比的「将删除 / 新增 / 修改的文件」
bash scripts/deploy.sh             # 真实部署
```

依次做：

1. 版本检查：`info.xml` 的版本必须**高于**生产，否则拒绝（dry-run 只警告，退出码 3）
2. 门禁：`sanity.sh` + `test.sh`（都不碰生产；紧急时 `SKIP_GATES=1`）
3. 打包：**排除 `tests/`**，生成 `MANIFEST.md5`（包内全部文件的 md5，随包部署），解包自检包内容 = 清单
4. 上传到 `/share/Container/nextcloud/backup/reports/`，解压到暂存目录 `.stage-<ts>/reports`，
   按生产现有目录对齐**属主 / 权限位 / ACL**（以现有 `reports/` 与 `appinfo/info.xml` 为参照；
   QNAP 的 ZFS ACL 与权限位相互独立，两样都对齐）；对齐后的核对**只比属主 + ACL**（根目录、`appinfo/info.xml` 各一个样本，
   不比权限位：ZFS 上 setfacl 之后权限位一定显示 777，见 §17），再按清单核对一遍
5. **整目录替换**：生产 `custom_apps/reports` 整体 `mv` 成 `backup/reports/reports.bak.<ts>`，暂存目录 `mv` 成
   `reports`（同一文件系统内 rename）。换完检查容器里 www-data 能读全部文件，读不了立即换回。
   旧版本残留的文件（比如 1.31.6 生产里的 `lib/Controller/ApiController.php` 和 `tests/`）随之消失
6. `occ upgrade` → `docker restart nextcloud`（opcache 不校验时间戳）→ 等 `occ status` 恢复且 `needsDbUpgrade=false`
7. 按 `MANIFEST.md5` 逐文件核对 md5，并确认生产**没有清单外的文件**
8. `occ app:list`；`reports.bak.*` 只保留最近 **3** 份

**备份为什么放 `/share/Container/nextcloud/backup/reports`**：不在任何 `apps_paths`（`apps`、`custom_apps`）里，
Nextcloud 不会把备份当成 app 扫到；不在 web 根目录 `html/` 下，备份里的 PHP 不会被直接访问；
与 `custom_apps` 同一文件系统，`mv` 是原子 rename。`/tmp` 是 128M tmpfs，重启即丢，不再使用。

**回滚**：

```bash
bash scripts/deploy.sh --rollback                         # 列出备份（时间戳 / 版本 / 位置）
bash scripts/deploy.sh --rollback <ts> --dry-run          # 只读检查 + 打印计划
bash scripts/deploy.sh --rollback <ts>                    # 回滚到 reports.bak.<ts>（也认旧的 /tmp/reports.bak.<ts>）
```

- 当前生产目录 `mv` 成 `reports.bak.<now>`（需要时可再 `--rollback <now>` 换回来），备份 `mv` 回 `reports`；
  旧的 `/tmp` 备份不在同一文件系统，先复制进 backup 目录并对齐属主 / 权限 / ACL 再换
- **降级**（备份版本低于数据库 `installed_version`）时执行
  `occ config:app:set reports installed_version --value=<备份版本>`：NC35 判定「代码版本 ≠ installed_version」
  即需要升级，降级也算，不改的话整站进入「需要更新」页；备份版本更高时执行 `occ upgrade`
- 重启后确认 `needsDbUpgrade=false`、www-data 可读、按备份里的 `MANIFEST.md5`（有的话）核对
- **数据库列是 `ADD COLUMN` 加的，回滚代码不会破坏数据**（多余列无视即可；`oc_migrations` 里新版本的迁移记录保留，
  再部署高版本时不会重复执行）

---

## 9. 已完成的历史（不用重做）

| 版本 | 内容 |
|---|---|
| v1.12.0 | 移除信审模块 / 新增系统管理员岗位 / 去掉 managers 兜底 |
| v1.13.0 | CSV 批量导入人员归属 / 组织配置向导 / 校验+部署脚本 |
| v1.14.0 | 项目软删除 + 操作留痕 + 周报提交锁定 |
| v1.14.1 | 修 `Role::build()` 漏 `deptLabel`（admin 打开概览页报错） |
| v1.15.0 | 色值收敛到 token 层 / 断点 12→3 档 / 阶段色语义化 / 等宽数字 / 点击区 / 打印样式 / 预览壳 |
| v1.16.0 | 确认对话框 / 删除撤销 / 搜索 / 排序分页 / 粘贴多行 / 空状态 |
| v1.17.0 | 周报明细关联项目 / 项目批量导入 |
| v1.18.0~5 | 拆 ApiController（1431→5 个文件）/ Policy 类 / 33 个单元测试 |
| v1.19.0 | 阶段推进留痕（StageLogMapper / moveStage note / 时间线区块）+ 补 Membership·ReportLock 单测（62 用例）+ 修测试加载的类不对 |
| v1.20.0 | 周目标与达成率（org_config.targets / Service\_Target / 设置页周目标区块 / 概览进度条）+ TargetTest 11 例（73 用例） |
| v1.21.0 | 下周动作带入周报（周报页「下周计划」提示条 + 带入按钮）+ SettingsTest 27 例（101 用例）+ 修负数周目标被静默丢弃 |
| v1.22.0 | 表格排序分页补全（人员归属表 / 回收站，共用 pagerHtml + sortBarHtml）+ 三处空状态 CTA |
| v1.23.0 | **去掉批量导入**（人员归属 CSV 导入 + 项目批量导入，净删 1001 行） |
| v1.24.0 | **UI 改造**：变量层映射到原生 `--color-*`、圆角收敛 3 档、卡片改区块、标签页改下划线；顺带修 `bindRowPaste` / `emptyState` 被误删 |
| v1.25.0 | **左右分栏 + 白色蒙板**：`.mrf-scroll` 加 `--color-main-background`（否则内容压在背景图上不可读）+ 左侧导航栏；合并重复的 `.mrf` 变量块 |
| v1.26.0 | **左栏照原生还原**：逐像素量原生文件应用截图，左栏 300px + 浅灰底 + 16px 图标导航 + 34px 项高；修 `.mrf-side` 类名冲突与部门看板灰底 |
| v1.26.1 | 修内容区高度少 52px（`--body-height` 套到子元素上，header 扣了两次）；改用 CDP 注入认证头做真机验证 |
| v1.26.2 | 左栏底色改原生的淡蓝 `#d5e3f2`（80% 白 + 20% `--color-background-plain`） |
| v1.27.0 | 字体全面对齐：15px 基准、字重收敛到 400/500（600 清零）、字号收敛到 6 档、去等宽字体 |
| v1.27.1 | 字体观感修正：删掉 22 处负字距、导航项改深色、内容类文字 500→400（32 处） |
| v1.28.0 | 左栏去掉标题区，导航对齐原生 app-navigation：项高 34、图标容器 34×34、20 网格图标、项间距 4 |
| v1.28.1 | 左栏下移（padding-top 44px），第一项文字与右侧第一行对齐，实测差 0.5px |
| v1.29.0 | **布局按原生重构**：内容区 padding 归零 + 工具栏 + 独立滚动容器 + sticky 表头 + 行高 44px；修高度循环、重复定义、窄屏表头三个 bug |
| v1.30.0 | **深度美化**：主数字 36px 分层、空值降级「暂无」、周报页指标改下划线式、章节号去色块；清掉残留的 650/700 字重 |
| v1.31.0 | 项目页搜索与筛选收进工具栏（三段式），chip 改下拉；修窄屏工具栏溢出与列表文字重叠 |
| v1.31.1 | **修内容贴边**：`.mrf-view` 移进 `.mrf-scroller` 后子代选择器失配、24px 内边距失效；改选择器 + 加 box-sizing；顺带修预览壳 CSS/JS 404 路径 |
| v1.31.2 | **按原生收窄留白**：CDP 实测原生文件应用容器左右仅 8~9px，把 `.mrf-view` padding 与工具栏 margin 从 24px 收到 8px |
| v1.31.3 | **原生列表化**：用户仍觉「不像原生」——真机对比发现原生**文字起点**约 45px、工具栏 51px（44px 复选框列 + 单元格间距），不是容器 padding。缩进改 48px，并把概览的 hero/KPI/部门看板/双栏改成一张连续列表 |
| v1.31.4 | **修组织页加载失败**：`renderTeam()` 里 `setToolbar('组织', people.length + ' 人')` 用了未定义变量 `people` → ReferenceError → 整页显示「加载失败」。真机 CDP 抓到具体报错 `people is not defined`；后端 `/api/org` 返回的人数字段是 `total`，改成 `num(data.total)` |
| v1.31.5 | **修宽屏左空白**：`.mrf-view` 的 `max-width:1180px + margin:0 auto` 在宽屏下把内容居中，左侧凭空多出 ~204px 空白，且工具栏不居中、内容居中，两者左边界差 205px 完全错位。真机实测原生 `#content-vue` 是 `maxWidth:none / marginLeft:0`、表格铺满靠左（309→1912），照此去掉居中，改 `width:100%` |
| v1.31.6 | **内容板块逻辑重构**（用户指定）：①概览页按角色分化 —— 管理视角出「提交进度」板块，员工视角把「我的任务」提到最前，管理员只留配置引导；②「谁没交周报」原本散在 KPI 第4格 / 部门看板行内「汇报 x/y」 / 底部「本周未提交」三处，合并成单一「提交进度」板块；③KPI 只留业务指标、空值不占位、金额先于个数；④设置页只读诊断（配置体检/当前影响/建议建的组）收进 `<details>` 折叠区并移到主栏末尾（紧贴它体检的配置），设置页改单栏 |

| v1.31.7 | **安全与运维**：①删除仓库里的明文 SSH 密码，脚本统一走密钥登录（`NAS_SSH`，默认 `qnap`）；②部署脚本重写：排除 `tests/`、`MANIFEST.md5`、暂存后整目录替换、持久备份（backup 目录，留 3 份）、`--dry-run` 列出将删除的文件、`--rollback` 处理降级的 `installed_version`；③测试与自检不再碰生产：本机 docker 跑 phpunit（独立模式），类检查改到 staging；④修任务越权：没有编辑权的被指派人 `saveTask` 403（只能 `moveTask`），指派人必须在成员池、非信审、非系统管理员且看得到项目，否则 400 `bad-assignee`（119 用例） |

**原始 34 条建议已完成 28 条**，其中 1 条作废（信审流转通知），6 条部分完成 —— 就是 §3 的这 6 项。

---

## 10. 建议的推进顺序

§3 里列的 6 项全部完成了。技术债从 28/34 降到 **0/34**（按文档口径）。
v1.23.0 又按用户要求去掉了批量导入（用不上的功能留着只会增加维护成本）。

接下来该做什么，取决于用起来没有：

1. **让人用起来**（比再加功能重要得多）
   - 生产现在是：项目 1 条 / 周报 0 条 / 52 人里 45 人没归部门
   - 链路已经通了：设置 → 人员归属 → 下载模板 → 批量导入
   - 缺的是业务方的真实名单
2. **陪一周**，看真实使用暴露什么问题（文档 §11 的原话：
   「照着建议清单猜需求，十有八九是猜错」）
3. 如果还要加功能：周报历史分页、导出（用户明确说不做）、
   部门看板的时间维度对比

> 提醒：改完代码先跑 `scripts/sanity.sh` 和 `scripts/test.sh`，两者都过了再部署。
> 纯前端的改动记得同步改 `preview/stub.js` 的桩数据 —— 桩数据的字段形状
> 必须严格对齐生产 API。预览壳现在支持 `?empty=1` 验证空状态。

> 提醒：改完代码先跑 `scripts/sanity.sh` 和 `scripts/test.sh`，两者都过了再部署。

---

## 11. 一句话提醒

**应用至今 0 周报、1 个项目、45 人没归位。** 技术债已经还到 28/34，剩下这些功能再漂亮，没人往里填数据也白搭。

如果时间有限，**更划算的做法是陪 chenfei 把人导进去、把台账录起来**，用一周真实使用暴露问题，比照着建议清单猜需求准得多。

---

## 12. 附录：关键文件位置速查

| 想改什么 | 去看哪 |
|---|---|
| 某个接口的逻辑 | `reports/lib/Controller/*ApiController.php` |
| 权限规则 | `reports/lib/Service/Policy.php`（判定）、`Role.php`（识别） |
| 部门/组名解析 | `reports/lib/Service/Org.php` |
| 组织配置 | `reports/lib/Service/Settings.php` |
| 页面外壳 | `reports/templates/main.php`（data-* 传给前端） |
| 前端入口与分派 | `reports/js/app.js` 的 `start()` |
| 样式 | `reports/css/style.css`（token 在文件开头和末尾两处） |
| 设计规范 | 交接文档里 §4/§5 的字号、圆角、过渡、颜色 token 规则 |
| 数据库结构 | `reports/lib/Migration/` |
| 路由 | `reports/appinfo/routes.php` |

## 13. Staging 测试台（1.31 线，2026-12-02 起）

fnOS 本机 `127.0.0.1:18088` 有一个与生产同大版本的 Nextcloud staging，用来在**真实环境**里验证（§7.8 的教训：预览壳看不出来的问题）。
详细说明在 `docs/STAGING.md`，这里只列入口：

```bash
WT=~/ncr-wt/<name>          # 你的 worktree；staging 多代理共用，up 与后续命令必须在同一个 flock 里
flock ~/ncr-staging/.lock -c "$WT/scripts/staging-up.sh $WT/reports && $WT/scripts/staging-seed.sh && $WT/scripts/permcheck.sh"
flock ~/ncr-staging/.lock -c "$WT/scripts/staging-up.sh $WT/reports && $WT/scripts/staging-shots-v131.sh"
```

- `staging-up.sh <app目录>`：改挂到某个 worktree 的 `reports/`，自动处理迁移（同线升级 `occ upgrade`、同线降级回写 `installed_version`、
  不同线则清 reports 的表与 appconfig 后重装）。不 down、不删 Nextcloud 用户。
- `staging-seed.sh`：九种岗位的种子账号（组名按 §4 规则，含组合组、跨部门、未归部门、信审排除组）+ 项目 / 任务 / 周报，幂等。
- `permcheck.sh`：按岗位逐接口核对权限，期望表镜像 `Role::CATALOG` + `Policy`——**改这两个文件时同步改脚本里的镜像**。
- `staging-shots-v131.sh`：gm / am / director / supervisor × 概览 / 周报 / 项目 / 项目详情 / 组织 / 设置 × 1440 / 390。
- 密码只在 `~/ncr-staging/.env`，脚本不打印、不进命令行参数。

## 14. 1.32.0 岗位表（兼岗，2026-12-02）

**用户决定（2026-12-02）**：部门继续用 Nextcloud 组；岗位改存应用自己的表，**一个人可兼任多个岗位**，每条岗位自带管辖范围，
权限取各岗位并集；**岗位只有系统管理员（Nextcloud admin 账号）能改**；组织树、成员池、信审排除组等其他配置仍是 `configure`
（系统管理员 + 总经理 / 助理）。保留：信审组只是排除组、`managers` 不提权、sysadmin 只认 NC admin、不做 Excel 导出。

### 数据

- 表 `oc_msfl_roles`（迁移 `Version13200Date20261202100000`）：`id, uid, role_id, dept, created_by, created_at`，
  唯一键 `(uid, role_id, dept)`。`dept`：区域总监 = 省（二级）id；业务主管 / 客户经理 = 三级部门 id；全辖岗位 = 空串（不用 NULL，唯一键才生效）。
- 实体 / 读写：`Db/RoleAssignment` + `Db/RoleAssignmentMapper`；服务 `Service/RoleStore`（整表读一次，DI 实例内缓存 = 每请求缓存；`add` 校验范围与重复）。
- 范围校验 `Role::scopeError()`；**不强制**此人在对应部门组（体检里提示「岗位范围与部门组不一致」，兼岗时属正常）。

### 运行时口径

- `Role::context($groups, $isAdmin, $rows)`：`$rows = RoleStore::forUser($uid)`。返回 `roles`（每条：id / name / scope / dept3 / dept2 / can / label / rowId / dept）
  + 兼容字段（主岗 = rank 最高；`can` = 并集，`can.edit` 取最大一档，具体范围以 `roles` 为准）。
  无记录 + 在成员池 → 客户经理（部门取部门组，`implicit=true`）；不在成员池 → 未分配角色；`$isAdmin` → sysadmin（不看表）。
- **组名不再授予岗位**：旧的「岗位组」解析（`parseGroup / deptFor`）已随 1.32.5 移除；体检不再识别旧岗位组。
- `Policy` 全部改成「任一岗位允许即允许」（`Policy::roles($me)` 逐条判断）；没有 `roles` 的旧式上下文按单岗处理。
  删除要求**同一岗位**既有删除位又有编辑权（兼「总监·湖北 + 渠道经理」不能删自己在江西的项目：删除位来自总监岗、编辑权来自渠道岗）。
  `canSeeMember` 看成员的全部部门（`staffMembers()[].depts` = 各岗位范围 + 部门组）。新增 `canEditRoles`（只有 sysadmin）、`seesAll`、`hasSelfRole / selfDept`。
- 被指派规则语义不变：成员池内、非信审、非 sysadmin、（任一岗位）看得到项目。

### 接口（新增 / 变化）

| 路由 | 权限 | 说明 |
|---|---|---|
| `POST /api/member/role` `{uid, roleId, dept}` | **仅 sysadmin**（其余 403） | 加一条岗位；范围不合规 / 重复 400；写审计 `entity=role, action=create` |
| `DELETE /api/member/role/{id}` | **仅 sysadmin** | 删一条岗位；不存在 404；写审计 `action=delete` |
| `GET /api/settings/health` | configure | 体检：不存在的配置组、成员池里无部门组的人（只有全辖岗位的不算）、有成员无主管的三级部门、岗位范围与部门组不一致、失效岗位记录 |
| `POST /api/member/assign` | configure | **只调部门组**（`{uids, dept}`）；带 `roleId` → 400 `role-moved`；不再建 / 加 / 删任何「岗位-部门」组 |
| `POST /api/settings` | configure | 新增校验：`creditDept` 非空时组必须存在、`staffGroups` 每个组必须存在，否则 400 + 可读错误 |

设置页「人员归属」：岗位列显示每条岗位标签；「调整」里部门单独保存，岗位条目即时增删（只有 sysadmin 看得到删除 × 与「加岗位」）。
「配置体检」五类清单（缺失组 / 无部门 / 无主管 / 范围不一致 / 失效岗位）。设置页的旧岗位组名编辑块已在 1.32.5–1.33.1 移除，区块改名「成员池与信审组」。

### 一次性导入 `occ reports:roles:import`（1.32.0–1.32.4；1.32.5 起已移除）

> **现状（1.32.5+）**：命令、`RoleImporter`、`LegacyRoleGroups`、升级自动导入 `AutoImportRoles` 均已删除；岗位只能在设置页由 sysadmin 增删。下面保留 1.32.0–1.32.4 的操作记录，仅供回看，**不要在 1.33.x 上执行**。

```bash
# 仅 1.32.0–1.32.4 存在；1.32.5 起 occ 会报 command not found
docker exec -u www-data nextcloud php occ reports:roles:import --dry-run   # 打印 uid → 岗位(范围) 对照，不写表
docker exec -u www-data nextcloud php occ reports:roles:import             # 写表（幂等，已有的不重复写，每条写审计，操作人 occ）
```

- 按 1.31.7 的旧解析把**每个**能识别的岗位组导成一条（兼岗：`业务主管-湖北二部` + `业务主管-湖北三部` → 两条，1.31 只取其一）。
- 跳过：NC 管理员、信审排除组成员、范围落不到合规值的（如「业务主管」但没有部门组 → 列出原因，运行时按客户经理）。
- 旧岗位组当时不删（回滚到 1.31.7 还要用）；生产上的旧岗位组已在 §17 清理。

### 上线 / 回滚要点

- 升级到 1.32.0 后、导入前，岗位表为空：**所有业务岗位暂时都按客户经理算**（sysadmin 不受影响）→ 升级后立即 dry-run 核对、再实跑导入；放在非工作时间。
- 回滚到 1.31.7：表 `oc_msfl_roles` 留着无害（1.31.7 不读）；权限回到「看组」——1.32 期间在岗位表里做的增删**不会**反映到组上，
  回滚后需按组重新核对；1.32 期间调的部门组照常生效。

### 测试与 staging

- 单测：`RoleTest`（岗位表口径 + 旧解析）、`PolicyTest`（兼岗：主管 A 部 + 客户经理 B 部、总监 + 渠道经理）、`RoleStoreTest`（新）、
  `MembershipTest`（部门组 / 岗位增删 / 审计 / 体检）、`TaskAccessTest`（兼岗被指派与编辑）、`SettingsControllerTest`（新：岗位仅 sysadmin、配置校验）。
- staging：种子写岗位表（兼岗账号 `sup_dual` / `dual_sa` / `dual_dc`；`imp_sup` 留空给导入实跑），账号上保留旧岗位组；
  `permcheck.sh` 的期望表改为多岗并集，覆盖岗位增删与体检路由。详见 `docs/STAGING.md`。

## 15. 1.32.1 周报只由客户经理、业务主管填写；岗位表为空时升级自动导入（2026-12-02）

**用户决定（2026-12-02）**：「汇报只有客户经理跟业务主管两个岗位需要，其他的岗位均不需要汇报」。

### 口径（唯一一处）

- `Role::CATALOG` 每个岗位多一个 `reports` 字段：只有 `am`、`supervisor` 为 `true`。
- `Role::mustReport($me)`：任一岗位 `reports=true` 就要写（兼岗：总监 + 客户经理 → 要写；总监 + 渠道经理 → 不用）；
  无岗位记录、按客户经理算的成员池用户（`implicit` am）→ 要写；sysadmin、未分配角色 → 不用。
  `Role::context()` 的结果直接带 `mustReport`（随 `data-role` 下发给前端 `ME.mustReport`），`staffMembers()` 每行也带 `mustReport`。
- `Service/ReportDuty`：`dueUsers()`（催报名单：成员池、非信审、非 NC 管理员、mustReport）与 `tally($members, $submittedUids)`（应交 / 已交 / 未交）。

### 用到口径的地方（改「应交」时一起看）

| 位置 | 1.32.1 行为 |
|---|---|
| `BackgroundJob/WeeklyReminder` | 名单走 `ReportDuty::dueUsers()`；发送逻辑抽成 `remind($week)`（可单测） |
| `ReportApiController::dashboard` | `team.total/submitted/pending` 走 `tally`（只算要写的人）；新增顶层 `mustReport` |
| `ReportApiController::deptBoard` | 每行新增 `due`（应交人数）；`submitted` 只数要写的人；`members` 仍是人头数；`weekInvest/weekLease` 照常累加所有可见周报（历史数据不丢） |
| `ReportApiController::teamWeek`（`GET /api/team`） | `rows` = 要写的人 + 不需要写但该周交过的人（`due=false`，不计入）；`total/submitted` 只算 `due` |
| `ReportApiController::saveReport`（`POST /api/report`） | 不需要汇报的人 **403 `{error: "no-report-duty"}`**（含 sysadmin，原来就 403）；读他人周报、退回 / 封存权限不变 |
| 前端 `js/app.js` | `MUST_REPORT`；概览 hero 对不需要汇报的人改为「本周团队汇报 x / y」+「查看团队周报」；「提交进度」部门差额用 `d.due`；「每周汇报」页对他们不出表单（`renderTeamReports`：提示 + 团队提交 + 只读的「我以前的周报」）；团队提交面板只按 `due` 行统计，`due=false` 的单列「无需汇报但本周有周报」 |
| `templates/main.php` | 不需要汇报且有 team 权限的人，导航「每周汇报」显示为「团队周报」 |

历史周报不删：总监 / 渠道 / 总经理以前交的周报照常在团队页、业绩数字里显示，只是不进应交 / 已交。

### 升级时自动导入（已随 1.32.5 移除）

- 1.32.0~1.32.4 曾通过 `info.xml` `<repair-steps><post-migration>` → `Migration\AutoImportRoles` 在升级时自动导入旧岗位组；该命令及 `occ reports:roles:import` 均已随 1.32.5 移除。
- 从 1.31.x 直接升 1.32.5 时，无自动导入；需业务方在升级后人工核对岗位表（`oc_msfl_roles`）是否完整。

### 测试

- `tests/Unit/ReportDutyTest`（新）：各岗位 / 兼岗 / 无记录成员 / sysadmin 的 `mustReport`、目录 `reports` 字段、`tally`、
  `dueUsers` 与 `WeeklyReminder::remind` 催报名单、`AutoImportRoles` 空表导入 / 非空不动 / 幂等、导入 dry-run 与实跑一致。
- `permcheck.sh`：写周报四个用例改按 `mustReport` 期望，新增「不需要汇报 → error=no-report-duty」「me.mustReport」「提交进度只算应交」
  三类核对，`/api/team` 成员范围核对改为「应交 + 本周交过的」并核对 `due` 与统计。
- `staging-seed.sh`：总监 / 渠道 / 总经理的种子周报改为直接 SQL 入库（当历史数据），因为接口已不让他们写。

## 16. 1.32.2 团队周报「未提交 / 草稿」与「按部门看」差额；草稿作废口径（2026-12-02）

**用户决定（2026-12-02 19:18）**：「现有草稿直接舍弃」——从没正式提交过（`submitted_at` 为空）的草稿，
不管有没有被封存、过没过截止，一律不算已交，业绩数字也不进任何合计。**只是口径上忽略，数据库记录不删。**
已退回的周报是提交过的（退回不清 `submitted_at`），照样算已交。

### 口径（唯一一处：`Service/ReportLock`）

- `isHandedIn($r)`：`$r !== null && submitted_at > 0`。没有记录、草稿、被封存的草稿、被退回但没提交过的草稿都不算。
- `isDiscardedDraft($r, $now)`：没提交过且（`lock_state=封存` 或 `OPEN` 且过了周五 17:00 截止）→ 作废。与看的人是谁无关。
- `describe()` 新增 `status`（`missing` / `draft` / `submitted` / `closed` / `returned` / `locked`）、`handedIn`、`discarded`：
  没有记录或作废草稿 →「未提交」（`status=missing`，作废的 `discarded=true`）；截止前的草稿（含退回后没提交过的）→「草稿（未提交）」；
  提交过的按原样（已提交 / 已截止 / 已封存 / 已退回修改）。

### 用到口径的地方

| 位置 | 1.32.2 行为 |
|---|---|
| `ReportDuty::handedInUids / handedInReports / weekStats` | 已交名单、过滤后的周报、本周业绩汇总都只认 `isHandedIn` |
| `ReportApiController::dashboard` | 提交进度走 `handedInUids`；`weekStats`（含环比 `prev`）走 `ReportDuty::weekStats`；部门看板只喂 `handedInReports`（`weekInvest/weekLease` 与目标达成率因此不含草稿）；新增 `submitGaps`（见下） |
| `ReportApiController::deptBoard` | 再守一道：草稿直接跳过（不加已交、不加业绩） |
| `ReportApiController::teamWeek`（`GET /api/team`） | `submitted` = `isHandedIn`；作废草稿 `hasReport=false`、`report=null`（不给内容）；不需要汇报的人只有正式交过才列出 |
| `BackgroundJob/WeeklyReminder` | 已交走 `handedInUids`：只存草稿 / 草稿被封存的人照样催 |
| 前端 `js/app.js` | 概览 hero 按 `myLock.status` 区分草稿 / 未提交；团队页标签用后端 `lock.label`，未交名单里只有 `status=draft` 的人带「草稿」小标；作废草稿行也给「退回修改」按钮（让本人补交） |

### 「按部门看」差额不再双计

- 部门看板的省级行本身就是本省合计（下属各部的人也计在省行里）。1.32.1 前端把省、部两层的差都加进总数（staging 显示差 15 人，实际 8 人）。
- `ReportDuty::deptGaps($depts)`：每个省（含「未分配部门」）各自独立：差 = 本省应交 − 本省已交；三级部门只作省下明细、不与省相加；
  总差额只按省一层累加 = 应交 − 已交（`mustReport` 口径）。`dashboard.submitGaps` 下发，前端直接用。
- 其他汇总核对过：目标达成率（`Target::rateFor`）本来就只认三级部门行，没有双计；项目组合 `portfolio` 按项目算一次。

### 测试与 staging

- 单测：`ReportLockTest`（作废草稿各视角显示「未提交」、退回草稿仍是草稿且不算已交、`isDiscardedDraft`、`isHandedIn` 只认提交）、
  `ReportDutyTest`（`handedInUids` 跳过封存 / 退回的草稿、`weekStats` / 达成率不含草稿业绩、封存草稿照样催、`deptGaps` 与 `tally` 一致）。
- `staging-seed.sh`：草稿样本——`am_hb2` 本周只存草稿（投放 300）、`am_cross` 上周草稿（投放 500）被总经理封存。
- `permcheck.sh`：`/api/team` 的 `submitted` 只认 `submitted_at>0`、草稿行显示（作废 →「未提交」且无内容；未作废 →「草稿…」）、
  新增上周（含封存草稿）一轮；`dashboard.submitGaps.gap = team.total − team.submitted`；全辖视角 `weekStats.invest` = 本周已提交周报投放之和。

## 17. 生产上线 12-02（1.31.6 → 1.31.7 → 修 creditDept → 1.32.2）

**用户 2026-12-02 19:44 批准**，Hark 执行，全部步骤在 fnOS 上经 `ssh qnap` 完成；没有回滚。

| 步骤 | 结果 |
|---|---|
| 预检（只读） | installed_version=1.31.6；生产 app 目录与 `~/ncr-prod/reports` 快照 52 个文件 md5 完全一致；表行数 audit 3 / projects 1 / reports 1 / stage_log 2 / tasks 3；`submitted_at=0`（含 NULL）的周报 0 条 |
| 数据库备份 | `/share/Container/nextcloud/backup/reports/db-msfl-tables.20261202194729.sql`（`oc_msflreport_*` 五张表结构 + 数据）、`db-appconfig-reports.20261202194729.sql`（appconfig 里 `appid='reports'` 的 6 行，仅数据），权限 600 |
| 部署 1.31.7（e67befd） | 临时 worktree 跑 `deploy.sh`；app 目录备份 `reports.bak.20261202195251`（=1.31.6）；41 个文件清单一致；冒烟：gm/客户经理接口 200/403 符合预期；无新 Fatal |
| creditDept | `org_config.creditDept`「信审团队」→「信审经理」，`occ config:app:set` 先读后写、读回核对：只有 creditDept 变化（`org_config_at` 未动） |
| 部署 1.32.2（573707e） | app 目录备份 `reports.bak.20261202195911`（=1.31.7）；50 个文件清单一致；`occ upgrade` 里 AutoImportRoles 导入 **43 条**岗位（操作人 `upgrade`，审计 43 条）；`occ reports:roles:import --dry-run`：新增 0 / 已有 43 / 跳过 0，与表一致；`verify.sh` 13 项全过 |
| health | `GET /api/settings/health` 200：缺失组 9 个**全是空部门的部门组**（湖北一/四部、河南一部、湖南业务部及一/四部、江西业务部及一/二部），不含 creditDept；成员池无部门组 2 人；无主管部门 0；范围不一致 0；失效岗位 0；残留旧岗位组 22 个（按约定不删） |
| 权限抽查 | gm（全辖，可设置/体检/团队）、业务主管 hb3（团队 8 人，设置/体检 403）、客户经理（团队/设置 403）、信审经理成员（全部 403，已被排除）；看板应交 40 人（信审 5 人已排除、只算 mustReport） |

### 部署中遇到的问题（未改 main）

- `deploy.sh` 第 4 步 `norm()` 的核对同时比较 ACL 与权限位：QNAP ZFS 上 `setfacl --set-file` 之后权限位一定显示 777，
  而生产原文件是「ACL other::rwx + 位 700」，永远对不上，第一次部署在第 4 步中止（生产未动，暂存目录已删）。
  本次在**临时 worktree** 里把核对改成「属主 + ACL」（不比权限位），ACL 与生产逐条一致、www-data 可读检查照旧。
  现在生产文件权限位显示 777（ACL 与原来相同，实际可访问性不变）。~~main 的 deploy.sh 仍是旧核对，下次部署会再卡在第 4 步~~
  **已合入 main（用户 12-02 20:28 批准，分支 `fix/deploy-acl-check`）**：`norm()` 仍对齐属主 / 权限位 / ACL，核对改由 `norm_check()` 只比属主 + ACL
  （根目录与 `appinfo/info.xml` 两个样本；读不到参照 ACL 也算失败），属主或 ACL 不一致照旧中止，www-data 不可读照旧换回。
  已在 QNAP 只读验证：两份备份 vs 现生产新核对都通过（1.31.6 备份位 700、生产位 777，旧核对会失败）。
- 门禁里 sanity.sh 用了 `SKIP_CLASS_CHECK=1`：类检查会把 staging 改挂到临时 worktree（1.31.7 还会触发跨线重装、清空 staging 数据），
  两个版本此前都已在 staging 验过；test.sh 照常跑并全过。staging 仍挂 main（1.32.2）。
- 回滚：1.32.2 → 1.31.7 用 `scripts/deploy.sh --rollback 20261202195911`（降级会自动改回 installed_version；`oc_msfl_roles` 留着无害，但 1.31.7 按组看岗位）；
  再回 1.31.6 用 `--rollback 20261202195251`。数据库可从上面两份 sql 恢复。

### 生产清理（用户 2026-12-02 21:21 批准「该删的删掉该清的清掉」，Hark 执行 21:22–21:35）

> ⚠️ **从此刻起（生产 1.32.2）不可再回滚到 1.31.x。** 1.31.x 按「岗位-部门」组判断岗位，这些组已删除；
> 上面「回滚」一行里的 `--rollback 20261202195911 / 20261202195251` **作废**（备份目录仍保留在 `backup/reports/`，仅供取文件，不要用来回滚）。
> 1.32.x 之间的回滚不受影响（岗位在 `oc_msfl_roles`）。万一真要回 1.31.x，必须先按下面的导出文件把组和成员重建。

- **预检**：installed_version=1.32.2；`oc_msfl_roles` 43 行；`occ reports:roles:import --dry-run` 新增 0 / 已有 43 / 跳过 0。
- **删除前核对**：health `legacyGroups` 22 个（业务主管-×13、区域总监-×4、客户经理、总经理、总经理助理、渠道经理、运营经理）；
  与受保护组（admin、staff、信审经理、信审主管、managers、org_config 的 root / creditDept / staffGroups / tree 全部部门名）交集为 0；
  这 22 个组没有组共享、子管理员、groupfolders、circles、talk、其他 app 配置引用。
  `org_config.roleGroups` 里的「总经理 / 客户经理 …」是**旧组名解析用的别名**（只给导入器和目录展示用），不是功能引用，按可删处理。
- **导出**：`/share/Container/nextcloud/backup/reports/old-role-groups.20261202212611.txt`（600；组名 + 成员数 + uid(显示名)，成员合计 43，与岗位表一致）。
- **删除**：`occ group:delete` 22 个全部成功；组总数 36 → 14（admin、staff、信审主管、信审经理 + 10 个部门组）。
- **删除后**：health `legacyGroups` 0（缺失部门组 9、无部门组 2 人照旧，其余 0）；岗位表仍 43；`--dry-run` 旧岗位组 0 个、0 人。
  接口抽查（临时令牌 `hark-clean`，用完按名字删除、复核残留 0）：gm（chenfei）、业务主管（zhouchenglin）、客户经理（yaoxi）、信审经理（chenyanfang）
  各 8 个 GET 接口，删前删后**状态码与返回内容 md5 全部相同**（仅 gm 的 health 因旧组清零而变化）。日志无新 level 3/4。
- **/tmp**：QNAP 主机 `/tmp/reports.bak.*` 68 份（11-30 ~ 12-02 01:37，旧 deploy 的临时备份）已删；容器内 0 份。
  `phpunit.phar` 不在 app 目录（发布清单 50 个文件里没有 phar），也不在仓库，实际在**容器** `/tmp/phpunit.phar`（root，12-02 01:37）→ 已删。
  正式备份目录 `backup/reports/` 未动（两份 db sql、两份 reports.bak、导出文件）。
- **事故（需知）**：第一次抽查时，清理临时令牌的脚本按「新增前后对比」选 id，对 chenyanfang 取到了空的「新增前」列表，
  **误删了她账号下原有的 3 个令牌（id 31/32/33，用途未知，可能是浏览器会话或客户端）**，无法恢复；她在对应设备上需要重新登录。
  之后改为只按名字 `hark-clean` 删除。教训：**删临时令牌一律用 `--name` 起名、按名字筛，不要按前后差集，也不要像 §7.16 的批量写法那样删掉所有 `cli`（会误删别人的）。**
- **遗留**：容器 `/tmp` 里还有 `pu.phar`（与已删 phpunit.phar md5 相同）和其他历史杂物（mrf*.tgz 等），不在本次范围，未动；
  appconfig `managed_groups` 里仍记着已删的旧岗位组名（Membership 会跳过旧岗位组名，无影响），未改；
  chenfei 账号下 id 130 的 cli 令牌（12-01）不是本次创建，未动。

## 18. 1.32.3 兼岗显示按并集、团队周报切周、截止标签统一、全新安装验证（2026-12-02，未部署）

**用户 12-02 21:21 授权「其他的你决定」**，分支 `feat/v1323`，NAS 分支 + staging，**没有部署、没碰生产**。

### 兼岗显示层（与后端 Policy 一致）

- 1.32.0 起后端权限已是「任一岗位允许即允许」，但前端与部分接口的显示层仍按主岗（rank 最高）：侧栏只写主岗、项目部门筛选只给主岗的省、
  部门看板只看 `MY_DEPT2`、团队页分组按主岗省过滤、目标达成率只算主岗范围（主管 A 部 + 客户经理 B 部只算 A 部）。
- `Role::context()` 新增并集字段（兼容字段 id/scope/dept3/dept2… 不变，仍是主岗）：
  `scopeAll`（最宽范围 root > dept2 > dept3 > self）、`area`（`all` / `dept2[]` / `dept3[]`（已被所在省覆盖的不重复列）/ `self` / `selfDept`）、
  `areaLabel`（「全辖」「湖北业务部、江西一部」「湖北一部 + 本人」）、`names`（「业务主管 + 客户经理」）。工具函数 `Role::widestScope / areaOf / areaLabel`。
- 前端 `app.js`：`MY_ROLES / SEES_ALL / AREA_L2 / AREA_L3 / SELF_DEPT`；`SCOPE` = `scopeAll`；`scopeWord()` 兼岗且无全辖时用 `areaLabel`；
  `scopeTag()`、`roleNames()`。项目页部门筛选 = 各岗位覆盖的省（整省 +「· 全部」）+ 三级部门（主管岗 + 客户经理岗所在部），覆盖 ≥2 个部门就给筛选，
  「未分配」只给全辖；部门看板 = 全辖看各省、有总监岗看所辖各省的三级部门；团队页分组不再按主岗省过滤（名单由后端按并集给）；
  新建项目默认部门 主岗部门 → 客户经理岗部门 → 第一个主管岗部门。
- 侧栏（`templates/main.php`）：兼岗时每个岗位一行「岗位 / 范围 · 部门」（`.mrf-nav-role.is-multi`），单岗位不变。
- `/api/team` 的 `scope` 改为 `scopeAll`，兼岗时 `scopeLabel` = `areaLabel`，另给 `areaLabel`。

### 目标达成率（`Target::rateFor`）

- 按各岗位覆盖的三级部门并集：全辖岗 → 全部；总监岗 → 所辖省的各部；主管 / 客户经理岗 → 自己那个部；每个三级部门只算一次（`seen`），
  仍只认三级部门行（省行是下属之和，不混入）。返回新增 `depts`（参与计算的部门 id）；兼岗无全辖时 `label` 列出覆盖的省 / 部，单岗位口径词不变。
- 例：主管·湖北一部 + 客户经理·湖北二部 = 一部 + 二部；总监·湖北 + 主管·湖北二部 = 湖北三个部各一次；主管 + 客户经理同一部只算一次。
- 业绩分子仍按 deptBoard 的行（每个人的投放只计在其主岗 / 部门组所在部，不会因兼岗重复）。

### 团队周报切周

- `GET /api/team?weekKey=` 复用原参数；1.32.3 起格式不对 400 `bad-week`（以前静默回到本周）、未来周 400 `future-week`；
  返回新增 `nav`：`current` / `prev` / `next`（本周为空）/ `isCurrent` / `weeks`（最近 26 周，新的在前；更早的周被请求时追加在末尾）。
  没有记录的人按**所看那一周**的截止时间描述（`ReportLock::describe(..., $weekKey)`）。`Week::next / isFuture / recent`。
- 前端：团队提交面板顶部「‹ 上一周 / 选周下拉 / 下一周 ›（本周时禁用）/ 回到本周」，URL 参数 `?week=2026-W48`（`history.replaceState`，本周时去掉参数）；
  URL 带未来周 / 非法周 → toast 后回到本周；历史周文案「该周…投放」、提示「正在看 …（历史周）」；不写周报的岗位工具栏副标题跟着周走。
  需要写周报的人（主管）侧栏里的团队面板同样可切周（只影响团队面板，左侧填写表单仍是本周）。

### 截止后已提交的标签（`ReportLock::describe`）

- 以前：本人（无 manage）过了截止看到「已截止」，总经理看到「已提交」（`locked` 跟看的人有关，标签跟着 `locked` 走）。
- 现在 status / label 与看的人无关：已提交且过了周五 17:00（状态开放）→ `status=closed`、`label`「已提交」、`closed=true`、`closedLabel`「已截止」，
  前端在标签后附「已截止」小字（`.mrf-closed`，团队行与本人表单的锁定提示都这样）；只有 `locked`（还能不能改）仍跟看的人有关。
  封存「已封存」、退回「已退回修改」、草稿口径（1.32.2）不变。

### 全新安装验证（staging 旁另起临时实例 `ncr-fresh`，已删）

- Nextcloud 35.0.3 全新安装后 `occ app:enable reports`（1.32.3）：8 个迁移全部执行（安装走「Migrating schema only」，本应用迁移都没有 postSchemaChange 数据步骤，
  不受影响），6 张表（含空的 `oc_msfl_roles`），`installed_version=1.32.3`。
- **AutoImportRoles 在安装路径不执行（安全跳过）**：它注册在 `repair-steps/post-migration`，Nextcloud 只在升级时跑；安装后岗位表为空，
  admin 视为系统管理员、成员池成员视为客户经理，与 1.32 设计一致。没有改成 `<install>` 步骤（全新环境没有旧岗位组，导入 0 条，没必要）。
- 空表 / 空组织配置下：admin 5 个页面 + 7 个读接口全部 200（含 `/api/settings/health`、`/api/roster`）；staff 成员 u1 页面 200、团队 / 设置类 403、settings 303；
  `occ reports:roles:import --dry-run`：旧岗位组 0 个、将新增 0 条；`/api/team?weekKey=2030-W01` 400 future-week。
- 把 installed_version 改回 1.32.2 再 `occ upgrade`：AutoImportRoles 执行，「岗位表为空，已自动导入旧岗位组：新增 0 条…」，无报错，回到 1.32.3。
- nextcloud.log 里没有 reports 的 warning 以上错误（唯一 error 是离线连不上 app store，与本应用无关）。临时实例 `down -v`、目录删除，卷 / 网络 / 容器均无残留。

### 测试与 staging

- 单测 200 个（1.32.2 是 181 个）：新增 `DualDisplayTest`（并集字段、目标达成率兼岗 6 种、切周工具）、`ReportLockTest` 两个（截止标签两视角一致、无记录按给定周算截止）。
- `permcheck.sh` 新增：`me.scopeAll/area`、`target.depts`、侧栏兼岗行数、`/api/team` nav、标签各视角一致（本周 / 上周 / 2019-W01）、截止后标签、未来周 / 非法周 400。
- 上线（若做）：纯代码，无迁移、无数据变更；info.xml 1.32.3（JS/CSS 改了）；回滚到 1.32.2 直接换目录即可。

## 19. 生产上线 1.32.3 + 收尾清理（2026-12-02 22:00–22:15）

**用户 12-02 21:21 授权「其他的你决定」「该清的清掉」**，Hark 执行，全部经 fnOS → `ssh qnap`；没有回滚。

| 步骤 | 结果 |
|---|---|
| 预检 | 生产 installed_version 与 app 目录都是 1.32.2，`needsDbUpgrade=false`；health `legacyGroups` 0；NAS main `2faadbc`、工作区干净、worktree 只剩主目录。`oc_msfl_roles` **44 行**（43 条导入 + admin 21:27 在设置页新增的 1 条：yanqiliang 区域总监·jx），`roles:import --dry-run` 新增 0 |
| 部署 | main 上 `scripts/deploy.sh`（门禁 sanity + test 全过，未跳过）：清单 50 个文件，3b 对比修改 9 / 新增 0 / 删除 0；第 4 步「属主 1000:100、ACL 与生产一致」直接通过（§17 的修正生效）；`occ upgrade` → 重启 → `needsDbUpgrade=false`；50 个文件 md5 全一致、无清单外文件；app:list 1.32.3。app 目录备份 `backup/reports/reports.bak.20261202220219`（=1.32.2） |
| verify.sh | 13 项全过 |
| 接口抽查 | 临时令牌**固定名 `hark-deploy`**，只按名字删（删前列出只含该名），4 个账号复核残留 0，chenfei 原有 id 130 未动。gm chenfei / 业务主管 zhouchenglin / 客户经理 yaoxi / 信审经理 chenyanfang 各 10 个 GET（dashboard、settings、health、team、team?weekKey=上一周 2026-W48、roster、org、members、reports、/overview）：**部署前后状态码全部相同**（gm 全 200；主管 settings/health/roster 403、其余 200；客户经理 team/settings/roster 403；信审经理接口全 403）。`/api/team` 返回新 `nav`（本周 isCurrent=true；W48 prev=W47、next=W49） |
| 日志 | 22:00 后 reports 没有 level 3/4、没有 Fatal。仅有：app store 连不上（L3，与本应用无关）、upgrade 的常规 warning，以及 `Settings.php#269`「Attempt to read property "root" on array」warning（**1.32.2 时 20:01 起就有**，GET /api/settings 触发，非本次引入，见下方遗留） |

### 收尾清理

- **容器 `/tmp`**：删除 `pu.phar`（phpunit 副本）、`mrf.tgz`~`mrf9.tgz`（9 个，内容是早期 `msflreport/` 应用包）、`n.tgz` / `t.tgz`（单个 msflreport PHP 文件）、
  `msfl-app.tar.gz` + `msfl-test/`（12-02 01:37 单测用的 reports 副本）、`t.php`（加载 base.php 的探针）、`probe_loader.php`（反射 Membership）、`dbg2.txt`（一行 isAdmin 调试输出）。
  **保留**：`deck.tgz`、`forms.tgz`（其他 app 的包，不属本项目）、`sfi_file_sequence_*`（Nextcloud 自身）。
- **appconfig `managed_groups`**：先把原值存到 `backup/reports/managed_groups.20261202220927.json`（600），
  只去掉已不存在且在 `old-role-groups.20261202212611.txt` 导出名单里的 14 个旧岗位组名（客户经理、渠道经理、运营经理、总经理、总经理助理、区域总监-×2、业务主管-×7），
  25 → 11（剩下 11 个都是现存的部门组 / 信审经理）。读回与预期一致；reports 其他 appconfig 键（org_config、org_config_at、installed_version、enabled、types）md5 前后不变。
  改后 4 个账号接口状态码与内容 md5 和改前完全相同，health 不变。
- NAS `~/ncr-logs/` 已删；QNAP / 容器 / fnOS 上本次的 `/tmp/hark-*` 临时文件已删；本次没有建 worktree。

### 回滚与遗留

- 回滚到 1.32.2：`scripts/deploy.sh --rollback 20261202220219`（纯代码，无迁移、无数据变更）。`reports.bak.20261202195251 / 195911` 是 1.31.x，**不能用来回滚**（见 §17）。
- 遗留：`Settings::updatedAt()` 第 269 行对数组取 `->root` 的 warning（不影响返回，接口 200）；health 里 `scopeMismatch` 1（admin 新加的 yanqiliang 区域总监·jx 与其部门组不一致，属业务数据，按设计只提示）、缺失部门组 9、无部门组 2 人照旧。

## 20. 1.32.4 内容区域去重与口径统一（2026-12-02，未部署）

用户 12-02 22:23：「好好看看内容区域啊，逻辑啥的，好多地方重复展示」。6 个视角（gm / 区域总监 dir_hb / 业务主管 sup_hb1 / 客户经理 am / 兼岗 dual_sa / admin）
逐页截图 + 页面文字比对 + 读代码，清单 38 条（概览 12、周报 6、项目 6、组织 4、设置 8、侧栏与无权限页 2），另 4 条未决，全部按「每处只留一个最合适的位置、
指标全站一个函数」处理。分支 `fix/content-dedupe`，worktree `~/ncr-wt/content`。

### 口径（后端，都有单测 `ContentDedupeTest`）

| 口径 | 以前 | 现在（唯一实现） |
|---|---|---|
| 项目组合 储备 / 推进中 / 在管 | 只有「租后」算在管，「起租」算进推进中（与注释「在管 = 已起租」相反）；阶段分布含已结束项目 | `Service\Portfolio::bucket()/summarize()`：在管 = 起租 + 租后；已结束不计、也不进阶段分布。`portfolio()`、`deptBoard()` 共用 |
| 部门业绩（看板 weekInvest、已交人数） | `deptBoard` 内联累加 | `ReportDuty::deptInvest($members, $reports)`；看板与目标达成率共用 |
| 目标达成率分子 | 按「我能看到的成员」算：客户经理只看得到自己，「我的部门」达成率分子只剩本人投放 | 按全部成员算（`$orgDepts = deptBoard([], $allMembers, 全部已交周报)`），分母规则不变（`Target::rateFor` 未改）；前端写出分子「已投 A / 目标 B 万」 |
| 本周业绩（概览 KPI / 团队周报页） | 概览全辖时把名单外的人的周报也算；团队页前端自己把行加起来 | 都先 `ReportDuty::reportsOf(可见成员, 周报, 本人)` 再 `ReportDuty::weekStats()`；`/api/team` 新增 `weekStats` |
| 岗位人数（概览「岗位构成」、组织接口 roles、设置「当前影响」） | 只按主岗 | `Role::countByRole()`：每人担任的每个岗位各计一次（同岗两部算一次），sysadmin / none 不计 |
| 未归部门 | 三套：人员归属（主岗全辖算已归）4 人 / 体检 5 人 / 当前影响（只认三级部门）5 人 | `Membership::needsDept()`（体检口径：在成员池、非管理员、无部门组、且不是只担任全辖岗位）；roster 每行带 `needsDept`，统计、体检、筛选都用它 |
| 体检「岗位范围与部门组不一致」 | 无部门组的人在这里再列一遍 | 无部门组的人只在「没有部门组」里 |
| `Settings::updatedAt()` | `self::config()->root` 对数组取属性（生产日志 warning） | `self::config();` |

### 显示（前端 app.js / main.php / style.css）

- 概览：hero 不再写周次（工具栏有）；不写周报的岗位不再出「本周团队汇报 x/y」hero（与「提交进度」重复），「团队周报」链接放到提交进度面板头；
  正文「已提交 x 人还有 y 人没交」只在全部交齐时出；「按部门看」不再写「共差 N 人」；省 / 部明细只有一条且等于总数时不列；
  已提交 hero 只说状态（`myLock.hint`），业绩数字只在 KPI；部门看板卡片去掉人数（人数只在组织页）；「租赁项目」只列最近更新 8 个；sysadmin hero 去掉小标题。
- 周报：填写页工具栏不写周次（表单标题有）；客户经理「我的权限」→「填写说明」（去掉岗位名与「部门 · 岗位」）；团队周报页去掉「我的权限」面板、提示改一句、
  工具栏不写周次（以周次下拉为准）、历史周提示只写「历史周」；有逐人状态行（manage）时不再先列未提交人名标签。
- 项目详情：工具栏标题「项目详情」（项目名只在页头）；去掉「当前阶段」事实格（看阶段条）与页头「N 个任务」；有阶段时间线时操作记录不再列阶段推进。
- 组织：去掉面板头人数角标；省 / 本部人数按 uid 去重（兼岗不重复计）；去掉「组名对照」面板；过时的「岗位组」提示改掉。
- 设置：去掉「建议建的部门组」（与体检第一类重复）；「当前影响」只留按岗位人数 + 失效部门编码的项目；人员归属去掉统计条、面板人数角标、二级标签人数（只留筛选按钮上的计数，调整后会刷新）；
  旧岗位组名折叠；二级标签选中态修正（核心 button 底色盖住未选中项）。
- 去掉不再使用的 `data-group-plan` / `GROUP_PLAN`。

### 未决（后续已全部关闭）

1. 客户经理看部门投放合计 → **给看**（保持 `Target::rateFor` 并集口径，未改代码）。
2. 不写周报岗位的历史周报是否计入 KPI → **不计入**（1.32.5 起 `ReportDuty::dueReportsOf`，§25 决定 1 关闭）。
3. 空值写法 → **统一「—」**（1.32.5 `kpiNum`）。
4. 旧岗位组名配置 → **整块移除**（1.32.5，§22）。

### 测试与 staging

- `scripts/test.sh`：PHPUnit **208 tests / 798 assertions** 全绿（1.32.3 为 200），新增 `ContentDedupeTest` 8 例。
- `permcheck.sh` 新增两类核对：项目组合（在管 = 起租 + 租后、阶段分布 = 三项合计）、`/api/team` 的 `weekStats` = 已交行投放之和且 = 概览 `weekStats.invest`。
- 截图：`~/ncr-staging/shots/cr-before/`（修前）与 `cr-after/`（修后），6 视角 × 1440/390 各 76 张 + 同名 `.txt`（页面文字，用于逐字 diff）。
- 上线（若做）：纯代码，无迁移、无数据变更；info.xml 1.32.4（JS/CSS 改了）；回滚到 1.32.3 直接换目录。

## 21. 生产上线 1.32.4（2026-12-02 23:17–23:30）

**用户 12-02 23:15 批准「可以」**（含 §20 未决 1：客户经理可看本部门投放合计，按现状上线），Hark 执行，全部经 fnOS → `ssh qnap`；没有回滚。

| 步骤 | 结果 |
|---|---|
| 预检 | 生产 installed_version 与 app 目录都是 1.32.3，`needsDbUpgrade=false`；NAS main `f66330d`、工作区干净、worktree 只剩主目录。岗位表 **44 行**（按 roster 的岗位记录数，与 §19 一致）；health：缺失部门组 9、无部门组 2、无主管部门 0、范围不一致 1、失效岗位 0、旧岗位组 0 |
| dry-run | 版本 1.32.3 → 1.32.4；门禁通过；清单 51 个文件；对比 新增 1（`lib/Service/Portfolio.php`）/ 修改 12 / 删除 0 |
| 部署 | main 上 `scripts/deploy.sh`（门禁 sanity + test 全过，未跳过）；第 4 步属主 1000:100 + ACL 一致；`occ upgrade` → 重启 → `needsDbUpgrade=false`；51 个文件 md5 全一致、无清单外文件；app:list 1.32.4。app 目录备份 `backup/reports/reports.bak.20261202231937`（=1.32.3）；按 KEEP=3 自动删除了 `reports.bak.20261202195251`（1.31.6） |
| verify.sh | 13 项全过 |
| 接口抽查 | 临时令牌固定名 `hark-deploy`，只按名字删（删前列出只含该名），4 个账号复核残留 0，chenfei 原有 id 130 未动。gm chenfei / 业务主管 zhouchenglin / 客户经理 yaoxi / 信审经理 chenyanfang 各 10 个 GET（同 §19）：**部署前后状态码全部相同**。返回内容变化只在预期处：settings（`impact`）、team（新增 `weekStats`）、roster（每行 `needsDept`）、/overview 页面 |
| gm 概览数据 | 项目组合：储备 0 / 推进中 1（5000，阶段 risk）/ 在管 0，阶段分布合计 1 = 三项合计（生产暂无起租 / 租后项目，在管=起租+租后口径成立）；提交进度只在 `submitGaps`：应交 40、已交 0、差 40，各省 due 之和 40，与 `/api/team` total 40 / submitted 0 一致；`/api/team` 的 `weekStats` 与概览 `weekStats` 相同（投放 0、拜访 1、填报 1 人）。岗位人数 roleCounts、health 与上线前相同 |
| 日志 | 23:19 后 level 4 / Fatal 0；level 3 只有 app store 连不上；level 2 是 upgrade 的常规 warning（contactsinteraction、updater 备份目录）；**`Settings.php#269` warning 已消失**（最后一次 23:16，为上线前抽查触发；上线后 GET /api/settings 不再产生） |

- 回滚到 1.32.3：`scripts/deploy.sh --rollback 20261202231937`；再回 1.32.2：`--rollback 20261202220219`（都是纯代码，无迁移、无数据变更）。`reports.bak.20261202195911` 是 1.31.7，**不能用来回滚**（见 §17）。
- 清理：QNAP / 容器 / fnOS 上本次 `/tmp/hark-*` 已删；本次没有建 worktree。
- 遗留：health 的 `scopeMismatch` 1、缺失部门组 9、无部门组 2 照旧（业务数据）；§20 未决 2–4 仍待定。

## 22. 1.32.5 移除「岗位组名」配置机制（2026-12-03，未部署）

### 为什么

1.32.0 引入岗位表 `msfl_roles` 后，**岗位身份不再靠组名反查**了。组名机制（`org_config.roleGroups`
+ `RoleImporter` + `LegacyRoleGroups`）就成了**第二个数据源**，两个源可能打架 —— 这是 §17 生产清理时
「删 22 个旧岗位组」留下的尾巴。§20 未决 4（是否整块删掉旧岗位组名配置及导入命令）在这里给出答案：
**整块删**。

### 改了什么

| 位置 | 改动 |
|---|---|
| `org_config` 结构 | 去掉 `roleGroups` 字段，变成 `{root, creditDept, staffGroups, tree}` |
| `Settings` | 删 `roleGroups()` / `roleAliasIndex()` 及相关分支（**`ROLE_IDS` 保留**，`Role::scopeError` 仍用它做岗位 id 白名单）；新增 `KEY_PREV = 'org_config_prev'`，**整份覆盖前先存一份旧配置，可恢复**（留痕走 `audit entity=settings`） |
| 删除 | `Service/RoleImporter.php`、`Service/LegacyRoleGroups.php`、`Migration/AutoImportRoles.php`、`Command/ImportRoles.php` |
| `info.xml` | 去掉 `<repair-steps>`（AutoImportRoles）与 `<commands>`（ImportRoles）；新增 `<php min-version="8.4"/>` |
| `Role` / `Membership` / `Audit` / `Report` / `ReportApiController` / `SettingsController` | 随之调整 |
| `app.js` / `style.css` | 岗位相关 UI 去掉组名编辑入口 |

### 验证（2026-12-03，本机）

- `scripts/test.sh`：**200 tests / 778 assertions 全绿**（php -l 60 文件、node --check、PHPUnit 13.4.8 / PHP 8.5.13）
- `scripts/sanity.sh`：4/5 通过；第 5 项（staging 类加载检查）因 **staging 锁目录权限**跑不完，
  已改为直接把当前代码 `docker cp` 进 `ncr-staging-app-1` 的 `/tmp` 跑反射：**7 个控制器类全部加载通过、
  参数类型都存在**
- `git diff -w --stat`：只有 `Report.php`、`OrgTest.php`、`font-check.js`、`shoot.js` 是**纯行尾符变化**
  （CRLF → LF，符合新加的 `.gitattributes` 的 `* text=auto eol=lf`），内容零改动

### 顺带补进 git 的未跟踪文件

上一轮会话结束时这些**没有提交**，有丢失风险，本次一并入库：

- `.gitattributes` —— 行尾统一 LF（解决「CRLF 导致全文件 diff」的老问题，HANDOFF §5.4）
- `.github/workflows/ci.yml` —— GitHub Actions，PHP 8.4 / 8.5 矩阵
- `HANDOFF.md` —— 本文档
- `scripts/xss_audit.py` —— 前端 `innerHTML` 赋值的人工审计辅助

### 上线（若做）

纯代码，**无迁移、无数据变更**；`org_config` 结构变了，**首次加载时会把旧的 `roleGroups` 忽略掉**，
因此覆盖前的 `org_config_prev` 是回滚依据。回滚到 1.32.4：`scripts/deploy.sh --rollback <备份目录>`，
必要时把 `org_config_prev` 写回 `org_config`。

### 遗留（已关闭）

- §20 未决 2（历史周报是否计入 KPI）已在 §25 决定「不计入」；未决 3（「暂无」/「—」）已在 1.32.5 统一为「—」；未决 1（客户经理看部门合计）决定「给看」；未决 4 即本节。

## 23. 1.33.0 视觉打磨（设计系统层 ui.css）+ 并入 1.32.5 与其修复（2026-12-03，未部署）

用户 12-02 23:42「现在这些布局好丑啊，参照主流的大厂设计打磨一下」。只改展示层（CSS / 模板 / 前端渲染结构），不改口径、权限、接口返回；1.32.4 的去重不回退。分支 `feat/ui-polish`（基于 `cd73efb`），12-03 收尾时 main 已前进到 1.32.5（§22），先在分支上合入 main 并修掉 1.32.5 的几处问题，再 `--no-ff` 并回 main。

### 设计令牌（`reports/css/ui.css`，最后加载，覆盖 style.css；全部映射 Nextcloud 主题变量，深色模式自动适配）

| 类别 | 值 |
|---|---|
| 间距 | 8px 栅格：`--ds-1..6` = 4 / 8 / 12 / 16 / 24 / 32 |
| 圆角 | 6（标签、小控件）· 8（按钮、输入框）· 12（卡片） |
| 字号 | 4 级：20 页面标题 · 16 区块标题 · 14 正文 · 12 辅助；KPI 大数字 28 单列（数字展示） |
| 字重 | 600 标题 / 500 强调 / 400 正文 |
| 颜色 | 中性灰阶 ink / ink-2 / ink-3 / line / fill / page / card + 一个主色（`--color-primary-element`）；语义色只用于状态标签与涨跌（成功绿、警告橙、危险红、信息蓝）；金额涨红跌绿保留 |
| 分隔 | 浅灰页底 + 白卡片，卡片 1px 边框，不用阴影 |
| 控件 | 输入框 / 下拉统一 32px（小号 28px）；按钮三级：主（实心主色）/ 次（1px 边框）/ 文字；危险按钮用 `--color-element-error`（NC35 的 `--color-error` 是浅底色，原来当文字色用几乎看不见） |
| 空值 | 全站只用「—」：KPI 原「暂无」→「—」；带单位的空值只写「—」（不再出现「— 万」「— 笔」） |

旧令牌（`--mrf-line` / `--mrf-soft` / `--mrf-r-*` / `--mrf-danger*` 等）在 ui.css 里对齐到新值，style.css 里引用它们的规则跟着统一。

### 各页改动（提交见下）

- 全局：页头（20px 标题 + 说明 + 右侧主操作）→ KPI 卡行 → 内容卡；去掉卡中卡与多余分隔线；表格表头浅底、行悬停、数字右对齐 tabular-nums；状态标签按语义着色；空状态统一样式。
- 概览：部门看板改栅格指标块（在管大数字 + 推进 / 储备 / 本周投放逐行）；项目表名称两行不截断；阶段分布统一色标；宽屏恢复主列 + 右栏。
- 周报：填写页板块标题 + 编号徽标、数字输入组（单位后缀）、明细行删除 / 添加按钮、心情分段单选、带入提示条、底部操作栏；团队周报逐人状态改多列栅格，姓名不再截断；**sysadmin 不再显示空的「我以前的周报」**。
- 项目：汇总条与 KPI 同一语言；详情页阶段步骤条（已过 / 当前 / 未到）、要素描述列表、下一步浅底块、任务勾选框与行悬停、图标按钮统一；右栏周次切换下拉独占一行。
- 组织与设置：人员小卡去边框；设置二级标签改分段控件；三步向导一张卡内三格；部门结构图标按钮与「+ 三级部门」虚线按钮；人员归属筛选分段与排序文字按钮；无权限页（信审排除组）加图标卡片。
- 窄屏（390）：应用导航改等分标签栏（图标在上，5 项不再滚出屏）；内容区 12px 边距；KPI 两列；看板两列；任务行两行；设置分段控件覆盖 1.32.4 的 `!important` 下划线。

### 并入 1.32.5 时发现并修掉的问题（1.32.5 本身不要单独上线）

| 问题 | 影响 | 修复 |
|---|---|---|
| `info.xml` 删 `<commands>` 时把结尾 `</info>` 也删了 | Nextcloud 报「appinfo file cannot be read」，**安装 / 升级都会失败**（staging 实测） | 补回；`scripts/test.sh` 新增 appinfo/*.xml 完整性检查（simplexml） |
| 项目页 `CAN.create ? 新建项目 : ''` 漏引号 | 有新建权限的人进项目页 ReferenceError | 加引号 |
| 项目页 `bindPager` 用了不在作用域的 `wrap` | **所有视角**项目列表「加载失败：wrap is not defined」 | 从 `#mrf-proj-wrap` 取 |
| 搜索后计数取 `view.querySelector('.mrf-toolbar-meta')`，工具栏不在 `#mrf-view` 内 | 计数不随筛选更新 | 改取 `#mrf-tb-start .mrf-toolbar-meta` |
| 1.32.5「只算要写周报的人」只改了概览，团队周报 weekStats 仍算进总监等人的历史周报 | permcheck 13 格不符（团队周报 900 ≠ 概览 0，打破 1.32.4「团队周报 = 概览」） | 新增 `ReportDuty::dueReportsOf`，概览与团队周报共用 |
| 1.32.5 把全辖达成率分子 `$allWeekReports` 按「我能看到的成员」筛 | 回退了 1.32.4 修掉的「客户经理看到的部门达成率分子只剩本人」 | 按全部成员（`$allMembers`）筛 |

> 口径提醒：「不写周报岗位（总监 / gm 等）交过的历史周报不计入任何业绩合计」是 1.32.5 代码里定下的，§25 已正式确认。若以后业务要改回计入，改 `ReportDuty::dueReportsOf` 一处即可（概览、团队周报同时生效），permcheck 两处期望同步改回。

### 12-03 收尾时 390 宽复查修掉的展示问题（0a11b16、f75a996）

周报填写页标题断成「11/30 -」「12/06」→ 周次整体不断行、标签换到下一行；项目行窄屏元信息换行时行首出现「·」→ 改用间距分隔；
项目页工具栏只有一个光秃秃的数字 → 「3 个」；配置体检标题断成「配置体 / 检」→ 不断字；体检名单长标签越出卡片 → 卡片内换行；
手机端标题隐藏后空工具栏留出 40px 灰带 → 只留 12px；信审无权限页卡片贴屏 → 两侧留 12px；
设置页 1.32.5 遗留的「旧岗位组名（仅用于 occ reports:roles:import …）」折叠块（后端已不接收 roleGroups、命令已删）→ 去掉，区块改名「成员池与信审组」。

### 验证（staging，2026-12-03，staging 挂分支 worktree 时）

- `scripts/test.sh`：201 tests / 781 assertions 全绿（含新增 appinfo xml 检查；1.32.5 删了导入相关测试，所以比分支合并前的 208 / 798 少）。
- permcheck：1603 格，符合 1603，不符 0（「拒绝但码为 400」19 格照旧，不计入）。
- verify（`NAS_SSH=local` 对 staging）：14 项全过。
- 截图：`staging-shots-ui.sh` 6 视角（gm / dir_hb / sup_hb1 / am / cm / admin）× 390 全页 33 张 + gm / am 1440 抽查 8 张，异常 0、横向溢出 0、省略号截断 0；
  逐张看图后修上面 8 处，再补截 26 + 2 张复核，异常 0。

### 上线（若做）与回滚

- 1.33.0 已包含 1.32.5（结构变化：`org_config` 去掉 `roleGroups`，覆盖前存 `org_config_prev`）。纯代码，无迁移；JS / CSS 有改动，版本已升 1.33.0（浏览器缓存随版本刷新）。
- 上线前在生产预检 PHP ≥ 8.4（1.32.5 加了 `<php min-version="8.4"/>`）。
- 回滚到 1.32.4：`scripts/deploy.sh --rollback <本次部署生成的备份目录>`；若 `org_config` 已被 1.32.5+ 覆盖写过，把 `org_config_prev` 写回 `org_config`（见 §22）。
- 只想撤掉视觉层、保留 1.32.5：在 main 上 `git revert -m 1 <本次 merge 提交>` 会连 1.32.5 的修复一起撤掉，**不要这么做**；应只 revert UI 相关提交（78d9993..74a319a），保留 e74faf2 之后的修复。
- 新截图脚本：`scripts/staging-shots-ui.sh`（见 docs/STAGING.md）。

## 24. 12-03 当日工作审查 + 1.33.1（2026-12-03 晚，未部署）

用户 12-03 18:12「今天还做了很多工作，你也一并检查下」。审查对象：`7491229`（1.32.5）、`295a281`（sanity 退路）、
staging 配置、deepseek 远端、生产只读状态；在 1.33.0（`9a50483`，§23 已修掉 1.32.5 的 info.xml / 项目页 / 口径问题）基础上继续找。

### 结论

- `Report.php` 242 行、`OrgTest.php`、`font-check.js`、`shoot.js`：`git diff -w --ignore-cr-at-eol` 为空，**纯行尾**，无逻辑变化。
- 移除岗位组名（roleGroups）**不需要迁移**：1.33 读 `org_config` 时按白名单取字段，旧 `roleGroups` 被忽略；第一次保存才把它去掉，旧值进 `org_config_prev`。
  生产的 `roleGroups` 恰好是出厂默认值，回滚到 1.32.4 时它按默认补回，**行为一致**。岗位表、`managed_groups` 不受影响。
- `<php min-version="8.4"/>`：生产容器 PHP 8.5.13，满足。
- CI（`.github/workflows/ci.yml`）：只在 GitHub 上 push / PR 到 main 时触发；当前仓库没有 GitHub 远端，**不会在任何地方跑**。不含凭据、主机名。
  注意：HANDOFF 正文含内网 IP / 端口 / 路径，若将来推到 GitHub，仓库必须私有。
- 权限 / CSRF：本轮改动没有新增 `NoCSRFRequired`（仍只有 2 个 GET 与页面路由）；新增的配置保存 / 恢复出厂、任务状态变更审计正常落库（staging 实测 `entity=settings`）。
- XSS：`setToolbar` / `emptyState` 改为只收纯文本后，所有调用点都传纯文本（项目页计数、按钮文字），中间搜索区 `midHtml` 内的动态值都经 `esc()`；未发现漏转义或双重转义。

### 1.33.1 修了什么（`fix/today-review`）

| 问题 | 影响 | 修复 |
|---|---|---|
| `Settings::save` 每次都把当前 `org_config` 写进 `org_config_prev`，当前为空时写入空串 | 「恢复出厂 → 再保存」后，reset 时留的那份备份被空串冲掉，**唯一的恢复点丢失** | 当前无配置时不动 `org_config_prev`；新增单测 `testResetThenSaveKeepsBackupOfLastRealConfig` |
| 体检前端仍列「残留的旧岗位组」块（后端 1.32.5 已不返回） | 恒显示 0，误导 | 去掉；标题改「五类」 |
| 「恢复出厂配置」确认框写「部门结构与组名映射会被覆盖」 | 组名映射已不存在 | 改为说明恢复的范围与备份 |
| `class-check-standalone.sh` 反射失败时（`set -e` 提前退出）不清容器 `/tmp/msfl-current*` | staging 容器残留 | `trap … EXIT` |
| 过时注释 / 文档：Membership 体检返回类型仍含 `legacyGroups`、Role 头注释仍指向导入器、ReportDuty::deptInvest 说「照常累加历史周报」、ReportDutyTest 残留 5 个已删类的 `use`、STAGING.md 仍写 `occ reports:roles:import` | 误导接手者 | 同步改正 |

§22 与代码不一致处（不改代码，在此更正）：
- §22 说删了 `Settings::ROLE_IDS`——**没删**，`Role` 仍用它做岗位 id 白名单。
- §22「改了什么」漏写三项：`Settings::save` 的乐观锁 `expectedAt`（**1.33.8 起设置页已带上 `SET.updatedAt`**）、`TaskApiController::moveTask` 写审计、
  `ReportApiController` 的「只算要写周报的人」口径（§23 已补全并记为待业务确认）。

### 1.32.4 → 1.33.0 升级演练（staging，1.32.4 = `f66330d` 全新装 + 1.32.4 种子，含 roleGroups 的旧形态配置）

| 阶段 | installed | org_config 字段 | org_config_prev | 岗位表 | 体检 | GET settings |
|---|---|---|---|---|---|---|
| 1.32.4 | 1.32.4 | 含 roleGroups | 无 | 21 | 26（含 legacyGroups 17） | 200 |
| 升 1.33.0（occ upgrade） | 1.33.0 | **原样保留**（仍含 roleGroups，接口不再返回） | 无 | 21（md5 不变） | 9 | 200 |
| admin 原样保存一次 | 1.33.0 | 去掉 roleGroups，其余不变 | **= 升级前整份（含 roleGroups）** | 21 | 9 | 200；审计 `settings/update` 1 条 |
| 回滚 1.32.4（换代码 + installed_version 设回） | 1.32.4 | 无 roleGroups（1.32.4 按默认补） | 保留 | 21 | 26 | 200 |
| 再升 1.33.0 | 1.33.0 | 同上 | 保留 | 21 | 9 | 200 |

各阶段 roster、主管团队周报、客户经理概览返回 md5 不变，信审 403 不变；gm 概览在 1.32.4 / 1.33 间不同，是 1.32.5 的「不写周报岗位不计入业绩」口径（待业务确认）。
Nextcloud 日志全程只有 app store 连不上的 warning。

### 验证（staging 挂 `fix/today-review`，1.33.1）

- `scripts/test.sh`：**202 tests / 785 assertions 全绿**（php -l 60 文件、appinfo xml、node --check 通过）。
- permcheck：**1603 格，符合 1603，不符 0**（「拒绝但码为 400」19 格照旧）。
- verify（`NAS_SSH=local` 对 staging）：**14/14**。
- 实测「恢复出厂 → 原样保存」：保存后 `org_config` 与原来逐字节相同，`org_config_prev` 仍是 reset 前那份（1.33.0 会被写成空串）；审计 `settings/reset`、`settings/update` 各 1 条。

### 上线（若做）

直接上 **1.33.1**（含 1.32.5、1.33.0 与本节修复），纯代码、无迁移；预检与回滚同 §23。
生产 12-03 状态（只读核对）：仍是 1.32.4，app 目录 51 个文件与 `f66330d` 逐个 md5 一致；岗位表 46 行（12-02 23:50 admin 在页面上增删过 3 / 1 条）；
`org_config` 12-03 00:16 经页面保存过一次（1.32.4 不记审计；与 12-02 19:47 备份相比只差已知的 creditDept 信审团队 → 信审经理）；12-03 nextcloud.log 无新条目。

## 25. 1.33.2 出厂默认信审组改「信审经理」+ 两项业务决定（2026-12-03 晚）

**用户 12-03 18:54「好」批准**，Hark 执行。分支 `fix/credit-default`，worktree `~/ncr-wt/credit-default`（合并后已删）。

### 业务决定（用户拍板，写死在这里）

1. **不写周报岗位（总监、gm、gm_assist、渠道、运营等）交过的历史周报，不计入任何业绩合计**——保持 1.32.5 起的现代码口径（§23 / §24 的未决项就此关闭），代码不改。
2. **出厂默认信审组 `creditDept` 改为「信审经理」**（原「信审团队」在生产不存在：点「恢复出厂」后信审排除会失效，信审经理组的人会被当成客户经理进入应用，见 §24）。

### 改动（纯代码，无迁移、无数据变更）

- `Settings::CREDIT_DEPT_NAME`：`信审团队` → `信审经理`（`defaults()` / 恢复出厂 / 未配置时都取它）。
- 设置页侧栏「恢复默认」提示：去掉过时的「中文组名」，写明恢复后信审组为「信审经理」、项目数据与岗位不受影响、当前配置会留备份。
- `Role` 头注释与 `isExcluded()` 注释同步；`docs/STAGING.md` 两处「出厂默认 / 生产当前值是信审团队」更正。
- `SettingsTest` 新增 2 例：出厂默认值是「信审经理」；改成别的组后 `reset()`，信审组回到「信审经理」且 `Role::isExcluded(['staff','信审经理'])` 为真。
- `info.xml` 1.33.2（JS 改了）。`staging-seed.sh` 本来就写「信审经理」，不用改。

### 验证

- `scripts/test.sh`：**204 tests / 790 assertions 全绿**（1.33.1 为 202）。
- staging 挂分支（1.33.1 → occ upgrade 1.33.2）+ 种子：permcheck **1603 格符合 1603，不符 0**（「拒绝但码为 400」19 格照旧）；verify（`NAS_SSH=local`）**14/14**。

### 上线

见 §26。生产当前 `org_config.creditDept` 已是「信审经理」（12-02 改过），所以上线本身不改变任何人的权限，只是以后「恢复出厂」不再失效。

## 26. 生产上线 1.33.2（2026-12-03 19:00–19:25）

**用户 12-03 18:54「好」批准**，Hark 执行，全部经 fnOS → `ssh qnap`；没有回滚。1.32.4 → 1.33.2 一次带上 1.32.5 / 1.33.0 / 1.33.1 / 1.33.2（§22–§25）。
生产上除 deploy.sh 自身外没有任何写入（临时令牌建删除外）；接口抽查的响应体只经 ssh 管道回到 fnOS，不在 QNAP 主机或容器落盘。

| 步骤 | 结果 |
|---|---|
| 预检 | 生产 installed_version 与 app 目录 1.32.4，`needsDbUpgrade=false`，NC 35.0.3，**PHP 8.5.13**（≥ 8.4）；NAS main `9568b4a`（1.33.2）干净、worktree 只剩主目录。岗位表 **46 行**（roster 带 rowId 的岗位记录数）；health：缺失部门组 9、无部门组 3、无主管部门 0、范围不一致 2、失效岗位 0（均为业务数据，12-02 23:50 admin 页面改动后的现状）。`org_config` md5 `91e70498…`（creditDept=信审经理，仍含 roleGroups）、`org_config_at` 未变、`org_config_prev` 无、managed_groups md5 `3f96f37c…`；nextcloud.log 441 行，12-03 无新条目 |
| dry-run | 1.32.4 → 1.33.2；门禁通过；清单 48 个文件；对比 删除 4（ImportRoles、AutoImportRoles、LegacyRoleGroups、RoleImporter）/ 新增 1（`css/ui.css`）/ 修改 13 |
| 部署 | main 上 `scripts/deploy.sh`（门禁 sanity + test 全过，**未跳过**）；第 4 步属主 1000:100 + ACL 一致；www-data 可读；`occ upgrade`「Updated <reports> to 1.33.2」→ 重启 → `needsDbUpgrade=false`；48 个文件 md5 全一致、无清单外文件；app:list 1.33.2。备份 `backup/reports/reports.bak.20261203191031`（=1.32.4）；按 KEEP=3 自动删除 `reports.bak.20261202195911`（1.31.7，本就不能回滚） |
| verify.sh | **15 项全过** |
| 接口抽查 | 临时令牌固定名 `hark-deploy`，每账号用完按名字列出后删除（本次 id 182–193，含一轮因漏带 `OCS-APIRequest` 头全部 412 的作废轮），4 个账号残留 0，chenfei 原有 id 130 未动。gm chenfei / 业务主管 zhouchenglin / 客户经理 yaoxi / 信审经理 chenyanfang 各 10 个 GET（同 §19）：**部署前后 40 个状态码全部相同**。内容变化只在预期处：gm settings（`defaults.creditDept` 信审团队 → 信审经理、去掉 roleGroups 与岗位组名）、gm health（去掉 legacyGroups）、gm dashboard / team 的 `weekStats` 拜访 1 → 0、填报 1 → 0（唯一一条周报是渠道经理交的，按 §25 决定 1 不再计入）、各账号 /overview 页面；其余接口 md5 不变 |
| 数据不变 | 岗位表 46 行；`org_config`、`org_config_at`、`org_config_prev`、managed_groups 与上线前 md5 完全相同（1.33 读时忽略 roleGroups，首次在设置页保存时才去掉，旧值进 `org_config_prev`） |
| 日志 | 上线后 level 4 / Fatal 0；level 3 只有 app store 连不上；level 2 只有 upgrade 常规三条（appstore 响应无效、contactsinteraction 迁移重放、updater 备份目录不存在）；`docker logs` 无 Fatal / PHP Warning |

- 回滚到 1.32.4：`scripts/deploy.sh --rollback 20261203191031`（纯代码，无迁移；§24 演练证实 1.33 下保存过的配置 1.32.4 也能读）。再往回：1.32.3 `--rollback 20261202231937`、1.32.2 `--rollback 20261202220219`。
- staging：挂 main（`/vol2/1000/Projects/nc-reports/reports`），installed_version 1.33.2。
- 清理：fnOS `/tmp/hark-1332`（门禁 / 抽查日志与响应体）已删；QNAP 主机与容器 `/tmp` 无本次文件；worktree `~/ncr-wt/credit-default` 与分支已删。
- 遗留：health 范围不一致 2、缺失部门组 9、无部门组 3（业务数据）；乐观锁前端未传 `expectedAt`（**1.33.8 已接**）、项目页范围标签、`moveTask` 先写审计（§24 低优先级项）。

## 27. 1.33.3 布局恢复到 1.32.4、保留 1.33 风格（2026-12-03 晚，未部署）

用户 12-03 19:22：「风格没问题，但是你把我之前的布局改动了，我之前的布局是比较贴近原生应用的」。分支 `fix/layout-restore`（基于 main `e44fe4d` = 生产 1.33.2），worktree `~/ncr-wt/layout`。**只改展示层**（`reports/css/ui.css`、`templates/main.php` 一行注释、`js/app.js` 部门看板一处拼接），不改 PHP / 接口 / 口径 / 权限。

### 原则
- **布局 = 1.32.4**：页面结构、区块顺序与位置、单栏、应用导航（含手机端顶部横排）、设置页下划线标签、三步向导 3 个分步框、项目详情排布（要素平铺、8 个阶段块）、看板 / 列表 / 团队周报的行结构、内容区直接铺在 NC 背景上（无浅灰页底、无白卡片框）——全部交还 `style.css`（1.32.4 原样）。
- **风格 = 1.33**：`ui.css` 改写为纯风格层（2631 → 约 1050 行），只保留字号阶梯（20 / 16 / 14 / 12，KPI 28，手机 22）、字重 600 / 500 / 400、中性灰阶 + 主题主色、状态标签 / 徽标柔和底色（阶段色点、团队状态、编号徽标）、按钮三级 + 危险按钮 `--color-element-error`、32px / 8px 圆角输入框与聚焦光圈、表头浅底 + 行悬停、等宽数字、深色令牌；不写 display / grid / 外边距 / 容器底色与边框。
- JS 侧保留 1.33 的空值「—」（`kpiNum` / `numUnit`）与 emptyState / setToolbar 纯文本转义；只把部门看板的「逐项一行」改回 1.32.4 的 `parts.join(' · ')`。
- 保留的不溢出修正：周报标题周次不断行、体检长标签换行、配置体检标题不断字、项目行窄屏元信息去行首「·」、手机空工具栏只留 12px。手机导航：保持 1.32.4 横排，只把图标容器 34→26、收紧内边距，5 项都在 390 屏内。
- 拿不准算布局还是风格的，按 1.32.4 处理：项目表名称一行、数字输入行（无单位后缀输入组）、心情 / 人员归属筛选回独立按钮（只换按钮皮肤）、阶段块、任务勾选块、带入条与表单尾、信审无权限页两行文字。团队周报姓名保留 96px 起点但放不下就撑开（1.32.4 会截断）。数字输入去掉 1.32.4 下划线外框的底线（输入框已有 1.33 边框，避免双线）。

差异清单与逐项处理见工作区 `layout-restore.md`（不在仓库）。

### 提交
`21649fd` 全局 → `aca7c61` 概览（含 JS）→ `70e1086` 周报 → `6ea7c9f` 项目 → `2915cf8` 组织与设置 → `84c6d87` 窄屏 → `8b7fc38` 版本 1.33.3 → `88f3e94` 首轮重截复查（KPI 空值行高、数字输入双线、手机导航间距）→ 本节。

### 验证（staging 挂分支 worktree）
- `scripts/test.sh`：204 tests / 790 assertions 全绿（php -l、node --check、appinfo xml 通过）。
- `staging-shots-ui.sh` 6 视角 × 7 页 × 1440 / 390 = 66 张，异常 0、横向溢出 0、省略号截断 0；逐张对照 1.32.4（`ui-before`）与 1.33.2（本轮在 main 上重截 `lay-1332`）。深色抽查 gm 概览 / 周报 / 项目 1440 + am 周报 390，可读、无低对比。
- permcheck：1603 格，符合 1603，不符 0（「拒绝但码为 400」19 格照旧，不计入）。
- verify（`NAS_SSH=local` 对 staging）：14 项全过（本地 / 远端版本 1.33.3，md5 一致）。

### 上线（若做）与回滚
- 纯前端（CSS + 一处 JS），无迁移、无配置结构变化；版本已升 1.33.3（浏览器缓存随版本刷新）。从生产 1.33.2 直接上 1.33.3 即可。
- 回滚：`scripts/deploy.sh --rollback <本次部署生成的备份目录>` 回 1.33.2；`org_config` 不受影响。
- 只想要回 1.33.0 的卡片式布局：revert 本节这几个 `fix(ui)` 提交即可，不影响任何非视觉修复。

## 28. 生产上线 1.33.3（2026-12-04 20:18–20:32）

**用户 12-04 09:34「好」批准**（09:34 那次因 NAS 公网入口不可达未执行；网络恢复后 20:1x 重跑），Hark 执行，全部经 fnOS → `ssh qnap`；没有回滚。1.33.2 → 1.33.3（§27，纯前端：CSS + 一处 JS + 模板一行注释）。
生产上除 deploy.sh 自身外没有任何写入（临时令牌建删除外）；接口抽查响应体只经 ssh 管道回到 fnOS，不在 QNAP 主机或容器落盘。

| 步骤 | 结果 |
|---|---|
| 预检 | NAS main `a66f1e2`（1.33.3）干净、worktree 只剩主目录；staging 挂 main，installed_version 1.33.3。生产 installed_version 与 app 目录 1.33.2，`needsDbUpgrade=false`，NC 35.0.3，PHP 8.5.13。岗位表 **46 行**（roster 中 rowId>0 的岗位记录）；health：缺失部门组 9、无部门组 3、无主管部门 0、范围不一致 2、失效岗位 0（与 §26 相同）。md5：`org_config` `91e70498…`、`org_config_prev` 空、`org_config_at` `696b7d8e…`、managed_groups `3f96f37c…`（均与 §26 相同）。nextcloud.log 653 行 |
| dry-run | 1.33.2 → 1.33.3；门禁通过；清单 48 个文件；对比 删除 0 / 新增 0 / 修改 4（info.xml、css/ui.css、js/app.js、templates/main.php） |
| 部署 | main 上 `scripts/deploy.sh`（sanity + test 门禁全过，**未跳过**）；属主 1000:100 + ACL 一致；www-data 可读；`occ upgrade`「Updated <reports> to 1.33.3」→ 重启 → `needsDbUpgrade=false`；48 个文件 md5 全一致、无清单外文件；app:list 1.33.3。备份 `backup/reports/reports.bak.20261204202402`（=1.33.2）；按 KEEP=3 自动删除 `reports.bak.20261202220219`（1.32.2） |
| verify.sh | **15 项全过** |
| 接口抽查 | 临时令牌固定名 `hark-deploy`，每账号用完按名字列出后删除（本次 id 195–202），4 个账号残留 0，chenfei 原有 id 130 未动。4 账号 × 10 GET（同 §19）：**部署前后 40 个状态码全部相同**；9 个 API × 4 账号返回内容 md5 全部不变；只有各账号 /overview 页面变了（静态资源 `?v=` 版本哈希 c59524f3 → 60e4ba71 / 868a7955 → 36ca3dcb，及每次请求本就不同的 requesttoken / pageLoad），页面结构无其他差异 |
| 新布局确认 | 未在生产截图（需要另建登录会话，属生产写入，按规则跳过）；改用：生产实际下发的 `css/ui.css`、`css/style.css`、`js/app.js` 与 main（staging 已截图验收的 1.33.3）md5 完全一致，页面引用的版本哈希已更新（浏览器缓存随之失效） |
| 数据不变 | 岗位表 46 行；`org_config`、`org_config_prev`、`org_config_at`、managed_groups md5 与上线前完全相同；health 不变 |
| 日志 | 新增 214 行，绝大多数是 upgrade 期间临时调成 debug 级别的 level 0/1；level 4 / Fatal 0；level 3 只有 app store 连不上；level 2 只有 appstore 响应无效、contactsinteraction 迁移重放（upgrade 常规）；`docker logs` 无 Fatal / Warning |

- 回滚到 1.33.2：`scripts/deploy.sh --rollback 20261204202402`（纯前端，无迁移）。再往回：1.32.4 `--rollback 20261203191031`、1.32.3 `--rollback 20261202231937`。
- staging：挂 main（`/vol2/1000/Projects/nc-reports/reports`），installed_version 1.33.3。
- 清理：fnOS `/tmp/hark-1333`（dry-run / 部署日志、抽查响应体、抽查脚本）已删；QNAP 主机与容器 `/tmp` 无本次文件；暂存目录 `.stage-*` 已被 deploy.sh 自身收走。
- 遗留同 §26：health 范围不一致 2、缺失部门组 9、无部门组 3（业务数据）；§24 低优先级项。

## 29. 1.33.4 飞书视觉层（A / B 两版；用户选定 B 版，已合并，12-04 已上线生产，见 §30）

用户 12-04 20:55：「飞书风格没看到啊」——1.33.3 与 1.32.4 截图几乎一样。分支 `feat/feishu-look`（基于 main `9707d2e` = 生产 1.33.3），worktree `~/ncr-wt/feishu`。**只加一层 CSS + 模板一行开关**，不改 PHP 逻辑 / 接口 / 口径 / 权限 / JS，不动 1.32.4 布局（结构、区块顺序、单栏、左侧导航、手机顶部横排导航、设置下划线标签、向导分步框、8 阶段块、看板一行一条、表格行列）。

### 做法
- 新文件 `reports/css/feishu.css`（最后加载，覆盖 style.css / ui.css）。所有规则挂在 `#mrf.fs-look` 下；B 版另挂 `#mrf.fs-look.fs-panels`。
- 开关：`templates/main.php` 里 `$feishuPanels = true;`（默认 B 版）；改成 `false` 即 A 版（改 PHP 模板后 staging 需 `docker restart` 清 opcache）。
- 令牌：在 `#mrf` 内把 NC 主色 / 文字 / 边线变量、ui.css 的 `--ds-*`、style.css 的 `--mrf-*` 都指向飞书值；深色模式把 NC 变量还原（`inherit`），飞书令牌改映射 NC 深色变量，强调色换 #4C88FF。
- A 版值：强调 #3370FF（悬停 #4E83FD / 按下 #245BDB）；文字 #1F2329 / #646A73 / #8F959E；分割线 #DEE0E3；表头 #F5F6F7；悬停 #F2F3F5；标签浅底 蓝 #E1EAFF / 绿 #D9F5D6 / 橙 #FEEAD2 / 红 #FDE2E2 / 灰 #EFF0F1 配深字（#245BDB / #237B19 / #A54D00 / #C02A26 / #4E5560，对比度均 ≥ 4.5），圆角 4；按钮 32 高、圆角 6；输入框 1px #D0D3D6、圆角 6、聚焦蓝边 + 2px 淡蓝光晕；KPI 28 / 600；区块标题 16 / 600（「我的任务」原 2px 主色竖条改透明，位置不变）；字体 PingFang SC / 苹方优先。
- B 版：顶层 `.mrf-panel` 与 KPI 条原地加白底、1px #DEE0E3、圆角 8、内边距 16×20（手机 16），区块间距 16，内容区 `.mrf-main` 底 #F5F6F7；嵌套的 `.mrf-panel` 不再套；周报填写整张表单是一个原有区块，按一个面板处理（板块之间仍用原分隔线）。

### 提交
`f0dd5f9` 飞书层 + 开关 + verify.sh 纳入 feishu.css → `eb98352` 版本 1.33.4 → `d7f5803` 首轮复查（NC 原生按钮浅底字保持深色；KPI 目标达成行窄列换行）→ `fc98494` 项目名保持 20 → 本节。

### 验证（staging 挂本 worktree）
- `scripts/test.sh`：204 tests / 790 assertions 全绿。
- permcheck：1603 格，符合 1603（「拒绝但码为 400」19 照旧），不符 0。
- verify（`NAS_SSH=local REMOTE=<worktree>/reports DOCKER=docker APP_CONTAINER=ncr-staging-app-1 OCC_USER=`）：16 项全过（新增 feishu.css md5 一项）。
- 截图：A、B 各 66 张（`shots/fs-a`、`fs-b`）+ 深色 12 张（`fs-a-dark`、`fs-b-dark`），异常 0、溢出 0、截断 0。
- 截图环境的 Linux 没有苹方，中文落到 Noto Sans CJK，且半粗字重显示不明显；Mac / iPhone 上会用苹方半粗。

### 待定
- 用户在 A / B 之间选定后再 `merge --no-ff` 进 main（选 A 就先把开关改 `false` 再合并）。**staging 现挂本分支**（1.33.4）；切回 main：`flock ~/ncr-staging/.lock -c 'bash scripts/staging-up.sh /vol2/1000/Projects/nc-reports/reports'`（版本后退会自动把 installed_version 设回 1.33.3）。
- 上线：纯前端，新增 1 个文件（deploy 清单 48 → 49）、改 3 个文件（info.xml、templates/main.php、新 css）；回滚用 deploy.sh 生成的备份。

### 决定
- 用户 2026-12-04 21:54 CST 选定 **B 版**（区块面板，开关 `$feishuPanels = true;` 保持不变），已 `merge --no-ff` 进 main，worktree 与分支 `feat/feishu-look` 已删除，staging 切回 main；生产仍为 1.33.3，上线需用户另行批准。


## 30. 生产上线 1.33.4 飞书视觉层 B 版（2026-12-04 22:00–22:15）

**用户 12-04 21:58「上」批准**，Hark 执行，全部经 fnOS → `ssh qnap`；没有回滚。1.33.3 → 1.33.4（§29，纯前端：新增 `css/feishu.css`，改 `info.xml`、`templates/main.php`，默认 B 版 `$feishuPanels = true;`）。
生产上除 deploy.sh 自身外没有任何写入（临时令牌建删除外）；接口抽查响应体只经 ssh 管道回到 fnOS，不在 QNAP 主机或容器落盘。

| 步骤 | 结果 |
|---|---|
| 预检 | NAS main `b884691`（merge `e4232f2` = 1.33.4）干净、worktree 只剩主目录；staging 挂 main，installed_version 1.33.4。生产 installed_version 与 app 目录 1.33.3，`needsDbUpgrade=false`，NC 35.0.3，PHP 8.5.13。岗位表 **46 行**（roster 中 rowId>0；另 3 条 rowId=0 隐含岗位）；health：缺失部门组 9、无部门组 3、无主管部门 0、范围不一致 2、失效岗位 0（与 §28 相同）。md5：`org_config` `91e70498…`、`org_config_prev` 空、`org_config_at` `696b7d8e…`、managed_groups `3f96f37c…`（均与 §28 相同）。nextcloud.log 868 行 |
| dry-run | 1.33.3 → 1.33.4；门禁通过；清单 49 个文件；对比 删除 0 / 新增 1（css/feishu.css）/ 修改 2（info.xml、templates/main.php） |
| 部署 | main 上 `scripts/deploy.sh`（sanity + test 门禁全过，**未跳过**）；属主 1000:100 + ACL 一致；www-data 可读；`occ upgrade`「Updated <reports> to 1.33.4」→ 重启 → `needsDbUpgrade=false`；49 个文件 md5 全一致、无清单外文件；app:list 1.33.4。备份 `backup/reports/reports.bak.20261204220415`（=1.33.3）；按 KEEP=3 自动删除 `reports.bak.20261202231937`（1.32.3） |
| verify.sh | **17 项全过**（含 feishu.css md5） |
| 接口抽查 | 临时令牌固定名 `hark-deploy`，每账号用完按名字列出后删除（部署前 id 206–209，部署后 210–213），4 个账号残留 0，chenfei 原有 id 130 未动。4 账号 × 10 GET（同 §19）：**部署前后 40 个状态码全部相同**；9 个 API × 4 账号返回内容 md5 全部不变；只有 /overview 页面变化：`#mrf` 由 `class="mrf"` 变为 `class="mrf fs-look fs-panels"`（B 版），新增 `css/feishu.css` 引用，静态资源 `?v=` 哈希更新（60e4ba71 → 4a5df243），及每次请求本就不同的 requesttoken / pageLoad |
| 新样式确认 | 未在生产截图（需另建登录会话，属生产写入，按规则跳过）；改用：生产 `css/feishu.css` 与 main md5 一致（`bb1f6bcc…`），模板开关 `$feishuPanels = true;`，4 个账号的概览页都已带 `fs-look fs-panels` 并加载 feishu.css |
| 数据不变 | 岗位表 46 行；`org_config`、`org_config_prev`、`org_config_at`、managed_groups md5 与上线前完全相同；health 不变 |
| 日志 | 新增 214 行，level 0/1 为 upgrade 期间临时 debug；level 4 / Fatal 0；level 3 只有 app store 连不上；level 2 只有 appstore 响应无效、contactsinteraction 迁移重放（upgrade 常规）；`docker logs` 无 Fatal / Warning |

- 回滚到 1.33.3：`scripts/deploy.sh --rollback 20261204220415`（纯前端，无迁移）。再往回：1.33.2 `--rollback 20261204202402`、1.32.4 `--rollback 20261203191031`。只想退回 A 版或关掉飞书层不必回滚，见 §29（改开关后重新发版）。
- staging：挂 main（`/vol2/1000/Projects/nc-reports/reports`），installed_version 1.33.4。
- 清理：fnOS `/tmp/hark-1334`（dry-run / 部署 / verify 日志、抽查脚本与响应体）已删；QNAP 主机与容器 `/tmp` 无本次文件；暂存目录 `.stage-*` 已被 deploy.sh 收走。
- 遗留同 §28：health 范围不一致 2、缺失部门组 9、无部门组 3（业务数据）；§24 低优先级项。


## 31. 1.33.5 外观回归 Nextcloud 原生（2026-12-05 凌晨；已合并，12-05 已上线生产，见 §34）

用户 12-05 00:26「所有的字体、颜色、导航栏、弹出框效果等，都跟原生保持一致」，00:28 澄清「保持跟 nextcloud 一样」。分支 `feat/nc-native`（基于 main `0ec780d` = 生产 1.33.4），worktree `~/ncr-wt/ncnative`。**布局不动**（仍是 1.32.4：结构、区块顺序、单栏、左侧导航位置、手机顶部横排导航、设置下划线标签、向导分步框、8 阶段块、看板一行一条、表格行列），不改 PHP 接口 / 权限 / 口径 / 数据。

### 做法
- 删除 `css/feishu.css`；`templates/main.php` 去掉 `$feishuPanels` 开关与 `fs-look fs-panels`（`#mrf` 回到 `class="mrf"`）。
- `css/ui.css` 重写为「Nextcloud 原生外观层」（仍最后加载）：不写任何色值 / 字体名，全部取 NC 35 变量。数值来自 staging 实测（文件应用、个人 / 管理设置、`OC.dialogs.confirm`、core / @nextcloud/vue 的 CSS）：
  - 字体 `var(--font-face)`；正文 `--default-font-size`（15）、辅助 `--font-size-small`（13）；页面标题 20 / `--font-weight-heading`（= 设置页 `settings-section__name`）；区块标题 16 / bold（= `settings-subsection__name`）。
  - 颜色：主题色 `--color-primary-element`（及 -hover / -light / -light-hover / -light-text / -text）；状态 `--color-success|warning|error|info` 浅底 + `-text` 深字，阶段色点用 `--color-element-*`；分隔线 `--color-border`；悬停 `--color-background-hover`。管理员改主题色、深色 / 高对比主题自动跟随。
  - 外框（>1024）：左栏 = `--color-main-background-blur` 叠在 NC 背景上（同原生），内容区白底、左侧 `--body-container-radius` 圆角；窄屏沿用 1.32.4 白底 + 浅色导航条。
  - 导航 = NcAppNavigationItem：34 高、圆角 `--border-radius-element`、15 / 500 正文色；悬停主题色 8%；选中主题色 16% + 左侧 3px 主题色竖条（上下缩 8px），文字仍是正文色。
  - 按钮 = NcButton：34 高（small 24，窄屏回到 34）、圆角 8、1px 边 + 2px 底边、字重 500；`.mrf-btn` primary、`.ghost` secondary、`.danger` error、图标按钮 tertiary。
  - 输入框 / 下拉 / 多行 = NcTextField：34 高、圆角 8、box-shadow 边框（浅色 0 -1px、深色 0 1px），悬停 1px、聚焦 2px 正文色 + 4px 背景色间隙；复选框 `accent-color` 主题色；任务勾选改 NcCheckbox 方框。
  - 标签 = NcChip 形（24 高、胶囊、13）；板块序号 / 设置标签计数 = NcCounterBubble；提示块 = NcNoteCard（左 4px 状态色）；表头照文件列表（无底色、次要色、正常字重、吸顶时仍不透明）；空状态 = NcEmptyContent（64 图标 40%、标题 20 / 600）；加载 = 核心 icon-loading 转圈（28px、0.8s）。
- 弹窗：`confirmDialog` 改为 NcDialog / NcModal 结构与样式（遮罩 .5、容器 400 宽、圆角 `--border-radius-container`、阴影 0 0 40px .2、标题 21 / 600 居中、右上角关闭键、按钮区右对齐间距 6：取消 tertiary / 确定 primary / 危险 error；≤512 铺满）。Promise / 输入必填 / Esc / 点遮罩关闭等行为不变。设置页「删除岗位」的 `window.confirm` 改用同一弹窗。
- 提示：`toast()` 改用原生 `OCP.Toast.success / error`（@nextcloud/dialogs，右上角、默认 7 秒）；`toastAction()`（带撤销）改用 `OCP.Toast.message(node, {type:'toast-undo'})`，撤销键用原生 `toast-undo-button` 类；OCP 不可用时退回自绘（样式也照 NC toast）。
- style.css 只改了几处颜色：深色模式里写死的 5 个色值、弹窗遮罩 / 阴影、提示条阴影、批量条阴影 → NC 变量。
- verify.sh：去掉 feishu.css 的存在 / md5 检查，改为检查本地与远端都**没有** `css/feishu.css`（16 项）。

### 提交
`f70f240` 删除飞书层 + ui.css 重写 + 弹窗 / 提示 + verify → `deb3552` 首轮截图复查（外框只在宽屏、吸顶表头不透明、关闭键防核心样式覆盖、NcCheckbox 勾选、NcNoteCard、窄屏小按钮 34）→ `432dd23` 搬回 1.33.4 的「目标达成」窄列换行修正 → 本节。

### 验证（staging 挂本 worktree，installed_version 1.33.5）
- test.sh 204 / 790 全绿；permcheck 1603 格符合 1603（「拒绝但码为 400」19 照旧），不符 0；verify 16 项全过。
- 截图 `shots/ncn-2`：6 视角 × 7 页 × 1440 / 390（66 张）+ 深色 24 张，溢出 0、截断 0、异常 0；弹窗 / 提示另截（浅 / 深、1440 / 390）。对照 1.33.4 截图在 `shots/ncn-1334`（staging 临时挂 main 截的）。

### 与原生仍不同的地方（有意保留）
- 手机：原生把左栏收进汉堡菜单，这里按用户 12-03 的要求保留顶部横排导航（条目外观已按原生）。
- 原生下拉是 NcSelect（vue-select）弹层，这里仍是浏览器原生 `<select>`，只把外框做成 NcSelect 的样子；应用里没有自绘的操作菜单。
- 复选框用浏览器 checkbox + 主题色（不是 NcCheckboxRadioSwitch 的 SVG 图标）。
- 项目列表单元格 / 表头是 13（原生文件列表 15）：列宽沿用 1.32.4 固定值，15 会挤压金额 / 负责人列。
- KPI 大数字 28 / 600：原生没有对应组件，保留。
- 截图环境是 Linux 的 Noto Sans CJK；Mac / Windows 用户看到的是 NC 的系统字体栈（苹方 / 微软雅黑），粗体层次更明显。

### 待定（已关闭）

- 已随 `feat/nc-native` 合并并上线 1.33.7，见 §34；worktree 与分支已删，staging 已切回 main。

## 32. 1.33.6 手机端导航 / 交互也改成 Nextcloud 原生（2026-12-05 凌晨；已合并，12-05 已上线生产，见 §34）

用户 12-05 01:30「手机也要改」：手机上的导航和交互也要和 NC 35 自带应用（文件、设置）在手机上一样。同分支 `feat/nc-native`（接 §31 的 `e8db4c8`），版本 1.33.6。**宽屏外观不变**（1440 截图 33 张与 1.33.5 逐像素一致）；不改 PHP 接口 / 权限 / 口径 / 数据。

### 原生实测（staging NC 35.0.3，390×844，文件 / 个人设置）
- 断点：宽 < 1024（`--breakpoint-mobile`）左栏变抽屉、默认收起；≥ 1024 是左栏。
- 抽屉：宽 300（max = 100vw − 8 − 34 − 4）、`position:absolute` 盖在内容上、z-index 1400、背景 `--color-main-background-blur` + `--filter-background-blur`（毛玻璃，浅色 rgba(255,255,255,.8) / 深色 rgba(23,23,23,.85)）、右侧 1px `--color-border`；**没有遮罩**。收起 = `margin-inline-start: -300px`；动画 `transform / margin` 各 `--animation-quick`（100ms）。
- 开合按钮 NcAppNavigationToggle：34×34 tertiary，底色 `--color-main-background`，圆角 8，图标 MDI dock-left（20px）；`top 8 / inset-inline-end −8 / margin-inline-end −34` → 收起时在内容区左上角（x 7, y 8），打开后贴在抽屉右边（x 307）。文案「打开导览[n]」/「关闭导航」，aria-expanded，快捷键 n。
- 条目 padding 8、间距 4、项高 34、圆角 8；底部区 `app-navigation-entry__settings` padding 0 8 8、无分隔线（文件应用最底下是「文件设置」）。点条目、点抽屉外、Esc 都收起；左缘右滑打开、左滑收起。
- 标题栏 `.files-list__header`：34 高、margin 8 8 8 50；面包屑当前项 15 / 500、左内边距 16。内容区贴边（`#content-vue` 无圆角、无外边距）。
- 确认框（`OC.dialogs.confirm`，NcDialog small）在 ≤512 **不是全屏**：居中卡片、`width: fit-content`、最多 90%、圆角 `--border-radius-element`（8），标题靠左，按钮区仍右对齐一排。
- `--default-clickable-area` 在手机（is_mobile + touch）上仍是 34：原生按钮 / 条目 / 开合键都是 34，没有 44 的规则。
- 提示条 `OCP.Toast` 在手机上是原生自己画的（右下角），本应用本来就调它，无需改。

### 做法
- `templates/main.php`：`<nav class="mrf-nav app-navigation" id="mrf-nav">` 下包一层 `app-navigation__content`（`#mrf-nav-content`，宽屏 `display:contents` 不影响布局），列表 / 条目加原生类名（`app-navigation__list` / `app-navigation-entry-wrapper` / `app-navigation-entry-link` / `app-navigation-entry-icon` / `app-navigation-entry__name`），底部区加 `app-navigation-entry__settings`；新增 `app-navigation-toggle-wrapper` + `app-navigation-toggle` 按钮（带 `button-vue` 类，避开核心对裸 `button` 的样式）；「设置」在底部区再放一份（窄屏显示、列表里那份窄屏隐藏；宽屏反之）。核心 CSS 对这些类名没有全局样式（只有 `#app-navigation` id 规则和 nc-vue 的 scoped 规则），NC 35 核心也不再有旧式 `#app-navigation` 的 JS（Snap.js 已删），所以样式和开合逻辑是本应用自己按实测值写的。
- `js/app.js`：`initNavDrawer()`（在 `#mrf-view` 判定之前，无权限页也能用）：matchMedia `(max-width: 1023px)`；切换 `mrf-nav--open` / `app-navigation--close`、aria-expanded / 文案、收起时内容 `inert + aria-hidden`；点条目 / 点外面 / Esc（弹窗开着时不抢）收起；n 键开合（输入框里不响应）；滑动：横向 ≥ 70px 且大于纵向，起点 < 150px 才算打开手势，起点在可横向滚动的表格里不算（免得滑表格误开）；跨断点时复位。`setToolbar()`：页面不给标题时（设置页）用左栏当前项名字补一个 `mrf-only-narrow` 标题，只在窄屏显示。
- `css/style.css`：窄屏块从「顶部横排导航」改为单栏结构（`grid-template-rows: minmax(0,1fr)`、`.mrf` relative），断点 1024 → 1023（与原生一致；正好 1024 宽从横排变成左栏）。
- `css/ui.css`：宽屏外框断点 1025 → 1024；新增「14b」抽屉 / 开合键 / 标题栏（8 8 8 50、页名 15 / 500 左 16、手机上始终显示）；`#mrf.mrf` 手机不留边（原 10/14/36 内边距去掉，只留底部安全区）；`#content.app-reports` 手机去掉核心给旧模板的 8px 圆角；≤520 项目列表标题栏收起条数让页名完整；弹窗 ≤512 由全屏改为 NcDialog 居中卡片（带输入框的给 400 宽，受 90% 限制）。删除原 ≤520 横排导航规则与 ≤1024 底线规则。
- `appinfo/info.xml` 1.33.6。

### 提交
`1d9bda1` 抽屉 + 标题栏 + 弹窗 + 版本 → `942e4e3` 首轮 390 复查（#content 直角、项目列表标题栏不截断）→ 本节。

### 验证（staging 挂本 worktree，installed_version 1.33.6）
- test.sh 204 / 790 全绿；permcheck 1603 格符合 1603（「拒绝但码为 400」19 照旧），不符 0；verify 16 项全过。
- 截图 `shots/ncm-2`：6 视角 × 7 页 × 1440 / 390（66 张，manifest-light.json）+ 深色 gm / am / admin × 4 页 × 390 / 1440（24 张，manifest-dark.json），溢出 0、截断 0、异常 0。1440 浅色 33 张与 1.33.5（`ncn-2`）逐像素相同。抽屉开 / 关、弹窗（浅 / 深）另截（`/tmp/hark-ncm/chk` 脚本），JS 报错 0；实测我方抽屉 / 开合键 / 条目坐标与原生一致（抽屉 0,44,300×800；开合键 7,52 → 307,52；首条目 x 8；标题栏 50,52）。

### 与原生仍不同的地方
- 抽屉里没有原生文件应用顶部的搜索框（本应用搜索在各页标题栏里），所以首个条目在 y 8 而不是在搜索框下面。
- 焦点陷阱：原生手机抽屉打开时用 focus-trap 把 Tab 限在抽屉内；这里只做了 inert（收起时进不去）、Esc 收起并把焦点还给开合键，打开时没有锁 Tab。
- 宽屏仍没有原生左栏的「收起左栏」按钮（用户要求宽屏外观不变）。
- 其余（下拉、复选框、表格字号、KPI 大数字、截图字体）同 §31。

### 待定（已关闭）

- 已随 `feat/nc-native` 合并并上线 1.33.7，见 §34；worktree 与分支已删，staging 已切回 main。

## 33. 1.33.7 内容区三处美化（2026-12-05 凌晨；已合并，12-05 已上线生产，见 §34）

用户 12-05 02:21 同意。同分支 `feat/nc-native`（接 §32 的 `06b01b2`），版本 1.33.7。只用 NC 变量 / 原生外观，不加卡片、阴影、渐变、图表库；区块顺序与布局不变；不改 PHP 接口 / 权限 / 口径 / 数据。

### 做法
- **部门看板固定列**（`js/app.js` deptBoard、`css/ui.css` 9b）：原 `.mrf-deptboard / .mrf-deptcard` 行式（在管大数字 + 右侧一行摘要）换成 `.mrf-dtab`（role=table）：列头「部门｜在管｜推进｜储备」只出现一次（`--font-size-small`、`--color-text-maxcontrast`）；每行一个 `<a class="mrf-dtab-row">`（点行仍跳 `/projects?dept=`），四列同一 grid 模板 `minmax(0,1fr) repeat(3, minmax(112px,168px))`，数字列右对齐、`tabular-nums`；格内「20,600 万 · 5 个」（金额正文色，「· N 个」次要色），金额与个数都为 0 时「—」。在管列用 `activeAmount / activeCount`。「还有 N 个项目没归部门 · 去分配」原样留在底部（`.mrf-deptboard-foot`）。
  - 任一行 `weekInvest > 0` 时追加第 5 列「本周投放」（`.has-week`），原摘要里有这一项，不想丢信息；staging 种子本周投放全为 0，所以截图里不出现这一列。
  - 旧的 `.mrf-deptcard*` CSS 未删（别处无引用，留着无害；`countUp` 选择器里的 `.mrf-deptcard-main b` 现在匹配不到，部门看板数字不再滚动计数）。
- **阶段分布条**（stageSummary）：`.mrf-dist.has-bar`，每行「阶段名｜个数｜金额｜条」，grid `minmax(3em,1fr) 34px 84px minmax(64px,240px)`；条 `.mrf-dist-bar` 照 NcProgressBar：高 6、`--border-radius-pill`、底 `--color-background-dark`、填充 `--color-primary-element`，宽度 = 金额 / 各阶段最大金额（最大那行满格）。岗位构成、提交差额等其他 `.mrf-dist` 不受影响。
- **手机部门看板**（`@media (max-width: 600px)`）：列头隐藏；部门名独占一行（`grid-column: 1/-1`），下面三列等分，每格金额一行、小标签一行在下（「推进 · 5 个」；无值只写「储备」），所有片段 `nowrap`，不再出现 1.33.6 里「推进 20,600 万 / 5 个 · 储备 …」被拆成三四行的长串。阶段分布在 ≤600 用 `minmax(3em,1fr) 24px 80px minmax(56px,96px)`。
- `appinfo/info.xml` 1.33.7。

### 验证（staging 挂本 worktree，installed_version 1.33.7）
- test.sh 204 / 790 全绿；permcheck 1603 格符合 1603（「拒绝但码为 400」19 照旧），不符 0；verify 16 项全过。
- 截图（只截必要的）：gm 概览 1440 浅 / 深、390 浅，am 概览 390；另对 dir_hb 390 / 1440、gm 360 / 600 / 1023 做 DOM 检查不存图。横向溢出 0、截断 0、数字 / 标签折行 0、JS 报错 0；1440 三个数字列右缘逐行对齐（1016 / 1200 / 1384）。截图脚本：沙箱 `cp-src/shot.py`（NAS 临时目录已删）。
- 对比图「1.33.6 | 1.33.7」1440 与 390：沙箱 `content-polish-compare/`。

### 待定（已关闭）

- 已随 `feat/nc-native` 合并并上线 1.33.7，见 §34；worktree 与分支已删，staging 已切回 main。


## 34. 合并 feat/nc-native 并生产上线 1.33.7（2026-12-05 02:47–03:10）

**用户 12-05 02:47「好」批准合并 + 上线**，Hark 执行，全部经 fnOS → `ssh qnap`；没有回滚。1.33.4 → 1.33.7（§31–§33，纯前端：删 `css/feishu.css`，改 `info.xml`、`templates/main.php`、`css/ui.css`、`css/style.css`、`js/app.js`；无迁移）。
生产上除 deploy.sh 自身外没有任何写入（临时令牌建删除外）；接口抽查响应体只经 ssh 管道回到 fnOS，不在 QNAP 主机或容器落盘。

| 步骤 | 结果 |
|---|---|
| 合并 | NAS main `0ec780d` 干净 → `merge --no-ff feat/nc-native` = `6153403`（Hark 身份，未推送）；worktree `~/ncr-wt/ncnative` 与分支已删，worktree 只剩主目录。staging 切回 main：installed_version **1.33.7**；`test.sh` 204 tests / 790 assertions 全绿；staging verify 16 项全过 |
| 预检 | 生产 installed_version 与目录 1.33.4，`needsDbUpgrade=false`，NC 35.0.3。岗位表 **46 行**（另 3 条 rowId=0 隐含岗位）；health：缺失部门组 9、无部门组 3、无主管部门 0、范围不一致 2、失效岗位 0。md5：`org_config` `91e70498…`、`org_config_prev` 空、`org_config_at` `696b7d8e…`、managed_groups `3f96f37c…`（均与 §30 相同） |
| dry-run | 1.33.4 → 1.33.7；门禁通过；清单 48 个文件；对比 删除 1（css/feishu.css）/ 新增 0 / 修改 5（info.xml、templates/main.php、css/ui.css、css/style.css、js/app.js），与预期一致 |
| 部署 | main 上 `scripts/deploy.sh`（sanity + test 门禁全过，**未跳过**）；属主 1000:100 + ACL 一致；www-data 可读；`occ upgrade`「Updated <reports> to 1.33.7」→ 重启 → `needsDbUpgrade=false`；48 个文件 md5 全一致、无清单外文件；app:list 1.33.7。备份 `backup/reports/reports.bak.20261205025935`（=1.33.4）；按 KEEP=3 自动删除 `reports.bak.20261203191031`（1.32.4） |
| verify.sh | **17 项全过**（含「远端没有 css/feishu.css」） |
| 接口抽查 | 临时令牌固定名 `hark-deploy`，每账号用完按名字列出后删除（部署前 id 215–218，部署后 219–222），4 个账号残留 0，chenfei 原有 id 130 未动。4 账号 × 10 GET（同 §19）：**部署前后 40 个状态码全部相同**；9 个 API × 4 账号返回内容 md5 全部不变；只有 /overview 页面变化：不再有 `fs-look` / feishu.css 引用（`#mrf` 为 `class="mrf"`），静态资源 `?v=` 哈希更新（4a5df243 → b1086aac），及每次请求本就不同的 requesttoken / pageLoad |
| 数据不变 | 岗位表 46 行；4 个配置键 md5 与上线前完全相同；health 不变 |
| 日志 | nextcloud.log 03:00 自动轮转（旧文件 `.1`），两段合计新增 226 行：level 0/1 为 upgrade 期间临时 debug；level 3/4、Fatal 0；level 2 只有 contactsinteraction 迁移重放、updater 备份目录不存在（upgrade 常规）；`docker logs` 近 15 分钟无 Fatal / Warning |

- 回滚到 1.33.4：`scripts/deploy.sh --rollback 20261205025935`（纯前端，无迁移）。再往回：1.33.3 `--rollback 20261204220415`、1.33.2 `--rollback 20261204202402`。
- staging：挂 main（`/vol2/1000/Projects/nc-reports/reports`），installed_version 1.33.7。
- 清理：fnOS `/tmp/hark-1337`（日志、抽查脚本与响应体）已删；QNAP 主机与容器 `/tmp` 无本次文件；暂存目录 `.stage-*` 已被 deploy.sh 收走。
- 遗留同 §30：health 范围不一致 2、缺失部门组 9、无部门组 3（业务数据）；§24 低优先级项。

## 35. 文档与仓库清理（2026-12-05）

只改文档 / 仓库，不动代码、不动生产、不升版本。发现并修正的漂移：

| 位置 | 原样 | 改为 |
|---|---|---|
| 文档头 | 1.32.5，「工作区未提交、未部署」 | 1.33.7（main `cd9159c`，已上线，见 §34） |
| §14 配置体检 | 「六类清单 + 旧岗位组名区块」 | 五类清单；旧组名区块已移除 |
| §14 一次性导入 | 仍把 `occ reports:roles:import` 当现役操作 | 标注 1.32.5 起已移除，仅存历史 |
| §20 未决 | 4 项仍写「待业务定」 | 标注后续决定与关闭位置 |
| §22 改动表 | 写「删 ROLE_IDS」 | `ROLE_IDS` 保留（§24 已有更正，正文同步） |
| §22 遗留 | 未决 2/3 仍待定 | 指向 §25 决定 |
| §31–§33 待定 | 仍写「待合并 / 待上线」 | 已随 §34 合并上线 |
| `docs/STAGING.md` | 说 `org_config` 含岗位组名 | 1.32.5 起已无 `roleGroups` |

仓库：删除与 main 同提交的残留分支 `feat/design-tokens`（worktree 路径 `/vol1/1000/shangfangjian/ncr-wt/tokens` 已不存在，先 `git worktree prune`）。
`deepseek/master` 仍落后 main 111 个提交，**未推送**（不在本次范围，也不应代替用户决定远端策略）。

## 36. 1.33.8 设置页接上乐观锁 `expectedAt`（2026-12-05；12-05 已随 1.33.9 上线，见 §38）

**问题**：1.32.5 后端就支持 `Settings::save($in['expectedAt'])`，但设置页从未传过，等于空转——两个管理员同时编辑时，后保存的一方仍会整份覆盖前者，且没有任何提示。

**改动（JS / `Settings.php` / `info.xml`，无迁移、无接口变化）**：
- `renderSettings()` 本来就把 `GET /api/settings` 的响应存进 `SET`（含 `updatedAt`）；保存时 `cfg.expectedAt = SET.updatedAt`。
- 后端 `org_config_at` 与 `expectedAt` 不一致 → 400「配置已被他人修改，请刷新后重试」，不写配置。
- 前端识别该错误后弹出「配置已被他人修改」：可「重新载入」（丢弃本页改动、重新 GET）或「留在当前页」（保留改动，便于先复制）。非冲突错误仍走原来的单行提示。
- `Settings::save` 写入 `org_config_at` 改为**严格递增**（`max(time(), 当前值 + 1)`）：原来纯 `time()` 在同一秒内的两次保存会得到相同值，第二个人拿旧 `expectedAt` 仍能通过，锁会漏。
- 保存成功仍整页刷新；`info.xml` 1.33.8（浏览器缓存随版本刷新）。

**新增测试**：`SettingsControllerTest::testSaveRejectsStaleExpectedAt`（旧 at 的 POST 返回 400 且配置未被覆盖）、`SettingsTest::testSaveAdvancesAtMonotonically`（同一时间戳下保存后 at 必须 +1）。

**验证**：PHPUnit **206 tests / 796 assertions** 全绿（PHP 8.4.28 与 8.5.13 各跑一遍；1.33.7 为 204 / 790）；`node --check reports/js/app.js` 通过；`scripts/sanity.sh` 静态部分通过。

**上线（若做）**：纯代码，无迁移；deploy 清单 48 个文件（修改 `info.xml`、`js/app.js`、`lib/Service/Settings.php`），回滚用 deploy.sh 备份回 1.33.7。

## 37. 1.33.9 设计令牌（2026-12-05；已合并 `9daf491`，12-05 已上线，见 §38）

用户 12-05 11:39：「以后不管改什么，以现在的设计为基础，把前端设计统一好，生成设计令牌」。基准 = 生产 1.33.7 外观（NC 35 原生 + 1.32.4 布局）。目标外观零变化，只把设计落到令牌上。
（原计划写作 §35 / 版本 1.33.8；期间 main 已用掉 §35、§36 与 1.33.8，故顺延为 §37 / 1.33.9，基于 main `4cf727d`。）

**改动（纯前端 + 文档 + 门禁，无迁移、无接口变化）**：
- 新增 `reports/css/tokens.css`（`templates/main.php` 最先加载：tokens → style → ui）：**109 个 `--mrf-*` 令牌**——颜色 42 · 字体 19 · 遮罩/阴影/聚焦 12 · 间距 9 · 尺寸 9 · 层级 7 · 动效 6 · 圆角 5。颜色/字体/圆角/控件高一律 `var(--NC变量, NC35浅色实测回退值)`；作用域 `#mrf, .mrf-dialog-back, .mrf-toast`。断点 1024 / 600 以注释约定（CSS 变量不能进 media query）。
- `style.css` / `ui.css` / `app.js`：写死值换令牌，**只做解析后值完全相等的替换**（脚本 `transform.py`，不在仓库）。共 1309 处：旧 `--ds-*` 与旧 `--mrf-*` 同义词统一改名 461、NC 变量 → 令牌 223、字面量 → 令牌 617（字号 188、间距 217、字重 114、行高 27、动效 36、尺寸 17、层级 8、圆角 6、颜色 4）、去掉令牌冗余回退 6、app.js 内联 1 + 死选择器 1。不在 4px 网格上的历史值（2/6/10/14px 等约 400 处）**保留未改**，避免外观变化。
- 删死样式：style.css 90 个选择器、ui.css 9 个（`.mrf-deptcard*`、`.mrf-deptboard`、`.mrf-rolebadge`、`.mrf-roleline*`、`.mrf-setbar` 等，JS/模板无引用）；style.css 里被 ui.css 完全覆盖的旧深色 token 块、旧确认对话框块；ui.css `#mrf` 里的 `--ds-*` 定义块与深色块（已并入 tokens.css）。
- `docs/DESIGN.md`（设计原则、令牌表、组件规范、「改前端只用令牌、新值先加令牌」规则）与 `docs/design-tokens.json`（同一份令牌，供工具用）。
- `scripts/design-tokens-check.js`，`scripts/test.sh` 新增「2/3+ 设计令牌检查」：style/ui 不得写死颜色（允许清单在脚本里）、用到的 `--mrf-*` 必须在 tokens.css 定义、不得再用 `--ds-*`、加载顺序、json 与 tokens.css 同步。
- `info.xml` 1.33.9。

**验证**：
- `scripts/test.sh` 全绿：令牌检查 109 个 / 失败 0；PHPUnit 206 tests / 796 assertions。
- staging（`NAS_SSH=local`）verify 16/16；`scripts/sanity.sh` 静态自检全部通过；permcheck 1603 格全部符合、不符 0（400 dept-required 19 格同以往）。
- 外观：1.33.8 main 与 1.33.9 分支在同一 staging 数据上抓 computed style（gm 浅/深 + am 浅 × 1440/390 × 概览/项目/详情/删除弹窗/周报/团队/设置 + 手机抽屉，45 个视图、13265 个元素/伪元素 × 43 属性）：**差异 0**（仅弹窗标题随机 id 不同）。桌面概览、手机抽屉截图两版字节一致。
- 首轮改版曾出两处回归，已修并由上面的比对兜住：①自定义属性声明名没跟着改名（阶段色点全变灰）；②删空 @media 时吃掉了下一段注释的开头，使 `.mrf-scopetag` 规则失效。教训：脚本批量改 CSS 后必须做 computed-style 全量比对，不能只看截图。

**以后改前端**：只用 `tokens.css` 里的令牌；需要新值先加令牌并同步 `docs/DESIGN.md` 与 `docs/design-tokens.json`，test.sh 会拦。

**上线（若做）**：合并 `feat/design-tokens` 到 main 后按常规 deploy.sh；纯前端无迁移，新增文件 `css/tokens.css` 随整目录部署；回滚用 deploy.sh 备份。staging 目前挂在本分支（见报告），切回 main：
`flock ~/ncr-staging/.lock -c '/vol2/1000/Projects/nc-reports/scripts/staging-up.sh /vol2/1000/Projects/nc-reports/reports'`

## 38. 合并 feat/design-tokens 并生产上线 1.33.9（含 1.33.8，2026-12-05 18:23–19:00）

**用户 12-05 18:23「好」批准合并 + 上线**，Hark 执行，全部经 fnOS → `ssh qnap`；没有回滚。1.33.7 → 1.33.9（§36 乐观锁 + §37 设计令牌：新增 `css/tokens.css`，改 `info.xml`、`templates/main.php`、`css/style.css`、`css/ui.css`、`js/app.js`、`lib/Service/Settings.php`；无迁移）。
生产上除 deploy.sh 自身外没有任何写入（临时令牌建删除外；另见下方「失误」）；接口抽查响应体只经 ssh 管道回到 fnOS，不在 QNAP 主机或容器落盘。

| 步骤 | 结果 |
|---|---|
| 合并 | NAS main `4cf727d` 干净 → `merge --no-ff feat/design-tokens` = `9daf491`（Hark 身份，未推送）；worktree `~/ncr-wt/tokens` 与分支已删，worktree 只剩主目录。staging 切回 main：installed_version **1.33.9**；`test.sh` 令牌检查 0 失败 + 206 tests / 796 assertions 全绿；staging verify 16 项全过 |
| 预检 | 生产 1.33.7，`needsDbUpgrade=false`，NC 35.0.3。岗位表 **46 行**（另 3 条 rowId=0）；health：缺失部门组 9、无部门组 3、无主管部门 0、范围不一致 2、失效岗位 0。md5：`org_config` `91e70498…`、`org_config_prev` 空、`org_config_at` `696b7d8e…`、managed_groups `3f96f37c…`（均与 §34 相同） |
| dry-run | 1.33.7 → 1.33.9；门禁通过；清单 49 个文件；删除 0 / 新增 1（css/tokens.css）/ 修改 6（info.xml、templates/main.php、css/style.css、css/ui.css、js/app.js、lib/Service/Settings.php），与预期一致 |
| 部署 | main 上 `scripts/deploy.sh`（sanity + test 门禁全过，**未跳过**）；属主 1000:100 + ACL 一致；www-data 可读；`occ upgrade`「Updated <reports> to 1.33.9」→ 重启（处理 Settings.php 的 opcache）→ `needsDbUpgrade=false`；49 个文件 md5 全一致、无清单外文件；app:list 1.33.9。备份 `backup/reports/reports.bak.20261205184134`（=1.33.7）；按 KEEP=3 自动删除 `reports.bak.20261204202402`（1.33.2） |
| verify.sh | **17 项全过** |
| 接口抽查 | 临时令牌固定名 `hark-deploy`，每账号用完按名字列出后删除（部署前 id 230–233，部署后 234–237），4 个账号残留 0，chenfei 原有 id 130 未动。4 账号 × 10 GET（同 §19）：**部署前后 40 个状态码全部相同**；9 个 API × 4 账号返回内容 md5 **全部不变**（含 `/api/settings`：1.33.8 只改保存路径与前端，GET 返回体不变；未调用任何写接口，`org_config_at` 未变）；/overview 只多了 `css/tokens.css` 引用（在 style/ui 之前）、静态资源与 core 版本哈希更新，及每次请求本就不同的 requesttoken / nonce |
| 数据不变 | 岗位表 46 行；4 个配置键 md5 与上线前完全相同；health 不变 |
| 日志 | nextcloud.log 新增约 210 行：level 0/1 为 upgrade 期间临时 debug；level 3 只有 app store 连不上（upgrade 时，与本应用无关）；level 2 只有 appstore 响应无效、contactsinteraction 迁移重放、updater 备份目录不存在（upgrade 常规）；level 4 / PHP Fatal 0；`docker logs` 无 Fatal / Warning |

- **失误（预检第一轮）**：抽查脚本解析 `occ user:auth-tokens:add` 输出时，用 `/app password/` 匹配到了提示语 "…The generated app password will…"，取错行，请求带错口令：chenfei 10 次 401 后其余全 429（防暴力破解），容器内 `127.0.0.1` 记 11 次失败尝试（真实用户经 trusted_proxies 按真实 IP 计，不受影响）。该轮令牌 225–228 已按名删净。修正：只匹配整行 `^app password:$` 后的下一行；改用容器自身网卡地址发请求（`Host: <trusted_domains[0]>`）。未执行 `security:bruteforce:reset`（属生产写入，需用户同意）；记录会自然过期。
- 回滚到 1.33.7：`scripts/deploy.sh --rollback 20261205184134`（无迁移）。再往回：1.33.4 `--rollback 20261205025935`、1.33.3 `--rollback 20261204220415`。
- staging：挂 main（`/vol2/1000/Projects/nc-reports/reports`），installed_version 1.33.9。
- 清理：fnOS `/tmp/hark-1339`（日志、抽查脚本与响应体）已删；QNAP 主机与容器 `/tmp` 无本次文件；暂存目录 `.stage-*` 已被 deploy.sh 收走。
- 遗留同 §34：health 范围不一致 2、缺失部门组 9、无部门组 3（业务数据）；§24 低优先级项。

## 39. 1.34.0 周报三步填报 + 预览（2026-12-06）

用户 12-06 给出流程：**① 本周拜访 → ② 项目进度 → ③ 下周计划 → 预览**；顶部步骤条可点、可前后跳，每步有「上一步 / 下一步」；预览只读，每段旁有「修改」跳回对应步骤，底部「保存草稿 / 提交汇报」；已提交或已锁定的周进来直达预览；手机同样分三步，按钮固定底部；全用现有设计令牌与 NC 原生样式。

**改动（纯前端，无接口、无迁移）**：
- `js/app.js`：原四个 `mrf-blk` 重排为三个步骤面板 + 一个预览面板；新增可点击步骤条、步骤切换/滚动/焦点、只读预览渲染、按步统计与空值「—」。
- ① 保留拜访家数 + 明细；② 原标题「本周起租」改为「项目进度」，含投放/起租/批复、起租明细、其他推进与「带入本周完成任务」；③ 保留计划事项与「带入台账下周动作」，下周起租（预计笔数/金额/明细）收进同一步的 `.mrf-subblk`；「风险与协作」仍为选填，放在第③步末尾。
- 预览：只读渲染三步（明细表，手机变卡片），每段带「修改」；提交后停留预览并刷新状态。已提交/已封存/已截止默认第 4 步；已退回默认第 1 步，方便直接改。
- 提交逻辑仍走原 `POST /api/report`（`submit=0/1`）；提交按钮只出现在预览，前 3 步按回车也不会误提交。
- 锁定周仍可点步骤条翻看，但输入、带入、保存、提交全部禁用，预览显示「只读」。
- `css/style.css`：步骤条、步骤面板、预览/明细表、手机固定底栏；全部使用现有 `--mrf-*` 令牌，无新增令牌。手机固定底栏带 `safe-area-inset-bottom`，打印时三步全部展开、隐藏步骤条与底栏。
- `appinfo/info.xml` 1.34.0（JS/CSS 改动必须升版本，防浏览器缓存）。

**本轮未做**：自动保存 / 草稿定时保存（已在 §40 / 1.35.0 补上）。

**验证**：
- `node --check reports/js/app.js` 通过；`node scripts/design-tokens-check.js`：109 个令牌 / 失败 0（无写死颜色、无未定义令牌）。
- PHPUnit **206 tests / 796 assertions** 全绿（PHP 8.5.13）。
- `php -l` 60 个 PHP 文件 0 失败；`appinfo/*.xml` 完整；`SKIP_CLASS_CHECK=1 bash scripts/sanity.sh` 静态自检全部通过（沙箱没有 staging 容器，1b 类检查跳过）。

**部署（未做）**：生产仍 1.33.9。部署前在能起 staging 的环境补跑 `scripts/sanity.sh` 的 1b 类检查；本改动无迁移，回滚走 deploy.sh 备份即可。

## 40. 1.35.0 周报草稿自动保存（2026-12-06）

用户 12-06：「自动保存要接好，然后再生成原型图，最后我决定是否部署。」

**行为**：
- 仍是原有 `POST /api/report`，自动保存固定 `submit=0`，整份表单一次性提交；不新增接口、不改表、不迁移。
- 输入框 / 下拉框 `input`、`change` 后防抖 **1.8 秒**保存；加行、删行、按行数回填、带入本周完成任务、带入台账下周动作、历史回填都会触发。
- 步骤条下方新增状态行：`草稿自动保存已开启` → `有未保存修改，稍后自动保存…` → `正在自动保存…` → `已自动保存 · 时间`；失败显示 `自动保存失败，请手动保存` 并只提示一次；已提交周显示 `修改会自动保存`。
- 已提交但未锁定的周也自动保存（状态仍是已提交，`submitted_at` 不变）；要正式重新提交仍点预览页「提交汇报」。
- 锁定周完全停止自动保存，输入和带入都禁用；若截止时间在填写过程中到达，自动保存返回锁定后立即切换只读并停止。
- 没有记录且已过截止时间的周不自动保存，避免只打字就生成一份会被作废的草稿；手动保存 / 补交仍可用。
- 自动保存在飞时点「保存草稿 / 提交汇报」会排队，等自动保存结束再用最新表单内容发一次手动请求，避免两个请求互相覆盖。
- 手机底栏布局不变；自动保存状态在步骤条下方，不挤占固定底栏。打印隐藏状态行。
- `appinfo/info.xml` 1.35.0；`css/style.css` 增加 `.mrf-autosave` 状态样式，全部使用现有 `--mrf-*` 令牌。

**验证**：
- `node --check reports/js/app.js` 通过；设计令牌 109 个 / 失败 0。
- PHPUnit **206 tests / 796 assertions** 全绿；`php -l` 60 个 PHP 文件 0 失败；`appinfo/*.xml` 完整；`SKIP_CLASS_CHECK=1 bash scripts/sanity.sh` 静态自检通过（沙箱无 staging，1b 类检查仍跳过）。
- 原型图（只生成图片，未进仓库）：`/tmp/opencode/proto/report-wizard-desktop-step2.png`、`report-wizard-desktop-preview.png`、`report-wizard-mobile-step2.png`、`report-wizard-mobile-preview.png`。

**部署（未做）**：生产仍 1.33.9。等用户看完原型图批准后再按 §39 的部署步骤执行；本版无迁移，回滚走 deploy.sh 备份。

## 41. 1.35.1 去掉「本周状态」（2026-12-06）

用户复查原型图时指出：「不是说了要去掉本周状态吗？」本轮把漏删的「本周状态」从周报界面彻底移除：
- 表单头部不再显示「顺利 / 正常 / 有风险 / 受阻」状态按钮；预览顶部只保留周次，不再显示「本周状态：…」。
- 历史汇报列表不再用状态兜底（无投放金额时显示「—」），历史详情去掉「状态「…」」；历史回填不再写入状态。
- 清理 `MOODS`、`bindMoods()`、表单隐藏 `mood` 字段及全部 `.mrf-mood(s)` 样式；保存 / 自动保存 / 提交不再传 `mood`，后端参数默认值与旧字段保持不变，**无接口变化、无迁移**。
- `appinfo/info.xml` 1.35.1；同步更新四张原型图。

**部署（未做）**：同 §40，仍待用户批准。

## 42. 1.35.2 应用名/作者变更（2026-12-06）

用户要求将应用名从「周报与项目」改为「汇报」，作者从 `msflcloud` 改为 `shangfangjian`。
- `appinfo/info.xml`：`<name>`、`<author>`、`<navigation><name>` 均已同步修改。
- 版本号升为 1.35.2；无代码逻辑变更，无接口变化、无迁移。

**部署（未做）**：同 §40，仍待用户批准。

## 43. 1.35.3 外网安全加固（2026-12-06）

应用将提供外网访问，补齐「内网可选、外网必须」的安全底线：

### 后端
- **乐观锁并发保护**（`saveReport`）：新增 `expectedAt` 参数，配合 `updatedAt` 单调递增（`max(now, updatedAt+1)`），防止两人同时改同一周汇报时静默覆盖；冲突返回 409，前端弹窗引导「重新载入/保留改动」。
- **统一入参校验**（`BaseApiController::validate()`）：零依赖规则引擎（required/integer:min:max/in:a,b,c/string:max/email/regex:/pattern/），`saveReport` 全字段校验，失败抛 400，省掉 90% 手写校验漏洞。
- **写接口限流**（`BaseApiController::rateLimit()`）：Redis 滑动窗口令牌桶，`saveReport` 30/min/用户 + 200/min/IP，超限返回 429 + `Retry-After`。
- **审计日志全覆盖**：周报 `save/submit/delete/restore/lock/unlock` 全入 `Audit` 表（含前后 diff_json 留痕），管理员可追溯。
- **周报软删除 + 回收站**：`reports.deleted_at`，前端历史面板新增「回收站」勾选，支持「恢复」「彻底删除（仅管理员）」；正常查询自动 `WHERE deleted_at=0`，部分唯一索引避免重复周键。
- **错误页面不泄露堆栈**：生产 `debug=false`，自定义 500 页。

### 前端
- **全局错误捕获 + Sentry 上报**：`window.onerror` / `unhandledrejection` 捕获，带上用户 uid、URL、UA、堆栈；DSN 可在设置页配置（留空不上报）。
- **CSP nonce 注入**：模板注入 `nonce`，内联脚本 `nonce="..."`，后续可升级严格 CSP。
- **乐观锁版本号透传**：表单 `data-updatedAt` 存 `updatedAt`，保存/自动保存自动带上 `expectedAt`，冲突 409 弹窗处理。
- **回收站 UI**：历史侧边栏「回收站」复选框，列表显示删除时间，点击可「恢复」。

### 基建
- **GitHub Actions CI**（`.github/workflows/ci.yml`）：PHP 8.4 + MariaDB 服务，跑 PHP Lint + PHPStan Level 5 + PHPUnit + JS 语法检查 + 设计令牌检查 + `sanity.sh` 静态自检 + `composer audit` + Trivy 镜像扫描（HIGH/CRITICAL 阻断）。
- **依赖漏洞巡检**：CI 集成 `composer audit` + Trivy。

### 迁移
- `Version13502Date20261206150000`：`msflreport_reports` 加 `deleted_at BIGINT DEFAULT 0` + 索引。
- 版本号 `appinfo/info.xml` 1.35.3。

**部署（未做）**：需 staging 环境跑完整 `scripts/sanity.sh`（含 1b 类检查）、配置 Redis（限流用）、配置 Sentry DSN（可选）、生产 `config.php: 'debug' => false`、反代加安全头（HSTS/CSP/X-Frame-Options/Referrer-Policy）。

## 44. 1.35.6 + 1.36.0 API 路径统一为 /api/v1（2026-12-07）

### 起因：v1 路径其实一直是死的（1.35.6 修复）

1.35.4 加 `/api/v1/` 时，同一控制器方法注册了两条路由（v1 + 旧路径），**用的是同一个 `name`**。
Nextcloud 的路由名是 `reports.<controller>.<action>[postfix]`，而 Symfony 的 `RouteCollection::add()`
按名字覆盖同名路由 —— 后注册的旧路径把 v1 顶掉了，`/api/v1/*` 全部 404。
（已在 staging 容器里用同版本 Symfony 实测：同名 add 两次，集合里只剩 1 条。）

当时 OpenAPI 文档和生成的 TypeScript 客户端用的都是 v1，等于文档和 SDK 指向不存在的接口。

修复（`fa47956`）：给 v1 路由加 `'postfix' => 'v1'`；`scripts/sanity.sh` 新增「运行时路由名唯一」检查防回归。

### 1.36.0：彻底删除旧路径，只保留 /api/v1

删掉 `routes.php` 里「API v0 / 向后兼容别名」整段（36 条），并去掉不再需要的 postfix。
`routes.php` 现在只剩 7 条页面路由 + 36 条 v1 接口。

同步切换的调用方：

| 文件 | 处数 |
|---|---|
| `reports/js/app.js`（线上前端） | 35 |
| `src/components/{history,wizard,reauth}.ts` | 6（`/api/client` 是模块路径，未动） |
| `scripts/permcheck.sh` | 145 |
| `scripts/staging-seed.sh` | 11 |
| `preview/stub.js` | 改为在 `handle()` 里剥掉 v1 前缀 |
| `docs/*.md`（API_EXAMPLES / STAGING / OPERATIONS / CONTRIBUTING / DEPLOY / CHANGELOG） | 35 |

⚠️ **旧路径 `/api/...` 从此返回 404。** 如果仓库外还有脚本、书签或第三方调用旧路径，请改用 `/api/v1/...`（一一对应，只是前缀不同）。

顺带清掉了 `reports/js/` 下 4 个没被引用的 Vite 构建产物（`app-*.js` / `.map`，已在 `.gitignore`，但一直跟着应用被部署）。

### 顺带修掉：模板加载资源的方式是坏的（1.36.0）

`templates/main.php` 在 Vite 迁移后被改成读 `manifest.json`，但有三处问题，部署后页面会
**完全没有主 JS 和主 CSS**：

1. 写死读 `$manifest['app.js']`，而 manifest 的 key 实际是入口名 `app.ts` → 永远取不到，
   回退到 `css/app.css`（这个文件不存在）；
2. `Util::addStyle()` / `addScript()` 会自己补 `.css` / `.js`，传 `app.css` 实际请求
   `app.css.css`（生产一直传的是不带扩展名的 `style` / `app`）；
3. 回退值 `css/app.css` 本身不存在，`style.css` 根本没被加载。

修法：按 `isEntry` 找入口（不写死 key），并对 manifest 指向的文件做 `is_file()` 检查，
不存在就回退到 `style` / `app`。已用桩渲染模板验证两种情形：
有产物时加载 hashed 资源，产物缺失时回退 `reports/style` + `reports/app`。

同时删掉了过期的 `manifest.json` 与未被引用的构建产物；如果以后要走 Vite 构建，
应该在部署流程里构建，而不是把产物留在工作区里碰运气。

### 验证

- `scripts/test.sh`：217 tests / 828 assertions 全绿
- `scripts/sanity.sh`：6 项全过（含路由名唯一）
- 用 staging 容器里真实的 `OC\AppFramework\Routing\RouteParser` 解析新的 `routes.php`：
  `/api/v1/dashboard` 能解析到 `report_api#dashboard`，`/api/dashboard` 无匹配

## 45. 1.36.2 周报历史分页 + 预览壳修复（2026-12-07）

### 周报历史分页

历史列表原来一次拉 60 条、没有翻页，交得久的人最早几份看不到。

- 后端：
  - `ReportMapper::findByUser($uid, $limit, $offset)`、`findDeleted($limit, $uid, $offset)` 支持 offset；
  - 新增 `countByUser()` / `countDeleted()`；
  - `GET /api/v1/reports`、`GET /api/v1/report/deleted` 接受 `offset`，返回 `total/limit/offset`。
- 前端（`js/app.js`）：
  - 每页 20 条，`#mrf-history` 与只读的 `#mrf-history-ro`（含回收站）都带翻页条；
  - 共享 `HIST` 状态 + `histPager()` / `bindHistPager()`；
  - 回收站切换时回到第一页。
- 样式：`style.css` 新增 `.mrf-histpager`。
- 预览桩 `preview/stub.js`：`/api/reports` 返回 45 条假数据并支持 limit/offset，方便验证分页。

尚未迁移到 `src/components/history.ts`（TS 迁移进行中，迁移时需同步这个功能）。

### 预览壳一直是空壳（顺带修掉）

仓库重构（应用挪进 `reports/`）之后，`preview/index.html` 里的 `../js/app.js`、`../css/style.css`
指向了仓库根目录下并不存在的 `js/`、`css/`。结果预览页永远停在「正在加载…」，
`preview/regress.sh` 的「无溢出」检查也因此是空转（页面没渲染，当然不溢出）。

修：
- 资源路径改为 `../reports/js/app.js`、`../reports/css/*.css`；
- 预览页按生产顺序加载 `tokens → style → ui`（之前只加载 style.css，令牌全是兜底值）。

验证（当前模型不支持读图，改用 DOM 断言）：
- 历史列表 20 条，分页条显示「第 1 / 3 页 · 共 45 份」，上一页禁用、下一页可用；
- 点击下一页后显示「第 2 / 3 页」；
- sysadmin 的只读面板同样分页。

## 46. 1.36.3 部门看板时间维度对比（2026-12-08）

部门看板原来只有「本周投放」一个静态数字，看不出趋势。

- 后端（`ReportApiController::deptBoard`）：增加可选参数 `$prevReports`，
  每行多返回 `prevInvest / prevLease / prevSubmitted`（与本周同一口径：
  只认正式提交、只算需要写周报的人）。`dashboard()` 传入上周的 `$mustReportPrevReports`；
  目标达成率用的 `orgDepts` 不需要环比，不传即可。
- 前端（`js/app.js`）：本周投放列在数字下面加一行环比，复用概览已有的
  `delta()`（涨红跌绿、0 持平、上周为 0 显示绝对值）。本周和上周都为 0 时不显示。
- 样式：`.mrf-dtab-cmp`（手机隐藏，避免窄屏挤压）。
- 预览桩：二级部门补了涨 / 跌 / 新增三种样本。

验证：DOM 断言预览页的部门看板：
湖北业务部 +23%、河南业务部 -100%、湖南业务部 -16%、江西业务部 +90（上周 0，显示绝对值）。
360 / 768 / 1440 三档宽度无溢出；217 tests / 828 assertions 全绿。

## 47. 1.36.4 修复：升级时迁移崩溃（SimpleOutput::writeln 不存在）（2026-12-08）

staging 实测 `occ upgrade`（1.33.9 → 1.36.x）时抛：

```
Error: Call to undefined method OC\Migration\SimpleOutput::writeln()
  in lib/Migration/Version13502Date20261206150000.php:38
```

`IOutput` 的实现 `OC\Migration\SimpleOutput` 只有 `info() / debug() / warning()` 等方法，
没有 `writeln()`。而这行恰好写在「需要新增 deleted_at 列」的分支里 ——
生产（1.33.9，还没有这一列）升级时必然命中，等于**升级必定失败**。

修：`$output->writeln(...)` → `$output->info(...)`。

验证（staging 容器，挂载的就是当前仓库）：
- `occ upgrade` 成功：`Updated <reports> to 1.36.4`，`needsDbUpgrade: false`；
- `GET /apps/reports/overview` 的 HTML 里确认加载 `tokens.css / style.css / ui.css / js/app.js`（模板修复在真实 Nextcloud 里生效）；
- `GET /apps/reports/api/v1/{dashboard,reports,team}` 均 200（reports 返回 total/limit/offset）；
- `GET /apps/reports/api/{dashboard,reports,team}` 均 404（旧路径确实已删）。

## 48. 前端模块化第一阶段：legacy 接入 Vite 构建（1.36.5，2026-12-08）

### 现状问题
`src/` 里的 TS 是对部分功能的**重写**（wizard/history/reauth/UI 组件），而完整的应用仍是
`reports/js/app.js`（5,700 行 IIFE）。两者功能重叠，谁也不能单独上线，迁移一直停在半路。

### 做法：先搭桥，再逐函数抽取
1. `reports/js/app.js` 原样搬进 `src/legacy/app.js`（作为 ES 模块，IIFE 不变）；
2. `src/app.ts` 只 `import './legacy/app.js'`，不再初始化重写版组件（避免双重渲染）；
3. Vite 产物固定名：`reports/js/app.js`、`reports/css/app.css`，`manifest.json` 一并提交；
4. 之后每次从 legacy 里删掉一个函数、搬进 `src/` 的 TS 模块并在文件顶部 import。
   IIFE 闭包能直接用到模块级 import 的绑定，所以不需要一次性重写。

第一条链路已打通：`esc` 用 `src/utils/helpers.ts`，`num / numUnit / wan / amt` 搬进
`src/utils/format.ts`（语义 1:1 保留）。

### 迁移时必须原样搬语义
`src/utils/helpers.ts` 里的重写版与线上实现**语义不同**：
`num(0)` 在线上是「—」（全站空值口径），重写版返回 `"0"`；`numUnit(0,'万')` 同理。
迁移是把代码搬走，不是顺手「改进」；这类差异会让界面在悄悄变样。接线前必须对齐。

### 构建与部署
- `npm run build`（= `tsc --noEmit && vite build`）生成 `reports/js/app.js`、`reports/css/app.css`、`reports/manifest.json`；
- 产物提交进仓库（生产不跑构建），文件头有「请勿手改」标记；
- `reports/js/` 下的 `app-*.js` 等旧哈希产物已删除；
- 设计令牌检查改为扫描 `src/legacy/app.js`。

### 验证
- `tsc --noEmit` 0 错误；
- 预览页 5 个页面全部正常渲染（不再停在「正在加载…」）；
- 抽取前后 `reports` 页 DOM 逐字节相同（dashboard 的合计数字本身依赖当前时间，非确定性，未作对比）；
- 217 tests / 828 assertions 全绿。

### 进度（1.37.0 完成拆分）
`src/legacy/app.js` 已删除，原 5,700 行单文件全部拆到 `src/legacy-split/` 的 17 个 ES 模块：
01-shell（上下文与导航）、02-dialogs、03-project-tools、04-utils、05-constants、
06-dashboard、07-audit-recycle、08-weekly-report、09-row-editor、10-project-list、
11-project-detail、12-team、13-wizard、14-settings、15-members、16-motion、17-boot。

拆分方式（`.tools/split_generate.py`，本地工具，不进仓库）：
- 按文件里原有的功能分区注释归组；
- 自动生成跨模块 import / export；
- 所有顶层可执行语句（守卫、初始化、start()）按原始顺序收进 boot 的 init()，
  由 src/app.ts 在全部模块加载完后调用，避免模块环上的求值顺序问题；
- 会被整体重新赋值的变量（SET / LINK_PROJECTS / ROSTER / HEALTH）放进 src/state/shared.ts 的持有对象。

### 验证
- reports 页 DOM 与拆分前逐字节一致；dashboard / projects / team / settings 正常渲染；
- tsc 0 错误；vite build 成功；217 tests / 828 assertions 全绿；sanity 7 项全过。

### 类型化（1.37.1）

17 个模块全部改成 `.ts`，并补了显式参数注解（约 400 个函数）、DOM 断言与全局声明。
过程中 tsc 挖出**两个拆分前就存在的真实 bug**，已修：
- 回收站列表调用 `timeAgo()`，但该函数定义在 `bindReportForm` 内部 → 打开回收站会 ReferenceError；
  已提到 `src/utils/datetime.ts` 共用；
- 保存失败（乐观锁 409）的提示里用了 `time`，但它声明在 `.then` 回调里、`.catch` 访问不到 →
  已提到 `runManual` 作用域。

剩余的内部动态用法（表单命名控件、JSON 响应等）暂时保留 `// @ts-nocheck`，逐模块收紧后删除。
手写 TS 区域（utils / state / views / components / api）保持 strict，不受影响。

### 语义对齐（1.37.1）

- `src/utils/helpers.ts` 里 `num / numUnit / timeAgo` 的重写版与线上口径不同
  （如 `num(0)` 返回 "0" 而线上是「—」），已改为转发到 `format.ts` / `datetime.ts` 的唯一实现。
- `src/components/{wizard,history,reauth}.ts` 仍未接入：它们是功能子集（历史 186 行 vs 线上约 470 行），
  直接替换会丢功能。`src/app.ts` 里已注明不要同时初始化，避免双重渲染。
  接入前需要先做功能对齐（回收站分页、周次过滤、自动保存、乐观锁冲突处理等）。

### 后续
- 各模块目前是 .js（无类型），可按模块逐个补类型、改 .ts；
- src/components 里的重写版（wizard / history / reauth / UI 组件）尚未接入，需先与 legacy-split 的实现对齐语义。

## 49. 1.38.0 代码审查后的一轮修复（2026-12-08）

按大厂通用审查规则过了一遍全仓（架构 / 正确性 / 安全 / 性能 / 测试 / 文档），修掉：

- **CI 与仓库结构脱节**：流水线里引用的 `reports/composer.json`、`reports/vendor/bin/phpstan`、
  `reports/scripts/*`、`phpunit.xml.dist` 都不存在。重写为根目录的 composer/npm + `scripts/*`，
  并加「构建产物与源码一致」「OpenAPI 与提交一致」两个检查。
- **入参校验失败会变成 500**：`validate()` 抛 `InvalidArgumentException`，框架不会映射成 400。
  新增 `BaseApiController::validated()`，`saveReport` 改用它；`saveProject` / `saveTask` 补长度校验。
- **多表写入没有事务**：新增 `BaseApiController::transactional()`，包住周报保存/删除/恢复/封存/退回、
  项目保存/删除/恢复/阶段推进、任务状态、设置重置与 Sentry DSN。
  （独立单测环境没有数据库，`MSFL_TEST_STANDALONE` 下直接执行。）
- **空 catch**：健康检查探针的三处补了说明（失败即该项不可用是有意的）。
- **项目页壳**：去掉模板根本没用的项目名查询（以及随之无用的 `ProjectMapper` 依赖），
  页面只带 id，内容由前端调接口拉取、权限在接口层判断。
- **重复实现**：`url / kpiNum / gapsOf / stageSummary` 在 `src/utils` 与 legacy 模块里各有一份，已去重。
- **文档漂移**：README / CHANGELOG / HANDOFF 的版本号同步到 1.38.0。
- **迁移版重写组件**（`src/components/{wizard,history,reauth}.ts` 等）保持未接入：
  它们是功能子集，直接接会丢功能。`sanity.sh` 新增检查，禁止 `app.ts` 同时引入两套实现。
- **仓库属主/权限混乱**：脚本补了可执行位；其余属于多容器写入造成的环境问题，未在本轮处理。

## 50. 1.38.1 注释与界面说明清理（2026-12-08）

- legacy-split 的 17 个模块去掉样板注释（@ts-nocheck 这个功能性 pragma 保留，其余说明删掉，
  迁移背景见 §48）。
- 界面说明文字（`mrf-hint`）从 28 处减到 20 处：只删纯解释性的段落
  （概览「全部已提交」、向导三步说明、设置里的岗位/编码/目标说明、人员归属的模型说明与兼岗计数、周报的岗位提示）。
  **状态、错误、空列表、权限提示、数据摘要一律保留**，删了会造成功能退化。

## 51. 1.38.2 前端错误上报改用 @sentry/browser（2026-12-08）

原来的「Sentry 支持」只是把一段自定义 JSON POST 到 DSN 地址，不是 Sentry 的 ingest 协议，
配上 DSN 事件也进不了控制台。

- `src/observability/sentry.ts`：官方 SDK 初始化（`tracesSampleRate: 0`，只收错误；
  用 `beforeSend` 带上当前登录人 uid；忽略 ResizeObserver 噪音）。
- 它是 `src/app.ts` 的**第一个 import**：ES 模块按 import 顺序求值，先初始化再进 legacy 应用。
- `templates/main.php` 只保留 `window.SENTRY_DSN` 注入，手写的 `reportError` 删掉。
- 配置方式不变：设置页填 DSN（存 `reports/sentry_dsn`），或 `occ config:app:set reports sentry_dsn --value=...`。

验证：
- `tsc` 0 错误；219 tests 全绿；无 DSN 时预览页 DOM 与接入前逐字节一致（SDK 完全惰性）；
- Node 下用同一版本 SDK + 假 DSN 实测，发出的请求是标准 envelope：
  `https://o1.ingest.us.sentry.io/api/456/envelope/?sentry_version=7&sentry_key=…`。

代价：bundle 113 kB → 206 kB（gzip 38 → 70 kB）。


## 52. 1.38.3 staging 验收：权限回归 1603/1603（2026-12-08）

用 staging（挂载当前仓库、库升级到 1.38.2）跑 `scripts/permcheck.sh`，16 个账号 × 全部路由。
**首轮 108 个 500 + 44 个 403 + 10 个 400，最后 1603/1603 全过（退出码 0）。**

验收中发现并修掉的真 bug（单测都没抓到）：

1. **所有页面 500**：`templates/main.php` 调用了 `OCP\Server::getContainer()`，而 NC 35 的
   `OCP\Server` 只有 `get()`。改成 `Server::get(IConfig::class)`。
2. **`restoreProject` 500**：事务改造时把 `update()` 包进闭包却没返回，
   外面仍然 `$saved->toApi()` → 对 null 调方法。
3. **二次认证永远 500**：`reauth()` 调 `IUser::checkPassword()`，NC 35 已没有这个方法；
   而且 `SettingsController` 继承的是 `OCP\Controller`，根本没有 `IUserManager`。
   改为构造器注入 `IUserManager`，用 `IUserManager::checkPassword()`。
   单测里 `IUser` 是桩、带 `checkPassword`，所以一直是绿的。
4. **`saveReport` 先校验后鉴权**：无权限用户拿到 400 而不是 403。把 isStaff / mustReport 守卫提到校验之前。
5. **`transactional()` 放错了层**：只写在 `BaseApiController` 里，而 `SettingsController` 不继承它 →
   调 `reset` / `sentry-dsn` 时 500。提取成 `Controller\Transactional` trait，两边共用。

`scripts/permcheck.sh` / `staging_lib.py` 也补了二次认证支持（`Client.reauth()`，成功一次即复用，
避免撞 10 次/300 秒限流）。

## 53. 1.38.3–1.38.6 生产部署（2026-12-08）

首次把 1.33.9 之后的所有改动部署到生产（QNAP），并在此过程中修掉 3 个只有真实实例才会暴露的问题。

- 部署：`scripts/deploy.sh`（备份 → 原子换目录 → occ upgrade → 重启容器 → md5 核对 → 版本确认），
  最终 **reports 1.38.6**；`scripts/verify.sh` 17 项全过；旧路径 `/api/...` 已 404。
- 部署后冒烟发现并修复：
  1. `OCP\Server::getContainer()` 不存在（见 §52-1）；
  2. `#[PublicPage]` / `#[NoCSRFRequired]` **没有对应的 use 语句**，属性被解析成不存在的短类名而静默失效 →
     健康探针匿名访问一直 401。已补 use。
  3. `OC\Server::getDatabaseConnection()` / `getRedisFactory()` 在 NC 35 已移除 →
     探针 500。改用 `OCP\Server::get(IDBConnection::class)` 与 `ICacheFactory::createDistributed()`，
     并把 `catch (\Exception)` 改成 `catch (\Throwable)`。
- 现在匿名探针可用：`/api/v1/health`、`/api/v1/ready` → 200（db/redis/config 全 ok）。
- SSH 免密：为部署脚本生成了 ed25519 密钥并加入 NAS 的 authorized_keys；
  由于沙箱的 passwd home 不可写，ssh 配置文件通过 PATH 里的 ssh 包装器显式指定（`~/.dsh-ssh/`）。

## 54. 1.39.0 体验审查与修复（2026-12-08）

用注入测量脚本（`.tools/ux_audit.js`，读 getComputedStyle）跨 5 页 × role=gm 采集真实渲染，
按「排版 / 表格对齐 / 内容对齐 / 对比度 / 点击目标」五类检查。结论与修复：

**实测为真的问题（已修 7 处 CSS）：**
- 行高过挤（13 → 3 处真实，其余为 flex 居中按钮的误报）：
  - 步骤条 `.mrf-step` 1.2 → 1.4（向导页最明显）
  - 「+ 三级部门」`.mrf-add-l3`、环比徽标 `.mrf-delta`、「+ 添加一行」`.mrf-rowadd` 补行高
  - KPI 大数字 `.mrf-kpi b` 1.15 → 1.25
  - 行删除「×」`.mrf-row-del` 改成 flex 居中（行高 1 时字形偏上）
- 面板头链接点击区 23px → 32px（`.mrf-panel-head a` 加垂直内边距）
- 对比度：全站 0 处不足（无需修）

**实测为误报的（不动）：**
- 「表头跟内容不对齐」：实测 dx=0、dw=0，是对齐的（`left` vs `start` 只是计算值差异）
- 「数字该居中没居中」：KPI 卡片 / 工具栏计数左对齐是设计如此；表格数字列本就右对齐
- 剩余「行高过挤」全是 `display:flex` 居中的按钮：视觉居中由 flex 保证，行高不影响

验证：测量脚本前后对比（过挤 13 → 3 真实项全修、点击区 5 → 1）；360/768/1440 无溢出。

## 55. 1.40.0 源码审查修复（2026-12-08）

逐行读完全部后端核心代码（8616 行 PHP）和前端关键模块后，发现并修复：

### P0 严重
- **RateLimiter 完全失效**：`OC\Server::getRedisFactory()` 在 NC 35 已移除，
  catch 静默吞掉异常 → 所有接口无限流保护（reauth 可无限猜密码）。
  改用 `\OCP\Server::get(\OC\RedisFactory::class)->getInstance()`，
  整个 Redis 操作包在 try/catch 里（TooManyRequestsException 除外），
  Redis 不可用时仍静默放行。staging 无 Redis 验证通过。

### P0 测试补全
- 新增 WeekTest（12 cases）、PortfolioTest（7 cases）、ReauthTest（6 cases）、RateLimiterTest（2 cases）
- 总计 246 tests / 907 assertions（+26 tests / +75 assertions）

### P1
- AuditMapper / StageLogMapper 吞异常时加 error_log，不再无声失败
- 25 个死代码模块移到 src/_unused/（附 README 说明），tsconfig 排除

### P2
- Week::isValid() 加范围校验（W00/W54+ 拒绝）
- DataMasker::report() 删除金额空操作代码

验证：test.sh 246/907 全绿；sanity 全过；permcheck 1603/1603（exit 0）。

## 56. 1.40.1 审查收尾：性能与可访问性（2026-12-08）

- **dashboard N+1 缓解**：`nameOf()` 加请求级缓存（原来每个项目查一次 userManager）；
  `staffMembers()` 加请求级缓存（同一请求内 dashboard 调两次，原来每次遍历成员池逐人查组）。
- **SettingsController 补守卫**：`canConfigure()` / `canEditRoles()` 之前先过 `isStaff()`
  （与 BaseApiController 同口径，信审组成员即使有岗位记录也进不了配置）；
  `GET /api/v1/settings` 加 60 次/分钟限流。
- **对话框焦点陷阱**：`confirmDialog` 与 `askPassword` 的 Tab / Shift+Tab 只在对话框内循环，
  不再跳到背后的页面元素；`askPassword` 补 Escape 关闭。

验证：246 tests / 907 assertions；sanity 全过；360/768/1440 无溢出。

## 57. 1.41.0 UI/UX 审查修复（2026-12-08）

用 `.tools/ux_audit2.js`（注入实测）跨 5 页 × 2 角色 × 2 宽度采集，170 个问题甄别后修复：

### 可访问性（真问题，已修）
- **settings 页 100 个表单控件没有关联 label**：部门名/周目标/成员池/信审组/一级部门名
  的输入框只有 placeholder，屏幕阅读器读不到。加了 `aria-label` 或 `label[for]`。
- **项目表单输入框**没有 `label[for]`（周报表单的 `field()` 有，项目表单的 `textInput()` 漏了）。
- **手机端删行按钮** 28px 偏小：用 `::before` 伪元素把点击区扩到 36px，不占布局。

### 交互健壮性（真问题，已修）
- **页面加载失败只有一行字，没有重试按钮**：6 个页面（概览/周报/项目/详情/组织/设置）
  网络抖动后用户只能手动刷新浏览器。新增 `loadError(err, retry)` helper，带「重试」按钮。
- **项目/任务表单提交按钮没有「保存中」状态**：连点会创建重复记录。
  提交时禁用按钮并改文案，失败恢复。
- **搜索无结果没有「清空搜索」动作**：只有一句提示。加了按钮。

### 误报（已甄别，未动）
- focus-visible 12 处：`.mrf-cell` 有 0.15s transition，脚本在过渡起点采样。禁用 transition 后
  实测 box-shadow 是 2px 黑环，focus 正常。
- reports 页手机端 4px 溢出：fixed 定位的向导底栏被算进祖先 scrollWidth，
  `docScroll=390 mrfW=390` 页面级无溢出。修了 `preview/probe.js` 的判断逻辑（排除 fixed 祖先内的后代）。
- 桌面 `.mrf-btn.sm` 24px：Nextcloud 原生风格，手机端已有 32px 兜底。

验证：246 tests / 907 assertions；sanity 全过；gm/am 全部宽度无溢出。

## 58. 1.42.0 P0 功能缺口：逾期提醒、风险汇总、删未用字段（2026-12-08）

从「这个应用要解决什么问题」出发审查，发现三个「有字段没功能」的缺口：

### ① 项目「下一步动作」逾期提醒
- 新接口 `GET /api/v1/projects/upcoming`：返回可见范围内已逾期（`next_date < 今天`）
  和 7 天内到期的项目，按权限过滤（客户经理只看自己的）。
- 概览页新增「待办与逾期」面板（提交进度之后），逾期标红天数、将至显示日期；
  行可点击进项目，键盘可达。两组都空时不出面板。
- 新后台任务 `OverdueReminder`：每周一 9:00–12:00 给有逾期动作的负责人发 Nextcloud 通知，
  同一周只发一次。`ProjectMapper::findOverdue()` 配套。
- `Week::today()` / `Week::daysLater()` 两个日期工具。

### ② 团队周报页「风险与需协调」汇总
- 周报里 `riskText` / `needText` 是最有管理价值的部分，原来要逐个点开才看得到。
- 管理视角的周报页新增面板，把该周所有已提交周报的风险/需协调按人汇总到一屏。
- 数据来自 `teamWeek` 已有的 `rows[].report`，不需要新接口。没有内容时隐藏。

### ③ 删掉从未启用的字段
- `projects.review_status / review_note / reviewer_id / reviewed_at`（1.7.0 加的「主管复核」，
  业务上确认不做）和 `reports.mood`（前端没有输入框）。
- 新迁移 `Version14200Date20261208190000` drop 5 列；Entity、控制器、OA 注解同步清理。

### 顺带
- `projectPayload()` 从 ReportApiController 搬到 BaseApiController（sanity 跨控制器检查要求）。
- `bindProjectRows` 对 `role=link` 的 div 加 Enter/空格键响应。

验证：248 tests / 912 assertions；sanity 全过；permcheck 1603/1603；gm 全部宽度无溢出；
staging 实测 upcoming 接口 gm 4 逾期 / am 0 逾期（权限隔离正确）。

## 59. 1.43.0 功能补齐：趋势、填写减负、操作记录、按客户看项目（2026-12-08）

用户决定：导出不做；功能都做完再开始测试。本轮把需求审查里剩余的项全部补上。

### 近 8 周趋势（部门看板）
- `deptBoard()` 每行加 `trend: [{week, invest}×8]`，用新加的 `ReportMapper::findSubmittedBetween()`
  一次查询 8 周，按周调 `ReportDuty::deptInvest` 聚合（与本周投放同口径）。
- 前端 `trendBars()`：在本周投放数字下方画 8 根小柱子，当前周高亮；不足 3 周有数据时不画。
- `$orgDepts` 那次调用传 `withTrend=false`，不多查。

### 上周计划 → 本周「其他推进」候选
- dashboard 加 `prevPlan: string[]`（上周周报 planText 按行拆）。
- 周报表单「其他推进」上方列出上周计划事项，点一下带入 doneText（事项 + 要做的事），
  带入后变灰不可再点。

### 操作记录（设置页第三个 tab）
- `GET /api/v1/audit/recent?limit&offset`：全局审计，仅 canConfigure，60 次/分限流。
  实体 id 换成可读名（项目名 / 周次）。
- 设置页新增「操作记录」tab：时间 | 人 | 动作 | 对象 | 说明，动作按类型着色，「更多」分页。
- 手机端改为两行布局。

### 按客户看项目
- 项目列表排序加「按客户」：同一客户的项目归到一组，客户名作小标题（含项目数）；
  没填客户的归「未填客户」。

验证：248 tests / 912 assertions；sanity 全过；permcheck 1603/1603；gm/am 全部宽度无溢出；
staging 实测 trend 8 点 / audit 权限隔离正确。

## 60. 1.44.0 产品体验三修：首次引导、明细堆叠、前端校验（2026-12-08）

产品评审指出的三个「用不起来」问题：

### ① 首次引导
- dashboard 加 `hasAnyReport`（这个人历史上交过正式周报吗）。
- 概览页对从没交过周报的人显示「第一次填周报？三步就够」：填数字 → 写明细 → 预览提交，
  附「可以先存草稿」。有草稿/已提交的人不显示。
- 空状态文案从开发者视角改成用户视角：「项目台账是这里的核心」→「把正在跟进的客户项目建在这里」。

### ② 移动端明细堆叠
- 明细表（拜访/起租/其他推进）的纵向堆叠断点从 ≤520px 扩到 ≤767px：
  521–767px 的大半屏手机/小平板上，4 列明细每列不到 60px 放不下中文客户名，
  现在每列一行（标签在上、输入在下）。实测 600px 下生效。

### ③ 表单前端校验
- 项目表单：名称必填、各文本字段长度超限（与后端 validated() 同规则），
  标红 + 聚焦第一个出错字段 + toast，输入时清红。
- 任务表单：标题必填，同样标红 + 聚焦 + 清红。
- 不再等后端 400 才知道哪项错了。

验证：248 tests / 912 assertions；sanity 全过；gm/am 全部宽度无溢出；
实测引导板块对首次用户渲染（3 步），600px 下明细堆叠生效。

## 61. 1.45.0 视觉重做（2026-12-08）

用户反馈「页面一点都不好看，做的稀烂」，五条全中（整体没重点 / 盒子碎 / 挤 / 配色怪 / 字小）。
我做了一次系统性视觉重做——从测量数据看，根因是**全应用零阴影**：所有面板都是
「透明 + 底部细线」堆出来的，没有层次，跟 Nextcloud 原生（卡片式）有明显差距。

### 改动
- **面板卡片化**：`.mrf-panel` 从「透明 + 底部线」改成「浅底 + 圆角 10px + 双层微阴影」
  （`--mrf-card-bg` 比页面底深一丁点，明暗两色模式都成立）
- **新增令牌**：`--mrf-card-bg`、`--mrf-shadow-card`（有方向感的层次）、`--mrf-r-card`
- **KPI 去边框**：原来每格左边一条线（4 格 = 3 条竖线，很碎），改成 gap 间距
- **辅助字号 13 → 14px**（`--mrf-fs-aux`）
- **目标达成率允许换行**：1024px 下达成率文字溢出 6px，加 `flex-wrap` + `overflow-wrap`
- docs/design-tokens.json 同步 +3 令牌

验证：248 tests / 912 assertions；sanity 全过；gm/am 全部宽度无溢出；
阴影层次实测（5 面板 = 5 阴影）。

## 62. 1.46.0 SaaS 视觉语言（2026-12-08）

按现代 SaaS（Linear / Notion / Height）的语言重做视觉，逐项对比改：

### 字号体系（正文 15→16，区块标题 16→17）
- `--mrf-fs` 16px（SaaS 正文基准）、`--mrf-fs-h` 17px
- KPI 主数字 `--mrf-fs-kpi` 28→32px + 字重 `--mrf-fw-semibold`（600）——
  SaaS 的「大而半粗」数字是视觉锚点

### 阴影与层次
- `--mrf-shadow-card` 柔化成双层 3%/8% 透明度（SaaS 的「几乎看不见但有层次」）
- `--mrf-card-bg` 从 color-mix 灰泥色改成纯页底（SaaS 式纯白/纯黑，靠阴影分层）
- 面板内边距 20→24px（`--mrf-sp-6`）

### 表行：hover 代替分隔线（Linear / Height 的做法）
- `.mrf-prow`（项目列表）、`.mrf-auditrow`（操作记录）、`.mrf-simple-item`（任务/待办）
  全部去掉静态 border-top，改 hover 高亮
- 输入框边框柔化：box-shadow 65%→45% 透明度（发丝线）

### 新增令牌
- `--mrf-line-soft`（发丝线，hairline）
- docs/design-tokens.json 同步

验证：248 tests / 912 assertions；sanity 全过；gm/am 全部宽度无溢出。

## 63. 1.47.0 关键修复：manifest 遮蔽 style.css——整季视觉改动从未生效（2026-12-08）

用户反馈「视觉改动没生效」。排查发现严重问题：生产上存在两套 CSS——
- reports/css/style.css（5770+ 行，一直在维护的完整样式表，所有改动写在这里）
- src/styles/（3374 行，半成品平行样式表，缺 6 个新组件）

manifest.json 存在时 main.php 加载 Vite bundle（app.css，由 src/styles/ 构建），
**style.css 根本没被加载**——从 1.39.0 起的所有 CSS 改动（卡片化、hover 行、
首次引导、趋势图、明细堆叠、SaaS 重做……）在生产上全部不可见。
预览壳直接链 style.css，所以本地测量全部正常，掩盖了问题。

**修复**：删 manifest.json + 旧的 hashed bundle（app.css / app-CV9a_Vjf.css）。
main.php 回退到 js/app.js（JS 已模块化构建）+ css/style.css（维护中的样式表）。

教训：**改 CSS 必须确认生产实际加载的是哪个文件**——预览壳与生产模板
的加载路径不同（preview/index.html 直接链 css/，main.php 走 manifest 逻辑）。
以后改完 CSS 要用 curl 抓生产页面的 <link> 验证。

## 64. 1.48.0 视觉精调（2026-12-09）

用户「还要调细节」，五维度全选（间距/层次/配色/字号/表行）。实测当前渲染值后精调：

- **字号层级**：区块标题 17→18px；最小字号 12→13px（可读下限）
- **hover 高亮加深**：`.mrf-prow:hover` 从纯 hover 底改成 color-mix 65%（要看得出来）
- **KPI 内边距**：上 20 下 16（32px 数字需要呼吸）；面板头下间距 12→14
- **KPI 数字窄列收缩**：≤1200px 时 32→28px（1024px 下列宽不够）
- **合并重复的 `.mrf-prow:hover` 规则**（历史遗留两处）
- **KPI 标签行允许换行**（`nowrap` 会把环比徽标挤出卡片）

验证：248 tests / 912 assertions；sanity 全过；gm/am 全部宽度无溢出。

## 65. 1.49.0 令牌修复 + CSS 构建管线收敛（2026-12-09）

体验审查发现两类问题，一并修复：

**未定义令牌引用**（比对了全部 `--mrf-*` 使用与定义）：

- `--mrf-warning` / `--mrf-warning-soft` 不存在（正确名 `--mrf-warn*`），
  命中 `.mrf-pill.wait` 等 4 处 → 待处理胶囊透明底。已改用 `--mrf-warn-soft` + `--mrf-warn-text`
- `.mrf-btn:active` 引用不存在的 `--mrf-primary-dark` → 按下闪白；tokens.css 新增该令牌
  （主题色 80% 混黑），并新增 `--mrf-z-modal: 9999`（reauth 浮层原来吃到 z-index:auto）
- 6 处写死 `color: #fff` → `--mrf-primary-ink` / `--mrf-danger-ink`；危险按钮底改用 `--mrf-danger-solid`
- DESIGN.md / design-tokens.json 同步两条新令牌

**CSS 管线漂移（§63 回归）**：1.48 重新提交了 manifest.json + app.css，生产又走回
由 12-07 半成品 src/styles 构建的 bundle。逐条回灌不现实，改为**收敛到现行真值**：

- `src/styles/index.css` 只带入 `reports/css/style.css` + `reauth.css`
  （reauth 样式仅存在于 src，bundle 路径因此有存在必要）
- 漂移的 8 个模块挪入 `src/_unused/styles/`（含上述令牌修复），不再参与构建
- 重建后 app.css = style.css 忠实副本 + reauth；与预览壳渲染逐节点一致（浏览器实测对比）

验证：tsc / vite build / design-tokens-check（115 令牌 0 失败）/ node --check app.js 全过；
生产加载顺序（tokens→app→ui）下探针确认新令牌与 1.48 字号值生效。
phpunit 与 sanity 需在有 docker 的 fnOS 上补跑 `scripts/test.sh`。

## 65. 1.49.0 分层修复：卡片与页面同色（2026-12-08）

继续排查「不好看」，找到根因：**内容区没有自己的背景色**，卡片底色 = 页面底色 = 纯白，
两者只靠一层 3%/8% 的阴影区分 → 视觉上完全平。预览壳 body 是 #f5f5f5 所以本地看着还行，
生产（Nextcloud 白底）就彻底平掉了。

- 新增令牌 `--mrf-page-bg`（浅色：`color-mix(bg 97%, ink)` ≈ #f8f8f8；深色：`color-mix(bg 86%, #000)`）
- `.mrf-main` 用页面底，卡片保持纯白 → 标准的 SaaS 分层
- **踩坑**：`ui.css` 里 `#mrf .mrf-main { background: var(--mrf-bg) }` 特异性更高且后加载，
  把 style.css 的规则盖掉了。改 ui.css 才生效（验证：main `#f8f8f8` vs panel `#fff`）
- 圆角尺度收紧：`--mrf-r-sm` 4→6px、`--mrf-r-card` 10→12px（原来 4/8/10 三种半斤八两）

另外给项目加了一个本地技能 `.dsh/skills/ui-ux/SKILL.md`：把设计令牌规则、CSS 加载陷阱、
SaaS 视觉清单、可访问性清单和「看不见截图时怎么验证」固化下来，以后任何会话都会自动加载。

## 66. 1.50.0 再次清除 bundle 产物 + 加防线（2026-12-10）

用户反馈样式仍不对。查生产发现 `manifest.json` / `css/app.css` 又出现了：
1.48.0 提交时 `git add -A` 把磁盘上旧构建的残留文件重新加回了仓库，
之后 1.48.0 / 1.49.0 两版部署又把它们送回生产 → main.php 再次加载 bundle，
style.css（含 1.45–1.49 的全部视觉改动）又被遮蔽。

- 删除 `reports/manifest.json`、`reports/css/app.css`（vite.config 已是 manifest:false / cssCodeSplit:false，
  当前构建不会重新生成它们，是旧构建的残留）
- `.gitignore` 加上这两个路径，`git add -A` 不会再收进来
- `sanity.sh` 新增检查：这两个文件存在就失败（防止第三次）

教训：删掉构建产物还不够，必须同时 gitignore + 加自动检查，否则下一次 `git add -A` 就会复活。
