# 变更日志

记录汇报应用的重要版本变更。格式基于 [Keep a Changelog](https://keepachangelog.com/)，版本号遵循语义化版本控制。

---

## [1.38.2] - 2026-12-08

### 变更
- 前端错误上报改用官方 `@sentry/browser` SDK（原来是把自定义 JSON POST 到 DSN，不是 Sentry 的 ingest 协议，事件进不了控制台）
- DSN 仍由 `main.php` 注入 `window.SENTRY_DSN`，未配置时不上报、也不加载任何额外逻辑
- 模板里手写的 `reportError` 已删除（SDK 自带全局捕获）

### 备注
- 前端 bundle 体积从约 113 kB 增到 206 kB（gzip 38 → 70 kB），这是 SDK 的成本；
  如果在意，可以改成「配置了 DSN 才动态加载」。

## [1.38.1] - 2026-12-08

### 变更
- 清理 legacy-split 模块的样板注释（保留必要的 `@ts-nocheck`）
- 删除 8 处纯解释性的界面说明文字（`mrf-hint`）；状态、错误、权限、数据摘要类提示保留

## [1.38.0] - 2026-12-08

### 变更
- 前端完成模块化：单文件 `app.js`（5,700 行）拆成 `src/legacy-split/` 的 17 个 ES 模块，
  由 Vite 构建，产物 `reports/js/app.js`、`reports/css/app.css`、`reports/manifest.json` 提交进仓库
- legacy 模块全部转为 `.ts` 并补参数注解；手写 TS 区域保持 strict

### 修复
- **`/api/v1/*` 路由实际不可达**：同一方法注册两次且路由名相同，Symfony 按名字覆盖
- **旧路径 `/api/...` 已删除**，前端 / 测试脚本 / 文档全部改用 `/api/v1`
- **模板资源加载**：manifest key 不匹配 + `addStyle/addScript` 扩展名处理错误（部署后没有主 JS / CSS）
- **升级迁移崩溃**：`SimpleOutput::writeln()` 不存在，生产升级必然失败
- 回收站列表按用户过滤（原实现先取全库前 N 条再筛）；删除类新接口补二次认证
- 多表写入改为事务（周报保存/删除/恢复/封存/退回、项目保存/删除/恢复/阶段推进、任务状态、设置重置）
- 入参校验失败返回 400（原来会变成 500）；`saveProject` / `saveTask` 补长度校验
- 两个拆分前就存在的前端 bug：`timeAgo` 跨作用域、409 冲突提示里的 `time` 未定义

### 工程
- CI 重写，与仓库实际结构一致（根目录的 composer / npm、`scripts/*`）
- `sanity.sh` 新增：运行时路由名唯一、真实 `RouteParser` 解析、前端入口只接一套实现

## [1.36.0] - 2026-12-07

### 变更
- **API 路径统一为 `/api/v1/`，旧的 `/api/...` 路径已删除（返回 404）**
  - 前端 `app.js`（35 处）、`src/components/*.ts`（6 处）、`scripts/permcheck.sh`（145 处）、
    `scripts/staging-seed.sh`（11 处）、`preview/stub.js` 全部改用 v1
  - `docs/*.md` 中的示例同步更新
- `routes.php` 只保留 7 条页面路由 + 36 条 v1 接口路由

### 修复
- **`/api/v1/*` 之前实际不可达**：同一控制器方法注册了 v1 与旧路径两条路由且路由名相同，
  Symfony `RouteCollection` 按名字覆盖，后注册的旧路径把 v1 顶掉。1.35.6 通过
  `'postfix' => 'v1'` 修复；1.36.0 删除旧路径后不再需要 postfix
- `scripts/sanity.sh` 新增「运行时路由名唯一」检查，防止路由再次互相覆盖

### 删除
- `reports/js/` 下 4 个未被引用的 Vite 构建产物（`app-*.js` / `.map`）

## [1.35.4] - 2026-12-07

### 新增
- OpenAPI 3.0 规范生成器（`scripts/generate-openapi.php`），生成 `reports/openapi.yaml`
- Swagger UI 交互式 API 文档（`GET /api/v1/docs`，`reports/templates/api-docs.php`）
- TypeScript API 客户端自动生成器（`scripts/generate-api-client.php`，生成 `src/api/v1/generated-client.ts`）
- API 契约测试套件（`reports/tests/Unit/ApiContractTest.php`）
- GitHub Pages API 文档部署工作流（`.github/workflows/docs.yml`）
- CI 中 OpenAPI 规范一致性检查步骤（`.github/workflows/ci.yml`）

### 变更
- 所有 API 路由增加 `/api/v1/` 前缀作为规范路径，保留 `/api/v1/` 作为向后兼容别名
- OpenAPI 规范仅文档化 `/api/v1/` 路径（34 路径、43 操作）
- `composer.json` 增加 `zircote/swagger-php:^4.0` 依赖
- `composer.json` autoload-dev 增加 `OCA\MsflReport\\` 映射

### 修复
- `scripts/generate-openapi.py` 中文全角句号语法错误
- `ProjectApiController` / `TaskApiController` 缺失 `#[NoAdminRequired]` 的方法补全
- `deleteProject` / `deletedProjects` 等方法缺失 `#[NoAdminRequired]` 导致静态检查失败
- OpenAPI 生成器中空数组 responses 回退默认值的 `??` 运算符陷阱

### 删除
- 临时调试脚本（`fix_attr.py`、`fix_generate_openapi.py`、`fix_script.py`）

---

## [1.35.3] - 2026-12-0x

### 新增
- 项目台账阶段推进与留痕（`moveStage`、`stageLog`）
- 项目审计日志与被周报提及记录（`projectAudit`、`projectMentions`）
- 项目回收站与恢复（`deletedProjects`、`restoreProject`）
- 任务状态流转（`moveTask`）
- 周报并发锁与乐观锁（`ReportLock`、`expectedAt`）
- 二次认证（`Reauth`，敏感操作前验证密码）
- 接口限流（`RateLimiter`，Redis 滑动窗口）

### 变更
- 权限判定统一迁移至 `Service/Policy`
- 岗位目录迁移至 `Service/Role` 与 `Service/RoleStore`
- 设置统一存储于 Nextcloud `appconfig`（`org_config` 等）

### 修复
- 周报保存脱敏回写丢数据
- 二次认证形同虚设

---

## [1.33.9] - 生产当前版本

- 基础周报填写与项目管理功能
- 基础权限与岗位体系

---

## 版本号说明

| 版本 | 对应 | 说明 |
|------|------|------|
| `1.35.x` | 开发/主分支 | 当前最新，含 OpenAPI、契约测试、客户端 SDK 等 |
| `1.33.x` | 生产 | 生产环境当前运行版本，功能相对精简 |

---

## 如何贡献变更日志

每个合并到 `main` 的 PR 应在 `CHANGELOG.md` 中对应版本下增加条目，格式：

```
### 新增
- 描述新增功能，关联 PR 编号

### 变更
- 描述向后兼容的变更

### 修复
- 描述缺陷修复

### 删除
- 描述移除的功能或文件
```

发布新版本时，基于 `git log` 中 Conventional Commits (`feat`/`fix`/`docs` 等) 自动生成或手动整理。
