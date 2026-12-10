#!/usr/bin/env bash
# 部署 reports/ 到生产 QNAP 的 custom_apps/reports（在 fnOS 上运行，经 SSH 密钥登录）。
#
# 用法：
#   scripts/deploy.sh --dry-run                 只打包、做只读远端查询，打印计划与「将删除的文件」，不写生产
#   scripts/deploy.sh                           真实部署
#   scripts/deploy.sh --rollback                列出 QNAP 上可用的备份
#   scripts/deploy.sh --rollback <ts> [--dry-run]
#                                               回滚到 $BK_ROOT/reports.bak.<ts>（也认旧的 /tmp/reports.bak.<ts>）
#
# 部署步骤：
#   1. 版本检查：reports/appinfo/info.xml 的 <version> 必须高于生产（否则拒绝；dry-run 只警告）
#   2. 门禁：scripts/sanity.sh + scripts/test.sh（都在 fnOS 本机 / staging 跑，不碰生产）
#   3. 打包：排除 tests/，生成 MANIFEST.md5（包内全部文件的 md5，随包部署），自检包内容 = 清单
#   4. 上传到 $BK_ROOT，解压到暂存目录 $BK_ROOT/.stage-<ts>/reports，
#      属主 / 权限位 / ACL 按生产现有目录与文件对齐（核对只比属主 + ACL），并按清单核对一遍
#   5. 整目录替换：生产 reports 整体 mv 成 $BK_ROOT/reports.bak.<ts>，暂存目录 mv 成 reports；
#      容器里 www-data 读不到任何文件就立即换回
#   6. occ upgrade → docker restart（opcache 不校验时间戳，必须重启）→ 等待 occ status 恢复
#   7. 按 MANIFEST.md5 逐文件核对 md5，并确认生产没有清单外的文件（旧文件不会残留）
#   8. occ app:list 确认版本；只保留最近 $KEEP 份 reports.bak.*
#   9. 发布记录：追加 docs/RELEASES.md，打 git tag v<版本>（失败不阻断部署）
#
# 回滚：当前目录 mv 成 reports.bak.<now>（可再「回滚」回来），备份 mv 回 reports；
#   备份版本低于数据库 installed_version 时执行
#   occ config:app:set reports installed_version --value=<备份版本>
#   （NC35 判定「代码版本 ≠ installed_version」即需要升级，降级会让整站进入「需要更新」页；
#   数据库列都是 ADD COLUMN 加的，不需要回滚数据库）；备份版本更高时执行 occ upgrade。
#
# 为什么备份放 $BK_ROOT（默认 /share/Container/nextcloud/backup/reports）：
#   - 不在任何 apps_paths（apps、custom_apps）里，Nextcloud 不会把备份当成 app 扫到；
#   - 不在 web 根目录 html/ 下，备份里的 PHP 不会被直接访问执行；
#   - 与 custom_apps 同一文件系统，mv 是原子 rename；/tmp 是 128M tmpfs，重启即丢。
#
# 环境变量：
#   NAS_SSH     SSH 目标（默认 qnap，即 ~/.ssh/config 里的别名，密钥登录）
#   BK_ROOT     备份目录（默认 /share/Container/nextcloud/backup/reports）
#   SKIP_GATES=1  跳过第 2 步门禁（仅限紧急情况）
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/.." && pwd)"
APPSRC="$ROOT/reports"

NAS_SSH="${NAS_SSH:-qnap}"
DOCKER="${DOCKER:-/share/ZFS1_DATA/.qpkg/container-station/bin/docker}"
CONTAINER="${CONTAINER:-nextcloud}"
APPS="${APPS:-/share/Container/nextcloud/nextcloud/html/custom_apps}"
APP="$APPS/reports"
APP_IN_CONTAINER=/var/www/html/custom_apps/reports
BK_ROOT="${BK_ROOT:-/share/Container/nextcloud/backup/reports}"
OCC="$DOCKER exec -u www-data $CONTAINER php occ"
KEEP=3
MANIFEST=MANIFEST.md5
# 目录 → "md5  ./相对路径" 清单（排除清单自身，按路径排序）。本地 GNU 与 QNAP busybox 输出一致，可直接 diff。
MD5_LIST_CMD="find . -type f ! -name $MANIFEST -print0 | xargs -0 md5sum | LC_ALL=C sort -k2"
BAK_RE='/reports\.bak\.[0-9]{14}$'

