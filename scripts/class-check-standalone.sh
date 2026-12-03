#!/usr/bin/env bash
# 类加载检查（独立版）：不依赖 staging 目录可写、不改共享 staging 状态。
#
# 用法: scripts/class-check-standalone.sh <应用目录> <容器名> <PHP脚本文件>
#
# 做法：把当前代码 tar 进容器的 /tmp，解开后在里面跑反射检查。
# 容器里的 /var/www/html 是 staging 实例（已装 reports 应用），只借用它的
# Nextcloud 运行时来 bootstrap；被检查的代码来自当前工作副本。
set -u

APP="${1:?用法: class-check-standalone.sh <应用目录> <容器名> <PHP脚本>}"
APPC="${2:?缺容器名}"
PHPSRC="${3:?缺 PHP 脚本}"

if ! docker inspect "$APPC" >/dev/null 2>&1; then
	echo "加载失败: 容器 $APPC 不在运行"
	exit 0
fi

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

tar czf "$TMP/app.tar.gz" -C "$(cd "$APP/.." && pwd)" "$(basename "$APP")" || {
	echo "加载失败: 打包失败"
	exit 0
}

# 反射脚本里把应用路径指向容器里的这份副本
sed "s|/var/www/html/custom_apps/reports|/tmp/msfl-current/reports|g" "$PHPSRC" > "$TMP/class.php"

docker cp "$TMP/app.tar.gz" "$APPC:/tmp/msfl-current.tar.gz" >/dev/null 2>&1 || {
	echo "加载失败: docker cp 失败"
	exit 0
}
docker cp "$TMP/class.php" "$APPC:/tmp/msfl-class.php" >/dev/null 2>&1 || {
	echo "加载失败: docker cp class.php 失败"
	exit 0
}

docker exec -u 0 "$APPC" sh -c '
	trap "rm -rf /tmp/msfl-current /tmp/msfl-current.tar.gz /tmp/msfl-class.php" EXIT
	set -e
	rm -rf /tmp/msfl-current
	mkdir -p /tmp/msfl-current
	tar xzf /tmp/msfl-current.tar.gz -C /tmp/msfl-current
	chmod -R a+rX /tmp/msfl-current
	php /tmp/msfl-class.php
	rm -rf /tmp/msfl-current /tmp/msfl-current.tar.gz /tmp/msfl-class.php
' 2>&1
