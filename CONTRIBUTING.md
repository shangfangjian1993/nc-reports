# 参与开发

## 1. 开发机器：飞牛 NAS（fnOS）

**所有源代码都在飞牛 NAS 上，本地不保存副本。**

| 项 | 值 |
|---|---|
| 主机 | 飞牛 NAS（fnOS），局域网 `10.0.0.8` 所在网段 |
| 工作目录 | `/vol2/1000/Projects/nc-reports` |
| GitHub | `git@github.com:shangfangjian1993/nc-reports.git`（remote 名 `origin`） |
| 代码托管（内部） | `/vol2/@appshare/fn-deepseek-harness/projects/reports`（裸仓库，remote 名 `deepseek`） |
| 需要写文件的命令 | 通过容器 `opencode`：`docker exec opencode sh -c 'cd /workspace/nc-reports && …'` |

仓库里不少文件属主不是当前用户，直接 `chmod` / `git` 会失败。需要时：
`docker exec opencode chmod 644 /workspace/nc-reports/<path>`。

## 2. 工具链

| 工具 | 用途 | 怎么跑 |
|---|---|---|
| PHP 8.5 | 后端语法检查、PHPUnit | `docker run --rm -v $PWD:/app:ro php:8.5-cli` |
| Node 22 + npm | 前端构建（Vite）、预览 | 本机 `npm` |
| Chromium | 预览页渲染、UX 测量、宽度回归 | `/usr/bin/chromium --headless=new` |
| Docker | 测试容器、staging 容器 `ncr-staging-app-1` | `docker exec …` |

## 3. 常用命令

```bash
npm run build                 # 前端构建（vite → reports/js/app.js）
npm run typecheck             # tsc
bash scripts/test.sh          # PHPUnit + php -l + 设计令牌检查
bash scripts/sanity.sh        # 静态自检（路由、短类名、双层初始化…）
PORT=8895 bash preview/regress.sh gm   # 宽度回归（320→1440 无溢出）
bash scripts/permcheck.sh     # 权限回归（16 账号 × 全部路由，需要 staging）
bash scripts/deploy.sh --dry-run       # 部署演练（只读）
bash scripts/deploy.sh                # 部署到生产
bash scripts/deploy.sh --rollback <时间戳>  # 回滚
```

`sanity.sh` 需要 `STAGING_DIR`（读取 staging 的配置做真实校验）：
`STAGING_DIR=/vol1/1000/shangfangjian/ncr-staging bash scripts/sanity.sh`

## 4. 分支与提交流程（GitHub）

仓库公开，GitHub Free 套餐，已开启 Pages 与分支保护。

**main 的保护规则**（Ruleset `main`，服务端强制）：
- 只能通过 Pull Request 合并，不能直推（`git push origin main` 会被拒绝）
- 必须 4 项 CI 全绿：`Static Analysis`、`Unit Tests (PHP 8.4)`、`Unit Tests (PHP 8.5)`、`Dependency Audit`
- 不需要批准（单人开发；规则集里的批准数是 0）
- 禁止 force push、禁止删除分支

推送凭据：本机 SSH 密钥（`~/.ssh/id_ed25519`，已注册到 GitHub）。
沙箱的 passwd home 不可写，ssh 读不到 `~/.ssh/config`，需要显式指定配置：
`ssh -F "$HOME/.gh-ssh/config" -T git@github.com`（验证用）。
推送要读写仓库 `.git`，须在 `opencode` 容器里执行（见上方的权限说明）。

### 日常流程

```bash
git checkout main && git pull
git checkout -b fix/xxx            # feat/ bugfix/ style/ docs/ …
# 改代码；跑 make all（test + sanity + regress）
git add -A && git commit -m "fix(xxx): 说明"
git push -u origin fix/xxx
# 开 PR（网页或 API）→ CI 全绿 → squash 合并
git checkout main && git pull
```

- 提交信息：`type(scope): 说明`（feat / fix / style / perf / refactor / docs / test / chore）。
- 也可用本地 pre-push 钩子提前拦截直推 main：`git config core.hooksPath scripts/hooks`
  （服务端规则已强制，钩子只是更早的反馈；`ALLOW_MAIN=1 git push origin main` 可越过钩子，
  但越不过 GitHub 的规则集）。
- CI（`.github/workflows/ci.yml`）：composer/npm 安装 → tsc → vite 构建 + 产物一致性 →
  php -l → 设计令牌 → sanity → OpenAPI 漂移 → PHPUnit（8.4/8.5）→ composer audit + Trivy。
- API 文档站：https://shangfangjian1993.github.io/nc-reports/（`docs.yml` 在推 main 时自动发布；
  应用内也有 `/apps/reports/api/v1/docs`）。
- 版本号在 `reports/appinfo/info.xml` 的 `<version>`；部署脚本要求它**严格大于**生产版本。

## 5. 部署链条

见 `docs/DEPLOY.md`。一句话：本地门禁全绿 → `deploy.sh`（打包 → SSH 上传 → 原子换目录 →
`occ upgrade` → 重启容器 → md5 逐文件核对 → 保留 3 份备份）。

## 6. 代码结构

```
reports/            Nextcloud 应用（PHP 后端 + 已构建的前端资源）
  lib/Controller/   接口层（BaseApiController 公共逻辑）
  lib/Service/      业务逻辑（Policy 是权限唯一出口）
  lib/Db/           Mapper 与实体
  css/              样式（tokens → style → ui，加载顺序不能变）
  tests/            PHPUnit
src/                前端 TypeScript（入口 src/app.ts）
  legacy-split/     拆分自原单文件应用（17 个模块，带 @ts-nocheck）
  utils/ views/ state/ 手写的严格类型模块
  _unused/          未接入的重写版（不要 import）
scripts/            构建、测试、部署、校验脚本
preview/            无后端预览壳（直接链 css/，用于 UX 测量）
docs/               架构、API、数据库、设计、部署、运维文档
.dsh/skills/        项目级 AI 技能（ui-ux 等）
```
