# Staging：fnOS 上的 Nextcloud 测试台（1.31 / 1.32 线）

用于 1.31 线的端到端验证、按岗位的接口权限巡检和真实环境截图（交接文档 §7.8：样式问题只在真实环境暴露）。
与生产同大版本（Nextcloud **35.0.3** / PHP **8.5** / MariaDB **10.11**），**仅绑定 `127.0.0.1:18088`**，不对外暴露。
生产仍只允许只读命令。

| 项 | 值 |
|---|---|
| compose 项目 | `~/ncr-staging`（不在仓库内；`compose.yaml` 由 `staging-up.sh` 生成） |
| 容器 | `ncr-staging-app-1`（`nextcloud:35-apache`）、`ncr-staging-db-1`（`mariadb:10.11`） |
| 地址 | `http://127.0.0.1:18088`（fnOS 本机）；别处访问：`ssh -L 18088:127.0.0.1:18088 <fnOS>` |
| 应用挂载 | `<某个 worktree>/reports` → `/var/www/html/custom_apps/reports`（**只读 bind mount**） |
| 数据 | 数据库卷 `ncr-staging_db`；Nextcloud 根目录 `~/ncr-staging/html/` |
| 密码 | `~/ncr-staging/.env`（chmod 600，首次 up 自动生成，**不进仓库、脚本不打印**） |
| 截图输出 | `~/ncr-staging/shots/`（1.31 全套在 `shots/v131/`） |
| 共享锁 | `~/ncr-staging/.lock`：多代理共用，**up 与后续命令必须在同一个 flock 里** |

## 脚本

```bash
L=~/ncr-staging/.lock; WT=~/ncr-wt/<name>
flock $L -c "$WT/scripts/staging-up.sh $WT/reports && $WT/scripts/staging-seed.sh"           # 起 + 种子
flock $L -c "$WT/scripts/staging-up.sh $WT/reports && $WT/scripts/permcheck.sh"              # 权限巡检（约 6 分钟）
flock $L -c "$WT/scripts/staging-up.sh $WT/reports && $WT/scripts/staging-shots-v131.sh"     # 全套截图（约 4 分钟）
flock $L -c "bash $WT/scripts/staging-shots-ui.sh"                                             # 1.33 多视角 × 多页 × 多宽度（见下文）
```

> 仓库里的 `scripts/*.sh` 没有可执行位（git 里是 100644），直接 `scripts/x.sh` 会「权限不够」，统一写 `bash scripts/x.sh`。

| 脚本 | 作用 |
|---|---|
| `staging-up.sh [--reset-app\|--keep-data] [APP_DIR]` | 启动 / 改挂 + 迁移，幂等。**调用约定**：`staging-up.sh <worktree>/reports`（`sanity.sh` 等依赖）；不带参数挂本 worktree 的 `reports/` |
| `staging-seed.sh` | 组织配置 + 群组 + 账号 + **岗位表（1.32，含兼岗）** + 项目 / 阶段时间线 / 任务 / 周报，幂等（二次运行只校正，项目 / 岗位不变就不调接口） |
| `permcheck.sh` | 按岗位逐接口打 `routes.php` 的全部路由（1.32：34 条），对比期望表，输出符合 / 不符 |
| `staging-shot.sh <user> <path> <out.png> [width]` | 单张截图 |
| `staging-shots-v131.sh` | 4 视角 × 6 页 × 1440/390 共 48 张 + `manifest.json` |
| `staging-shots-ui.sh` | 1.33：6 视角 × 7 页 × 任意宽度（可选深色），每张另存页面文字 `.txt`，`manifest.json` 自动记横向溢出与省略号截断 |
| `staging-down.sh [--purge]` | 停止（默认保留数据）。**共享 staging 平时不要 down** |
| `staging_lib.py` | 上面几个 Python 段共用：occ / SQL / 带 `OCS-APIRequest` + `requesttoken` 的会话客户端 |

其他 occ：`docker exec ncr-staging-app-1 php occ <cmd>`（容器以宿主 uid 运行，无需 `-u`）。

## 挂载与迁移（`staging-up.sh` 怎么处理版本）

