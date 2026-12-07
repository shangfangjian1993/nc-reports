# 数据库 Schema 文档

汇报应用的数据库表全部由 Doctrine DBAL Migration 管理，位于 `reports/lib/Migration/`。表名前缀为 `msflreport_`（岗位分配表为 `msfl_roles`）。

当前迁移版本：`Version13502Date20261206150000`（最新），共 9 个迁移步骤。

---

## 1. 表概览

| 表 | 说明 | 迁移版本 |
|----|------|----------|
| `msflreport_reports` | 周报主表 | Version1000 |
| `msflreport_projects` | 项目台账 | Version1000 |
| `msflreport_tasks` | 项目任务 | Version1000 |
| `msflreport_audit` | 操作审计日志 | Version11400 |
| `msflreport_stage_log` | 项目阶段推进留痕 | Version11900 |
| `msfl_roles` | 岗位分配（兼岗支持） | Version13200 |

> 表名前缀由 Nextcloud 安装时的数据库前缀决定，此处以 `msflreport_` 为例（迁移代码中硬编码，未走 Nextcloud 默认 `oc_` 前缀）。

---

## 2. 表结构详情

### 2.1 msflreport_reports（周报）

| 字段 | 类型 | 约束 | 默认 | 说明 |
|------|------|------|------|------|
| id | BIGINT UNSIGNED | PK, autoincrement, notnull | — | 周报 ID |
| user_id | STRING(64) | notnull | — | 填报人 UID |
| week_key | STRING(10) | notnull | — | 周次，格式 `YYYY-WNN` |
| done_text | TEXT | nullable | — | 本周完成 |
| plan_text | TEXT | nullable | — | 下周计划 |
| risk_text | TEXT | nullable | — | 风险事项 |
| need_text | TEXT | nullable | — | 需求事项 |
| mood | STRING(16) | notnull | `正常` | 心情：顺利/正常/有风险/受阻 |
| invest_amount | BIGINT UNSIGNED | notnull, default 0 | 0 | 本周投放（万元） |
| lease_count | INTEGER | notnull, default 0 | 0 | 起租数量 |
| approve_count | INTEGER | notnull, default 0 | 0 | 审批数量 |
| visit_count | INTEGER | notnull, default 0 | 0 | 拜访数量 |
| visit_text | TEXT | nullable | — | 拜访详情 |
| lease_text | TEXT | nullable | — | 起租详情 |
| next_lease_count | INTEGER | notnull, default 0 | 0 | 下周起租数量 |
| next_lease_amount | INTEGER | notnull, default 0 | 0 | 下周起租金额 |
| next_lease_text | TEXT | nullable | — | 下周起租详情 |
| created_at | BIGINT(20) | notnull, default 0 | 0 | 创建时间戳 |
| updated_at | BIGINT(20) | notnull, default 0 | 0 | 更新时间戳 |
| submitted_at | BIGINT(20) | nullable | — | 提交时间戳 |
| lock_state | SMALLINT | notnull | — | 锁定状态 |

**索引**：
- 主键：`id`
- 唯一索引：`(user_id, week_key)` → `msflrep_user_week`（同一用户同一周只能有一条周报）
- 普通索引：`(week_key)` → `msflrep_week`

---

### 2.2 msflreport_projects（项目台账）

| 字段 | 类型 | 约束 | 默认 | 说明 |
|------|------|------|------|------|
| id | BIGINT UNSIGNED | PK, autoincrement, notnull | — | 项目 ID |
| name | STRING(190) | notnull | — | 项目名称 |
| description | TEXT | nullable | — | 项目描述 |
| owner_id | STRING(64) | notnull | — | 项目所有人 UID |
| status | STRING(20) | notnull, default `active` | `active` | 状态：planning/active/paused/done |
| start_date | DATE | nullable | — | 开始日期 |
| due_date | DATE | nullable | — | 到期日期 |
| created_at | BIGINT(20) | notnull, default 0 | 0 | 创建时间戳 |
| updated_at | BIGINT(20) | notnull, default 0 | 0 | 更新时间戳 |
| client_name | STRING(190) | nullable | — | 客户名称 |
| biz_type | STRING(20) | notnull, default `direct` | `direct` | 业务类型：direct/saleback/operating/sublease |
| asset_desc | STRING(190) | nullable | — | 资产描述 |
| amount | BIGINT UNSIGNED | notnull, default 0 | 0 | 金额（元） |
| term_months | INTEGER | notnull, default 0 | 0 | 期限（月） |
| rate | DECIMAL(5,2) | notnull, default 0 | 0 | 利率（%） |
| stage | STRING(20) | notnull, default `reserve` | `reserve` | 阶段：reserve/initiate/dd/risk/approve/sign/fund/post |
| next_action | STRING(190) | nullable | — | 下一步行动 |
| next_date | DATE | nullable | — | 下一步日期 |
| dept_id | STRING | nullable | — | 部门 ID |
| review_status | STRING | nullable | — | 审核状态 |
| review_note | TEXT | nullable | — | 审核备注 |
| reviewer_id | STRING(64) | nullable | — | 审核人 UID |
| reviewed_at | INTEGER | nullable | — | 审核时间戳 |
| deleted_at | BIGINT UNSIGNED | nullable | — | 软删除时间戳 |
| deleted_by | STRING(64) | nullable | — | 删除人 UID |

