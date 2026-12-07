# 测试策略

汇报应用的测试体系分为 **单元测试（PHPUnit）**、**静态自检（sanity.sh）** 和 **API 契约测试** 三层，全部在独立模式下运行，不依赖真实数据库或 Nextcloud 实例。

---

## 1. 测试金字塔

```
        E2E（手动/验收测试）
       ┌──────────────┐
       │  API 契约测试  │  ← 契约测试：响应是否符合 OpenAPI Schema
       ├──────────────┤
       │  单元测试      │  ← PHPUnit：控制器/服务/权限/锁/限流
       ├──────────────┤
       │  静态自检      │  ← sanity.sh：语法/路由/NoAdminRequired
       └──────────────┘
```

---

## 2. 单元测试（PHPUnit）

### 2.1 测试位置

```
reports/tests/
├── phpunit.xml          # PHPUnit 配置（独立模式，内存配置）
├── bootstrap.php        # 测试引导（初始化 OCP\Server 桩）
├── Support/
│   └── FakeSession.php  # 独立模式下的内存会话实现
└── Unit/
    ├── BaseTestCase.php # 测试基类（内存 appconfig、岗位表、会话）
    ├── SettingsControllerTest.php
    ├── MembershipTest.php
    ├── OrgTest.php
    ├── PolicyTest.php
    ├── ReportLockTest.php
    ├── ReportDutyTest.php
    ├── RoleStoreTest.php
    ├── RoleTest.php
    ├── SettingsTest.php
    ├── TargetTest.php
    ├── TaskAccessTest.php
    └── ApiContractTest.php   # API 契约测试
```

### 2.2 运行方式

```bash
cd reports
vendor/bin/phpunit --configuration tests/phpunit.xml
```

预期：全部通过，约 213 个测试，800+ 个断言。

### 2.3 测试基类（BaseTestCase）

`BaseTestCase` 提供以下能力，所有测试类应继承它：

| 能力 | 说明 |
|------|------|
| 独立模式 | `IConfig` 为内存桩，不写入真实 Nextcloud 配置 |
| 组织配置固定 | `useConfig()` 写入确定的部门树/信审组/成员池，测试间隔离 |
| 岗位表内存化 | `memoryRoleStore()` 模拟 `RoleAssignmentMapper`，含唯一键校验 |
| 会话模拟 | `FakeSession` 模拟 `ISession`，支持二次认证会话标记 |
| setUp/tearDown | 每测试前重置配置与 Org 缓存，测试后还原 |

### 2.4 编写单元测试的规范

1. **继承 BaseTestCase**，不要直接继承 `PHPUnit\Framework\TestCase`。
2. **不要依赖真实数据库或外部服务**，所有依赖用 `createStub()` 模拟。
3. **测试方法命名** 以 `test` 开头，用驼峰，中文说明放在方法注释。
4. **敏感操作测试**：默认会话已标记“刚刚验证过”，测门禁时需自行移除 `Reauth::SESSION_KEY`。
5. **断言状态码与错误码**：不仅断言 HTTP 状态码，还断言返回体中的 `error` 字段（如 `bad-assignee`, `note-required`, `reauth-required`）。

示例：

```php
public function testOnlySysadminCanAddRole(): void {
    $body = ['uid' => 'am', 'roleId' => 'am', 'dept' => 'hb2'];
    $this->assertSame(403, $this->controller('gm', $body)->addRole()->getStatus());
    $this->assertSame(200, $this->controller('admin', $body)->addRole()->getStatus());
}
```

---

## 3. API 契约测试

位于 `reports/tests/Unit/ApiContractTest.php`，验证控制器实际响应是否符合 `reports/openapi.yaml` 定义的 Schema。

### 3.1 测试内容

| 测试方法 | 验证目标 |
|----------|----------|
| `testEndpointsConformToOpenApiSchema` | 5 个核心端点（保存周报、我的周报、项目详情、新建任务、修改任务状态）的状态码与响应字段类型是否符合 Schema |
| `testOpenApiSpecHasResponsesForAllPaths` | OpenAPI 规范中每个 path 都有 `responses` 定义 |
| `testOpenApiSchemasHaveType` | OpenAPI 规范中每个 schema 都有 `type` 定义 |