log()  { printf '\n==> %s\n' "$*"; }
die()  { printf '\n[失败] %s\n' "$*" >&2; exit 1; }
# 远端命令一律密钥登录；BatchMode 让缺密钥时直接失败而不是卡在密码提示
ssh_q() { ssh -o BatchMode=yes -o ConnectTimeout=15 "$NAS_SSH" "$@"; }
# 只读远端命令：dry-run 下也执行（stdin 断开，避免吃掉循环输入，见 HANDOFF §7.2）
ro()   { ssh_q "$@" </dev/null; }
# 写远端：把一段 sh 脚本送到 QNAP 执行；dry-run 下只打印
DRY=0
rw()   { # 说明 脚本
	local what="$1" script="$2"
	if [ "$DRY" = 1 ]; then
		printf '  [dry-run] %s：ssh %s sh -s <<\n' "$what" "$NAS_SSH"
		printf '%s\n' "$script" | sed 's/^/      | /'
	else
		printf '%s\n' "$script" | ssh_q sh -s
	fi
}
ver_of() { grep -o '<version>[^<]*' "$1" | head -1 | sed 's/<version>//'; }
ver_gt() { [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | tail -1)" = "$1" ]; }
ver_lt() { ver_gt "$2" "$1"; }
remote_ver() { ro "grep -o '<version>[^<]*' '$1/appinfo/info.xml' 2>/dev/null | head -1 | sed 's/<version>//'" || true; }

# 暂存目录对齐属主 / 权限 / ACL 的 sh 片段：以生产现有 reports/（目录）与 appinfo/info.xml（文件）为准。
# QNAP 的 ZFS ACL 与权限位相互独立（ls 显示 700 的文件 ACL 里 other 仍可读），所以两样都对齐；
# 但 ZFS 上 setfacl 之后权限位一定显示 777（生产原文件是「ACL other::rwx + 位 700」），权限位永远对不上，
# 所以核对只比「属主 + ACL」（目录、文件各取一个样本），不比权限位（HANDOFF §17）。实际可读性由第 5 步 www-data 检查兜底。
# $1 = 要对齐的目录，$2 = 参照目录（生产现有的 reports）
NORMALIZE_SH='
# 只读核对：样本目录（根）与样本文件（appinfo/info.xml）的属主 + ACL 与参照一致；不比权限位
norm_check() {
	tgt="$1"; ref="$2"
	for p in "" /appinfo/info.xml; do
		ra="$(getfacl -c "$ref$p" 2>/dev/null)"
		printf "%s\n" "$ra" | grep -q "^user::" || { echo "读不到参照 ACL：$ref$p" >&2; return 1; }
		a="$(stat -c %u:%g "$ref$p"; printf "%s\n" "$ra")"
		b="$(stat -c %u:%g "$tgt$p" 2>/dev/null; getfacl -c "$tgt$p" 2>/dev/null)"
		[ "$a" = "$b" ] || { echo "属主/ACL 与参照不一致：${p:-/}" >&2; return 1; }
	done
}
norm() {
	tgt="$1"; ref="$2"
	[ -d "$ref" ] && [ -f "$ref/appinfo/info.xml" ] || { echo "参照目录不完整：$ref" >&2; return 1; }
	own="$(stat -c %u:%g "$ref")"
	dmode="$(stat -c %a "$ref")"
	fmode="$(stat -c %a "$ref/appinfo/info.xml")"
	chown -R "$own" "$tgt"
	find "$tgt" -type d -exec chmod "$dmode" {} +
	find "$tgt" -type f -exec chmod "$fmode" {} +
	dacl="$(mktemp)"; facl="$(mktemp)"
	getfacl -c "$ref" 2>/dev/null >"$dacl"
	getfacl -c "$ref/appinfo/info.xml" 2>/dev/null >"$facl"
	find "$tgt" -type d -exec setfacl --set-file="$dacl" {} +
	find "$tgt" -type f -exec setfacl --set-file="$facl" {} +
	rm -f "$dacl" "$facl"
	norm_check "$tgt" "$ref" || return 1
	echo "  属主 $own、ACL 与生产一致（目录、文件样本；权限位 ZFS 上会显示 777，不参与核对）"
}'

# 等容器恢复：occ status 里 installed=true 且 needsDbUpgrade=false
wait_up() {
	local st=""
	for _ in $(seq 1 45); do
		st="$(ro "$OCC status --output=json" 2>/dev/null || true)"
		printf '%s' "$st" | grep -q '"installed":true' && break
		sleep 2
	done
	printf '%s' "$st" | grep -q '"installed":true' || return 1
	printf '%s' "$st" | grep -q '"needsDbUpgrade":false' || return 2
}

# www-data 在容器里读不到的文件（应为空）
unreadable() { ro "$DOCKER exec -u www-data $CONTAINER sh -c 'cd $APP_IN_CONTAINER && find . ! -readable | head -20'"; }

# ====================================================================== 回滚
if [ "${1:-}" = "--rollback" ]; then
	shift
	TS=""
	for arg in "$@"; do
		case "$arg" in
			--dry-run) DRY=1 ;;
			-*) die "未知参数：$arg" ;;
			*) [ -z "$TS" ] || die "多余参数：$arg"; TS="$arg" ;;
		esac
	done
	if [ -z "$TS" ]; then
		echo "QNAP 上的备份（时间戳  版本  位置）："
		ro "for d in \$(ls -1d $BK_ROOT/reports.bak.* /tmp/reports.bak.* 2>/dev/null); do printf '  %s  %s  %s\n' \"\${d##*/reports.bak.}\" \"\$(grep -o '<version>[^<]*' \$d/appinfo/info.xml 2>/dev/null | sed 's/<version>//')\" \"\${d%/*}\"; done" || true
		echo "用法：scripts/deploy.sh --rollback <ts> [--dry-run]"
		exit 0
	fi
	[[ "$TS" =~ ^[0-9]{8}-?[0-9]{4,6}$ ]] || die "时间戳格式不对：$TS（形如 20261202013742 或旧格式 20261202-013742）"
	[ "$DRY" = 1 ] && log "DRY-RUN：回滚只做只读检查，不写生产"

	log "1/4 检查备份 reports.bak.$TS"
	BACKUP="$(ro "for d in $BK_ROOT/reports.bak.$TS /tmp/reports.bak.$TS; do [ -d \$d ] && { echo \$d; break; }; done" || true)"
	[ -n "$BACKUP" ] || die "找不到备份：$BK_ROOT/reports.bak.$TS（或 /tmp/reports.bak.$TS）"
	ro "test -f $BACKUP/appinfo/info.xml && test -f $BACKUP/templates/main.php" || die "备份不完整（缺 appinfo/info.xml 或 templates/main.php）：$BACKUP"
	BV="$(remote_ver "$BACKUP")"
	CV="$(remote_ver "$APP")"
	IV="$(ro "$OCC config:app:get reports installed_version" 2>/dev/null | tr -d '\r' || true)"
	[ -n "$BV" ] || die "读不出备份版本"
	echo "  备份 $BACKUP：$BV"
	echo "  生产代码：${CV:-（无）}；数据库 installed_version：${IV:-（读取失败）}"
	SAMEFS="$(ro "stat -c %d $APPS $BACKUP | sort -u | wc -l")"

	NOW="$(date +%Y%m%d%H%M%S)"
	CUR_BAK="$BK_ROOT/reports.bak.$NOW"
	STAGE="$BK_ROOT/.stage-$NOW"
	if [ "$SAMEFS" = 1 ]; then
		# 同一文件系统：备份直接 mv 回去（rename，属主/权限/ACL 原样）
		PREP="set -e; test -d $BACKUP; mkdir -p $STAGE; mv $BACKUP $STAGE/reports"
	else
		# 旧的 /tmp 备份在 tmpfs 上：复制进 BK_ROOT 暂存，再按生产现有目录对齐属主/权限/ACL
		PREP="set -e; mkdir -p $STAGE; cp -a $BACKUP $STAGE/reports