- 换挂载会重建 app 容器（compose 只改 bind mount；数据库卷和 `html/` 不动）。不会 `down`。
- 每次成功后把「迁移名 → 文件 sha1」记在 appconfig `ncr_staging / reports_migrations`。下次 up 时：
  - **不同线**（库里执行过的迁移在代码里不存在 / 内容变了 / 来历不明，例如旧 1.11 线装的——它有 5 个同名但内容不同的迁移）
    → 自动**重装**：`app:disable` → DROP `oc_msflreport_*` → 删 `oc_migrations` / `oc_appconfig` / `oc_preferences` /
    `oc_jobs` / `oc_notifications` 里 reports 的行 → `docker restart` → `app:enable` 全新建表。
    **业务数据和组织配置会清空**（Nextcloud 用户与群组不动），之后跑 `staging-seed.sh`。`--keep-data` 时改为报错退出。
  - **同线升版本** → `occ upgrade` 跑新增迁移，数据保留。
  - **同线降版本**（别的分支刚把 installed_version 升到 1.31.7，再挂回 1.31.6）→ 把 `installed_version` 设回代码版本，数据保留。
  - `--reset-app` 强制重装。
- 系统配置（语言 / 时区 / theming 等）放在迁移之后设：`needsDbUpgrade` 时 occ 只开放少量命令。
- 改 PHP：staging 开了 `opcache.validate_timestamps=1, revalidate_freq=0`，一般即时生效；拿不准就 `docker restart ncr-staging-app-1`
  （重启进程，不是重建容器）。JS/CSS 仍需升 `info.xml` 版本。

## 组织配置与账号（密码见 `~/ncr-staging/.env`）

`org_config` = 出厂默认部门树（华中业务部 / 湖北·河南·湖南·江西 4 省 9 部）+ **信审排除组 `信审经理`**
（同 `reports/tests/Unit/BaseTestCase`；注意代码出厂默认与生产当前值都是 `信审团队`）+ 周目标 hb1 3000 / hb2 2000 / he1 2500。
岗位组名取出厂默认（总经理 / 总经理助理 / 渠道经理 / 运营经理 / 区域总监 / 业务主管 / 客户经理），组名规则见交接文档 §4。

**1.32 起岗位来自岗位表 `oc_msfl_roles`**（交接文档 §14），下表「岗位表」列就是种子写进去的内容（admin 走 `/api/member/role`）；
「群组」列里的旧岗位组**故意保留**，模拟生产升级前的样子，给 `occ reports:roles:import` 与体检「残留旧岗位组」用，1.32 运行时不看它们。
岗位表内容 = 按导入规则从旧岗位组算出的结果，只有 `imp_sup` 故意留空（导入实跑后成为 业务主管·湖南一部；重跑 seed 会再清空）。

`admin` 用 `NC_ADMIN_PASSWORD`；其余全部用 `NC_TEST_PASSWORD`（新增账号也用它）。

| uid | 显示名 | 群组（含保留的旧岗位组） | 岗位表（1.32） | 用途 |
|---|---|---|---|---|
| `admin` | admin | admin | —（sysadmin，不进表） | 只配置不参与业务；唯一能改岗位的账号 |
| `gm` | 张总 | staff, 总经理 | gm | 截图视角 gm |
| `gma` | 李助理 | staff, 总经理助理 | gm_assist | |
| `ops` | 王运营 | staff, 运营经理 | ops | |
| `chn` | 赵渠道 | staff, 渠道经理 | channel | |
| `dir_hb` | 钱总监 | staff, 区域总监-湖北业务部 | director·hb | 截图视角 director |
| `dir_hn` | 孙总监 | staff, 区域总监, 河南业务部 | director·he | |
| `sup_hb1` | 周主管 | staff, 业务主管-湖北一部, 湖北一部 | supervisor·hb1 | 截图视角 supervisor |
| `sup_hb3` | 吕主管 | staff, 业务主管-湖北三部 | supervisor·hb3 | 无部门组（体检：范围与部门组不一致） |
| `sup_jx1` | 郑主管 | staff, 业务主管, 江西一部 | supervisor·jx1 | |
| `sup_dual` | 吴主管 | staff, 业务主管-湖北二部, 业务主管-湖北三部 | supervisor·hb2 + supervisor·hb3 | **兼岗**（1.31 只取其一） |
| `dual_sa` | 许兼岗 | staff, 业务主管-湖北一部, 客户经理-湖北二部, 湖北一部 | supervisor·hb1 + am·hb2 | **兼岗**：主管 A 部 + 客户经理 B 部 |
| `dual_dc` | 何兼岗 | staff, 区域总监-河南业务部, 渠道经理 | director·he + channel | **兼岗**：总监 + 渠道经理 |
| `imp_sup` | 施导入 | staff, 业务主管-湖南一部, 湖南一部 | （空，导入后 supervisor·hu1） | 导入命令实跑样本 |
| `am` | 冯经理 | staff, 客户经理-湖北一部, 湖北一部 | am·hb1 | 主力；截图视角 am |
| `am_hb2` | 陈经理 | staff, 客户经理, 湖北二部 | am·hb2 | |
| `am_hn1` | 褚经理 | staff, 客户经理-河南一部, 河南一部 | am·he1 | 上周周报被封存 |
| `am_hun1` | 卫经理 | staff, 客户经理, 湖南一部 | am·hu1 | 上周周报被退回 |
| `am_cross` | 杨经理 | staff, 客户经理-河南二部, 湖北二部 | am·he2 | 岗位范围（河南二部）≠ 部门组（湖北二部） |
| `am_nodept` | 蒋经理 | staff, 客户经理, managers | （空 → 成员池默认客户经理·未分配） | 在旧 `managers` 组验证不提权 |
| `pc_am` | 巡检客户经理 | staff, 客户经理, 湖北一部 | am·hb1 | permcheck 专用（岗位增删巡检用它的 am·he1） |
| `cm` | 韩信审经理 | staff, 信审经理 | （空） | 信审排除：打不开应用 |
| `cl` | 沈信审主管 | staff, 信审经理, 信审主管 | （空） | 信审排除；另在旧线遗留组「信审主管」 |
| `outsider` | 局外人 | （无） | （空） | 不在成员池 |

