#!/usr/bin/env bash
# 门禁：在 fnOS 本机用 docker 跑（不碰生产、不连 NAS）。
#
#   1. php -l          reports/ 下全部 *.php（PHP 8.5）
#      xml 完整性   reports/appinfo/*.xml（simplexml）
#   2. node --check    reports/js/*.js
#      设计令牌检查 scripts/design-tokens-check.cjs（1.33.9 起）
#   3. phpunit         reports/tests（PHP 8.5 + phpunit + nextcloud/ocp；不需要 Nextcloud 实例，
#                      OCP\Server::get() 由测试里的内存替身接住，见 reports/tests/bootstrap.php）
#
# 测的是「当前工作副本」：工作副本以只读方式挂进容器，测试的 autoloader 指向它。
#
# vendor/（phpunit + nextcloud/ocp）按顺序找：VENDOR_DIR → 本仓库 vendor/ →
#   主仓库（git worktree 的公共目录）vendor/ → ~/ncr-staging/vendor/。都没有时用
#   composer 镜像按仓库根的 composer.json 在本仓库装一份。
#
# 用法：scripts/test.sh [phpunit 参数…]，例如 scripts/test.sh --filter TaskAccess
# 环境变量：PHP_IMAGE（默认 php:8.5-cli）/ NODE_IMAGE（默认 node:22-alpine）/ VENDOR_DIR
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/.." && pwd)"
PHP_IMAGE="${PHP_IMAGE:-php:8.5-cli}"
NODE_IMAGE="${NODE_IMAGE:-node:22-alpine}"
MIRROR_PREFIX="${MIRROR_PREFIX:-docker.m.daocloud.io/library/}"

log() { printf '\n==> %s\n' "$*"; }
die() { printf '\n[失败] %s\n' "$*" >&2; exit 1; }

ensure_image() {
	local img="$1"
	docker image inspect "$img" >/dev/null 2>&1 && return 0
	log "拉取镜像 $img"
	if docker pull "${MIRROR_PREFIX}${img}" >/dev/null 2>&1; then
		docker tag "${MIRROR_PREFIX}${img}" "$img"
	else
		docker pull "$img" >/dev/null
	fi
}

# 找 vendor/：必须同时有 phpunit 与 nextcloud/ocp
find_vendor() {
	local common cand
	common="$(git -C "$ROOT" rev-parse --path-format=absolute --git-common-dir 2>/dev/null || true)"
	for cand in "${VENDOR_DIR:-}" "$ROOT/vendor" "${common:+$(dirname "$common")/vendor}" "$HOME/ncr-staging/vendor"; do
		[ -n "$cand" ] || continue
		if [ -f "$cand/autoload.php" ] && [ -f "$cand/bin/phpunit" ] && [ -d "$cand/nextcloud/ocp/OCP" ]; then
			(cd "$cand" && pwd)
			return 0
		fi
	done
	return 1
}

# 以当前用户身份运行（仓库靠 ACL 授权给本用户），工作副本只读挂载
drun() {
	docker run --rm -i -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$ROOT:/app:ro" -w /app "$@"
}

ensure_image "$PHP_IMAGE"
ensure_image "$NODE_IMAGE"

log "1/3 php -l（$PHP_IMAGE）"
drun "$PHP_IMAGE" sh -c '
	n=0; bad=0
	for f in $(find reports -name "*.php" | sort); do
		n=$((n+1))
		if ! out=$(php -l "$f" 2>&1); then bad=$((bad+1)); echo "$out"; fi
	done
	echo "php -l: $n 个文件，$bad 个失败"
	[ "$bad" -eq 0 ]
'

log "1/3+ appinfo/*.xml 是完整的 XML（1.32.5 曾丢了 </info>，Nextcloud 直接拒装）"
drun "$PHP_IMAGE" php -r '
	libxml_use_internal_errors(true); $bad = 0;
	foreach (glob("reports/appinfo/*.xml") as $f) {
		if (simplexml_load_file($f) === false) { $bad++; echo "XML 不完整: $f\n"; foreach (libxml_get_errors() as $e) echo "  ", trim($e->message), "\n"; libxml_clear_errors(); }
	}
	echo "appinfo xml: ", $bad, " 个失败\n"; exit($bad ? 1 : 0);
'

log "2/3 node --check reports/js/*.js（$NODE_IMAGE）"
drun "$NODE_IMAGE" sh -c '
	n=0; bad=0
	for f in $(find reports/js -maxdepth 1 -name "*.js" | sort); do
		n=$((n+1))
		node --check "$f" || { bad=$((bad+1)); echo "失败: $f"; }
	done
	echo "node --check: $n 个文件，$bad 个失败"
	[ "$n" -gt 0 ] && [ "$bad" -eq 0 ]
'

log "2/3+ 设计令牌检查 scripts/design-tokens-check.cjs（不写死颜色、令牌已定义、加载顺序、文档同步；见 docs/DESIGN.md）"
drun "$NODE_IMAGE" node scripts/design-tokens-check.cjs

log "3/3 phpunit（$PHP_IMAGE）"
if ! VENDOR="$(find_vendor)"; then
	# 都没有：按仓库根的 composer.json 在本仓库装一份（vendor/ 已在 .gitignore）
	log "composer install（${COMPOSER_IMAGE:-composer:2}）"
	ensure_image "${COMPOSER_IMAGE:-composer:2}"
	docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -e COMPOSER_HOME=/tmp/composer \
		-v "$ROOT:/app" -w /app "${COMPOSER_IMAGE:-composer:2}" \
		composer install --no-interaction --no-progress --prefer-dist --ignore-platform-req=ext-*
	VENDOR="$(find_vendor)" || die "找不到 vendor/（需要 phpunit + nextcloud/ocp）：设 VENDOR_DIR"
fi
echo "  vendor：$VENDOR"
RC=0
drun -v "$VENDOR:/vendor:ro" -e MSFL_VENDOR=/vendor "$PHP_IMAGE" \
	php /vendor/bin/phpunit -c reports/tests/phpunit.xml --cache-directory /tmp/phpunit-cache \
	--colors=never "$@" || RC=$?

echo
if [ "$RC" -eq 0 ]; then
	echo "测试全部通过"
else
	echo "测试失败（退出码 $RC）"
fi
exit "$RC"
