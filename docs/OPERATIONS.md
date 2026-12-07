# 运维手册

面向运维人员，说明汇报应用的日志、监控、限流、常见故障处理与日常维护操作。

---

## 1. 应用架构简述

汇报应用运行在 Nextcloud 容器中，由 PHP-FPM 处理请求，MySQL/MariaDB 存储业务数据，Redis 用于缓存与接口限流。所有 API 挂载在 `/apps/reports/api/v1/` 下。

---

## 2. 日志

### 2.1 Nextcloud 主日志

路径：Nextcloud `data/nextcloud.log`（或按 `config.php` 中的 `logfile` 配置）。

查看应用相关日志：

```bash
grep "reports" /path/to/nextcloud/data/nextcloud.log | tail -50
```

按级别过滤：

```bash
grep "reports" /path/to/nextcloud/data/nextcloud.log | grep -i "error\|fatal\|exception" | tail -20
```

### 2.2 PHP 错误日志

由 PHP-FPM 配置决定，通常位于：

```bash
/var/log/php8.4-fpm.log
# 或
/var/log/nginx/error.log
```

### 2.3 应用内审计日志

所有业务变更写入数据库表 `msflreport_audit`，可通过 SQL 查询：

```sql
-- 最近 50 条审计记录
SELECT * FROM msflreport_audit ORDER BY created_at DESC LIMIT 50;

-- 某用户的所有操作
SELECT * FROM msflreport_audit WHERE actor_id = 'am_zhangsan' ORDER BY created_at DESC;

-- 某项目的操作历史
SELECT * FROM msflreport_audit WHERE entity = 'project' AND entity_id = 123 ORDER BY created_at DESC;
```

审计输出到前端前会经过 `Service/DataMasker` 脱敏（隐藏敏感字段）。

---

## 3. 监控指标

应用本身不暴露独立 Prometheus Endpoint，建议通过以下方式监控：

| 指标 | 采集方式 | 告警建议 |
|------|----------|----------|
| HTTP 5xx 错误率 | Web Server / Nextcloud 访问日志 | 5 分钟内 > 1% |
| 接口响应时间 | APM / Web Server 日志 | p95 > 2 秒 |
| 数据库连接数 | MySQL/MariaDB `show processlist` | 持续 > 80% 最大连接数 |
| Redis 内存/连接 | Redis `INFO` | 内存使用 > 80% |
| 次数限制触发频率 | 应用日志中 `rateLimit` 相关记录 | 短期内大量 429 |

### 3.1 健康检查端点

两个公开端点（无需登录，供 K8s/负载均衡探活）：

```bash
# 健康检查
curl -i https://nextcloud.example.com/apps/reports/api/v1/health
# 预期：HTTP 200, body: {"ok":true,...}

# 就绪检查
curl -i https://nextcloud.example.com/apps/reports/api/v1/ready
# 预期：HTTP 200, body: {"ok":true,...}
```

这两个端点不经过 `#[NoAdminRequired]` 权限拦截（`security: []`），可直接用于存活/就绪探针。

---

## 4. 限流（Rate Limiting）

应用基于 Redis 有序集合实现滑动窗口限流，位于 `reports/lib/Service/RateLimiter.php`。

### 4.1 限流规则

| 接口 | 规则 | 超限响应 |
|------|------|----------|
| 周报保存（按用户） | 30 次/分钟 | HTTP 429 |
| 全局（按客户端 IP） | 200 次/分钟 | HTTP 429 |

### 4.2 故障降级

Redis 不可用时，限流自动降级为“放行”（不阻断业务），不会导致接口不可用。

### 4.3 排查限流误报

```bash
# 查看 Redis 中限流键
redis-cli keys "rl:*"

# 查看某用户的周报保存计数
redis-cli zcard "rl:report:save:am_zhangsan"

# 如需清理某个用户的限流记录
redis-cli del "rl:report:save:am_zhangsan"
```

---

## 5. 常见故障处理

### 5.1 应用启用失败

**现象**：Nextcloud 后台启用「汇报」应用时报错。