$NORMALIZE_SH
norm $STAGE/reports $APP"
	fi
	SWAP="set -e; mkdir -p $BK_ROOT
if [ -d $APP ]; then mv $APP $CUR_BAK; fi
if ! mv $STAGE/reports $APP; then [ -d $CUR_BAK ] && mv $CUR_BAK $APP; echo '换目录失败，已恢复原目录' >&2; exit 1; fi
rmdir $STAGE
grep -o '<version>[^<]*' $APP/appinfo/info.xml"
	VERFIX=""
	if [ -z "$IV" ]; then
		echo "  [警告] 读不到 installed_version，回滚后请手工确认 occ status 的 needsDbUpgrade"
	elif ver_lt "$BV" "$IV"; then
		VERFIX="$OCC config:app:set reports installed_version --value=$BV"
		echo "  降级：备份 $BV 低于 installed_version $IV → 改回 $BV（否则整站进入「需要更新」）"
	elif ver_gt "$BV" "$IV"; then
		VERFIX="$OCC upgrade"
		echo "  升级：备份 $BV 高于 installed_version $IV → 回滚后 occ upgrade"
	fi

	log "2/4 换目录（当前生产保存为 $CUR_BAK，可再用 --rollback $NOW 换回）"
	rw "备份就位" "$PREP"
	rw "换目录" "$SWAP"
	log "3/4 版本与重启"
	[ -n "$VERFIX" ] && rw "修正版本" "$VERFIX"
	rw "重启容器" "$DOCKER restart $CONTAINER >/dev/null"
	if [ "$DRY" = 1 ]; then
		log "DRY-RUN 结束：生产未改动（真实回滚后会等待 occ status、检查 needsDbUpgrade 与可读性，并按 $MANIFEST 核对）"
		exit 0
	fi
	wait_up || die "容器未恢复或 needsDbUpgrade 仍为 true：检查 occ config:app:get reports installed_version 是否为 $BV"
	log "4/4 回滚后核对"
	bad="$(unreadable)"; [ -z "$bad" ] || { echo "$bad"; die "www-data 读不到以上文件"; }
	if ro "test -f $APP/$MANIFEST"; then
		bad="$(ro "cd $APP && md5sum -c $MANIFEST 2>&1 | grep -v ': OK\$'" || true)"
		[ -z "$bad" ] && echo "  $MANIFEST 全部一致" || { echo "$bad" | head -20; die "文件与备份清单不一致"; }
	else
		echo "  备份没有 $MANIFEST（旧格式），info.xml md5：$(ro "md5sum $APP/appinfo/info.xml" | cut -d' ' -f1)"
	fi
	echo "  installed_version：$(ro "$OCC config:app:get reports installed_version" | tr -d '\r')"
	ro "$OCC app:list" | grep -i 'reports:' | sed 's/^/  /' || true
	log "回滚完成：$BV（回滚前的目录在 $CUR_BAK）"
	exit 0
