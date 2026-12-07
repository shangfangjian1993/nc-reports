# 汇报应用 REST API 文档

**版本**: 1.35.3  
**基础路径**: `/apps/reports/api`  
**协议**: HTTP/HTTPS  
**数据格式**: JSON  
**字符编码**: UTF-8

---

## 1. 概述

汇报应用是 Nextcloud 的企业级业务应用，用于周报管理、项目台账、任务跟踪和团队协作。本 API 遵循 OpenAPI 3.0.3 规范。

### 1.1 认证

所有业务接口均需要 Nextcloud 登录会话，通过 `requesttoken` 请求头进行 CSRF 保护：

```
Header: requesttoken: <nextcloud_request_token>
```

公开健康检查接口（`/api/v1/health`, `/api/v1/ready`）无需认证。

### 1.4 API 版本管理

| 版本 | 路径前缀 | 状态 | 说明 |
|------|----------|------|------|
| v1 | `/api/v1/` | 稳定 | 当前规范版本，所有新功能在此版本发布 |
| v0 | `/api/` | 弃用 | 向后兼容别名，指向 v1 相同控制器方法，未来版本可能移除 |

**迁移指南**：
- 现有 `/api/` 调用继续正常工作，无需立即更改
- 新集成请使用 `/api/v1/` 前缀
- 如需从 v0 迁移到 v1，仅需将路径前缀从 `/api/` 替换为 `/api/v1/`，控制器方法和参数完全兼容

### 1.2 状态码

| 状态码 | 含义 |
|--------|------|
| 200 | 请求成功 |
| 400 | 参数错误或验证失败 |
| 403 | 权限不足 |
| 404 | 资源不存在 |
| 409 | 并发冲突 |
| 422 | 参数验证失败 |
| 429 | 请求过于频繁（限流） |
| 500 | 服务器内部错误 |

### 1.3 错误响应格式

```json
{
  "error": "bad-request",
  "message": "参数错误"
}
```

---

## 2. 周报 API

### 2.1 保存或提交周报

`POST /api/v1/report`

保存周报草稿（`submit=0`）或正式提交周报（`submit=1`），支持乐观锁并发控制。

**请求体**

| 字段 | 类型 | 必填 | 说明 | 示例 |
|------|------|------|------|------|
| weekKey | string | 是 | 周次，格式 `YYYY-WNN` | `2026-W49` |
| mood | string | 否 | 心情：顺利/正常/有风险/受阻 | `正常` |
| investAmount | integer | 否 | 投资金额（元） | 120 |
| leaseCount | integer | 否 | 起租数量 | 2 |
| approveCount | integer | 否 | 审批数量 | 1 |
| visitCount | integer | 否 | 拜访数量 | 5 |
| visitText | string | 否 | 拜访详情（最大 65535 字符） | 客户A: 沟通进展 |
| leaseText | string | 否 | 起租详情 | 项目A 起租 50万 |
| doneText | string | 否 | 完成事项 | 完成需求文档 |
| planText | string | 否 | 下周计划 | 下周拜访客户C |
| riskText | string | 否 | 风险事项 | 项目B 逾期风险 |
| needText | string | 否 | 需求事项 | 需要法务支持 |
| nextLeaseCount | integer | 否 | 下周起租数量 | 1 |
| nextLeaseAmount | integer | 否 | 下周起租金额 | 50 |
| nextLeaseText | string | 否 | 下周起租详情 | 项目C 预计下周起租 |
| submit | integer | 否 | 是否提交：0 草稿 / 1 正式 | 0 |
| expectedAt | integer | 否 | 预计完成时间戳 | 1703000000 |

**响应 200**

```json
{
  "ok": true,
  "report": { ... },
  "lock": { ... },
  "updatedAt": 1703000001
}
```

**响应码**

| 码 | 说明 |
|----|------|
| 200 | 保存/提交成功 |
| 400 | 参数错误 |
| 403 | 权限不足 |
| 409 | 并发冲突，请刷新后重试 |
| 429 | 请求过于频繁 |

---

### 2.2 获取我的周报列表

`GET /api/v1/reports`

返回当前用户最近的周报记录。

**查询参数**：无

**响应 200**

```json
{
  "reports": [ { ...Report } ]
}
```

**响应码**：200, 400, 403, 404

---

### 2.3 获取团队周报统计

`GET /api/v1/team`

返回团队成员的周报提交情况、业绩统计和导航信息。

**查询参数**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| weekKey | string | 否 | 周次，格式 `YYYY-WNN`，默认本周 |

**响应 200**

```json
{
  "weekKey": "2026-W49",
  "weekLabel": "2026年第49周",
  "members": [ ... ],
  "summary": { ... },
  "nav": { ... }
}
```