**排查**：
1. 检查 PHP 版本：`php -v` 需要 >= 8.4.1。
2. 检查依赖：`composer install --working-dir=reports --no-dev --no-progress` 是否成功。
3. 查看 Nextcloud 日志：`data/nextcloud.log` 中是否有类加载错误。
4. 检查数据库连接及 `msflreport_*` 表是否存在。

### 5.2 接口返回 500

**现象**：业务接口返回 HTTP 500。

**排查**：
1. 查看 PHP-FPM 错误日志。
2. 查看 Nextcloud 日志中对应请求的堆栈跟踪。
3. 确认数据库表已迁移（`msflreport_reports`、`msflreport_projects` 等）。
4. 确认 `oc_appconfig` 中应用配置未损坏。

### 5.3 周报保存返回 409（并发冲突）

**现象**：用户保存周报时提示“并发冲突，请刷新后重试”。

**原因**：乐观锁检测到 `updatedAt` 已被其他请求修改。

**处理**：
- 告知用户刷新页面后重新编辑保存。
- 如频繁发生，检查是否有脚本/前端重复提交。

### 5.4 二次认证不生效

**现象**：敏感操作（改配置、调岗位）未要求重新输入密码。

**排查**：
1. 确认会话（session）正常工作，未过期。
2. 确认 Redis 缓存可用（Reauth 标记存储在会话中）。
3. 检查 `Service/Reauth::SESSION_KEY` 是否在会话中正确设置。

### 5.5 前端页面空白或报错

**现象**：打开汇报应用页面空白或 JS 报错。

**排查**：
1. 浏览器开发者工具查看控制台错误。
2. 确认 `reports/js/app-*.js` 构建产出存在且完整。
3. 确认 `reports/manifest.json` 与实际文件名一致。
4. 检查 CSP（内容安全策略）是否阻止内联脚本。

---

## 6. 日常维护

### 6.1 清理缓存

```bash
# Nextcloud 缓存
sudo -u www-data php occ cache:clear

# 应用级配置缓存（Org 等）
# 由应用内 Org::flush() 自动处理，通常无需手动干预
```

### 6.2 数据库表空间

`msflreport_audit` 表会随时间增长（每条业务变更一条记录）。如需归档：

```sql
-- 归档 1 年前的审计记录（示例，需根据业务需求决定保留期）
INSERT INTO msflreport_audit_archive SELECT * FROM msflreport_audit WHERE created_at < UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL 1 YEAR));
DELETE FROM msflreport_audit WHERE created_at < UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL 1 YEAR));
```

> 注：`msflreport_audit_archive` 需手动创建，应用本身不自动建档表。

### 6.3 版本升级

见 `docs/DEPLOY.md` 第 7 节。

---

## 7. 安全相关运维

| 项目 | 配置/检查 |
|------|----------|
| CSRF 保护 | 所有业务接口需 `requesttoken` 请求头 |
| 认证 | 基于 Nextcloud 会话，无独立登录 |
| 敏感操作 | 改配置/岗位/人员归属前需二次认证（Reauth） |
| 数据脱敏 | 审计日志通过 `DataMasker` 脱敏后返回前端 |
| 依赖漏洞 | CI 中运行 `composer audit` 与 Trivy 扫描（见 `.github/workflows/ci.yml`） |

---

## 8. 紧急联系

| 角色 | 联系方式 |
|------|----------|
| 应用维护者 | shangfangjian（shangfangjian@example.com） |
| Nextcloud 管理员 | 按贵公司 IT 运维联系方式 |
| 基础设施 | Redis / 数据库 / K8s 负责团队 |

---

## 9. 相关文档

| 文档 | 内容 |
|------|------|
| `docs/DEPLOY.md` | 生产部署与环境变量 |
| `docs/SECURITY.md` | 安全模型、认证授权、脱敏 |
| `docs/ARCH.md` | 后端架构、权限模型 |
| `docs/DB_SCHEMA.md` | 数据库表结构 |
| `.github/workflows/ci.yml` | CI 流水线（含依赖漏洞扫描） |
