#!/usr/bin/env bash
# 停止 staging 实例。默认保留数据（数据库卷 + html/），下次 staging-up.sh 原样恢复。
#
# 用法：
#   scripts/staging-down.sh           # 停止并删除容器，保留数据
#   scripts/staging-down.sh --purge   # 连数据一起删（数据库卷 + html/ + shots/），.env 保留
set -euo pipefail

STAGING_DIR="${STAGING_DIR:-$HOME/ncr-staging}"
PROJECT=ncr-staging
[ -f "$STAGING_DIR/compose.yaml" ] || { echo "未找到 $STAGING_DIR/compose.yaml，staging 未建过"; exit 0; }
cd "$STAGING_DIR"

dc() { docker compose -p "$PROJECT" --env-file .env --env-file runtime.env -f compose.yaml "$@"; }

if [ "${1:-}" = "--purge" ]; then
	dc down -v --remove-orphans
	# html/ 里有容器（uid 同宿主）写的文件，直接删即可
	rm -rf html shots
	echo "==> 已停止并清空数据（.env 保留，密码不变）"
else
	dc down --remove-orphans
	echo "==> 已停止（数据保留在卷 ncr-staging_db 与 $STAGING_DIR/html）"
fi
