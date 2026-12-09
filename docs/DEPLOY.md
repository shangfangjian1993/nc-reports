# 生产部署指南

汇报应用作为 Nextcloud 的官方 App，部署在 Nextcloud 环境中。本文档面向运维与发布人员。

---

## 0. 本项目的真实部署链条（先看这个）

生产环境：QNAP NAS 上的 Nextcloud 容器（`nextcloud`），应用目录
`/share/Container/nextcloud/nextcloud/html/custom_apps/reports`。
部署从飞牛 NAS 上的仓库执行，脚本 `scripts/deploy.sh` 通过 SSH 操作 QNAP。

```
开发（飞牛 NAS 仓库）
   │  ① 门禁：test.sh / sanity.sh / permcheck.sh / regress.sh
   ▼
scripts/deploy.sh
   │  ② 打包 reports/（排除 tests、清单外的构建产物）
   │  ③ SSH 上传 tar.gz → 校验 md5
   │  ④ 解到暂存目录，核对 MANIFEST.md5、属主/ACL
   │  ⑤ 原子换目录：reports → reports.bak.<时间戳>，暂存 → reports
   │  ⑥ occ upgrade（数据库迁移）+ 重启 nextcloud 容器
   │  ⑦ 逐文件 md5 核对，残留备份只保留最近 3 份
   ▼
生产 1.xx.x
```

- **前置条件**：SSH 免密到 QNAP（`~/.ssh/config` 里的 `qnap` 别名，或 `NAS_SSH=user@host`）。
- **版本门禁**：`reports/appinfo/info.xml` 的 `<version>` 必须严格大于生产版本。
- **回滚**：`scripts/deploy.sh --rollback <时间戳>`（备份在
  `/share/Container/nextcloud/backup/reports/`）。
- **部署后验证**：`scripts/verify.sh`（版本、md5、应用状态共 17 项）。
- **演练**：`scripts/deploy.sh --dry-run` 打印全部远端命令，不改生产。

> 注意：容器重启会让生产应用中断数十秒；`occ upgrade` 期间处于维护模式。

---

## 1. 环境要求

| 项 | 要求 | 说明 |
|----|------|------|
| Nextcloud | 30.x ~ 35.x | 见 `reports/appinfo/info.xml` `<dependencies>` |
| PHP | >= 8.4.1 | 需要 `pdo_mysql`, `intl`, `gd`, `zip`, `redis` 扩展 |
| 数据库 | MySQL 8.0+ / MariaDB 10.11+ | Nextcloud 兼容即可 |
| 缓存/会话 | Redis | 用于 RateLimiter 接口限流与 Nextcloud 缓存 |
| Web Server | Apache / Nginx / PHP-FPM | 按 Nextcloud 官方部署方式 |
| Composer | 2.x | 后端依赖管理 |
| NPM / Node.js | 18+ | 前端资源构建（可选，已构建的资源可直接部署） |

---

## 2. 部署步骤

### 2.1 拉取代码

```bash
git clone <仓库地址> nc-reports
cd nc-reports
git checkout main
```

### 2.2 安装后端依赖

```bash
composer install --working-dir=reports --prefer-dist --no-dev --no-progress --optimize-autoloader
```

生产环境建议使用 `--no-dev` 避免安装开发依赖（PHPUnit 等）。

### 2.3 构建前端资源

如果服务器可联网且有 Node.js 环境：

```bash
npm install --prefix .  # 或 cd 到前端目录
npm run build
```

构建产出：`reports/js/app-*.js`、`reports/js/app-*.css`、`reports/manifest.json`。

如无法在服务器构建，可在 CI 或本地构建后将 `reports/js/`、`reports/manifest.json` 同步到服务器。

### 2.4 安装到 Nextcloud

将 `reports/` 目录完整拷贝到 Nextcloud 的 `apps/` 目录：

```bash
cp -r reports /path/to/nextcloud/apps/reports
chown -R www-data:www-data /path/to/nextcloud/apps/reports
```

然后在 Nextcloud 管理后台 → 应用 中启用「汇报」应用。首次启用时会自动执行数据库迁移（创建 `msflreport_*` 表）。

---

## 3. 环境变量与配置

汇报应用不依赖 `.env` 文件，所有配置通过 Nextcloud 配置系统管理：

### 3.1 Nextcloud 系统配置（config/config.php）

需在 Nextcloud 主配置中确保：

