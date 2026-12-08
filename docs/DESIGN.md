# 周报与项目 · 前端设计规范（1.33.9 起）

> 以 1.33.7 生产外观为基准（Nextcloud 35 原生外观 + 1.32.4 布局），把设计落到令牌上。
> 令牌唯一来源：`reports/css/tokens.css`；机器可读副本：`docs/design-tokens.json`；
> 门禁：`scripts/design-tokens-check.cjs`（由 `scripts/test.sh` 调用）。

## 1. 设计原则

1. **跟 Nextcloud 原生一致。** 参照物是 NC 35 自带的「文件」「设置」「Deck」：字体、颜色、圆角、控件高度、导航、弹窗、提示条都取 NC 主题变量，管理员换主题色、用户切深色 / 高对比时自动跟随。
2. **不做卡片化。** 不加卡片底色、卡片套卡片、阴影、渐变；用留白和 1px 分隔线分区。阴影只留给浮层（弹窗、下拉）。
3. **不引图表库。** 比例用 NC 原生进度条的样子（高 6、两端圆角、主题色填充、浅灰底）；数字用等宽数字（`font-variant-numeric: tabular-nums`）右对齐。
4. **布局沿用 1.32.4。** 左栏 + 内容区；<1024 左栏变抽屉；≤600 手机单列。改风格不改布局。
5. **能用原生就用原生。** 提示一律 `OCP.Toast`；确认弹窗用 NcDialog 的结构与尺寸；导航用 NcAppNavigation 的类名与结构。

## 2. 令牌怎么用

- 作用范围：`#mrf`（应用根节点）以及挂在 body 下的 `.mrf-dialog-back`（确认弹窗）、`.mrf-toast`（自绘提示条兜底）。`#mrf` 外面的 NC 外框（`#content`、`.mrf-scroll`）不在范围内，那里只能直接用 NC 变量。
- 命名：`--mrf-<类>-<档>`。颜色按语义（`ink / muted / line / primary / danger / warn / ok / info`），状态色三件套 = 实色（无后缀）· `-soft` 浅底 · `-text` 浅底上的字。
- 每个令牌都引用 NC 变量并给回退值；回退值是 NC 35.0.3 浅色默认主题的实测值，只在 NC 变量缺失时生效。
- 深色：除输入框边线（`--mrf-input-shadow`，浅色画下沿、深色画上沿）外，颜色都由 NC 变量自己切换，令牌不分深浅。
- 断点不能用 CSS 变量，约定写死：**1024**（≥1024 左栏常驻，<1024 抽屉）、**600**（≤600 手机排版）。新代码只用这两个；旧代码里还有 860 / 520 / 380 等局部断点，保持不动。
- 组件局部变量（不是令牌，可在组件内自定义）：`--mrf-dtab-cols`（部门看板列宽）、`--mrf-rate`（目标完成率）、`--mrf-st`（阶段色点当前色）。

## 3. 令牌表

共 109 个：颜色 42 · 字体 19 · 遮罩 / 阴影 / 聚焦 12 · 间距 9 · 尺寸 9 · 层级 7 · 动效 6 · 圆角 5。
「NC 35 浅色实测」一栏为 — 的，是由 NC 变量或颜色混合计算出来的，随主题变。

#### 颜色：底 / 字 / 线

