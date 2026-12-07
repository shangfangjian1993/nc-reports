# 后端架构文档

汇报应用的后端基于 Nextcloud App Framework，采用分层架构：Controller（接口层） → Service（业务逻辑层） → Db/Mapper（数据访问层），辅以 Policy（权限判定）与各类专用 Service（限流、二次认证、锁、设置等）。

---

## 1. 分层概览

```
┌─────────────────────────────────────┐
│   Nextcloud HTTP 请求入口              │
└──────────────┬───────────────────────┘
               ▼
┌─────────────────────────────────────┐
│   Route (appinfo/routes.php)         │
│   /api/v1/* → Controller 方法          │
└──────────────┬───────────────────────┘
               ▼
┌─────────────────────────────────────┐
│   Controller 层（7 个 ApiController）  │
│   - 接收请求、校验参数、调用 Service   │
│   - 返回 JSONResponse                │
│   - 所有业务方法标注 #[NoAdminRequired] │
└──────────────┬───────────────────────┘
               ▼
┌─────────────────────────────────────┐
│   Service 层（业务逻辑）               │
│   - Policy：权限判定                  │
│   - Role/RoleStore：岗位目录与缓存     │
│   - Settings：组织配置                │
│   - ReportLock：周报并发锁             │
│   - RateLimiter：接口限流              │
│   - Reauth：二次认证                   │
│   - ReportDuty/Membership/Org/Target/Portfolio/Week/DataMasker │
└──────────────┬───────────────────────┘
               ▼
┌─────────────────────────────────────┐
│   Db 层（Entity + Mapper）             │
│   - Entity：数据模型（Report/Project/Task/...）│
│   - Mapper：SQL 查询与 CRUD            │
└─────────────────────────────────────┘
               ▼
┌─────────────────────────────────────┐
│   Nextcloud 数据库（OCP\\IDBConnection） │
└─────────────────────────────────────┘
```

---

## 2. Controller 层

### 2.1 BaseApiController

所有业务控制器的公共基类，位于 `reports/lib/Controller/BaseApiController.php`，提供：

| 方法 | 说明 |
|------|------|
| `uid(): string` | 当前登录用户 UID |
| `isAdmin(): bool` | 是否系统管理员 |
| `isStaff(): bool` | 是否可进入应用（成员池且不在信审排除组） |
| `me(): array` | 当前用户岗位上下文（单请求缓存） |
| `denied(): JSONResponse` | 返回 403 权限不足 |
| `audit(...)` | 记录操作审计日志 |
| `rateLimit(...)` | 接口限流 |

### 2.2 业务控制器列表

| 控制器 | 文件 | 主要职责 | 路由前缀 |
|--------|------|----------|----------|
| `ReportApiController` | `lib/Controller/ReportApiController.php` | 周报增删改查、提交、退回、锁定、回收站、我的周报、团队周报 | `/api/v1/report*` |
| `ProjectApiController` | `lib/Controller/ProjectApiController.php` | 项目 CRUD、回收站、阶段推进、审计、被提及 | `/api/v1/project*` |
| `TaskApiController` | `lib/Controller/TaskApiController.php` | 任务 CRUD、状态流转 | `/api/v1/task*` |
| `SettingsController` | `lib/Controller/SettingsController.php` | 组织配置、Sentry DSN、健康检查、二次认证、人员归属、岗位 | `/api/v1/settings*`, `/api/v1/member*`, `/api/v1/health`, `/api/v1/ready`, `/api/v1/reauth` |
| `OrgApiController` | `lib/Controller/OrgApiController.php` | 组织架构图、成员列表 | `/api/v1/org`, `/api/v1/members` |
| `PageController` | `lib/Controller/PageController.php` | 前端页面渲染（首页/概览/周报/项目/团队/设置） | `/`, `/overview`, `/report`, ... |

### 2.3 权限约定

- 所有业务方法均标注 `#[NoAdminRequired]`，表示**不要求系统管理员**即可访问（真正的权限由 `Policy` 判定）。
- 静态自检脚本 `scripts/sanity.sh` 会校验每个业务方法是否都带 `#[NoAdminRequired]`。

---

## 3. Service 层

### 3.1 Policy（权限判定）

位于 `reports/lib/Service/Policy.php`，是权限判定的单一入口。不直接处理 HTTP，仅基于角色上下文与资源返回布尔值。

