# 汇报应用（Nextcloud App）

部门内部使用的每周工作汇报与项目管理工具：按周填写工作汇报，按项目跟踪任务与进度，支持提交统计与自动提醒。

**应用 ID**：`reports`  
**当前版本**：1.40.1  
**兼容 Nextcloud**：30.x ~ 35.x  
**PHP 要求**：>= 8.4.1

---

## 1. 项目定位

汇报应用是 Nextcloud 的企业级内部业务扩展，面向金融租赁/租赁行业部门，核心能力：

- **周报管理**：按周次（`YYYY-WNN`）填写工作汇报，含拜访、起租、完成、计划、风险、需求等字段；支持草稿/提交/退回/锁定/回收站生命周期；支持乐观锁并发控制。
- **项目台账**：租赁项目全生命周期管理（新建/编辑/删除/恢复），阶段推进（reserve → initiate → dd → risk → approve → sign → fund → post），任务与进度跟踪。
- **任务管理**：项目下任务新建、状态流转（todo/doing/done）、优先级、截止日期、指派人。
- **组织与权限**：基于岗位目录（sysadmin/gm/director/supervisor/am/ops/channel 等）的细粒度权限，支持兼岗、部门作用域、信审排除组、二次认证。
- **审计留痕**：所有业务操作自动留痕（谁、何时、对哪条记录、做了什么），支持项目审计日志与阶段推进留痕。

---

## 2. 快速开始

### 2.1 环境要求

| 项 | 要求 |
|----|------|
| PHP | >= 8.4.1 |
| Nextcloud | 30.x ~ 35.x |
| 依赖管理 | Composer、NPM/Vite |

### 2.2 安装依赖

```bash
# 后端 PHP 依赖
composer install --working-dir=reports --prefer-dist --no-progress

# 前端依赖
npm install
```

### 2.3 构建前端资源

```bash
# 类型检查 + Vite 打包
npm run build

# 开发模式（热重载）
npm run dev
```

### 2.4 运行测试

```bash
# 单元测试（PHPUnit）
cd reports
vendor/bin/phpunit --configuration tests/phpunit.xml

# 静态自检（语法/路由/NoAdminRequired）
SKIP_CLASS_CHECK=1 bash scripts/sanity.sh

# OpenAPI 规范生成（校验是否最新）
php scripts/generate-openapi.php reports/openapi.yaml
git diff --exit-code reports/openapi.yaml
```

### 2.5 部署到 Nextcloud

将 `reports/` 目录放置到 Nextcloud 的 `apps/` 目录下，然后在 Nextcloud 后台启用「汇报」应用即可。

---

## 3. 目录结构

```
nc-reports/
├── README.md                 # 项目说明（本文件）
├── composer.json             # PHP 依赖
├── package.json              # 前端依赖
├── vite.config.ts            # Vite 构建配置
├── reports/                  # Nextcloud 应用主目录
│   ├── appinfo/
│   │   ├── info.xml          # 应用元数据
│   │   └── routes.php        # 路由定义
│   ├── lib/
│   │   ├── Controller/       # 控制器层（BaseApiController + 7 个子类）
│   │   ├── Db/               # 数据层（Entity + Mapper）
│   │   └── Service/          # 业务逻辑层（Policy/Role/Settings/RateLimiter 等）
│   ├── js/app.js             # 前端入口（Vite 构建产出）
│   ├── src/                  # 前端源码（TypeScript）
│   │   ├── api/              # API 客户端（含 auto-generated-client.ts）
│   │   ├── components/       # UI 组件
│   │   ├── state/            # 状态管理
│   │   ├── types/            # TypeScript 类型定义
│   │   └── app.ts            # 应用启动
│   ├── templates/            # PHP 模板（main.php / api-docs.php）
│   ├── tests/                # PHPUnit 单元测试
│   ├── openapi.yaml          # OpenAPI 3.0 规范（自动生成）
│   └── app.svg               # 应用图标
├── docs/
│   ├── API.md                # REST API 文档
│   ├── ARCH.md               # 后端架构（见本目录）
│   ├── DB_SCHEMA.md          # 数据库 Schema（见本目录）
│   ├── DESIGN.md             # 前端设计规范（设计令牌）
│   ├── DEPLOY.md             # 生产部署（见本目录）
│   ├── OPERATIONS.md         # 运维手册（见本目录）
│   ├── SECURITY.md           # 安全说明（见本目录）
│   ├── STAGING.md            # Staging 环境部署
│   ├── TESTING.md            # 测试策略（见本目录）
│   └── design-tokens.json    # 设计令牌机器可读副本
├── scripts/
│   ├── generate-openapi.php  # OpenAPI 规范生成器
│   ├── generate-api-client.php   # TypeScript 客户端生成器
│   └── sanity.sh             # 静态自检脚本
├── .github/workflows/
│   ├── ci.yml                # CI 流水线
│   ├── docs.yml              # GitHub Pages 文档部署
│   └── trivy-scheduled.yml   # 依赖漏洞定期扫描
└── HANDOFF.md                # 项目交接文档
```