fi

# ====================================================================== 部署
for arg in "$@"; do
	case "$arg" in
		--dry-run) DRY=1 ;;
		-h|--help) sed -n '2,36p' "$0"; exit 0 ;;
		*) die "未知参数：$arg" ;;
	esac
done

TS="$(date +%Y%m%d%H%M%S)"
STAGE_R="$BK_ROOT/.stage-$TS"
UPLOAD="$BK_ROOT/.upload-$TS.tar.gz"
BACKUP="$BK_ROOT/reports.bak.$TS"
[ "$DRY" = 1 ] && log "DRY-RUN：不会写入生产（只执行本地步骤和只读远端查询）"

# ---------------------------------------------------------------- 1. 版本检查
log "1/8 版本检查"
[ -f "$APPSRC/appinfo/info.xml" ] || die "找不到 $APPSRC/appinfo/info.xml"
LOCAL_VER="$(ver_of "$APPSRC/appinfo/info.xml")"
REMOTE_VER="$(remote_ver "$APP")"
[ -n "$REMOTE_VER" ] || die "读取生产版本失败（ssh $NAS_SSH 不通？）"
echo "  本地 $LOCAL_VER / 生产 $REMOTE_VER"
VERSION_OK=1
if ! ver_gt "$LOCAL_VER" "$REMOTE_VER"; then
	VERSION_OK=0
	msg="本地版本 $LOCAL_VER 不高于生产 $REMOTE_VER：拒绝部署（改 JS/CSS/迁移都必须升 info.xml 的 <version>）"
	[ "$DRY" = 1 ] && echo "  [拒绝] $msg（dry-run 继续展示后续步骤）" || die "$msg"