| 令牌 | 取值 | NC 35 浅色实测 | 用途 |
|---|---|---|---|
| `--mrf-bg` | `var(--color-main-background, #ffffff)` | #ffffff | 内容区底、弹窗底、输入框底 |
| `--mrf-ink` | `var(--color-main-text, #222222)` | #222222 | 正文字色 |
| `--mrf-muted` | `var(--color-text-maxcontrast, #6b6b6b)` | #6b6b6b | 次要文字、说明、表头 |
| `--mrf-line` | `var(--color-border, #ededed)` | #ededed | 分隔线、表格线 |
| `--mrf-border` | `var(--color-border-dark, #dbdbdb)` | #dbdbdb | 较深的边线 |
| `--mrf-line-max` | `var(--color-border-maxcontrast, #7d7d7d)` | #7d7d7d | 高对比边线（输入框边） |
| `--mrf-hover` | `var(--color-background-hover, #f5f5f5)` | #f5f5f5 | 行 / 条目悬停底 |
| `--mrf-fill` | `var(--color-background-dark, #ededed)` | #ededed | 中性浅底（标签、静默徽标） |
| `--mrf-track` | `var(--color-background-darker, var(--color-background-dark, #ededed))` | — | 进度条底槽 |
| `--mrf-nav-bg` | `color-mix(in srgb, var(--color-main-background, #fff) 80%, var(--color-background-plain, var(--color-primary, #0082c9)) 20%)` | — | 左栏底：80% 内容底 + 20% 页面背景色（NC 左栏是半透明白叠在背景上） |

#### 颜色：主题色

| 令牌 | 取值 | NC 35 浅色实测 | 用途 |
|---|---|---|---|
| `--mrf-primary` | `var(--color-primary-element, #00679e)` | #00679e | 主题色：主按钮底、选中、链接、进度条填充 |
| `--mrf-primary-hover` | `var(--color-primary-element-hover, #00507a)` | #00507a | 主按钮悬停 |
| `--mrf-primary-dark` | `color-mix(in srgb, var(--color-primary-element, #00679e) 80%, #000)` | #005380 | 主按钮按下 |
| `--mrf-primary-ink` | `var(--color-primary-element-text, #ffffff)` | #ffffff | 主题色底上的字 |
| `--mrf-primary-soft` | `var(--color-primary-element-light, #e5eff5)` | #e5eff5 | 导航选中底、次级按钮底 |
| `--mrf-primary-soft-hover` | `var(--color-primary-element-light-hover, #d9e3e8)` | #d9e3e8 | 次级按钮悬停 |
| `--mrf-primary-soft-ink` | `var(--color-primary-element-light-text, #00293f)` | #00293f | 浅主题色底上的字 |
| `--mrf-tint-8` | `color-mix(in srgb, var(--color-primary-element, #00679e) 8%, transparent)` | — | 主题色 8% 叠层（悬停） |
| `--mrf-tint-16` | `color-mix(in srgb, var(--color-primary-element, #00679e) 16%, transparent)` | — | 主题色 16% 叠层（按下 / 选中行） |
| `--mrf-tint-22` | `color-mix(in srgb, var(--color-primary-element, #00679e) 22%, transparent)` | — | 主题色 22% 叠层 |

#### 颜色：状态

| 令牌 | 取值 | NC 35 浅色实测 | 用途 |
|---|---|---|---|
| `--mrf-danger` | `var(--color-error-text, #8a0000)` | #8a0000 | 错误文字（浅底上） |
| `--mrf-danger-soft` | `var(--color-error, #ffe7e7)` | #ffe7e7 | 错误浅底 |
| `--mrf-danger-soft-hover` | `var(--color-error-hover, #ffc3c3)` | #ffc3c3 | 错误浅底悬停 |
| `--mrf-danger-solid` | `var(--color-element-error, #c90000)` | #c90000 | 危险按钮底、错误实色 |
| `--mrf-danger-strong` | `var(--color-text-error, var(--color-element-error, #c90000))` | — | 表单校验错误字 |
| `--mrf-danger-ink` | `var(--color-primary-element-text, #ffffff)` | #ffffff | 危险按钮上的字 |
| `--mrf-danger-border` | `var(--color-border-error, var(--color-element-error, #c90000))` | — | 校验失败的输入框边 |
| `--mrf-warn` | `var(--color-element-warning, #bf7900)` | #bf7900 | 警告实色 |
| `--mrf-warn-text` | `var(--color-warning-text, #664700)` | #664700 | 警告文字（浅底上） |
| `--mrf-warn-soft` | `var(--color-warning, #ffeec5)` | #ffeec5 | 警告浅底 |
| `--mrf-warn-line` | `var(--color-warning-hover, #ffe4a1)` | #ffe4a1 | 警告浅底悬停 / 边 |
| `--mrf-ok` | `var(--color-element-success, #099f05)` | #099f05 | 成功实色 |
| `--mrf-ok-text` | `var(--color-success-text, #005416)` | #005416 | 成功文字（浅底上） |
| `--mrf-ok-soft` | `var(--color-success, #d8f3da)` | #d8f3da | 成功浅底 |
| `--mrf-ok-border` | `var(--color-border-success, var(--color-element-success, #099f05))` | — | 校验通过的输入框边 |
| `--mrf-info` | `var(--color-element-info, #0077c7)` | #0077c7 | 信息实色（提示条左边线） |
| `--mrf-info-text` | `var(--color-info-text, #0066ac)` | #0066ac | 信息文字 |
| `--mrf-info-soft` | `var(--color-info, #d5f1fa)` | #d5f1fa | 信息浅底 |

