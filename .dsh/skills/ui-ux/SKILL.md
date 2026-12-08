---
name: ui-ux
description: 改本项目（Nextcloud 汇报应用 reports）的界面、样式、交互、文案或做 UX 审查时使用。包含设计令牌规则、CSS 架构陷阱、现代 SaaS 视觉清单、可访问性清单，以及看不见截图时如何用注入探针验证。
whenToUse: 任务是「调样式 / 改布局 / 优化体验 / 审查 UI / 加页面元素」，或用户在抱怨界面不好看、太挤、对不齐、字太小。
---

# 本项目的 UI/UX 规范

## 0. 铁律：确认生产到底加载哪个 CSS

**曾经发生过的事故**：`reports/css/style.css`（5770+ 行，一直在维护）与 `src/styles/`
（3374 行，半成品平行样式表）同时存在。`manifest.json` 存在时 `main.php` 加载 Vite
bundle（由 `src/styles/` 构建），**style.css 根本不生效**，整季的视觉改动在生产上全部不可见，
而预览壳直接链 style.css，本地测什么都正常。

**改 CSS 之前先确认**：
```bash
# 生产实际加载的 CSS（看 HTML 的 <link>，或看容器里有没有 manifest.json）
ssh qnap 'docker exec nextcloud sh -c "ls /var/www/html/custom_apps/reports/manifest.json 2>&1"'
```
- 没有 `manifest.json` → 加载 `css/tokens.css` + `css/style.css` + `css/ui.css`（**当前状态**）
- 有 `manifest.json` → 加载 `css/app.css`（`src/styles/` 的构建产物）

**当前**：manifest 已删除，改 `reports/css/*.css` 才有效。`src/styles/` 是遗留的半成品，
不要再往里加东西。

## 1. 设计令牌（tokens.css 是唯一来源）

- **禁止写死颜色/间距/圆角/字号**：`scripts/design-tokens-check.cjs` 会拦（CI 也跑）。
  需要新值就先在 `tokens.css` 定义，再同步 `docs/design-tokens.json`。
- 常用令牌：
  - 颜色 `--mrf-bg / --mrf-ink / --mrf-muted / --mrf-line / --mrf-line-soft / --mrf-hover / --mrf-card-bg`
  - 强调 `--mrf-primary / --mrf-primary-soft / --mrf-ok / --mrf-warn / --mrf-danger`
  - 字号 `--mrf-fs-micro(13) / --mrf-fs-aux(14) / --mrf-fs(16) / --mrf-fs-h(18) / --mrf-fs-lg(18) / --mrf-fs-title(20) / --mrf-fs-kpi(32)`
  - 间距 `--mrf-sp-1..6` = 4/8/12/16/20/24
  - 圆角 `--mrf-r(8) / --mrf-r-card(10) / --mrf-r-pill`
  - 阴影 `--mrf-shadow-card`（双层极淡，SaaS 式）
- 加载顺序必须是 `tokens → style → ui`（ui.css 是 Nextcloud 原生外观层，要最后覆盖）。

## 2. 视觉语言（现代 SaaS：Linear / Notion / Height）

- **层次靠阴影和留白，不靠边框和色块**。卡片 = 纯底 + 圆角 10 + `--mrf-shadow-card`。
- **表格行不要静态分隔线**：行与行之间无线，`:hover` 才高亮（`--mrf-hover` 加深一档）。
- **留白要大方**：面板内边距 24px（`--mrf-sp-6`），面板间距由 `.mrf-view` 的 `gap` 统一管，
  `.mrf-panel` 不要再自带 `margin-bottom`（会双重间距）。
- **数字是视觉锚点**：KPI 用 `--mrf-fs-kpi`(32) + `--mrf-fw-semibold`；表格数字列右对齐 + `tabular-nums`。
- **字号层级**：页面标题 20 > 区块标题 18 > 正文 16 > 辅助 14 > 最小 13。不要出现 <13px 的可读文字。
- **一行一个职责**：不要把「标题 + 说明 + 操作」挤在一行；长文本要能换行（`overflow-wrap: anywhere`），
  不要让容器撑破（`nowrap` 是溢出的头号原因）。

## 3. 可访问性清单（每次改 UI 都过一遍）

- [ ] 每个 `input/select/textarea` 都有 `<label for>` 或 `aria-label`（**本项目曾一次查出 100 个缺失**）
- [ ] 图标按钮有 `aria-label`
- [ ] 可点击的 `div/span` 有 `role` + `tabindex` + Enter/空格键响应（或用真正的 `button`）
- [ ] 弹窗有焦点陷阱（Tab 不跳出）和 Escape 关闭
- [ ] 文字对比度 ≥ 4.5（大字 ≥ 3）
- [ ] 点击目标 ≥ 32px（手机上尤其重要；不够时用 `::before { position:absolute; inset:-4px }` 扩，不占布局）
- [ ] heading 层级不跳跃（h2 → h3，不要 h2 → h4）
- [ ] `prefers-reduced-motion` 下不做动画（`REDUCE` 标志）
- [ ] 颜色不是唯一的信息载体（涨跌除了红绿还有 ▲▼ 和文字）

## 4. 交互约定

- **加载失败必须给「重试」**，不能只有一行红字（`loadError(err, retry)`）。
- **提交按钮必须防重复**：提交时 `disabled` + 改文案（「保存中…」），失败恢复。
- **破坏性操作必须确认**，删除后尽量给「撤销」（`toastAction`）。
- **表单前端先校验**：必填/长度，标红 + 聚焦第一个出错字段，输入时清红；不要只依赖后端 400。
- **空状态要引导**：一句用户视角的话 + 一个动作按钮。别写「台账是这里的核心」这种开发者视角的话。

## 5. 看不见截图时怎么验证

**当前模型可能读不了图片**。这时不要靠猜，用注入探针拿真实的计算样式：

```bash
# 1. 生成注入页（preview/index.html 直接链 css/*.css，是真实渲染）
# 2. 用 headless chromium 打开并把测量结果写进 <pre id="audit">
/usr/bin/chromium --headless=new --disable-gpu --no-sandbox --disable-dev-shm-usage \
  --user-data-dir=$TMP --virtual-time-budget=8000 --window-size=1440,900 \
  --dump-dom "http://127.0.0.1:PORT/preview/__probe.html?page=dashboard&role=gm" > out.html
```

能测的：溢出（`scrollWidth > clientWidth`）、元素位置/宽度、字号行高、颜色与对比度、
点击目标尺寸、label 关联、重复 id、heading 层级。
**测不了的**：好不好看、是否有设计感、颜色搭配是否舒服。后者必须让用户指认，或者拿到截图。

**宽度回归**（必跑）：`PORT=8895 bash preview/regress.sh gm`（和 `am`）→ 「无溢出」。

## 6. 常用命令

```bash
npm run build                       # 前端（vite → reports/js/app.js）
bash scripts/test.sh                # PHPUnit + lint + 设计令牌
STAGING_DIR=/vol1/1000/shangfangjian/ncr-staging bash scripts/sanity.sh
PORT=8895 bash preview/regress.sh gm
bash scripts/deploy.sh              # 部署到生产（要升 info.xml 版本）
```

文件权限：仓库里有些文件属主不是当前用户（`chmod` 会失败），需要时用
`docker exec opencode chmod 644 /workspace/nc-reports/<path>`。
