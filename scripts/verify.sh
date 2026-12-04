#!/bin/bash
# reports 应用自检
#   1. 本地文件齐全
#   2. 本地 PHP 全部通过语法检查（fnOS 本机 docker 跑 php -l，不在生产容器里执行）
#   3. 本地 / 远端版本号一致
#   4. 本地 / 远端关键文件 md5 一致（tests/ 不部署，不比对）；远端有 MANIFEST.md5 时逐文件核对
#   5. 应用在 Nextcloud 里已启用
#
# 用法：
#   scripts/verify.sh
#   用 SSH 密钥登录 NAS：主机取环境变量 NAS_SSH（默认 qnap，即 ~/.ssh/config 里的别名）
#
#   对 fnOS 本机 staging 核对（不连生产）：NAS_SSH=local 时「远端」命令在本机执行，
#     NAS_SSH=local REMOTE=<staging 挂载的 reports 目录> DOCKER=docker APP_CONTAINER=ncr-staging-app-1 OCC_USER= \
#       bash scripts/verify.sh
#   （APP_CONTAINER 默认 nextcloud；OCC_USER 默认 www-data，置空则 docker exec 不带 -u——staging 容器以宿主 uid 运行）
set -u

HERE="$(cd "$(dirname "$0")" && pwd)"
APPROOT="$(cd "$HERE/.." && pwd)"
APPDIR="$APPROOT/reports"
NAS_SSH="${NAS_SSH:-qnap}"
REMOTE="${REMOTE:-/share/Container/nextcloud/nextcloud/html/custom_apps/reports}"
DOCKER="${DOCKER:-/share/ZFS1_DATA/.qpkg/container-station/bin/docker}"
APP_CONTAINER="${APP_CONTAINER:-nextcloud}"
OCC_USER="${OCC_USER-www-data}"

PASS=0
FAIL=0

ok()  { printf '  \033[32m✓\033[0m %s\n' "$1"; PASS=$((PASS + 1)); }
bad() { printf '  \033[31m✗\033[0m %s\n' "$1"; FAIL=$((FAIL + 1)); }

nas() {
  if [ "$NAS_SSH" = "local" ]; then
    bash -c "$*" < /dev/null
    return
  fi
  # 注意：ssh 默认会读 stdin，循环里会把 find 的输出吃掉，所以这里断开 stdin
  ssh -o BatchMode=yes -o ConnectTimeout=15 "$NAS_SSH" "$@" < /dev/null
}

echo "== 1. 本地文件 =="
for f in appinfo/info.xml appinfo/routes.php templates/main.php js/app.js css/style.css css/ui.css; do
  if [ -f "$APPDIR/$f" ]; then ok "$f"; else bad "$f 缺失"; fi
done
# 1.33.5 起飞书视觉层已删除（外观回归 Nextcloud 原生），本地与远端都不应再有 css/feishu.css
if [ -e "$APPDIR/css/feishu.css" ]; then bad "css/feishu.css 应已删除（1.33.5 起不再使用）"; else ok "css/feishu.css 已删除"; fi

echo "== 2. PHP 语法检查（本机 docker：${PHP_IMAGE:-php:8.5-cli}）=="
if out="$(docker run --rm -u "$(id -u):$(id -g)" -v "$APPDIR:/app:ro" -w /app "${PHP_IMAGE:-php:8.5-cli}" sh -c '
    n=0; bad=0
    for f in $(find . -name "*.php" | sort); do
      n=$((n+1)); php -l "$f" >/dev/null 2>&1 || { bad=$((bad+1)); echo "     ${f#./}: $(php -l "$f" 2>&1 | tail -n 1)"; }
    done
    echo "$n 个文件，$bad 个有语法错误"; [ "$bad" -eq 0 ]' 2>&1)"; then
  ok "全部 PHP 文件语法正常（$(echo "$out" | tail -n 1)）"
else
  echo "$out"
  bad "PHP 语法检查失败"
fi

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
for f in js/app.js css/style.css css/ui.css appinfo/info.xml; do
  L="$(md5sum "$APPDIR/$f" | cut -d' ' -f1)"
  R="$(nas "md5sum $REMOTE/$f 2>/dev/null" | cut -d' ' -f1)"
  if [ -n "$R" ] && [ "$L" = "$R" ]; then
    ok "$f  $L"
  else
    bad "$f 本地=$L 远端=${R:-（读不到）}"
  fi
done

if [ -n "$(nas "ls $REMOTE/css/feishu.css 2>/dev/null")" ]; then
  bad "远端仍有 css/feishu.css（1.33.5 起应删除）"
else
  ok "远端没有 css/feishu.css"
fi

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
done < <(find "$APPDIR" -name '*.php' -not -path "$APPDIR/tests/*" | sort)
if [ "$PHP_MISMATCH" -eq 0 ]; then
  ok "$PHP_COUNT 个 PHP 文件 md5 全部一致"
fi

# 新部署脚本会随包放 MANIFEST.md5：有就逐文件核对一遍（只读）
if nas "test -f $REMOTE/MANIFEST.md5"; then
  MBAD="$(nas "cd $REMOTE && md5sum -c MANIFEST.md5 2>&1 | grep -v ': OK\$'" || true)"
  if [ -z "$MBAD" ]; then ok "MANIFEST.md5 逐文件核对一致"; else echo "$MBAD" | head -20 | sed 's/^/     /'; bad "MANIFEST.md5 核对不一致"; fi
fi

echo "== 5. 应用状态 =="
LIST="$(nas "$DOCKER exec ${OCC_USER:+-u $OCC_USER} $APP_CONTAINER php occ app:list 2>/dev/null" | grep -i 'reports:')"
if [ -n "$LIST" ]; then
  ok "$LIST"
else
  bad "reports 应用未在 app:list 中找到"
fi

echo
echo "通过 $PASS 项，失败 $FAIL 项"
[ "$FAIL" -eq 0 ]