#### 颜色：项目阶段色点

| 令牌 | 取值 | NC 35 浅色实测 | 用途 |
|---|---|---|---|
| `--mrf-st-reserve` | `var(--color-text-maxcontrast, #6b6b6b)` | #6b6b6b | 阶段：储备 |
| `--mrf-st-early` | `var(--color-element-info, #0077c7)` | #0077c7 | 阶段：立项 / 尽调 |
| `--mrf-st-review` | `var(--color-element-warning, #bf7900)` | #bf7900 | 阶段：风审 / 审批 |
| `--mrf-st-deal` | `var(--color-element-success, #099f05)` | #099f05 | 阶段：签约 / 起租 |
| `--mrf-st-post` | `var(--color-primary-element, #00679e)` | #00679e | 阶段：租后 |

#### 遮罩 / 阴影 / 聚焦

| 令牌 | 取值 | NC 35 浅色实测 | 用途 |
|---|---|---|---|
| `--mrf-backdrop` | `rgba(0, 0, 0, .5)` | — | 弹窗遮罩 |
| `--mrf-shadow-color` | `var(--color-box-shadow, rgba(77, 77, 77, .5))` | rgba(77, 77, 77, .5) | 阴影色 |
| `--mrf-shadow` | `0 0 10px var(--color-box-shadow, rgba(77, 77, 77, .5))` | — | 浮层阴影（下拉、菜单） |
| `--mrf-shadow-dialog` | `0 0 40px rgba(0, 0, 0, .2)` | — | 弹窗阴影（NcModal） |
| `--mrf-focus-outline` | `2px solid var(--color-main-text, #222222)` | — | 键盘聚焦描边 |
| `--mrf-focus-gap` | `0 0 0 4px var(--color-main-background, #ffffff)` | — | 聚焦描边外的背景色间隙 |
| `--mrf-input-border` | `var(--color-border-maxcontrast, #7d7d7d)` | #7d7d7d | 输入框边线色 |
| `--mrf-input-shadow` | `0 -1px var(--mrf-input-border), 0 0 0 1px color-mix(in srgb, var(--mrf-input-border), 65% transparent)` | — | 输入框边（NcTextField 用 box-shadow 画，浅色下沿 / 深色上沿） |
| `--mrf-print-line` | `#ccc` | #ccc | 打印时的表格线 |
| `--mrf-loading-light` | `var(--color-loading-light, #cccccc)` | #cccccc | 加载圈浅色段 |
| `--mrf-loading-dark` | `var(--color-loading-dark, #444444)` | #444444 | 加载圈深色段 |
| `--mrf-invert-if-dark` | `var(--background-invert-if-dark, none)` | none | 深色时反色（图标） |

#### 字体