### 3.2 被测端点

| 端点 | 方法 | 预期状态码 | Schema 验证字段 |
|--------|------|------------|-----------------|
| `POST /api/v1/report` | saveReport | 200/400/403 | ok, report, lock, updatedAt |
| `GET /api/v1/reports` | myReports | 200/400 | reports[] |
| `GET /api/v1/project/{id}` | projectDetail | 200/403/404 | project, tasks[], members[], canEdit, canDelete, canManage, audit[], timeline[] |
| `POST /api/v1/task` | saveTask | 200/400/404 | ok, task |
| `POST /api/v1/task/{id}/status` | moveTask | 200/400/403/404 | ok, task |

### 3.3 Schema 校验规则

- **对象**：检查是否为关联数组、必填字段是否存在、每个字段的类型是否匹配。
- **数组**：检查是否为数组、元素类型是否匹配。
- **字符串/整数/布尔/数字**：检查 PHP 类型；若 Schema 有 `enum`，检查值是否在枚举范围内。
- **$ref**：当前仅解析为对应 Schema 名称，不做深度递归校验。

### 3.4 运行

```bash
cd reports
vendor/bin/phpunit --filter ApiContractTest tests/phpunit.xml
```

---

## 4. 静态自检（sanity.sh）

位于 `scripts/sanity.sh`，无需数据库，CI 中每次 push/PR 自动运行。

### 4.1 检查项

| 检查 | 说明 |
|------|------|
| 1. 短类名 use 来源 | 控制器中使用的短类名是否都有对应的 `use` 导入 |
| 1b. 类是否存在 | 控制器引用的类在 staging 容器中是否存在（可跳过：`SKIP_CLASS_CHECK=1`） |
| 2. 路由映射 | routes.php 的 43 条路由是否都对得上控制器方法 |
| 2b. 跨控制器调用 | 是否有该搬进 BaseApiController 却没搬的跨控制器调用 |
| 3. #[NoAdminRequired] | 每个业务方法是否都标注 `#[NoAdminRequired]` |

### 4.2 运行方式

```bash
# 本地（跳过 staging 类检查）
SKIP_CLASS_CHECK=1 bash scripts/sanity.sh

# CI 中（完整运行）
bash scripts/sanity.sh
```

预期输出：`静态自检全部通过`。

---

## 5. OpenAPI 规范一致性检查

CI 的 `generate-openapi` 步骤会：

1. 运行 `php scripts/generate-openapi.php reports/openapi.yaml` 生成最新规范。
2. 执行 `git diff --exit-code reports/openapi.yaml` 检查规范是否与代码同步。
3. 若不一致，CI 失败并提示：`OpenAPI spec is out of date. Run: php scripts/generate-openapi.php reports/openapi.yaml`。

---

## 6. CI 流水线

`.github/workflows/ci.yml` 包含三个 Job：

| Job | 作用 |
|-----|------|
| `static-analysis` | PHP 语法检查、PHPStan、JS 语法检查、设计令牌检查、静态自检、OpenAPI 规范一致性 |
| `unit-tests` | MariaDB 服务 + PHPUnit 单元测试（含覆盖率） |
| `dependency-audit` | Composer 依赖漏洞审计 + Trivy 文件系统漏洞扫描 |

`.github/workflows/docs.yml`：推送 `main` 时将 OpenAPI 规范与 Swagger UI 部署到 GitHub Pages。

---

## 7. 覆盖率目标

| 层级 | 目标覆盖率 |
|------|------------|
| 控制器方法 | 100% 业务方法有单元或契约测试覆盖 |
| 权限判定（Policy） | 100% 分支覆盖 |
| 服务类（Settings/RateLimiter/Reauth/ReportLock） | ≥ 90% 行覆盖 |
| API 契约 | 5 个核心端点的请求/响应契约 |

---

## 8. 相关文档

| 文档 | 内容 |
|------|------|
| `docs/API.md` | REST API 接口定义（被契约测试验证） |
| `reports/openapi.yaml` | OpenAPI 3.0 规范（被契约测试验证） |
| `scripts/sanity.sh` | 静态自检脚本 |
| `.github/workflows/ci.yml` | CI 流水线配置 |
| `HANDOFF.md` | 项目交接 |