fi
SAMEFS="$(ro "d=$BK_ROOT; [ -d \$d ] || d=\$(dirname \$d); stat -c %d $APPS \$d | sort -u | wc -l" || echo 0)"
[ "$SAMEFS" = 1 ] || die "备份目录 $BK_ROOT 与 $APPS 不在同一文件系统，换目录不是原子操作：请设置 BK_ROOT"
echo "  备份目录 $BK_ROOT 与 custom_apps 同一文件系统，且不在 apps_paths / web 根目录内"
echo "  生产目录属主/权限：$(ro "stat -c '%U:%G 目录%a' $APP; stat -c '文件%a' $APP/appinfo/info.xml" | tr '\n' ' ')"

# ---------------------------------------------------------------- 2. 门禁
log "2/8 门禁 scripts/sanity.sh + scripts/test.sh（本机 / staging，不碰生产）"
if [ "${SKIP_GATES:-0}" = 1 ]; then
	echo "  SKIP_GATES=1，跳过门禁（请在提交说明里写明原因）"
else
	GLOG="$(mktemp /tmp/reports-deploy-gate.XXXXXX)"
	for g in sanity.sh test.sh; do
		if ! bash "$HERE/$g" >"$GLOG" 2>&1; then
			tail -40 "$GLOG" >&2; rm -f "$GLOG"
			die "门禁 $g 未通过，停止部署"
		fi
		echo "  $g：$(grep -E '静态自检全部通过|^OK \(|^Tests:|测试全部通过' "$GLOG" | tail -1)"
	done
	rm -f "$GLOG"
fi

# ---------------------------------------------------------------- 3. 打包
log "3/8 打包 reports/（排除 tests/，生成 $MANIFEST）"
STAGE="$(mktemp -d /tmp/reports-deploy.XXXXXX)"
trap 'rm -rf "$STAGE"' EXIT
# 仓库在 fnOS 上靠 ACL 授权、权限位是 000：先经 tar 规范权限解到暂存目录（cp 出来的副本会是 000）
tar cf - --mode='u=rwX,go=rX' -C "$ROOT" --exclude='reports/tests' --exclude='.phpunit.cache' --exclude='.DS_Store' \
	--exclude="reports/$MANIFEST" reports | tar xf - -C "$STAGE" --no-same-owner --no-same-permissions
chmod -R u+rwX,go+rX "$STAGE/reports"
[ ! -e "$STAGE/reports/tests" ] || die "包里还有 tests/"
LMAN="$STAGE/$MANIFEST"
(cd "$STAGE/reports" && eval "$MD5_LIST_CMD") >"$LMAN"
NFILES="$(wc -l <"$LMAN")"
[ "$NFILES" -gt 0 ] || die "清单为空"
grep -q ' \./appinfo/info\.xml$' "$LMAN" || die "清单里没有 appinfo/info.xml"
cp "$LMAN" "$STAGE/reports/$MANIFEST"
PKG="$STAGE/reports.tar.gz"
tar czf "$PKG" --owner=0 --group=0 --numeric-owner --mode='u=rwX,go=rX' --sort=name -C "$STAGE" reports
# 自检：解包后的文件 = 清单
mkdir "$STAGE/x" && tar xzf "$PKG" -C "$STAGE/x"
cmp -s "$STAGE/x/reports/$MANIFEST" "$LMAN" || die "包内 $MANIFEST 与本地清单不一致"
(cd "$STAGE/x/reports" && eval "$MD5_LIST_CMD") | cmp -s - "$LMAN" || die "包内文件与清单不一致"
rm -rf "$STAGE/x"
PKG_MD5="$(md5sum "$PKG" | cut -d' ' -f1)"
echo "  清单 $NFILES 个文件（+ $MANIFEST），包 $(du -h "$PKG" | cut -f1)，md5 $PKG_MD5"