| 令牌 | 取值 | NC 35 浅色实测 | 用途 |
|---|---|---|---|
| `--mrf-font` | `var(--font-face, system-ui, -apple-system, "Segoe UI", Roboto, Oxygen-Sans, Cantarell, Ubuntu, "Helvetica Neue", "Noto Sans", "Liberation Sans", Arial, sans-serif, "Apple Color Emoji", "Segoe UI Emoji", "Segoe UI Symbol", "Noto Color Emoji")` | system-ui, -apple-system, "Segoe UI", Roboto, Oxygen-Sans, Cantarell, Ubuntu, "Helvetica Neue", "Noto Sans", "Liberation Sans", Arial, sans-serif, "Apple Color Emoji", "Segoe UI Emoji", "Segoe UI Symbol", "Noto Color Emoji" | 字体族：同 NC body（--font-face） |
| `--mrf-fs-micro` | `12px` | 12px | 原生最小字号；只用于徽标、角标等极小处 |
| `--mrf-fs-aux` | `var(--font-size-small, 13px)` | 13px | 辅助文字、表头、说明 |
| `--mrf-fs` | `var(--default-font-size, 15px)` | 15px | 正文、导航、按钮、输入框 |
| `--mrf-fs-h` | `16px` | 16px | 区块标题（settings-subsection__name） |
| `--mrf-fs-lg` | `18px` | 18px | 强调数字、空状态标题 |
| `--mrf-fs-title` | `20px` | 20px | 页面标题（settings-section__name） |
| `--mrf-fs-dialog` | `21px` | 21px | 弹窗标题（NcDialog） |
| `--mrf-fs-xl` | `24px` | 24px | 大号数字（历史值，新代码少用） |
| `--mrf-fs-kpi` | `28px` | 28px | 概览 KPI 主数字 |
| `--mrf-fw-regular` | `400` | 400 | 常规 |
| `--mrf-fw-medium` | `var(--font-weight-element, 500)` | 500 | 按钮、导航、强调（NC 元素字重） |
| `--mrf-fw-semibold` | `var(--font-weight-heading, 600)` | 600 | 页面标题、KPI、弹窗标题（NC 标题字重） |
| `--mrf-fw-bold` | `700` | 700 | 区块标题（settings-subsection__name） |
| `--mrf-lh-none` | `1` | 1 | 数字、图标行 |
| `--mrf-lh-tight` | `1.2` | 1.2 | 紧凑标题 |
| `--mrf-lh-snug` | `1.4` | 1.4 | 多行标签 |
| `--mrf-lh` | `var(--default-line-height, 1.5)` | 1.5 | 正文（NC 默认行高） |
| `--mrf-lh-relaxed` | `1.6` | 1.6 | 长段说明 |

#### 间距：NC 4px 网格

| 令牌 | 取值 | NC 35 浅色实测 | 用途 |
|---|---|---|---|
| `--mrf-sp-1` | `var(--default-grid-baseline, 4px)` | 4px | 4 |
| `--mrf-sp-2` | `calc(var(--default-grid-baseline, 4px) * 2)` | 8px | 8：条目内边距、按钮间距 |
| `--mrf-sp-3` | `calc(var(--default-grid-baseline, 4px) * 3)` | 12px | 12：控件内边距、卡片内距 |
| `--mrf-sp-4` | `calc(var(--default-grid-baseline, 4px) * 4)` | 16px | 16 |
| `--mrf-sp-5` | `calc(var(--default-grid-baseline, 4px) * 5)` | 20px | 20 |
| `--mrf-sp-6` | `calc(var(--default-grid-baseline, 4px) * 6)` | 24px | 24：区块间距 |
| `--mrf-sp-8` | `calc(var(--default-grid-baseline, 4px) * 8)` | 32px | 32 |
| `--mrf-sp-10` | `calc(var(--default-grid-baseline, 4px) * 10)` | 40px | 40 |
| `--mrf-sp-12` | `calc(var(--default-grid-baseline, 4px) * 12)` | 48px | 48 |

#### 圆角

| 令牌 | 取值 | NC 35 浅色实测 | 用途 |
|---|---|---|---|
| `--mrf-r-sm` | `var(--border-radius-small, 4px)` | 4px | 徽标、提示条、小元素 |
| `--mrf-r` | `var(--border-radius-element, 8px)` | 8px | 按钮、输入框、导航条目 |
| `--mrf-r-lg` | `var(--border-radius-container, 12px)` | 12px | 弹窗、内容区外框 |
| `--mrf-r-pill` | `var(--border-radius-pill, 100px)` | 100px | 胶囊标签、进度条两端 |
| `--mrf-r-round` | `50%` | 50% | 圆点、头像 |