| 方法 | 说明 |
|------|------|
| `canViewProject($me, $project)` | 是否可看项目 |
| `canEditProject($me, $project)` | 是否可编辑项目 |
| `canDeleteProject($me, $project)` | 是否可删除项目 |
| `canCreateProject($me)` | 是否可新建项目 |
| `canManageReports($me)` | 是否可管理报告（回收站等） |
| `canBeAssigned($ctx, $project)` | 是否可被指派为任务负责人 |
| `canConfigure($me)` | 是否可配置组织 |
| `canViewProject(...)` | 视项目可见性 |

### 3.2 Role / RoleStore（岗位目录）

岗位目录位于 `reports/lib/Service/Role.php`，预置岗位：

| 岗位 ID | 名称 | Level | Scope | 填报义务 | 可配置 | 说明 |
|---------|------|-------|-------|----------|--------|------|
| `sysadmin` | 系统管理员 | 1 | root | 否 | 是 | 维护组织、岗位与人员配置 |
| `gm` | 总经理 | 1 | root | 否 | 是 | 全辖经营、审批与人事 |
| `gm_assist` | 总经理助理 | 1 | root | 否 | 是 | 协助总经理督办 |
| `ops` | 运营经理 | 1 | root | 否 | 否 | 中后台运营 |
| `channel` | 渠道经理 | 1 | root | 否 | 否 | 渠道与同业合作 |
| `director` | 区域总监 | 2 | dept2 | 否 | 否 | 本省经营指标 |
| `supervisor` | 业务主管 | 3 | dept3 | 是 | 否 | 本部门项目推进与周报把关 |
| `am` | 客户经理 | 3 | self | 是 | 否 | 自营客户拓展与周报 |

- `Scope`：`root`（全辖）、`dept2`（二级部门/省份）、`dept3`（三级部门）、`self`（仅本人）。
- `reports: true` 表示该岗位有周报填报义务。
- `RoleStore`（`reports/lib/Service/RoleStore.php`）提供岗位记录的持久化与单请求缓存。

### 3.3 Settings（组织配置）

位于 `reports/lib/Service/Settings.php`，将组织配置（根部门、信审组、成员池等）存储在 Nextcloud `appconfig` 中，键：

| 键 | 说明 |
|----|------|
| `org_config` | 组织配置 JSON（根部门、信审部门、成员池群组、部门树） |
| `org_config_at` | 配置修改时间戳（乐观锁） |
| `org_config_prev` | 上一版本配置 |
| `sentry_dsn` | Sentry 错误追踪 DSN |

配置修改采用乐观锁：读取时记录 `org_config_at`，保存时校验未被他人修改。

### 3.4 ReportLock（周报并发锁）

位于 `reports/lib/Service/ReportLock.php`，实现周报的乐观锁：保存/提交时校验 `updatedAt`，防止并发覆盖。

### 3.5 RateLimiter（接口限流）

位于 `reports/lib/Service/RateLimiter.php`，基于 Redis 有序集合的滑动窗口限流：

- 周报保存：30 次/分钟/用户 + 200 次/分钟/客户端 IP
- Redis 不可用时不阻断业务（降级通过）

### 3.6 Reauth（二次认证）

位于 `reports/lib/Service/Reauth.php`，敏感操作前验证密码：

- 会话中记录最近验证时间（窗口期，默认 5 分钟）
- 改配置、调岗位、改人员归属前需重新确认密码
- 验证通过后在会话中标记，窗口期内免重复验证

### 3.7 其他 Service

| Service | 职责 |
|---------|------|
| `ReportDuty` | 周报义务判定（哪些岗位需要填报） |
| `Membership` | 人员归属（部门、群组） |
| `Org` | 组织树构建与部门归属 |
| `Target` | 目标/指标计算 |
| `Portfolio` | 项目组合视图 |
| `Week` | 周次工具（`YYYY-WNN`，Asia/Shanghai 时区） |
| `DataMasker` | 审计日志脱敏 |

---

## 4. Db 层

### 4.1 Entity（数据模型）

所有实体继承 `OCP\AppFramework\Db\Entity`，位于 `reports/lib/Db/`：

| 实体 | 表 | 主要字段 |
|------|----|----------|
| `Report` | `*reports` | userId, weekKey, mood, investAmount, leaseCount, approveCount, visitCount, visitText, leaseText, doneText, planText, riskText, needText, status, lockState, createdAt, updatedAt, submittedAt |
| `Project` | `*projects` | name, description, status, startDate, dueDate, clientName, bizType, amount, termMonths, rate, stage, deptId, ownerId, deletedAt, deletedBy |
| `Task` | `*tasks` | projectId, title, description, assigneeId, status, priority, dueDate, createdAt, updatedAt |
| `Audit` | `*audit` | entity, entityId, action, actorId, actorName, detail, createdAt |
| `StageLog` | `*stage_logs` | projectId, fromStage, toStage, note, actorId, actorName, createdAt |
| `RoleAssignment` | `*role_assignments` | uid, roleId, dept, createdBy, createdAt |

