#!/bin/bash
# 跑单元测试。
#
# 测的是「当前工作副本」，不是线上已部署的那份：
# 本地代码打包送进容器的 /tmp/msfl-test，测试的 autoloader 指向它。
#
# 依赖：QNAP 上的 nextcloud 容器里能跑 PHP；phpunit.phar 放在
# /share/Container/nextcloud/tools/（在 web 根目录之外，不会被公网访问到）。
#
# 用法: scripts/test.sh（SSH 密钥登录，主机取 NAS_SSH，默认 qnap）
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
APPROOT="$(cd "$HERE/.." && pwd)"
NAS_SSH="${NAS_SSH:-qnap}"
DOCKER="${DOCKER:-/share/ZFS1_DATA/.qpkg/container-station/bin/docker}"
TOOLS="${TOOLS:-/share/Container/nextcloud/tools}"
PHAR="$TOOLS/phpunit.phar"
WORKDIR="/tmp/msfl-test"

ssh_do() {
	ssh -o BatchMode=yes -o ConnectTimeout=15 "$NAS_SSH" "$@"
}

echo "== 1. 把 phpunit 放进容器 =="
if ! ssh_do "test -f '$PHAR'"; then
	echo "NAS 上找不到 phpunit.phar：$PHAR" >&2
	echo "在容器里下载一份并拷过去：" >&2
	echo "  docker exec nextcloud curl -sL -o /tmp/phpunit.phar https://phar.phpunit.de/phpunit-11.phar" >&2
	echo "  docker cp <container>:/tmp/phpunit.phar $PHAR" >&2
	exit 1
fi
ssh_do "cat '$PHAR' | $DOCKER exec -i nextcloud sh -c 'cat > /tmp/phpunit.phar && chmod +x /tmp/phpunit.phar'"

echo "== 2. 把当前代码同步到容器 =="
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
tar czf "$TMP/app.tar.gz" -C "$APPROOT" reports
# 先传到 NAS 宿主的 /tmp，再从宿主管道进容器（宿主的 /tmp 容器看不到）
ssh_do "cat > /tmp/msfl-app.tar.gz" < "$TMP/app.tar.gz"
ssh_do "cat /tmp/msfl-app.tar.gz | $DOCKER exec -i nextcloud sh -c 'cat > /tmp/msfl-app.tar.gz'"
ssh_do "$DOCKER exec nextcloud sh -c 'rm -rf $WORKDIR && mkdir -p $WORKDIR && tar xzf /tmp/msfl-app.tar.gz -C $WORKDIR && ls $WORKDIR/reports'"

echo
echo "== 3. 跑测试 =="
ssh_do "$DOCKER exec -w $WORKDIR/reports/tests nextcloud php /tmp/phpunit.phar -c $WORKDIR/reports/tests/phpunit.xml --testdox"
RC=$?

echo
if [ "$RC" -eq 0 ]; then
	echo "测试全部通过"
else
	echo "测试失败（退出码 $RC）"
fi
exit $RC