#### 尺寸

| 令牌 | 取值 | NC 35 浅色实测 | 用途 |
|---|---|---|---|
| `--mrf-h-ctl` | `var(--default-clickable-area, 34px)` | 34px | 按钮、输入框、导航条目、抽屉开合键 |
| `--mrf-h-ctl-sm` | `var(--clickable-area-small, 24px)` | 24px | 小号控件（NcButton small） |
| `--mrf-nav-h` | `var(--default-clickable-area, 34px)` | 34px | 左栏 / 抽屉条目高 |
| `--mrf-h-row` | `44px` | 44px | 表格行、可点行 |
| `--mrf-bar-h` | `6px` | 6px | 进度条 / 比例条（NcProgressBar） |
| `--mrf-side-w` | `var(--navigation-width, 300px)` | 300px | 左栏 / 手机抽屉宽 |
| `--mrf-content-w` | `1180px` | 1180px | 内容最大宽 |
| `--mrf-dialog-w` | `400px` | 400px | 弹窗宽（NcDialog small） |
| `--mrf-sethead-h` | `52px` | 52px | 设置页吸顶头高度（app.js 运行时改写） |

#### 层级

| 令牌 | 取值 | NC 35 浅色实测 | 用途 |
|---|---|---|---|
| `--mrf-z-raised` | `1` | 1 | 局部抬升（弹窗关闭键） |
| `--mrf-z-bar` | `5` | 5 | 批量操作条 |
| `--mrf-z-sethead` | `8` | 8 | 设置页吸顶头 |
| `--mrf-z-sticky` | `10` | 10 | 表头吸顶 |
| `--mrf-z-drawer` | `1400` | 1400 | 手机抽屉（同 NC） |
| `--mrf-z-dialog` | `9998` | 9998 | 确认弹窗 |
| `--mrf-z-modal` | `9999` | 9999 | 二次认证浮层（弹窗之上、提示条之下） |
| `--mrf-z-toast` | `10000` | 10000 | 自绘提示条 |

#### 动效

| 令牌 | 取值 | NC 35 浅色实测 | 用途 |
|---|---|---|---|
| `--mrf-dur-1` | `100ms` | 100ms | 悬停、颜色过渡（NC quick） |
| `--mrf-dur-2` | `200ms` | 200ms | 展开、淡入 |
| `--mrf-dur-3` | `300ms` | 300ms | 抽屉、较大位移 |
| `--mrf-ease` | `ease` | ease | 缓动 |
| `--mrf-anim-quick` | `var(--animation-quick, 100ms)` | 100ms | 跟随 NC（减少动效时为 0） |
| `--mrf-anim-slow` | `var(--animation-slow, 200ms)` | 200ms | 跟随 NC（减少动效时为 0） |

## 4. 组件规范