> 表名前缀由 Nextcloud 数据库表前缀决定（通常是 `oc_` 或自定义）。

### 4.2 Mapper（数据访问）

每个 Entity 对应一个 Mapper，负责 SQL 构建与 CRUD，继承 `OCP\AppFramework\Db\Mapper`。常用方法：

| Mapper | 主要方法 |
|--------|----------|
| `ReportMapper` | findByUserAndWeek, findByWeek, findByUser, findRecentByUsers, softDelete, restore, hardDelete, findDeleted |
| `ProjectMapper` | findById, insert, update, findDeleted, findByProject（通过 TaskMapper 关联） |
| `TaskMapper` | findById, insert, update, delete, findByProject |
| `AuditMapper` | findByEntity（留痕查询） |
| `StageLogMapper` | 阶段推进留痕写入 |
| `RoleAssignmentMapper` | findAllRows, findOne, insert, delete（带唯一键 uid+roleId+dept 校验） |

---

## 5. 请求处理流程

以 `POST /api/v1/report`（保存/提交周报）为例：

```
1. 路由匹配 → ReportApiController::saveReport()
2. 参数校验（$this->validate()）：weekKey 必填且符合 ^\d{4}-W\d{2}$，各字段类型/范围
3. 限流：rl:report:save:{uid} (30/分/用户) + rl:global:{ip} (200/分/IP)
4. isStaff() 判定 → 否则 403
5. Role::mustReport($me) → 否则 403（非报告义务岗位不可填报）
6. weekKey > 本周 → 400 future-week
7. ReportLock 乐观锁校验（updatedAt）
8. 写入数据库（ReportMapper insert/update）
9. 写入 Audit 留痕
10. 返回 200 { ok, report, lock, updatedAt }
```

---

## 6. 审计留痕

所有业务变更（项目 CRUD、阶段推进、周报提交/锁定、角色变更等）均写入 `audit` 表，通过 `BaseApiController::audit()` 记录，字段包括：entity、entityId、action、actorId、actorName、detail、createdAt。审计日志输出通过 `DataMasker` 脱敏后返回给前端。

---

## 7. 约定与规范

| 约定 | 说明 |
|------|------|
| 所有业务方法 | 必须标注 `#[NoAdminRequired]` |
| 参数校验 | 使用 `$this->validate([...])` 统一入口 |
| 响应格式 | `JSONResponse`，成功返回 `['ok' => true, ...]`，错误返回 `['error' => 'code', 'message' => '...']` |
| 日期/周次 | 周次格式 `YYYY-WNN`，时区 `Asia/Shanghai` |
| 错误码 | 如 `not-found`, `denied`, `bad-stage`, `note-required`, `future-week`, `no-report-duty`, `bad-assignee` |
| 静态自检 | `scripts/sanity.sh` 校验语法、路由映射、跨控制器调用、NoAdminRequired |

---

## 8. 扩展指南

### 新增 API 端点

1. 在 `reports/appinfo/routes.php` 添加路由（`/api/v1/*` 为规范路径，可选保留 `/api/*` 兼容别名）。
2. 在对应 `*ApiController` 添加公共方法，标注 `#[NoAdminRequired]`。
3. 在方法内进行参数校验、权限判定（`Policy`）、业务逻辑（`Service`）、数据写入（`Mapper`）。
4. 如需纳入 OpenAPI 规范，在方法上添加 `#[OA\Post/Get/Delete(...)]` 注解，并重新运行 `php scripts/generate-openapi.php`。
5. 运行 `scripts/sanity.sh` 与 PHPUnit 确保无回归。

### 新增业务实体

1. 在 `reports/lib/Db/` 新建 Entity 类（继承 `OCP\AppFramework\Db\Entity`，定义 `addType`）。
2. 在 `reports/lib/Db/` 新建 Mapper 类（继承 `OCP\AppFramework\Db\Mapper`，实现 CRUD）。
3. 在 `reports/lib/Service/` 如有需要新建专用 Service。
4. 在 `scripts/generate-openapi.php` 的 `getComponentSchemas()` 中添加 Schema 定义，或在控制器中添加 `#[OA\Schema]` 注解。
