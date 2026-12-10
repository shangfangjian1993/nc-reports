# 协作规则（给 AI 代理）

## 不要自动推送 / 开 PR / 部署

**改动默认只留在本地**：可以改文件、可以本地 `git commit`，但**不要** `git push`、
不要开 PR、不要触发部署，除非用户明确要求。

原因：合并 PR 会自动触发 Deploy 工作流（staging 验证 → 生产上线），
频繁 PR 就等于频繁部署。

用户明确说「提交」「推送」「开 PR」「部署」时才做。

## 其他约定

- 用户用中文交流，回复用中文。
- 版本号 `reports/appinfo/info.xml` 的 `<version>` 必须严格大于生产版本才能部署。
- 涉及 CSS 时先看 `.dsh/skills/ui-ux/SKILL.md`（两套样式表的历史坑）。
- 门禁：`make all`（test + sanity + regress）。