---

### 2.4 退回周报

`POST /api/v1/report/return`

退回用户的周报，需要说明原因。

**请求体**

| 字段 | 类型 | 必填 | 说明 |
|------|------|------|------|
| uid | string | 是 | 用户 ID |
| weekKey | string | 是 | 周次 |
| reason | string | 是 | 退回原因 |

**响应码**：200, 400, 403, 404

---

### 2.5 锁定周报

`POST /api/v1/report/lock`

锁定指定用户的周报，防止进一步修改。

**请求体**

| 字段 | 类型 | 必填 | 说明 |
|------|------|------|------|
| uid | string | 是 | 用户 ID |
| weekKey | string | 是 | 周次 |

**响应码**：200, 400, 403, 404

---

### 2.6 删除周报（软删除）

`POST /api/v1/report/delete`

将周报移至回收站。

**请求体**

| 字段 | 类型 | 必填 | 说明 |
|------|------|------|------|
| uid | string | 是 | 用户 ID |
| weekKey | string | 是 | 周次 |

**响应码**：200, 400, 403, 404

---

### 2.7 获取已删除周报列表

`GET /api/v1/report/deleted`

返回回收站中的周报列表。

**响应码**：200, 403

---

### 2.8 恢复周报

`POST /api/v1/report/restore`

从回收站恢复已删除的周报。

**请求体**

| 字段 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | integer | 是 | 周报 ID |

**响应码**：200, 400, 403, 404

---

### 2.9 永久删除周报

`POST /api/v1/report/hard-delete`

从数据库永久删除周报（不可恢复）。

**请求体**

| 字段 | 类型 | 必填 | 说明 |
|------|------|------|------|
| uid | string | 是 | 用户 ID |
| weekKey | string | 是 | 周次 |

**响应码**：200, 400, 403, 404

---

## 3. 项目 API

### 3.1 新建或更新项目

`POST /api/v1/project`

创建新项目或更新现有项目。

**请求体**

| 字段 | 类型 | 必填 | 说明 | 示例 |
|------|------|------|------|------|
| id | integer | 否 | 项目 ID，0 表示新建 | 0 |
| name | string | 是 | 项目名称 | 项目A |
| description | string | 否 | 项目描述 | 项目描述 |
| status | string | 否 | 状态：planning/active/paused/done | active |
| startDate | string | 否 | 开始日期 | 2024-01-01 |
| dueDate | string | 否 | 到期日期 | 2024-12-31 |
| clientName | string | 否 | 客户名称 | 客户A |
| bizType | string | 否 | 业务类型：direct/saleback/operating/sublease | direct |
| assetDesc | string | 否 | 资产描述 | |
| amount | integer | 否 | 金额（元） | 1000000 |
| termMonths | integer | 否 | 期限（月） | 12 |
| rate | number | 否 | 利率（%） | 5.5 |
| stage | string | 否 | 阶段：reserve/initiate/dd/risk/approve/sign/fund/post | initiate |
| nextAction | string | 否 | 下一步行动 | 跟进合同 |
| nextDate | string | 否 | 下一步日期 | 2024-02-01 |
| deptId | string | 否 | 部门 ID | dept_001 |

**响应 200**

```json
{
  "ok": true,
  "project": { ...Project }
}
```

**响应码**：200, 400, 403, 404, 422

---

### 3.2 获取项目详情

`GET /api/v1/project/{id}`

返回项目详情、任务列表、成员列表、权限标识、审计日志、时间线。

**路径参数**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | integer | 是 | 项目 ID |

**响应 200**

```json
{
  "project": { ...Project },
  "tasks": [ { ...Task } ],
  "members": [ ... ],
  "canEdit": true,
  "canDelete": false,
  "canManage": true,
  "audit": [ ... ],
  "timeline": [ ... ]
}
```

**响应码**：200, 403, 404

---

### 3.3 删除项目（软删除）

`DELETE /api/v1/project/{id}`

将项目移至回收站，可随时恢复。

**路径参数**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | integer | 是 | 项目 ID |

**响应 200**

```json
{
  "ok": true,
  "restorable": true
}
```

**响应码**：200, 403, 404

---

### 3.4 恢复项目

`POST /api/v1/project/{id}/restore`

从回收站恢复已删除的项目。

**路径参数**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | integer | 是 | 项目 ID |

**响应码**：200, 400, 403, 404

---

### 3.5 获取回收站项目列表

`GET /api/v1/projects/deleted`

返回已删除的项目列表，包含删除时间和删除人。

**响应 200**

```json
{
  "projects": [ { ...Project } ]
}
```