种子账号的「应用相关组」会被 `staging-seed.sh` 校正回上表（其他组不动）；手工调过归属后重跑 seed 即复位。

种子业务数据（全部走应用 API，带 OCS-APIRequest + requesttoken）：15 个项目（8 个阶段全覆盖，9 个三级部门 + 1 个无部门；
新建时逐阶段推进，留下阶段时间线）、13 个任务（含「指派给 am、但 am 改不了该项目」的样本）、上周与本周 16 份周报
（明细行第 4 列带项目 id，项目详情能看到「被写进周报」）、一份封存 / 一份退回。周次按运行当天（Asia/Shanghai）计算；
周报只补缺不覆盖（过了周五 17:00 本人改不了）。
1.32.1 起只有客户经理、业务主管能写周报：总监 / 渠道 / 总经理（`dir_hb` `dir_hn` `chn` `gm`）的种子周报改为 SQL 直接入库，
当作「历史数据」，用来验证它们照常显示、但不计入应交 / 已交（团队周报页列在「无需汇报但本周有周报」）。
1.32.2 草稿样本（只是口径上忽略，记录保留）：`am_hb2` 本周只存草稿（投放 300，团队页「草稿（未提交）」）、
`am_cross` 上周草稿（投放 500）被总经理封存（团队页上周显示「未提交」）；二者都不算已交，投放不进本周业绩 / 部门看板 / 达成率。

## 权限巡检 `permcheck.sh`

- 17 个账号列：`admin gm gma ops chn dirHB dirHN sup1 sup3 supD dualSA dualDC am amX am0 cm out`（后三个 + supD 是兼岗）；
  对 routes.php 的 7 个页面 + 27 个接口逐格打。
- 期望表 = 脚本内 `CATALOG`（镜像 `Role::CATALOG`）+ Policy 镜像函数（1.32：每个账号是岗位列表，`can_view / can_edit / can_delete /
  can_save_dept / can_see_member` 都是「任一岗位允许」，删除要求同一岗位既能删又能改），按控制器判定顺序（isStaff → 参数校验 → Policy）组合。
  **改 Role.php / Policy.php 或种子的 ROLES 时同步改脚本里的镜像 / ACCOUNTS。**
- 除状态码外还核对数据范围：`me` 身份解析（主岗 + 兼岗全集）、dashboard 项目可见范围、team 成员可见范围（成员按各岗位范围 + 部门组算部门）、新建项目落到的部门。
- 岗位增删：`POST /api/member/role`、`DELETE /api/member/role/{id}` 只有 admin 200、其余（含总经理）403；只动 pc_am 的「客户经理·河南一部」一条，SQL 预置 / 清理（连同审计）。
  `POST /api/member/assign` 带 roleId → configure 岗位 400 `role-moved`；`GET /api/settings/health` 看 configure。