---

## 3. 核心模块

| 模块 | 说明 |
|------|------|
| `Controller/*ApiController` | HTTP 接口层，所有业务方法均标注 `#[NoAdminRequired]` |
| `Db/*` | 数据实体（Entity）与数据访问（Mapper） |
| `Service/Policy` | 权限判定（谁能看/编辑/删除哪个项目/报告） |
| `Service/Role` | 岗位目录（sysadmin/gm/director/supervisor/am 等） |
| `Service/Settings` | 组织配置（根部门、信审组、成员池、Sentry DSN） |
| `Service/RateLimiter` | 接口限流（滑动窗口，基于 Redis） |
| `Service/Reauth` | 二次认证（敏感操作前验证密码） |
| `Service/ReportLock` | 周报并发锁（乐观锁，updatedAt 校验） |

---

## 4. 接口概览

所有 API 均挂载在 `/apps/reports/api/` 下，当前规范版本为 **v1**（路径前缀 `/api/v1/`），保留 `/api/` 作为向后兼容别名。

| 分类 | 路径前缀 | 说明 |
|------|----------|------|
| 周报 | `/api/v1/report*` | 保存/提交、列表、团队统计、退回、锁定、删除、恢复 |
| 项目 | `/api/v1/project*` | 新建/编辑、详情、删除、恢复、回收站、推进阶段、审计、提及 |
| 任务 | `/api/v1/task*` | 新建/编辑、修改状态、删除 |
| 组织 | `/api/v1/org`, `/api/v1/members` | 组织架构、成员列表 |
| 设置 | `/api/v1/settings*` | 组织配置、Sentry DSN、健康检查 |
| 系统 | `/api/v1/health`, `/api/v1/ready`, `/api/v1/reauth` | 公开探活、二次认证 |

详细接口定义见 `docs/API.md` 与 `reports/openapi.yaml`。

---

## 5. 权限模型简述

- **岗位（Role）**：sysadmin（系统管理员）、gm（总经理）、director（区域总监）、supervisor（业务主管）、am（客户经理）等，每个岗位有 `scope`（root/dept2/dept3/self）和 `can` 权限集。
- **身份**：每次请求解析当前用户的岗位上下文（`Service/Role::context`），缓存单请求生命周期。
- **准入**：`isStaff()` 判断用户是否在成员池且不在信审排除组。
- **业务权限**：交给 `Service/Policy`，按项目/报告资源与操作类型判定。
- **敏感操作**：改配置、调岗位、改人员归属前需二次认证（`Service/Reauth`）。

---

## 6. 关联文档

| 文档 | 内容 |
|------|------|
| `docs/API.md` | REST API 接口详细定义（请求/响应、错误码） |
| `docs/ARCH.md` | 后端架构、分层、权限模型 |
| `docs/DB_SCHEMA.md` | 数据库表结构与字段说明 |
| `docs/DEPLOY.md` | 生产部署与环境变量 |
| `docs/TESTING.md` | 测试策略与运行方式 |
| `docs/OPERATIONS.md` | 运维手册、监控、故障处理 |
| `docs/SECURITY.md` | 安全模型、认证授权、脱敏 |
| `docs/CONTRIBUTING.md` | 代码规范与贡献流程 |
| `docs/DESIGN.md` | 前端设计令牌与 UI 规范 |
| `HANDOFF.md` | 项目交接与历史背景 |

---

## 7. 许可证

AGPL-3.0-only。详见 `reports/appinfo/info.xml`。