**索引**：
- 主键：`id`
- 普通索引：`(status)` → `msflproj_status`

---

### 2.3 msflreport_tasks（项目任务）

| 字段 | 类型 | 约束 | 默认 | 说明 |
|------|------|------|------|------|
| id | BIGINT UNSIGNED | PK, autoincrement, notnull | — | 任务 ID |
| project_id | BIGINT UNSIGNED | notnull | — | 所属项目 ID |
| title | STRING(190) | notnull | — | 任务标题 |
| description | TEXT | nullable | — | 任务描述 |
| assignee_id | STRING(64) | nullable | — | 指派人 UID |
| status | STRING(20) | notnull, default `todo` | `todo` | 状态：todo/doing/done |
| priority | SMALLINT | notnull, default 0 | 0 | 优先级：0/1/2 |
| due_date | DATE | nullable | — | 截止日期 |
| created_at | BIGINT(20) | notnull, default 0 | 0 | 创建时间戳 |
| updated_at | BIGINT(20) | notnull, default 0 | 0 | 更新时间戳 |

**索引**：
- 主键：`id`
- 普通索引：`(project_id)` → `msfltask_project`
- 普通索引：`(assignee_id, status)` → `msfltask_assignee`

---

### 2.4 msflreport_audit（操作审计日志）

| 字段 | 类型 | 约束 | 默认 | 说明 |
|------|------|------|------|------|
| id | BIGINT UNSIGNED | PK, autoincrement, notnull | — | 审计 ID |
| entity | STRING(32) | notnull | — | 实体类型：project/report/task/role |
| entity_id | BIGINT(20) | notnull, default 0 | 0 | 实体 ID |
| action | STRING(32) | notnull | — | 操作类型：create/update/delete/restore/stage/submit/save/unlock/lock |
| actor_id | STRING(64) | nullable, default `` | — | 操作人 UID |
| actor_name | STRING(64) | nullable, default `` | — | 操作人姓名 |
| detail | TEXT | nullable | — | 操作详情 |
| created_at | BIGINT(20) | notnull, default 0 | 0 | 操作时间戳 |

**索引**：
- 主键：`id`

---

### 2.5 msflreport_stage_log（阶段推进留痕）

| 字段 | 类型 | 约束 | 默认 | 说明 |
|------|------|------|------|------|
| id | BIGINT UNSIGNED | PK, autoincrement, notnull | — | 日志 ID |
| project_id | BIGINT UNSIGNED | notnull | — | 项目 ID |
| from_stage | STRING(20) | nullable, default `` | — | 原阶段 |
| to_stage | STRING(20) | notnull, default `` | — | 目标阶段 |
| note | TEXT | nullable | — | 阶段变更原因 |
| actor_id | STRING(64) | nullable, default `` | — | 操作人 UID |
| actor_name | STRING(64) | nullable, default `` | — | 操作人姓名 |
| created_at | BIGINT(20) | notnull, default 0 | 0 | 操作时间戳 |

**索引**：
- 主键：`id`

---

### 2.6 msfl_roles（岗位分配）

> 表名前缀为 `msfl_`（非 `msflreport_`），历史遗留。