- 写接口只做可回滚的事（自建 `permcheck-*` 项目 / 任务、`2020-W10` 周报，结束硬删；软删 / 推进阶段 / 改任务每次后用 SQL 复原；
  `/api/settings` 保存与 reset 前后快照并写回 `org_config`）。
- `KNOWN` 里的已知问题按「应该怎样」写期望，main 上显示为「已知不符」，不影响退出码；新发现的不符退出码 1。
- 「期望 403、实际 400 dept-required」（总监 / 主管编辑辖外项目先撞上部门校验）记为符合，单独列出。
- 1.32.1 应交口径：写周报四个用例按 `mustReport`（只有客户经理 / 业务主管，含兼岗与无记录成员）期望，其余岗位 403 `no-report-duty`；
  另核对 `me.mustReport`、dashboard `team.total/pending` 只算应交、`/api/team` 的 `rows`（应交 + 本周交过的）与 `due` / `total` / `submitted`。
- 1.32.2 已交口径：`/api/team` 的 `submitted` 只认 `submitted_at>0`，草稿行显示核对（作废 →「未提交」且不给内容）、另跑上周一轮；
  `dashboard.submitGaps.gap = team.total − team.submitted`；全辖视角 `weekStats.invest` = 本周已提交周报投放之和。
- 1.32.3 兼岗显示层与切周：每个账号核对 `me.scopeAll / me.area`（各岗位范围并集）与 `dashboard.target.depts`（目标达成率覆盖的三级部门，
  并集、每部一次，镜像 `TARGETS` = 种子 `org_config.targets`）；侧栏 `/overview` 里 `mrf-nav-role is-multi` 行数 = 兼岗岗位数（单岗位 0）；
  `/api/team` 的 `nav`（prev / next / current / isCurrent，本周 next 为空）；同一份周报各视角标签一致（以 gm 为准，本周 / 上周 / 2019-W01 各一轮），
  截止后已提交 =「已提交」+ `closed`；`/api/team?weekKey=<下周>` → 400 `future-week`、非法周次 → 400 `bad-week`（无团队权仍 403）。
- 1.32.4 口径：dashboard `portfolio`（在管 = 起租 + 租后、推进中 = 立项…签约、已结束不计；`byStage` 合计 = 三项合计）；
  `/api/team` 的 `weekStats.invest` = 已交行投放之和，且本周与 dashboard `weekStats.invest` 相等（同一函数、同一成员口径）。
- 明细 JSON：`~/ncr-staging/permcheck-last.json`。

## 全新安装验证（1.32.3 做过一次，临时实例已删）

需要验证「全新安装」时不要动 `~/ncr-staging`，另起一个临时实例（compose 项目名 `ncr-fresh`、端口 18089、目录 `~/ncr-fresh`，
同样的 nextcloud:35-apache + mariadb:10.11 镜像，worktree 的 `reports/` 只读挂到 `custom_apps/reports`），
`occ app:enable reports` 后核对表 / 迁移 / 接口，最后 `docker compose -p ncr-fresh … down -v` 并删目录。结论见 HANDOFF §18。

## 截图 `staging-shots-v131.sh`

- 视角：gm / am(`am`) / director(`dir_hb`) / supervisor(`sup_hb1`)；页面：overview 概览、report 周报、projects 项目、
  project 项目详情（各视角取一个看得见的种子项目）、team 组织、settings 设置；宽度 1440 与 390（移动：触屏 + 2x）。
- 文件名 `<视角>-<页面>-<宽度>.png`，`manifest.json` 记最终 URL / HTTP 码 / 是否落在登录页 / 页面里有无「加载失败」/ JS 报错；有异常退出码 1。
- 非配置岗位访问 settings 会被 303 回概览，截到的就是概览（属预期，manifest 的 `final` 可见）。
- 浏览器镜像 `ncr-staging/playwright:1.49.0`（首次由 `staging-shot.sh` 从 `mcr.microsoft.com/playwright/python:v1.49.0-jammy` 派生）。
- 密码只经环境变量传进容器，不进命令行参数。

## 截图 `staging-shots-ui.sh`（1.33 视觉打磨起）