# ---------------------------------------------------------------- 3b. 与生产对比
log "3b 与生产现有文件对比（$APP）"
ro "cd $APP && $MD5_LIST_CMD" >"$STAGE/remote.md5" || die "读取生产文件清单失败"
awk 'NR==FNR { l[$2] = $1; next } NF { r[$2] = $1 }
	END {
		for (f in r) if (!(f in l)) print "删除", f
		for (f in l) { if (!(f in r)) print "新增", f; else if (l[f] != r[f]) print "修改", f }
	}' "$LMAN" "$STAGE/remote.md5" | LC_ALL=C sort -k1,1 -k2 >"$STAGE/diff.txt"
for k in 删除 新增 修改; do
	n="$(grep -c "^$k " "$STAGE/diff.txt" || true)"
	printf '  将%s的文件：%s 个\n' "$k" "$n"
	grep "^$k " "$STAGE/diff.txt" | sed 's/^[^ ]* \.\//      /' || true
done
echo "  （$MANIFEST 本身为新增；生产里清单外的文件会随整目录替换消失）"

# ---------------------------------------------------------------- 4. 上传 + 暂存
log "4/8 上传并解压到暂存 $STAGE_R/reports（对齐属主/权限/ACL）"
if [ "$DRY" = 1 ]; then
	echo "  [dry-run] cat reports.tar.gz | ssh $NAS_SSH 'mkdir -p $BK_ROOT && cat > $UPLOAD'（之后核对 md5 $PKG_MD5）"
else
	ssh_q "mkdir -p $BK_ROOT && cat > $UPLOAD" <"$PKG"
	[ "$(ro "md5sum $UPLOAD" | cut -d' ' -f1)" = "$PKG_MD5" ] || die "上传后 tar 包 md5 不一致"
	echo "  上传完成，md5 一致"