| 组件 | 规范 |
|---|---|
| 页面标题 | `--mrf-fs-title`（20）/ `--mrf-fw-semibold`（600），同设置页 settings-section__name |
| 区块标题 | `--mrf-fs-h`（16）/ `--mrf-fw-bold`，同 settings-subsection__name |
| 正文 / 辅助 | `--mrf-fs`（15）·`--mrf-ink`；辅助 `--mrf-fs-aux`（13）·`--mrf-muted` |
| KPI 数字 | `--mrf-fs-kpi`（28）/ `--mrf-fw-semibold`，等宽数字 |
| 按钮 | NcButton：高 `--mrf-h-ctl`（34）、圆角 `--mrf-r`（8）、字重 `--mrf-fw-medium`；主按钮 `--mrf-primary` 底 + `--mrf-primary-ink` 字；次级 `--mrf-primary-soft`；危险 `--mrf-danger-solid`；tertiary 透明底、悬停 `--mrf-tint-8` |
| 输入框 | NcTextField：高 34、圆角 8、边线用 `--mrf-input-shadow`（不是 border）；聚焦 `--mrf-focus-outline` + `--mrf-focus-gap`；校验失败 `--mrf-danger-border` |
| 导航（左栏 / 抽屉） | NcAppNavigation 结构与类名（`app-navigation*`）；条目高 `--mrf-nav-h`（34）、圆角 `--mrf-r`（8）、内边距 `--mrf-sp-2`、条目间距 `--mrf-sp-1`；选中 `--mrf-primary-soft` / `--mrf-primary-soft-ink`；左栏底 `--mrf-nav-bg` |
| 手机抽屉（<1024） | 宽 `--mrf-side-w`（300），盖在内容上，`--mrf-z-drawer`（1400），毛玻璃底同 NC，无遮罩；开合键 34×34；点条目 / 点外面 / Esc 收起，n 键开合 |
| 弹窗 | 用 NcDialog 结构：遮罩 `--mrf-backdrop`，宽 `--mrf-dialog-w`（400，最多 90%），圆角 `--mrf-r-lg`（12），阴影 `--mrf-shadow-dialog`，标题 `--mrf-fs-dialog`（21）/ 600 居中，右上 34×34 关闭键，按钮右对齐。只用 `confirmDialog()`，不要另写弹窗 |
| 提示 | 一律 `OCP.Toast`（app.js 的 `toast()` / `toastAction()` 已封装，撤销按钮照原生 showUndo）；自绘 `.mrf-toast` 只是原生接口异常时的兜底 |
| 表格 / 列表 | 行高 `--mrf-h-row`（44），分隔线 `--mrf-line`，悬停 `--mrf-hover`；表头 `--mrf-fs-aux` / `--mrf-muted`；数字右对齐、等宽；空值显示「—」 |
| 标签 / 徽标 | 胶囊 `--mrf-r-pill`、`--mrf-fs-aux`；状态用 `--mrf-*-soft` 底 + `--mrf-*-text` 字；阶段色点 6×6 圆点 `--mrf-st-*` |
| 进度条 / 比例条 | NcProgressBar 外观：高 `--mrf-bar-h`（6）、`--mrf-r-pill`、填充 `--mrf-primary`、底槽 `--mrf-track` |
| 空状态 / 加载 | NcEmptyContent：图标 + 标题 + 说明；加载圈 `--mrf-loading-light` / `--mrf-loading-dark` |

## 5. 以后改前端的规则（必须遵守）

1. **只用令牌。** style.css / ui.css / app.js 里的颜色、字号、字重、行高、圆角、控件高度、阴影、层级、动效时长只能写 `var(--mrf-*)`。
2. **新值先加令牌。** 确实需要新值时：先在 `tokens.css` 加令牌（引用 NC 变量 + 回退值，写清用途注释）→ 同步本文件的令牌表与 `docs/design-tokens.json`（`python3` 生成脚本见 HANDOFF §35）→ 再去用。不要在规则里就地写数。
3. **间距走 4px 网格**（`--mrf-sp-*`）。1.32.4 布局里留下的非 4 倍数间距（2 / 6 / 10 / 14 等，约 300 处）是历史值，为保证外观不变没有强改；改到哪一块时顺手并入网格，并在提交说明里写明可见变化。
4. **不加**卡片底色、阴影、渐变、图表库；不自绘弹窗和提示条。
5. **门禁**：`scripts/test.sh` 会跑 `design-tokens-check.cjs`：style.css / ui.css 出现写死颜色（#hex / rgb / hsl）、用到 tokens.css 没定义的 `--mrf-*`、还在用旧前缀 `--ds-*`、样式加载顺序不是 tokens → style → ui、`design-tokens.json` 与 tokens.css 不同步，任何一条都会让测试失败。允许清单写在脚本顶部，新增例外要写理由。
6. 改外观要附前后截图（staging，桌面 1440 + 手机 390），说明哪些地方变了。