**响应码**：200, 403

---

### 3.6 推进项目阶段

`POST /api/v1/project/{id}/stage`

推进项目到下一阶段或回退阶段。回退必须写明原因。

**路径参数**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | integer | 是 | 项目 ID |

**查询参数**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| stage | string | 否 | 目标阶段：reserve/initiate/dd/risk/approve/sign/fund/post |
| note | string | 否 | 阶段变更原因（回退时必填） |

**响应码**：200, 400, 403, 404

---

### 3.7 获取项目审计日志

`GET /api/v1/project/{id}/audit`

返回项目的操作审计日志（最近 50 条）。

**路径参数**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | integer | 是 | 项目 ID |

**响应码**：200, 403, 404

---

### 3.8 获取项目被提及记录

`GET /api/v1/project/{id}/mentions`

返回最近 12 周内提到该项目的周报明细。

**路径参数**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | integer | 是 | 项目 ID |

**响应码**：200, 403, 404

---

## 4. 任务 API

### 4.1 新建或更新任务

`POST /api/v1/task`

创建新任务或更新现有任务。

**请求体**

| 字段 | 类型 | 必填 | 说明 | 示例 |
|------|------|------|------|------|
| id | integer | 否 | 任务 ID，0 表示新建 | 0 |
| projectId | integer | 是 | 项目 ID | 1 |
| title | string | 是 | 任务标题 | 任务标题 |
| description | string | 否 | 任务描述 | 任务描述 |
| assigneeId | string | 否 | 被指派人 ID | user123 |
| status | string | 否 | 状态：todo/doing/done | todo |
| priority | integer | 否 | 优先级：0/1/2 | 1 |
| dueDate | string | 否 | 截止日期 | 2024-12-31 |

**响应 200**

```json
{
  "ok": true,
  "task": { ...Task }
}
```

**响应码**：200, 400, 403, 404

---

### 4.2 修改任务状态

`POST /api/v1/task/{id}/status`

修改任务状态（todo/doing/done）。项目编辑权或本人是被指派人时可操作。

**路径参数**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | integer | 是 | 任务 ID |

**查询参数**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| status | string | 否 | 目标状态：todo/doing/done |

**响应码**：200, 400, 403, 404

---

### 4.3 删除任务

`DELETE /api/v1/task/{id}`

删除任务（硬删除）。需要项目编辑权。

**路径参数**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | integer | 是 | 任务 ID |

**响应 200**

```json
{
  "ok": true
}
```

**响应码**：200, 403, 404

---

## 5. 组织与人员 API

### 5.1 获取组织架构

`GET /api/v1/org`

返回组织架构图。

**响应码**：200, 403

---

### 5.2 获取成员列表

`GET /api/v1/members`

返回成员列表。

**响应码**：200, 403

---

### 5.3 人员归属（roster）

`GET /api/v1/roster`

返回人员归属信息。

**响应码**：200

---

### 5.4 成员指派

`POST /api/v1/member/assign`

指派成员。

**响应码**：200, 403

---

### 5.5 添加角色

`POST /api/v1/member/role`

添加岗位角色（仅系统管理员）。

**响应码**：200, 403

---

### 5.6 移除角色

`DELETE /api/v1/member/role/{id}`

移除岗位角色（仅系统管理员）。

**路径参数**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | integer | 是 | 角色 ID |

**响应码**：200, 403

---

## 6. 设置 API

### 6.1 获取设置

`GET /api/v1/settings`

返回系统配置。

**响应码**：200, 403

---

### 6.2 保存设置

`POST /api/v1/settings`

保存系统配置。

**请求体**

| 字段 | 类型 | 说明 |
|------|------|------|
| orgExcludeRoles | string[] | 组织排除角色 |
| excludeGroups | string[] | 排除分组 |
| reviewerGroups | string[] | 审核分组 |
| sentryDsn | string | Sentry DSN |

**响应码**：200, 400, 403

---

### 6.3 重置设置

`POST /api/v1/settings/reset`

重置设置为默认值。

**响应码**：200, 403

---

### 6.4 保存 Sentry DSN

`POST /api/v1/settings/sentry-dsn`

保存 Sentry 错误追踪 DSN。

**响应码**：200, 403

---

### 6.5 健康检查

`GET /api/v1/settings/health`

检查设置服务健康状态。

**响应码**：200, 403

---

## 7. 系统 API

### 7.1 公开健康检查

`GET /api/v1/health`

供 K8s/负载均衡探活，无需登录。

**响应码**：200, 503

---

### 7.2 就绪检查

`GET /api/v1/ready`

供 K8s/负载均衡探活，无需登录。

**响应码**：200, 503

---

### 7.3 二次认证