fi
rw "解压到暂存并对齐权限" "set -e
mkdir -p $STAGE_R
tar xzf $UPLOAD -C $STAGE_R
rm -f $UPLOAD
test -f $STAGE_R/reports/appinfo/info.xml
test -f $STAGE_R/reports/$MANIFEST
$NORMALIZE_SH
norm $STAGE_R/reports $APP
cd $STAGE_R/reports && bad=\$(md5sum -c $MANIFEST 2>&1 | grep -v ': OK\$' || true)
[ -z \"\$bad\" ] || { echo \"\$bad\" | head; echo '暂存目录与清单不一致' >&2; exit 1; }
echo '  暂存目录与清单一致'"

# ---------------------------------------------------------------- 5. 换目录
log "5/8 换目录：reports → $BACKUP，暂存 → reports"
echo "  现有备份：$(ro "ls -1d $BK_ROOT/reports.bak.* 2>/dev/null | tr '\n' ' '" || true)"
echo "  旧脚本留在 /tmp（tmpfs，重启即丢）的备份：$(ro "ls -1d /tmp/reports.bak.* 2>/dev/null | wc -l" || echo '?') 份，新脚本不再往 /tmp 写"
rw "换目录" "set -e
test -d $APP; test -d $STAGE_R/reports
mv $APP $BACKUP
if ! mv $STAGE_R/reports $APP; then mv $BACKUP $APP; echo '换目录失败，已恢复原目录' >&2; exit 1; fi
rmdir $STAGE_R
grep -o '<version>[^<]*' $APP/appinfo/info.xml"
if [ "$DRY" = 0 ]; then
	bad="$(unreadable)"
	if [ -n "$bad" ]; then
		echo "$bad" | sed 's/^/    /'
		ssh_q "set -e; mv $APP $BK_ROOT/.failed-$TS; mv $BACKUP $APP" </dev/null
		die "容器里 www-data 读不到以上文件，已换回原目录（新目录留在 $BK_ROOT/.failed-$TS 供排查）"
	fi
	echo "  容器内 www-data 可读全部文件"
else
	echo "  [dry-run] 之后检查：docker exec -u www-data $CONTAINER find $APP_IN_CONTAINER ! -readable 为空，否则立即换回"
fi

# ---------------------------------------------------------------- 6. 迁移 + 重启
log "6/8 occ upgrade + docker restart $CONTAINER"
rw "迁移" "$OCC upgrade"
rw "重启容器" "$DOCKER restart $CONTAINER >/dev/null"
if [ "$DRY" = 0 ]; then
	wait_up || die "容器未恢复或仍需升级；回滚：scripts/deploy.sh --rollback $TS"
	echo "  容器已恢复，needsDbUpgrade=false"
fi

# ---------------------------------------------------------------- 7. 清单核对
log "7/8 按 $MANIFEST 逐文件核对 md5（+ 无清单外文件）"
if [ "$DRY" = 1 ]; then
	echo "  [dry-run] 部署后：生产 find|md5sum 清单必须与本地 $MANIFEST 逐行一致（$NFILES 个文件）"
else
	ro "cd $APP && $MD5_LIST_CMD" >"$STAGE/after.md5" || die "读取生产文件清单失败"
	if cmp -s "$STAGE/after.md5" "$LMAN"; then
		echo "  一致：$NFILES 个文件 md5 全部相同，无多余文件"
	else
		diff "$LMAN" "$STAGE/after.md5" | head -40 | sed 's/^/    /'
		die "部署后与清单不一致；回滚：scripts/deploy.sh --rollback $TS"
	fi
fi

# ---------------------------------------------------------------- 8. app:list + 清理旧备份
log "8/8 occ app:list；只保留最近 $KEEP 份备份"
ro "$OCC app:list" | grep -i 'reports:' | sed 's/^/  当前 /' || true
rw "清理旧备份" "for old in \$(ls -1d $BK_ROOT/reports.bak.* 2>/dev/null | grep -E '$BAK_RE' | sort -r | tail -n +$((KEEP + 1))); do rm -rf \"\$old\"; echo \"  清理旧备份 \$old\"; done"

# ---------------------------------------------------------------- 9. 发布记录 + git tag
# 都不阻断部署：这步失败只影响可追溯性，不影响已经在跑的生产。
if [ "$DRY" = 0 ]; then
	log "9/9 发布记录 + git tag"
	REL_AT="$(TZ=Asia/Shanghai date '+%Y-%m-%d %H:%M')"
	REL_SHA="$(git -C "$ROOT" rev-parse --short HEAD 2>/dev/null || echo '?')"
	REL_FILE="$ROOT/docs/RELEASES.md"
	if [ -f "$REL_FILE" ]; then
		printf '| %s | %s | %s | %s |\n' "$LOCAL_VER" "$REL_AT" "$REL_SHA" "$TS" >>"$REL_FILE" \
			&& echo "  已追加到 docs/RELEASES.md（记得提交）" \
			|| echo "  [警告] 写发布记录失败" >&2
	else
		echo "  [警告] $REL_FILE 不存在，跳过记录" >&2
	fi
	if git -C "$ROOT" rev-parse -q --verify "refs/tags/v$LOCAL_VER" >/dev/null 2>&1; then
		echo "  tag v$LOCAL_VER 已存在，跳过"
	elif git -C "$ROOT" tag -a "v$LOCAL_VER" -m "部署 $LOCAL_VER（$REL_AT，备份 $TS）" 2>/dev/null; then
		echo "  已打 tag v$LOCAL_VER（发布：git push origin v$LOCAL_VER）"
	else
		echo "  [警告] 打 tag 失败（仓库权限），不影响部署" >&2
	fi
fi

if [ "$DRY" = 1 ]; then
	if [ "$VERSION_OK" = 0 ]; then
		log "DRY-RUN 结束：版本检查未通过，真实部署会在第 1 步中止（退出码 3）"
		exit 3
	fi
	log "DRY-RUN 结束：生产未改动"
else
	log "部署完成：$LOCAL_VER（备份 $BACKUP；回滚：scripts/deploy.sh --rollback $TS）"
	echo "提醒：部署后打一遍接口（HANDOFF §7.4），或跑 scripts/verify.sh"
fi
