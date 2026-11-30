#!/bin/bash
# reports 应用自检
#   1. 本地文件齐全
#   2. 本地 PHP 全部通过语法检查（在远端 nextcloud 容器里跑 php -l）
#   3. 本地 / 远端版本号一致
#   4. 本地 / 远端关键文件 md5 一致
#   5. 应用在 Nextcloud 里已启用
#
# 用法：
#   NAS_PASS='你的密码' scripts/verify.sh
#   不设 NAS_PASS 时走普通 ssh（需已配好免密）
set -u

HERE="$(cd "$(dirname "$0")" && pwd)"
APPROOT="$(cd "$HERE/.." && pwd)"
APPDIR="$APPROOT/reports"
NAS="${NAS:-shangfangjian@10.0.0.8}"
REMOTE="${REMOTE:-/share/Container/nextcloud/nextcloud/html/custom_apps/reports}"
DOCKER="${DOCKER:-/share/ZFS1_DATA/.qpkg/container-station/bin/docker}"

PASS=0
FAIL=0

ok()  { printf '  \033[32m✓\033[0m %s\n' "$1"; PASS=$((PASS + 1)); }
bad() { printf '  \033[31m✗\033[0m %s\n' "$1"; FAIL=$((FAIL + 1)); }

nas() {
  # 注意：ssh 默认会读 stdin，循环里会把 find 的输出吃掉，所以这里断开 stdin
  if [ -n "${NAS_PASS:-}" ]; then
    sshpass -p "$NAS_PASS" ssh -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null \
      -o LogLevel=ERROR -o PreferredAuthentications=password -o PubkeyAuthentication=no \
      -o ConnectTimeout=15 "$NAS" "$@" < /dev/null
  else
    ssh -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null \
      -o LogLevel=ERROR -o ConnectTimeout=15 "$NAS" "$@" < /dev/null
  fi
}

echo "== 1. 本地文件 =="
for f in appinfo/info.xml appinfo/routes.php templates/main.php js/app.js css/style.css; do
  if [ -f "$APPDIR/$f" ]; then ok "$f"; else bad "$f 缺失"; fi
done

echo "== 2. PHP 语法检查 =="
ERRFILE="$(mktemp)"
while IFS= read -r f; do
  out="$(nas "$DOCKER exec -i nextcloud php -l" < "$f" 2>&1 | tail -n 1)"
  case "$out" in
    *"No syntax errors"*) ;;
    *) printf '     %s: %s\n' "${f#$APPDIR/}" "$out"; echo "$f" >> "$ERRFILE" ;;
  esac
done < <(find "$APPDIR" -name '*.php' | sort)
if [ -s "$ERRFILE" ]; then
  bad "$(wc -l < "$ERRFILE") 个 PHP 文件有语法错误"
else
  ok "全部 PHP 文件语法正常"
fi
rm -f "$ERRFILE"

echo "== 3. 版本号 =="
LOCAL_VER="$(sed -n 's|.*<version>\([^<]*\)</version>.*|\1|p' "$APPDIR/appinfo/info.xml" | head -1)"
REMOTE_VER="$(nas "sed -n 's|.*<version>\\([^<]*\\)</version>.*|\\1|p' $REMOTE/appinfo/info.xml 2>/dev/null | head -1")"
echo "     本地 $LOCAL_VER / 远端 ${REMOTE_VER:-（读不到）}"
if [ -n "$REMOTE_VER" ] && [ "$LOCAL_VER" = "$REMOTE_VER" ]; then
  ok "版本号一致"
else
  bad "版本号不一致（远端还没部署本次改动？）"
fi

echo "== 4. md5 一致性 =="
# JS / CSS / info.xml
for f in js/app.js css/style.css appinfo/info.xml; do
  L="$(md5sum "$APPDIR/$f" | cut -d' ' -f1)"
  R="$(nas "md5sum $REMOTE/$f 2>/dev/null" | cut -d' ' -f1)"
  if [ -n "$R" ] && [ "$L" = "$R" ]; then
    ok "$f  $L"
  else
    bad "$f 本地=$L 远端=${R:-（读不到）}"
  fi
done

# PHP 文件也要逐个比对：版本号一样不代表代码传上去了
PHP_MISMATCH=0
PHP_COUNT=0
while IFS= read -r f; do
  PHP_COUNT=$((PHP_COUNT + 1))
  rel="${f#$APPDIR/}"
  L="$(md5sum "$f" | cut -d' ' -f1)"
  R="$(nas "md5sum $REMOTE/$rel 2>/dev/null" | cut -d' ' -f1)"
  if [ -z "$R" ] || [ "$L" != "$R" ]; then
    bad "PHP $rel 本地=$L 远端=${R:-（读不到）}"
    PHP_MISMATCH=$((PHP_MISMATCH + 1))
  fi
done < <(find "$APPDIR" -name '*.php' | sort)
if [ "$PHP_MISMATCH" -eq 0 ]; then
  ok "$PHP_COUNT 个 PHP 文件 md5 全部一致"
fi

echo "== 5. 应用状态 =="
LIST="$(nas "$DOCKER exec -u www-data nextcloud php occ app:list 2>/dev/null" | grep -i 'reports:')"
if [ -n "$LIST" ]; then
  ok "$LIST"
else
  bad "reports 应用未在 app:list 中找到"
fi

echo
echo "通过 $PASS 项，失败 $FAIL 项"
[ "$FAIL" -eq 0 ]
