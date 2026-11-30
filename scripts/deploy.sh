#!/bin/bash
# 一键部署 reports 应用到 QNAP 上的 Nextcloud
#
#   打包 → 上传 → 备份旧版 → 解压覆盖 → occ upgrade → 重启容器 → md5 校验
#
# 用法：
#   NAS_PASS='你的密码' scripts/deploy.sh
#   不设 NAS_PASS 时走普通 ssh（需已配好免密）
#
# 回滚（部署后若出问题）：
#   NAS_PASS='...' scripts/deploy.sh --rollback /tmp/reports.bak.20261130-101530
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
APPROOT="$(cd "$HERE/.." && pwd)"
NAS="${NAS:-shangfangjian@10.0.0.8}"
REMOTE="${REMOTE:-/share/Container/nextcloud/nextcloud/html/custom_apps}"
DOCKER="${DOCKER:-/share/ZFS1_DATA/.qpkg/container-station/bin/docker}"

nas() {
  if [ -n "${NAS_PASS:-}" ]; then
    sshpass -p "$NAS_PASS" ssh -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null \
      -o LogLevel=ERROR -o PreferredAuthentications=password -o PubkeyAuthentication=no \
      -o ConnectTimeout=15 "$NAS" "$@"
  else
    ssh -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null \
      -o LogLevel=ERROR -o ConnectTimeout=15 "$NAS" "$@"
  fi
}

# ---- 回滚模式 ----
if [ "${1:-}" = "--rollback" ]; then
  BACKUP="${2:?用法: deploy.sh --rollback <备份目录>}"
  echo "== 回滚到 $BACKUP =="
  nas "set -e
    rm -rf '$REMOTE/reports'
    cp -a '$BACKUP' '$REMOTE/reports'
    grep -o '<version>[^<]*' '$REMOTE/reports/appinfo/info.xml'
    $DOCKER restart nextcloud
    echo '已回滚并重启'"
  echo "完成。"
  exit 0
fi

TS="$(date +%Y%m%d-%H%M%S)"
BACKUP="/tmp/reports.bak.$TS"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

echo "== 0. 部署前检查 =="
if [ ! -f "$APPROOT/reports/appinfo/info.xml" ]; then
  echo "找不到 $APPROOT/reports/appinfo/info.xml" >&2
  exit 1
fi
VERSION="$(sed -n 's|.*<version>\([^<]*\)</version>.*|\1|p' "$APPROOT/reports/appinfo/info.xml" | head -1)"
echo "     待部署版本 $VERSION"
if ! grep -q '<version>' "$APPROOT/reports/appinfo/info.xml"; then
  echo "info.xml 里没有 <version>，先升版本号再部署" >&2
  exit 1
fi
# 静态自检：抓 php -l 抓不到、但会让线上 500 的问题（类不存在、特性丢失、路由对不上）
if [ -f "$HERE/sanity.sh" ]; then
  echo "     静态自检…"
  if ! bash "$HERE/sanity.sh" >/tmp/msfl-sanity.log 2>&1; then
    cat /tmp/msfl-sanity.log >&2
    echo "静态自检没过，先别部署" >&2
    exit 1
  fi
  echo "     静态自检通过"
fi

echo "== 1. 打包 =="
tar czf "$TMP/reports.tar.gz" -C "$APPROOT" reports
ls -l "$TMP/reports.tar.gz" | awk '{print "     "$5" bytes"}'

echo "== 2. 上传 =="
cat "$TMP/reports.tar.gz" | nas "cat > /tmp/reports.tar.gz && ls -l /tmp/reports.tar.gz | awk '{print \$5\" bytes\"}'"

echo "== 3. 备份旧版本 =="
nas "set -e
  rm -rf '$BACKUP'
  cp -a '$REMOTE/reports' '$BACKUP'
  echo '     备份到 $BACKUP'"

echo "== 4. 解压覆盖 =="
nas "set -e
  cd '$REMOTE'
  tar xzf /tmp/reports.tar.gz
  grep -o '<version>[^<]*' '$REMOTE/reports/appinfo/info.xml'
  rm -f /tmp/reports.tar.gz"

echo "== 5. 执行迁移 =="
nas "$DOCKER exec -u www-data nextcloud php occ upgrade"

echo "== 6. 重启容器（opcache 不校验时间戳，必须重启）=="
nas "$DOCKER restart nextcloud"

echo "== 7. 校验 =="
for f in js/app.js css/style.css appinfo/info.xml; do
  L="$(md5sum "$APPROOT/reports/$f" | cut -d' ' -f1)"
  R="$(nas "md5sum $REMOTE/reports/$f" | cut -d' ' -f1)"
  if [ "$L" = "$R" ]; then
    printf '  \033[32m✓\033[0m %s  %s\n' "$f" "$L"
  else
    printf '  \033[31m✗\033[0m %s 本地=%s 远端=%s\n' "$f" "$L" "$R"
    echo "部署校验失败，回滚命令："
    echo "  NAS_PASS='***' scripts/deploy.sh --rollback $BACKUP"
    exit 1
  fi
done

nas "$DOCKER exec -u www-data nextcloud php occ app:list" | grep -i 'reports:'

echo
echo "部署完成（v$VERSION）。"
echo "如需回滚： NAS_PASS='***' scripts/deploy.sh --rollback $BACKUP"