| 字段 | 类型 | 约束 | 默认 | 说明 |
|------|------|------|------|------|
| id | BIGINT UNSIGNED | PK, autoincrement, notnull | — | 岗位记录 ID |
| uid | STRING(64) | notnull, default `` | — | 用户 UID |
| role_id | STRING(32) | notnull, default `` | — | 岗位 ID（sysadmin/gm/director/supervisor/am/ops/channel 等） |
| dept | STRING(64) | nullable, default `` | — | 管辖部门（省 id / 三级部门 id / 空串 = 全辖） |
| created_by | STRING(64) | nullable, default `` | — | 创建人 UID |
| created_at | BIGINT(20) | notnull, default 0 | 0 | 创建时间戳 |

**索引**：
- 主键：`id`
- 唯一约束：`(uid, role_id, dept)`（应用层强制，防止重复插入）

---

## 3. 实体与表映射

| Entity 类 | 表 | 文件 |
|-----------|-----|------|
| `OCA\MsflReport\Db\Report` | `msflreport_reports` | `reports/lib/Db/Report.php` |
| `OCA\MsflReport\Db\Project` | `msflreport_projects` | `reports/lib/Db/Project.php` |
| `OCA\MsflReport\Db\Task` | `msflreport_tasks` | `reports/lib/Db/Task.php` |
| `OCA\MsflReport\Db\Audit` | `msflreport_audit` | `reports/lib/Db/Audit.php` |
| `OCA\MsflReport\Db\StageLog` | `msflreport_stage_log` | `reports/lib/Db/StageLog.php` |
| `OCA\MsflReport\Db\RoleAssignment` | `msfl_roles` | `reports/lib/Db/RoleAssignment.php` |

---

## 4. 迁移版本历史

| 版本 | 日期 | 变更内容 |
|------|------|----------|
| `Version1000Date20261128000000` | 2026-11-28 | 创建 reports/projects/tasks 三张基础表 |
| `Version1100Date20261128020000` | 2026-11-28 | projects 增加投放/审批/客户/业务类型等字段 |
| `Version11000Date20261129010000` | 2026-11-29 | reports 增加下周起租相关字段 |
| `Version11400Date20261130160000` | 2026-11-30 | 创建 audit 表；projects/reports 增加软删除/提交/锁定字段 |
| `Version11900Date20261201010000` | 2026-12-01 | 创建 stage_log 阶段推进留痕表 |
| `Version13200Date20261202100000` | 2026-12-02 | 创建 roles 岗位分配表 |
| `Version13502Date20261206150000` | 2026-12-06 | reports 增加 deleted_at 字段 |

---

## 5. 设计约定

| 约定 | 说明 |
|------|------|
| 时间戳 | 所有 `*_at` 字段均为 Unix 时间戳（秒），类型 `BIGINT(20)` |
| 日期 | `start_date`/`due_date`/`next_date` 为 `DATE` 类型（`Y-m-d`） |
| 周次 | `week_key` 格式 `YYYY-WNN`（如 `2026-W49`），时区 `Asia/Shanghai` |
| 软删除 | 项目通过 `deleted_at` > 0 标记为已删除，支持恢复；周报通过 `lock_state` 与状态字段管控 |
| 金额 | `amount`/`invest_amount` 等为整数（元），`rate` 为 DECIMAL(5,2)（百分比） |
| 枚举字段 | mood/status/stage/biz_type 等在应用层枚举，数据库仅存 STRING |

---

## 6. 常用查询示例

```sql
-- 某用户某周的周报
SELECT * FROM msflreport_reports
WHERE user_id = 'am_zhangsan' AND week_key = '2026-W49';

-- 某项目的所有任务
SELECT * FROM msflreport_tasks
WHERE project_id = 123 ORDER BY created_at;

-- 某项目的审计日志（最近 50 条）
SELECT * FROM msflreport_audit
WHERE entity = 'project' AND entity_id = 123
ORDER BY created_at DESC LIMIT 50;

-- 软删除的项目
SELECT * FROM msflreport_projects
WHERE deleted_at > 0;

-- 用户的岗位分配（含兼岗）
SELECT * FROM msfl_roles WHERE uid = 'am_zhangsan';
```

---

## 7. 修改 Schema

如需修改数据库表结构：

1. 在 `reports/lib/Migration/` 新建 `VersionXXXXDateYYYYMMDDHHMMSS.php`，继承 `OCP\Migration\SimpleMigrationStep`。
2. 在 `changeSchema()` 中使用 `$schema->createTable()` / `$table->addColumn()` 等方法。
3. 版本号必须单调递增，格式为 `Version<版本号>Date<YYYYMMDDHHMMSS>`。
4. 部署时 Nextcloud 会自动检测并执行未应用的迁移。
