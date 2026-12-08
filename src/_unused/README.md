# _unused — 未接入的重写模块

这些文件是前端模块化迁移过程中产生的重写版组件，**当前从入口不可达**。

## 为什么留着

- `components/wizard.ts`、`history.ts`、`reauth.ts`：与 `legacy-split/` 里的实现功能重叠，
  是计划中的替代版，但尚未完成对接和验证。
- `components/ui/*`：通用 UI 组件库（Button / Input / Modal / Select / Table），
  设计为逐步替换 legacy 里的内联 HTML，但目前没有接入。
- `api/client.ts`、`generated-client.ts`：OpenAPI 生成的类型安全客户端，未接入。
- `state/store.ts`：状态管理重写版，未接入。
- `types/index.ts`、`utils/rows.ts`、`utils/toast.ts`：配套的类型和工具，随上面的模块一起搁置。
- `styles/*`（1.49 起）：P1 拆分出的模块化 CSS（base / layout / components / tables / wizard / mobile / print / tokens）。
  1.39–1.48 的视觉迭代实际都改在 `reports/css/style.css` 上，这套模块从诞生起就在漂移，已从构建剔除。
  `src/styles/index.css` 现在直接带入 `reports/css/style.css` + `reauth.css`；tokens 唯一来源仍是 `reports/css/tokens.css`。

## 规则

- **不要从这里 import**——sanity 检查会拦截双重初始化。
- 如果要启用某个模块，先把它移回 `src/` 对应位置，接好入口，跑通测试后再删这里的副本。
- 如果确认不再需要，直接删除整个 `_unused/` 目录。
