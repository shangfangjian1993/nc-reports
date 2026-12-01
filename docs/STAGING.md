# Staging：fnOS 上的 Nextcloud 测试台（1.31 线）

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
```

| 脚本 | 作用 |
|---|---|
| `staging-up.sh [--reset-app\|--keep-data] [APP_DIR]` | 启动 / 改挂 + 迁移，幂等。**调用约定**：`staging-up.sh <worktree>/reports`（`sanity.sh` 等依赖）；不带参数挂本 worktree 的 `reports/` |
| `staging-seed.sh` | 组织配置 + 群组 + 账号 + 项目 / 阶段时间线 / 任务 / 周报，幂等（二次运行只校正，项目不变就不调接口） |
| `permcheck.sh` | 按岗位逐接口打 `routes.php` 的全部 31 条路由，对比期望表，输出符合 / 不符 |
| `staging-shot.sh <user> <path> <out.png> [width]` | 单张截图 |
| `staging-shots-v131.sh` | 4 视角 × 6 页 × 1440/390 共 48 张 + `manifest.json` |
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

`admin` 用 `NC_ADMIN_PASSWORD`；其余全部用 `NC_TEST_PASSWORD`（新增账号也用它）。

| uid | 显示名 | 群组 | 推导出的岗位 · 部门 | 用途 |
|---|---|---|---|---|
| `admin` | admin | admin | sysadmin · 全辖 | 只配置不参与业务 |
| `gm` | 张总 | staff, 总经理 | gm · 全辖 | 截图视角 gm |
| `gma` | 李助理 | staff, 总经理助理 | gm_assist · 全辖 | |
| `ops` | 王运营 | staff, 运营经理 | ops · 全辖 | |
| `chn` | 赵渠道 | staff, 渠道经理 | channel · 全辖 | |
| `dir_hb` | 钱总监 | staff, 区域总监-湖北业务部 | director · 湖北 | 组合组；截图视角 director |
| `dir_hn` | 孙总监 | staff, 区域总监, 河南业务部 | director · 河南 | 纯岗位组 + 省组 |
| `sup_hb1` | 周主管 | staff, 业务主管-湖北一部, 湖北一部 | supervisor · 湖北一部 | 截图视角 supervisor |
| `sup_hb3` | 吕主管 | staff, 业务主管-湖北三部 | supervisor · 湖北三部 | 只有组合组（同生产 zhouchenglin） |
| `sup_jx1` | 郑主管 | staff, 业务主管, 江西一部 | supervisor · 江西一部 | 纯岗位组 + 部门组 |
| `sup_dual` | 吴主管 | staff, 业务主管-湖北二部, 业务主管-湖北三部 | supervisor · 二部或三部之一 | 边界：同 rank 只取组顺序里第一个，1.31 不支持身兼两部 |
| `am` | 冯经理 | staff, 客户经理-湖北一部, 湖北一部 | am · 湖北一部 | 主力；截图视角 am |
| `am_hb2` | 陈经理 | staff, 客户经理, 湖北二部 | am · 湖北二部 | |
| `am_hn1` | 褚经理 | staff, 客户经理-河南一部, 河南一部 | am · 河南一部 | 上周周报被封存 |
| `am_hun1` | 卫经理 | staff, 客户经理, 湖南一部 | am · 湖南一部 | 上周周报被退回 |
| `am_cross` | 杨经理 | staff, 客户经理-河南二部, 湖北二部 | am · **河南二部** | 跨部门：组合组的部门优先于部门组 |
| `am_nodept` | 蒋经理 | staff, 客户经理, managers | am · 未分配 | 未归部门；在旧 `managers` 组验证不提权 |
| `pc_am` | 巡检客户经理 | staff, 客户经理, 湖北一部 | am · 湖北一部 | permcheck 专用 |
| `cm` | 韩信审经理 | staff, 信审经理 | 排除 | 打不开应用 |
| `cl` | 沈信审主管 | staff, 信审经理, 信审主管 | 排除 | 另在旧线遗留组「信审主管」 |
| `outsider` | 局外人 | （无） | none | 不在成员池 |

种子账号的「应用相关组」会被 `staging-seed.sh` 校正回上表（其他组不动）；手工调过归属后重跑 seed 即复位。

种子业务数据（全部走应用 API，带 OCS-APIRequest + requesttoken）：15 个项目（8 个阶段全覆盖，9 个三级部门 + 1 个无部门；
新建时逐阶段推进，留下阶段时间线）、13 个任务（含「指派给 am、但 am 改不了该项目」的样本）、上周与本周 16 份周报
（明细行第 4 列带项目 id，项目详情能看到「被写进周报」）、一份封存 / 一份退回。周次按运行当天（Asia/Shanghai）计算；
周报只补缺不覆盖（过了周五 17:00 本人改不了）。

## 权限巡检 `permcheck.sh`

- 14 个账号列：`admin gm gma ops chn dirHB dirHN sup1 sup3 am amX am0 cm out`；对 routes.php 的 7 个页面 + 24 个接口逐格打。
- 期望表 = 脚本内 `CATALOG`（镜像 `Role::CATALOG`）+ Policy 镜像函数（`can_view / can_edit / can_delete / can_save_dept / can_see_member`），
  按控制器判定顺序（isStaff → 参数校验 → Policy）组合。**改 Role.php / Policy.php 时同步改脚本里的镜像。**
- 除状态码外还核对数据范围：`me` 身份解析、dashboard 项目可见范围、team 成员可见范围、新建项目落到的部门。
- 写接口只做可回滚的事（自建 `permcheck-*` 项目 / 任务、`2020-W10` 周报，结束硬删；软删 / 推进阶段 / 改任务每次后用 SQL 复原；
  `/api/settings` 保存与 reset 前后快照并写回 `org_config`）。
- `KNOWN` 里的已知问题按「应该怎样」写期望，main 上显示为「已知不符」，不影响退出码；新发现的不符退出码 1。
- 「期望 403、实际 400 dept-required」（总监 / 主管编辑辖外项目先撞上部门校验）记为符合，单独列出。
- 明细 JSON：`~/ncr-staging/permcheck-last.json`。

## 截图 `staging-shots-v131.sh`

- 视角：gm / am(`am`) / director(`dir_hb`) / supervisor(`sup_hb1`)；页面：overview 概览、report 周报、projects 项目、
  project 项目详情（各视角取一个看得见的种子项目）、team 组织、settings 设置；宽度 1440 与 390（移动：触屏 + 2x）。
- 文件名 `<视角>-<页面>-<宽度>.png`，`manifest.json` 记最终 URL / HTTP 码 / 是否落在登录页 / 页面里有无「加载失败」/ JS 报错；有异常退出码 1。
- 非配置岗位访问 settings 会被 303 回概览，截到的就是概览（属预期，manifest 的 `final` 可见）。
- 浏览器镜像 `ncr-staging/playwright:1.49.0`（首次由 `staging-shot.sh` 从 `mcr.microsoft.com/playwright/python:v1.49.0-jammy` 派生）。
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
| 数据 | 1 项目 / 0 周报 / 52 用户 | 上表 21 个账号、15 项目、16 周报 |
| 缓存 | APCu + Redis | 仅 APCu，文件锁走数据库 |
