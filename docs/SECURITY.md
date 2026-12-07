# 安全模型

说明汇报应用的认证、授权、CSRF 保护、接口限流、数据脱敏与敏感操作防护。

---

## 1. 认证（Authentication）

应用本身不维护独立用户体系，完全依赖 Nextcloud 会话：

- 用户通过 Nextcloud 登录后，即持有有效会话。
- 后端通过 `$this->userSession->getUser()` 获取当前登录用户（`OCP\IUser`）。
- 无 Token、无 JWT、无单独登录端点；所有请求需携带 Nextcloud 会话 Cookie。

### 公开端点

以下端点无需登录，供 K8s/负载均衡探活：

- `GET /api/v1/health`
- `GET /api/v1/ready`

其余所有业务接口均要求登录。

---

## 2. 授权（Authorization）

授权分为三层：身份准入 → 岗位作用域 → 业务权限。

### 2.1 身份准入（isStaff）

`BaseApiController::isStaff()` 判定用户能否进入应用：

- 用户必须在 Nextcloud 中登录。
- 用户所在群组不得在“信审排除组”中（`Role::isExcluded()`）。
- Nextcloud 系统管理员自动通过。

未通过 `isStaff()` 的请求，所有业务接口返回 **403 权限不足**。

### 2.2 岗位目录（Role）

位于 `reports/lib/Service/Role.php`，预置岗位：

| 岗位 | Scope | 作用域 | 填报义务 | 可配置组织 |
|------|-------|--------|----------|------------|
| sysadmin | root | 全辖 | 否 | 是 |
| gm | root | 全辖 | 否 | 是 |
| gm_assist | root | 全辖 | 否 | 是 |
| ops | root | 全辖 | 否 | 否 |
| channel | root | 全辖 | 否 | 否 |
| director | dept2 | 二级部门（省） | 否 | 否 |
| supervisor | dept3 | 三级部门 | 是 | 否 |
| am | self | 仅本人 | 是 | 否 |

- **Scope** 决定数据可见范围：`root` 全辖、`dept2` 本省、`dept3` 本部门、`self` 仅本人。
- **填报义务**（`reports: true`）的岗位（supervisor、am）才可提交周报；无义务的岗位调用周报保存接口返回 403。

### 2.3 业务权限（Policy）

位于 `reports/lib/Service/Policy.php`，基于角色上下文与具体资源判定：

| 方法 | 保护资源 |
|------|----------|
| `canViewProject` | 项目查看 |
| `canEditProject` | 项目编辑/删除 |
| `canCreateProject` | 项目新建 |
| `canManageReports` | 报告回收站等管理操作 |
| `canBeAssigned` | 任务指派（是否可被指派为负责人） |
| `canConfigure` | 组织配置修改 |

所有业务方法在 Controller 内调用 `Policy` 方法，判定不通过返回 **403**。

### 2.4 #[NoAdminRequired]

所有业务方法均标注 `#[NoAdminRequired]`，含义：**不要求系统管理员即可访问**。真正的权限由 `Policy` 在方法内部判定。静态自检脚本 `scripts/sanity.sh` 会逐方法核对。

---

## 3. CSRF 保护

所有状态修改接口（POST/PUT/DELETE）均受 Nextcloud `requesttoken` 机制保护：

- 前端必须从页面 `<meta name="requesttoken">` 读取令牌，并放入请求头：`requesttoken: <token>`。
- 后端通过 Nextcloud 框架自动校验；缺失或错误的 token 返回 403。
- OpenAPI 规范中所有业务路径均标注 `security: [requesttoken: []]`。

公开健康检查端点（`/api/v1/health`、`/api/v1/ready`）不要求 `requesttoken`，因为它们只返回服务状态，不修改数据。

---

## 4. 接口限流

位于 `reports/lib/Service/RateLimiter.php`，基于 Redis 有序集合滑动窗口：

| 接口 | 规则 | 超限响应 |
|------|------|----------|
| 周报保存（按用户 UID） | 30 次/分钟 | HTTP 429 |
| 全局（按客户端 IP） | 200 次/分钟 | HTTP 429 |

- Redis 不可用时自动降级为“放行”，不阻断业务。
- 超限返回 `HTTP 429 请求过于频繁`。

---

## 5. 二次认证（Reauth）

位于 `reports/lib/Service/Reauth.php`，用于敏感操作前的密码再确认：

### 5.1 受保护的敏感操作

- 组织配置保存（`SettingsController::save`）
- 岗位增删（`addRole` / `removeRole`）
- 人员归属变更（`assign`）

### 5.2 流程

1. 用户执行敏感操作，后端检查会话中是否有最近的认证标记（`Reauth::SESSION_KEY`）。
2. 若无标记或已过期（默认窗口期 5 分钟），返回 `403 reauth-required`。
3. 前端提示用户输入密码，调用 `POST /api/v1/reauth` 校验。
4. 校验通过后，会话中写入认证时间戳，窗口期内后续敏感操作免重复验证。

### 5.3 审计

每次二次认证（成功/失败）均写入审计日志（`audit` 表，action 为 `reauth`）。

---

## 6. 数据脱敏

审计日志（`msflreport_audit`）中的 `detail` 字段可能包含敏感信息，返回给前端前通过 `Service/DataMasker` 脱敏：

- 脱敏规则集中在 `DataMasker::audit()`。
- 前端展示的审计列表均为已脱敏内容，原始数据仅在数据库中。

---

## 7. 数据库安全

| 措施 | 说明 |
|------|------|
| 参数化查询 | 所有 SQL 通过 Doctrine DBAL / Nextcloud Mapper 执行，禁止字符串拼接，防止 SQL 注入 |
| 软删除 | 项目通过 `deleted_at` 标记删除，支持恢复，防止误删数据丢失 |
| 唯一约束 | 周报 `(user_id, week_key)` 唯一，防止同一周重复提交；岗位 `(uid, role_id, dept)` 唯一，防止重复岗位 |
| 乐观锁 | 周报保存校验 `updatedAt`，防止并发覆盖 |

---

## 8. 依赖与供应链安全

- 后端依赖通过 Composer 管理，`composer.lock` 锁定精确版本。
- CI 中运行 `composer audit --no-dev` 检查已知漏洞。
- CI 中运行 Trivy 对 `reports/` 目录进行文件系统漏洞扫描（高危/严重漏洞会导致 CI 失败）。
- 前端依赖通过 `package-lock.json` 锁定版本。

---

## 9. 安全事件响应

| 事件 | 建议操作 |
|------|----------|
| 发现接口越权 | 检查 `Policy` 方法是否在所有入口处调用；核对 `#[NoAdminRequired]` 是否被滥用 |
| 发现限流被绕过 | 确认 Redis 可用，检查是否有绕过 `RateLimiter::hit()` 的代码路径 |
| 发现敏感信息泄露 | 检查 `DataMasker` 是否覆盖所有返回给前端的字段；检查审计日志是否在返回前脱敏 |
| 依赖漏洞通告 | 升级 `composer.lock` / `package-lock.json` 中的受影响包，重新部署 |

---

## 10. 联系方式

安全问题请联系：shangfangjian（shangfangjian@example.com），或在 GitHub 中私密提交 Issue。