```bash
# 默认：gm / dir_hb / sup_hb1 / am / cm / admin × overview report projects project team settings members × 1440 390
flock ~/ncr-staging/.lock -c "bash $WT/scripts/staging-up.sh $WT/reports && bash $WT/scripts/staging-seed.sh && SHOT_DIR=ui-xxx bash $WT/scripts/staging-shots-ui.sh"
SHOT_USERS="gm am" SHOT_WIDTHS="1920 1280" SHOT_DIR=ui-xxx bash $WT/scripts/staging-shots-ui.sh        # 只截部分视角 / 宽度
SHOT_SCHEME=dark SHOT_PAGES="overview report project" SHOT_DIR=ui-dark bash $WT/scripts/staging-shots-ui.sh   # 深色模式
```

- 视角：gm 总经理 / dir_hb 区域总监 / sup_hb1 业务主管 / am 客户经理 / cm 信审经理（排除组，只截无权限页）/ admin 系统管理员 / dual_sa 兼岗（需显式写进 `SHOT_USERS`）。
- 页面：overview / report / projects / project（每视角一个看得见的种子项目）/ team / settings / members（`settings?tab=members`，仅 gm、admin）。
- 文件名 `<视角>-<页面>-<宽度>[-dark].png` + 同名 `.txt`（页面文字，便于 grep「加载失败」或核对文案）；
  `manifest.json` 每行带 `overflow`（越出视口右边的元素数）与 `clipped`（被省略号截断的文字数）及样例。
- 登录页 / 加载失败 / JS 报错记为异常，退出码 1；溢出 / 截断只记录不判失败——**仍要逐张 read_file 看图**，
  自动检测抓不到「难看换行」（如 1.33 收尾时的「11/30 -」「12/06」）和越出卡片但没越出视口的标签。
- 390 宽是 2x 设备像素（图宽 780），长页 8000px 以上，看图时切段拼排更省事。
- 密码只经环境变量传进容器，不进命令行参数。

## 与生产的已知差异

| 项 | 生产 | staging |
|---|---|---|
| opcache | `validate_timestamps=Off`（改 PHP 要重启） | `On`、`revalidate_freq=0` |
| 进程用户 | www-data | 宿主 uid 1000（fnOS 仓库目录靠 ACL 授权，www-data 读不到 bind mount） |
| 应用目录 | 可写的真实目录 | 只读 bind mount |
| 访问 | `https` + `overwriteprotocol=https`（截图要 CDP 注入认证头，见 §7.8） | 纯 http，登录表单即可 |
| 后台任务 | `cron` | AJAX，无 cron（周五催报需要时 `occ background-job:list` + `background-job:execute <id> --force-execute`） |
| 安全 | 正常 | 关闭了暴力破解保护与限流（种子 / 巡检 / 截图频繁登录） |
| 外观 | theming：msflcloud、纯色背景 `#2d73be`、禁用户主题；另有 logo/slogan | 前三项对齐；无 logo/slogan；禁用了 firstrunwizard 等弹窗 |
| 组织配置 | `creditDept=信审团队`，树多出湖北四/五部、河南三/四部、湖南三/四部 | `creditDept=信审经理`，出厂默认 9 部 |
| 数据 | 1 项目 / 0 周报 / 52 用户 | 上表 24 个账号、15 项目、16 周报 |
| 缓存 | APCu + Redis | 仅 APCu，文件锁走数据库 |

## 导入命令与 verify（1.32）

```bash
# 1.32.1 升级时自动导入（岗位表为空才导入）的验证：清空 → 回设版本 → upgrade，`Repair info:` 行就是导入明细
docker exec ncr-staging-db-1 … "DELETE FROM oc_msfl_roles"            # 用 staging_lib.sql，密码只走环境变量
docker exec ncr-staging-app-1 php occ config:app:set reports installed_version --value=1.32.0
docker exec ncr-staging-app-1 php occ upgrade -v                       # 表被自动填上；之后跑 staging-seed.sh 恢复种子岗位
docker exec ncr-staging-app-1 php occ reports:roles:import --dry-run   # uid → 岗位(范围) 对照，不写表
docker exec ncr-staging-app-1 php occ reports:roles:import             # 写表；种子下只会新增 imp_sup 一条，其余「已有」
# verify.sh 默认连生产（只读）；对本机 staging 核对用：
NAS_SSH=local REMOTE=$WT/reports DOCKER=docker APP_CONTAINER=ncr-staging-app-1 OCC_USER= bash $WT/scripts/verify.sh
```