`POST /api/v1/reauth`

敏感操作前验证密码。

**响应码**：200, 403

---

## 8. 页面 API（前端路由）

| 路径 | 方法 | 说明 |
|------|------|------|
| `/` | GET | 首页 |
| `/overview` | GET | 概览页 |
| `/report` | GET | 周报填写页 |
| `/projects` | GET | 项目列表页 |
| `/projects/{id}` | GET | 项目详情页 |
| `/team` | GET | 团队页 |
| `/settings` | GET | 设置页 |

---

## 9. 数据模型

### 9.1 Report（周报）

| 字段 | 类型 | 说明 |
|------|------|------|
| id | integer | 周报 ID |
| userId | string | 用户 ID |
| userName | string | 用户姓名 |
| weekKey | string | 周次 `YYYY-WNN` |
| weekLabel | string | 周次标签 |
| mood | string | 心情：顺利/正常/有风险/受阻 |
| investAmount | integer | 投资金额 |
| leaseCount | integer | 起租数量 |
| approveCount | integer | 审批数量 |
| visitCount | integer | 拜访数量 |
| nextLeaseCount | integer | 下周起租数量 |
| nextLeaseAmount | integer | 下周起租金额 |
| visitText | string | 拜访详情 |
| leaseText | string | 起租详情 |
| doneText | string | 完成事项 |
| planText | string | 下周计划 |
| riskText | string | 风险事项 |
| needText | string | 需求事项 |
| status | string | 状态：draft/submitted/returned/locked |
| lockedBy | string|null | 锁定人 |
| lockedAt | integer|null | 锁定时间戳 |
| createdAt | integer | 创建时间戳 |
| updatedAt | integer | 更新时间戳 |
| deletedAt | integer|null | 删除时间戳 |

### 9.2 Project（项目）

| 字段 | 类型 | 说明 |
|------|------|------|
| id | integer | 项目 ID |
| name | string | 项目名称 |
| description | string | 项目描述 |
| status | string | 状态：planning/active/paused/done |
| startDate | date|null | 开始日期 |
| dueDate | date|null | 到期日期 |
| clientName | string|null | 客户名称 |
| bizType | string | 业务类型 |
| assetDesc | string|null | 资产描述 |
| amount | integer | 金额（元） |
| termMonths | integer | 期限（月） |
| rate | number | 利率（%） |
| stage | string | 阶段 |
| nextAction | string|null | 下一步行动 |
| nextDate | date|null | 下一步日期 |
| deptId | string|null | 部门 ID |
| ownerId | string | 所有者 ID |
| ownerName | string | 所有者姓名 |
| progress | integer | 进度（0-100） |
| taskTotal | integer | 任务总数 |
| taskDone | integer | 已完成任务数 |
| createdAt | integer | 创建时间戳 |
| updatedAt | integer | 更新时间戳 |
| deletedAt | integer|null | 删除时间戳 |

### 9.3 Task（任务）

| 字段 | 类型 | 说明 |
|------|------|------|
| id | integer | 任务 ID |
| projectId | integer | 项目 ID |
| title | string | 任务标题 |
| description | string | 任务描述 |
| assigneeId | string|null | 被指派人 ID |
| assigneeName | string|null | 被指派人姓名 |
| status | string | 状态：todo/doing/done |
| priority | integer | 优先级：0/1/2 |
| dueDate | date|null | 截止日期 |
| createdAt | integer | 创建时间戳 |
| updatedAt | integer | 更新时间戳 |

### 9.4 AuditEntry（审计日志）

| 字段 | 类型 | 说明 |
|------|------|------|
| id | integer | 审计 ID |
| entity | string | 实体类型 |
| entityId | integer | 实体 ID |
| action | string | 操作类型 |
| detail | string | 操作详情 |
| userId | string | 操作用户 ID |
| userName | string | 操作用户姓名 |
| createdAt | integer | 操作时间戳 |

---

## 10. 限流规则

| 接口 | 限流规则 |
|------|----------|
| POST /api/v1/report | 30 次/分钟/用户 + 200 次/分钟/客户端 IP |
| 其他接口 | 按 Nextcloud 默认限流 |

---

## 11. 变更日志

### 1.35.3
- 新增 OpenAPI 3.0 规范文档
- 完善所有控制器的 OA 注解
- 补全 23 个业务方法的 `#[NoAdminRequired]` 注解
- 修复 generate-openapi.py 中文标点符号语法错误

### 1.35.2
- 项目阶段推进/回退接口
- 任务状态修改接口
- 周报并发锁优化

---

## 12. 联系方式

- 联系人：shangfangjian
- 邮箱：shangfangjian@example.com
