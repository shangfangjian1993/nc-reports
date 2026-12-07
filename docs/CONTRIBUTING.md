# 贡献指南

欢迎为「汇报」应用贡献代码。本文档说明代码规范、提交流程与分支策略，帮助贡献者快速上手。

---

## 1. 行为准则

请遵循基本的开源协作礼仪：尊重他人、清晰表达、聚焦问题本身。所有讨论应在 Issue 或 Pull Request 中公开进行。

---

## 2. 开发环境准备

```bash
# 1. 克隆代码
git clone <仓库地址> nc-reports
cd nc-reports

# 2. 安装后端依赖
composer install --working-dir=reports --prefer-dist --no-progress

# 3. 安装前端依赖
npm install

# 4. 验证环境
php -v                          # 需要 >= 8.4.1
node -v                         # 需要 >= 18
SKIP_CLASS_CHECK=1 bash reports/scripts/sanity.sh   # 静态自检应通过
vendor/bin/phpunit --configuration reports/tests/phpunit.xml   # 单元测试应通过
```

---

## 3. 分支策略

采用基于 `main` 的简单分支模型：

| 分支 | 用途 | 保护规则 |
|------|------|----------|
| `main` | 生产发布分支，始终可部署 | 受保护，禁止直接推送，必须通过 PR 合并 |
| `feature/*` | 新功能开发分支 | 从 `main` 分出，完成后合并回 `main` |
| `fix/*` | 缺陷修复分支 | 从 `main` 分出，完成后合并回 `main` |
| `hotfix/*` | 紧急生产修复 | 从 `main` 分出，修复后立即合并并发布 |

### 3.1 创建功能分支

```bash
git checkout main
git pull origin main
git checkout -b feature/save-report-lock
```

### 3.2 提交代码

1. 确保所有检查通过（见第 4 节）。
2. 提交到自己的功能分支。
3. 在 GitHub 发起 Pull Request，目标分支为 `main`。
3. 等待 Code Review 与 CI 通过后合并。

---

## 4. 代码检查清单（提交前必读）

在发起 PR 之前，必须全部通过：

### 4.1 PHP 语法

```bash
cd reports
find . -name '*.php' ! -path './vendor/*' -exec php -l {} \; | grep -v "No syntax errors" && exit 1 || true
```

### 4.2 静态自检

```bash
SKIP_CLASS_CHECK=1 bash scripts/sanity.sh
```

预期输出：`静态自检全部通过`。检查项包括：

- 短类名都有对应的 `use` 导入
- 路由（`routes.php`）与控制器方法一一对应
- 没有需要搬进 `BaseApiController` 的跨控制器调用
- 每个业务方法都标注 `#[NoAdminRequired]`

### 4.3 单元测试

```bash
vendor/bin/phpunit --configuration tests/phpunit.xml
```

预期：全部通过（当前约 213 个测试）。

### 4.4 OpenAPI 规范

如果修改了控制器路由、方法签名或 OA 注解，必须重新生成规范并检查是否有变更：

```bash
php scripts/generate-openapi.php reports/openapi.yaml
git diff --exit-code reports/openapi.yaml
```

若有变更，将 `reports/openapi.yaml` 一并提交。

### 4.5 前端构建（如有前端改动）

```bash
npm run build   # tsc --noEmit + vite build
```

---

## 5. 代码规范

### 5.1 PHP

- 遵循 PSR-12（文件已声明 `declare(strict_types=1)`）。
- 类、方法、属性使用驼峰命名；常量全大写下划线。
- 控制器业务方法必须标注 `#[NoAdminRequired]`。
- 参数校验统一使用 `$this->validate([...])`。
- 错误返回统一格式：`['error' => 'code', 'message' => '中文说明']`。
- 所有 SQL 通过 Mapper 执行，禁止在 Controller 中直接拼接 SQL。
- 中文注释使用简体中文，句号使用全角 `。`（代码内部字符串除外）。

### 5.2 TypeScript / 前端

- 使用 `declare(strict_types=1)` 等价约束（TS `strict` 模式）。
- 组件放在 `src/components/`，状态在 `src/state/`，API 客户端在 `src/api/v1/`。
- 自动生成的客户端 `src/api/v1/generated-client.ts` **禁止手动修改**，如需变更请重新运行 `php scripts/generate-api-client.php`。
- 样式优先使用设计令牌（`--mrf-*`），见 `docs/DESIGN.md`。

### 5.3 提交信息

遵循 [Conventional Commits](https://www.conventionalcommits.org/) 格式：

```
<type>(<scope>): <简短说明>

<可选的详细描述>
```

| type | 说明 |
|------|------|
| `feat` | 新功能 |
| `fix` | 缺陷修复 |
| `docs` | 文档变更 |
| `style` | 代码格式（不影响逻辑） |
| `refactor` | 重构（不修复缺陷、不加功能） |
| `perf` | 性能优化 |
| `test` | 增加或修改测试 |
| `chore` | 构建/工具/依赖变更 |

示例：

```
feat(api): 补全项目控制器 OA 注解

- saveProject/deleteProject/restoreProject 添加 #[OA\Post/Delete] 注解
- 重新生成 reports/openapi.yaml
```

---

## 6. Pull Request 流程

1. **标题**：使用 Conventional Commits 格式。
2. **描述**：说明变更目的、涉及的接口、是否有破坏性变更、是否需要更新文档。
3. **关联 Issue**：若有对应 Issue，在描述中引用（如 `Closes #123`）。
4. **Checklist**：
   - [ ] PHP 语法检查通过
   - [ ] 静态自检通过（`scripts/sanity.sh`）
   - [ ] 单元测试全部通过
   - [ ] OpenAPI 规范已重新生成（如涉及接口变更）
   - [ ] 文档已更新（如涉及接口或架构变更）
5. **审核**：至少一名维护者 Review 并通过后方可合并。
6. **合并**：使用 Squash 合并，保持 `main` 提交历史整洁。

---

## 7. 文档更新要求

涉及以下变更时，必须同步更新文档：

| 变更类型 | 需更新的文档 |
|----------|-------------|
| 新增/修改 API 接口 | `docs/API.md`、`reports/openapi.yaml`、`src/api/v1/generated-client.ts` |
| 新增/修改数据库表 | `docs/DB_SCHEMA.md` |
| 修改后端架构/分层 | `docs/ARCH.md` |
| 修改部署流程 | `docs/DEPLOY.md` |
| 修改测试策略 | `docs/TESTING.md` |
| 修改前端设计/令牌 | `docs/DESIGN.md`、`docs/design-tokens.json` |

---

## 8. 发布流程

维护者执行：

1. 在 `main` 分支创建 Release Tag，格式 `v<major>.<minor>.<patch>`（如 `v1.35.4`）。
2. 更新 `reports/appinfo/info.xml` 中的 `<version>`。
3. 在 GitHub Release 中填写变更说明（基于 Conventional Commits 自动生成或手动撰写）。
4. 部署到生产环境（见 `docs/DEPLOY.md`）。

---

## 9. 联系方式

- 维护者：shangfangjian
- 邮箱：shangfangjian@example.com
- 问题与建议：在 GitHub Issues 中提交