```php
'redis' => [
    'host' => 'redis',
    'port' => 6379,
],
'filelocking.enabled' => true,
'memcache.locking' => '\OC\Memcache\Redis',
'memcache.local' => '\OC\Memcache\Redis',
```

### 3.2 应用级配置（通过界面或 API 设置）

在应用内「设置」页面可配置：

| 配置项 | 说明 | 默认值 |
|--------|------|--------|
| 根部门 | 组织树根节点 | — |
| 信审部门 | 信审排除组（不计入成员池） | — |
| 成员池群组 | 有资格进入应用的群组 | — |
| Sentry DSN | 错误追踪上报地址 | 空（不上报） |

这些配置存储在 Nextcloud `oc_appconfig` 表中，应用名为 `reports`。

---

## 4. Web Server 配置示例

### 4.1 Apache（推荐）

确保 `.htaccess` 可被读取，Nextcloud 官方配置即可。汇报应用的路由由 Nextcloud 路由系统处理，无需额外配置。

### 4.2 Nginx + PHP-FPM

参考 Nextcloud 官方 Nginx 配置，关键点：

```nginx
location ~ ^/apps/reports/(?:.*\.php(?:$|/)) {
    fastcgi_split_path_info ^(.+?\.php)(/.*)$;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_param PATH_INFO $fastcgi_path_info;
    fastcgi_param HTTPS on;
    fastcgi_pass php:9000;
}
```

确保 `reports/js/`、`reports/css/` 等静态资源可直接访问。

---

## 5. 数据库迁移

应用启用时，Nextcloud 会自动运行 `reports/lib/Migration/` 下所有未应用的迁移。如需手动检查：

```bash
# 在 Nextcloud 根目录
sudo -u www-data php occ maintenance:mode --on
sudo -u www-data php occ app:enable reports
sudo -u www-data php occ maintenance:mode --off
```

迁移版本历史见 `docs/DB_SCHEMA.md` 第 4 节。

---

## 6. 升级

1. 拉取新代码：`git pull`
2. 更新依赖：`composer install --working-dir=reports --no-dev --no-progress`
3. 如前端有变更，重新构建并同步 `reports/js/`、`reports/manifest.json`
4. 在 Nextcloud 后台禁用再启用应用（触发新迁移），或等待自动检测
5. 清除 Nextcloud 缓存：`sudo -u www-data php occ cache:clear`

---

## 7. 验证部署

```bash
# 1. 公开健康检查（无需登录）
curl -I https://nextcloud.example.com/apps/reports/api/v1/health
# 预期：HTTP 200

# 2. 登录后访问应用
# 浏览器打开 https://nextcloud.example.com/index.php/apps/reports/

# 3. 运行静态自检
cd /path/to/nc-reports
SKIP_CLASS_CHECK=1 bash reports/scripts/sanity.sh

# 4. 生成并校验 OpenAPI 规范
php reports/scripts/generate-openapi.php reports/openapi.yaml
git -C /path/to/nc-reports diff --exit-code reports/openapi.yaml
```

---

## 8. 备份与恢复

| 对象 | 备份方式 |
|------|----------|
| Nextcloud 数据库 | 定期 `mysqldump`，包含 `oc_appconfig`（应用配置）与 `msflreport_*` 表 |
| Nextcloud 配置 | 备份 `config/config.php` |
| 上传文件 | Nextcloud `data/` 目录（汇报应用本身不产生文件） |
| 代码 | Git 仓库 |

恢复时先恢复数据库与配码，再重新部署 `reports/` 应用目录，启用应用即可。

---

## 9. 故障排查

| 现象 | 排查方向 |
|------|----------|
| 应用启用失败 | 检查 PHP 版本 >= 8.4.1，检查数据库连接，查看 Nextcloud 后台日志 |
| 接口返回 500 | 检查 PHP 错误日志、`nextcloud.log`，确认数据库表是否已迁移 |
| 限流失效 | 检查 Redis 是否可用，确认 `redis` 配置在 `config.php` 中 |
| 前端页面空白 | 检查 `reports/js/` 构建产出是否完整，浏览器控制台报错 |
| 二次认证不生效 | 确认会话（session）正常工作，Redis 缓存可用 |

---

## 10. 相关文档

| 文档 | 内容 |
|------|------|
| `README.md` | 项目快速开始 |
| `docs/ARCH.md` | 后端架构 |
| `docs/DB_SCHEMA.md` | 数据库表结构 |
| `docs/OPERATIONS.md` | 运维手册、监控、故障处理 |
| `docs/SECURITY.md` | 安全模型 |
