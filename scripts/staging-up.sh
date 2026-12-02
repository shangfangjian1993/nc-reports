#!/usr/bin/env bash
# 启动 / 改挂 fnOS 上的 Nextcloud staging 实例，并把 reports 应用的库表迁移到挂载版本。幂等。
#
# 用法（staging 多代理共用，必须整段持锁）：
#   flock ~/ncr-staging/.lock -c 'scripts/staging-up.sh ~/ncr-wt/<name>/reports && <命令>'
#
#   scripts/staging-up.sh                       # 挂本 worktree 的 reports/
#   scripts/staging-up.sh ~/ncr-wt/foo/reports  # 改挂某个 worktree 的 reports/
#   scripts/staging-up.sh --reset-app [DIR]     # 强制清掉 reports 的表与 appconfig 后重装
#   scripts/staging-up.sh --keep-data [DIR]     # 迁移不匹配时报错退出，绝不清数据
#   NCR_APP_DIR=~/ncr-wt/foo/reports scripts/staging-up.sh
#
# 迁移处理（1.31 线有 7 个迁移；旧 1.11 线有 5 个同名但内容不同的迁移）：
#   - 每次成功后把「迁移文件名 → sha1」记在 appconfig（appid=ncr_staging, key=reports_migrations）。
#   - 下次 up 时，库里已执行过的迁移只要有一个在挂载目录里不存在、内容变了、或来历不明
#     （没有记录，比如旧线脚本装的），就判定「库表与代码不是一条线」→ 自动重装：
#     app:disable → DROP oc_msflreport_* 与 oc_msfl_roles（1.32 岗位表）→ 删 oc_migrations / oc_appconfig / oc_preferences /
#     oc_jobs / oc_notifications 里 reports 的行 → app:enable（按当前代码全新建表）。
#     重装会清空 staging 的业务数据与组织配置，跑完请再跑 scripts/staging-seed.sh。
#     Nextcloud 用户与群组不动；容器不 down。
#   - 同一条线只是版本号前进：occ upgrade 跑新增迁移，数据保留。
#   - 同一条线但版本号后退（别的分支刚升过版本再挂回）：把 installed_version 设回代码版本，数据保留。
#   调用约定（sanity.sh 等依赖）：scripts/staging-up.sh <app目录>，app 目录是某个 worktree 的 reports/。
#
# 环境变量（都有默认值）：STAGING_DIR（~/ncr-staging）、STAGING_PORT（18088）、
#   MIRROR_PREFIX（docker.m.daocloud.io/library/）、NC_IMAGE、DB_IMAGE。
# 密码在 $STAGING_DIR/.env（首次运行自动生成，chmod 600，不进仓库，脚本不打印）。
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
STAGING_DIR="${STAGING_DIR:-$HOME/ncr-staging}"
PORT="${STAGING_PORT:-18088}"
MIRROR_PREFIX="${MIRROR_PREFIX:-docker.m.daocloud.io/library/}"
NC_IMAGE="${NC_IMAGE:-${MIRROR_PREFIX}nextcloud:35-apache}"
DB_IMAGE="${DB_IMAGE:-${MIRROR_PREFIX}mariadb:10.11}"
PROJECT=ncr-staging
APPC=ncr-staging-app-1
DBC=ncr-staging-db-1

MODE=auto
ARG_DIR=""
for a in "$@"; do
	case "$a" in
		--reset-app) MODE=reset ;;
		--keep-data) MODE=keep ;;
		-h|--help) sed -n '2,30p' "$0"; exit 0 ;;
		-*) echo "!! 未知参数 $a" >&2; exit 2 ;;
		*) ARG_DIR="$a" ;;
	esac
done
APP_DIR="${ARG_DIR:-${NCR_APP_DIR:-$ROOT/reports}}"

log() { printf '==> %s\n' "$*"; }
die() { printf '!! %s\n' "$*" >&2; exit 1; }

[ -d "$APP_DIR" ] || die "$APP_DIR 不存在"
APP_DIR="$(cd "$APP_DIR" && pwd)"
[ -f "$APP_DIR/appinfo/info.xml" ] || die "$APP_DIR 不是 reports 应用目录（缺 appinfo/info.xml）——新线的应用目录是 reports/，旧线才是 app/"
grep -q '<id>reports</id>' "$APP_DIR/appinfo/info.xml" || die "$APP_DIR/appinfo/info.xml 的 id 不是 reports"
APP_VERSION="$(python3 -c 'import re,sys;print(re.search(r"<version>([^<]+)</version>",open(sys.argv[1],encoding="utf-8").read()).group(1))' "$APP_DIR/appinfo/info.xml")"

mkdir -p "$STAGING_DIR"/{html/custom_apps/reports,shots,php}
cd "$STAGING_DIR"
touch .lock
if flock -n .lock true 2>/dev/null; then
	printf '!! 提醒：没有持有 %s/.lock。staging 多代理共用，请用 flock 包住 up 与后续命令。\n' "$STAGING_DIR" >&2
fi

# ---- 1. 机密：只在首次生成 -------------------------------------------------
gen() { python3 -c 'import secrets,string;a=string.ascii_letters+string.digits;print("".join(secrets.choice(a) for _ in range(20)))'; }
if [ ! -f .env ]; then
	log "生成 $STAGING_DIR/.env"
	( umask 077; cat > .env <<EOF
# ncr-staging 机密（仅 fnOS 本机，不进仓库）
NC_ADMIN_USER=admin
NC_ADMIN_PASSWORD=$(gen)
# 所有种子账号（gm / am / …）共用的测试密码
NC_TEST_PASSWORD=Stg-$(gen)
MARIADB_ROOT_PASSWORD=$(gen)
MARIADB_PASSWORD=$(gen)
EOF
	)
fi
chmod 600 .env

# ---- 2. 运行参数（非机密，每次覆盖） --------------------------------------
cat > runtime.env <<EOF
# 由 staging-up.sh 生成，勿手改
APP_DIR=$APP_DIR
STAGING_PORT=$PORT
NC_IMAGE=$NC_IMAGE
DB_IMAGE=$DB_IMAGE
RUN_UID=$(id -u)
RUN_GID=$(id -g)
EOF

# staging 专用 PHP 配置：打开时间戳校验（生产是 Off）
cat > php/zz-staging.ini <<'EOF'
opcache.validate_timestamps=1
opcache.revalidate_freq=0
memory_limit=512M
upload_max_filesize=64M
post_max_size=64M
EOF

# ---- 3. compose 文件（每次覆盖，真相在本脚本） ----------------------------
# fnOS 的仓库目录靠 ACL 授权给 uid 1000，容器内 www-data(33) 读不到 bind mount，
# 所以 app 容器以宿主 uid:gid 运行，html 用宿主目录而不是命名卷。
cat > compose.yaml <<'EOF'
name: ncr-staging
services:
  db:
    image: ${DB_IMAGE}
    restart: unless-stopped
    command: --transaction-isolation=READ-COMMITTED --character-set-server=utf8mb4 --collation-server=utf8mb4_general_ci
    environment:
      MARIADB_ROOT_PASSWORD: ${MARIADB_ROOT_PASSWORD}
      MARIADB_DATABASE: nextcloud
      MARIADB_USER: nextcloud
      MARIADB_PASSWORD: ${MARIADB_PASSWORD}
      TZ: Asia/Shanghai
    volumes:
      - db:/var/lib/mysql
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 5s
      timeout: 5s
      retries: 30
  app:
    image: ${NC_IMAGE}
    restart: unless-stopped
    user: "${RUN_UID}:${RUN_GID}"
    depends_on:
      db:
        condition: service_healthy
    ports:
      - "127.0.0.1:${STAGING_PORT}:80"
    environment:
      MYSQL_HOST: db
      MYSQL_DATABASE: nextcloud
      MYSQL_USER: nextcloud
      MYSQL_PASSWORD: ${MARIADB_PASSWORD}
      NEXTCLOUD_ADMIN_USER: ${NC_ADMIN_USER}
      NEXTCLOUD_ADMIN_PASSWORD: ${NC_ADMIN_PASSWORD}
      NEXTCLOUD_TRUSTED_DOMAINS: "localhost 127.0.0.1"
      TZ: Asia/Shanghai
    volumes:
      - ./html:/var/www/html
      - ${APP_DIR}:/var/www/html/custom_apps/reports:ro
      - ./php/zz-staging.ini:/usr/local/etc/php/conf.d/zz-staging.ini:ro
volumes:
  db:
EOF

dc() { docker compose -p "$PROJECT" --env-file .env --env-file runtime.env -f compose.yaml "$@"; }

for img in "$NC_IMAGE" "$DB_IMAGE"; do
	docker image inspect "$img" >/dev/null 2>&1 || { log "拉取 $img"; docker pull "$img"; }
done

# 只有挂载 / 镜像变了 compose 才会重建 app 容器；数据（db 卷、html/）不动。从不 down。
log "启动（app 挂载 $APP_DIR → custom_apps/reports:ro，版本 $APP_VERSION）"
dc up -d --remove-orphans

occ() { docker exec -i "$APPC" php /var/www/html/occ "$@"; }
dbq() { docker exec -i -e MYSQL_PWD "$DBC" mariadb -unextcloud nextcloud -N -B; }
export MYSQL_PWD
MYSQL_PWD="$(grep '^MARIADB_PASSWORD=' .env | cut -d= -f2-)"

log "等待 Nextcloud 就绪"
for i in $(seq 1 120); do
	if out="$(curl -fsS "http://127.0.0.1:$PORT/status.php" 2>/dev/null)" && grep -q '"installed":true' <<<"$out"; then
		break
	fi
	[ "$i" = 120 ] && { dc logs --tail 60 app; die "等待超时"; }
	sleep 3
done
log "status: $out"

# ---- 4. reports 应用：判断迁移是否同线，必要时重装 ------------------------
CUR_MAP="$(python3 - "$APP_DIR/lib/Migration" <<'PY'
import hashlib, json, os, re, sys
d = sys.argv[1]
out = {}
for f in sorted(os.listdir(d)):
    m = re.match(r"Version(\w+)\.php$", f)
    if m:
        out[m.group(1)] = hashlib.sha1(open(os.path.join(d, f), "rb").read()).hexdigest()
print(json.dumps(out, sort_keys=True))
PY
)"
APPLIED="$(echo "SELECT version FROM oc_migrations WHERE app='reports' ORDER BY version" | dbq | tr '\n' ' ')"
STORED="$(occ config:app:get ncr_staging reports_migrations 2>/dev/null || true)"
VERDICT="$(CUR_MAP="$CUR_MAP" APPLIED="$APPLIED" STORED="$STORED" python3 <<'PY'
import json, os
cur = json.loads(os.environ["CUR_MAP"])
applied = os.environ["APPLIED"].split()
try:
    stored = json.loads(os.environ["STORED"] or "{}")
except ValueError:
    stored = {}
bad = []
for v in applied:
    if v not in cur:
        bad.append(f"{v}（代码里没有）")
    elif v not in stored:
        bad.append(f"{v}（来历不明）")
    elif stored[v] != cur[v]:
        bad.append(f"{v}（内容变了）")
print("ok" if not bad else "mismatch " + "；".join(bad))
PY
)"
INSTALLED="$(occ config:app:get reports installed_version 2>/dev/null || true)"
log "库里 reports：版本 ${INSTALLED:-未安装}，已执行迁移 $(wc -w <<<"$APPLIED") 个；挂载代码 $APP_VERSION，迁移 $(python3 -c 'import json,sys;print(len(json.loads(sys.argv[1])))' "$CUR_MAP") 个"

reset_app() {
	log "重装 reports：清表 + 清 reports 的 appconfig / 迁移记录 / 后台任务（用户与群组不动）"
	occ app:disable reports >/dev/null 2>&1 || true
	tables="$(echo "SELECT table_name FROM information_schema.tables WHERE table_schema='nextcloud' AND (table_name LIKE 'oc\\_msflreport\\_%' OR table_name='oc_msfl_roles')" | dbq | tr '\n' ' ')"
	{
		for t in $tables; do echo "DROP TABLE IF EXISTS \`$t\`;"; done
		echo "DELETE FROM oc_migrations WHERE app='reports';"
		echo "DELETE FROM oc_appconfig WHERE appid IN ('reports','ncr_staging');"
		echo "DELETE FROM oc_preferences WHERE appid='reports';"
		echo "DELETE FROM oc_jobs WHERE class LIKE 'OCA\\\\\\\\MsflReport\\\\\\\\%';"
		echo "DELETE FROM oc_notifications WHERE app='reports';"
	} | dbq
	log "  已删表：${tables:-（无）}"
	# APCu / opcache 里可能还缓存着旧的 appconfig 与类：重启容器进程（不是重建容器）
	docker restart "$APPC" >/dev/null
	for i in $(seq 1 60); do
		curl -fsS "http://127.0.0.1:$PORT/status.php" 2>/dev/null | grep -q '"installed":true' && break
		sleep 2
	done
}

case "$MODE:$VERDICT" in
	reset:*) reset_app ;;
	auto:ok|keep:ok) ;;
	auto:mismatch*) log "迁移不同线：${VERDICT#mismatch }"; reset_app ;;
	keep:mismatch*) die "迁移不同线（${VERDICT#mismatch }），--keep-data 下不清数据。去掉该参数或用 --reset-app" ;;
esac

# 降级（库里 installed_version 高于挂载代码，常见于别的分支刚升过版本号再挂回 main）：
# 迁移已判定同线，直接把 installed_version 设回代码版本，免得 Nextcloud 拒绝或走 upgrade。
INSTALLED="$(occ config:app:get reports installed_version 2>/dev/null || true)"
if [ -n "$INSTALLED" ] && python3 -c 'import sys
v=lambda s:[int(x) for x in s.split(".") if x.isdigit()]
sys.exit(0 if v(sys.argv[1])>v(sys.argv[2]) else 1)' "$INSTALLED" "$APP_VERSION"; then
	log "降级：库里 $INSTALLED > 代码 $APP_VERSION，installed_version 设回 $APP_VERSION"
	occ config:app:set reports installed_version --value="$APP_VERSION" >/dev/null
fi

occ app:enable reports
if occ status --output=json | grep -q '"needsDbUpgrade":true'; then
	log "检测到应用版本变化，执行 occ upgrade"
	occ upgrade
	docker restart "$APPC" >/dev/null
	for i in $(seq 1 60); do
		curl -fsS "http://127.0.0.1:$PORT/status.php" 2>/dev/null | grep -q '"installed":true' && break
		sleep 2
	done
fi

# 校验：代码里的迁移都执行了、表都在
APPLIED="$(echo "SELECT version FROM oc_migrations WHERE app='reports' ORDER BY version" | dbq | tr '\n' ' ')"
CUR_MAP="$CUR_MAP" APPLIED="$APPLIED" python3 <<'PY' || die "迁移没有全部执行"
import json, os, sys
cur = set(json.loads(os.environ["CUR_MAP"]))
applied = set(os.environ["APPLIED"].split())
miss = sorted(cur - applied)
if miss:
    print("!! 未执行：", " ".join(miss), file=sys.stderr)
    sys.exit(1)
PY
occ config:app:set ncr_staging reports_migrations --value="$CUR_MAP" >/dev/null
log "reports $(occ config:app:get reports installed_version)；表：$(echo "SELECT GROUP_CONCAT(table_name ORDER BY table_name SEPARATOR ' ') FROM information_schema.tables WHERE table_schema='nextcloud' AND (table_name LIKE 'oc\\_msflreport\\_%' OR table_name='oc_msfl_roles')" | dbq)"
# ---- 5. 系统配置（放在应用迁移之后：needsDbUpgrade 时 occ 只开放少量命令，读回的值会混进提示） -----------------------------------------------------------
occ config:system:set overwrite.cli.url --value="http://127.0.0.1:$PORT" >/dev/null
occ config:system:set trusted_domains 0 --value=localhost >/dev/null
occ config:system:set trusted_domains 1 --value=127.0.0.1 >/dev/null
occ config:system:set default_language --value=zh_CN >/dev/null
occ config:system:set default_locale --value=zh_CN >/dev/null
occ config:system:set default_phone_region --value=CN >/dev/null
occ config:system:set default_timezone --value=Asia/Shanghai >/dev/null
occ config:system:set loglevel --value=2 --type=integer >/dev/null
occ config:system:set auth.bruteforce.protection.enabled --value=false --type=boolean >/dev/null
occ config:system:set ratelimit.protection.enabled --value=false --type=boolean >/dev/null
# 外观对齐生产：纯色背景 #2d73be、禁用户自选主题（cachebuster 只在值变化时才加，保持幂等）
theme_changed=0
setapp() {
	local cur
	cur="$(occ config:app:get "$1" "$2" 2>/dev/null || true)"
	if [ "$cur" != "$3" ]; then occ config:app:set "$1" "$2" --value="$3" >/dev/null; theme_changed=1; fi
}
setapp theming name msflcloud
setapp theming backgroundMime backgroundColor
setapp theming background_color '#2d73be'
setapp theming disable-user-theming true
if [ "$theme_changed" = 1 ]; then
	cb="$(occ config:app:get theming cachebuster 2>/dev/null || echo 0)"
	occ config:app:set theming cachebuster --value="$(( ${cb:-0} + 1 ))" >/dev/null
fi
for a in firstrunwizard nextcloud_announcements recommendations; do
	occ app:disable "$a" >/dev/null 2>&1 || true
done

log "就绪：http://127.0.0.1:$PORT  （仅本机；别处访问用 ssh -L $PORT:127.0.0.1:$PORT）"
log "种子数据：scripts/staging-seed.sh；权限巡检：scripts/permcheck.sh；截图：scripts/staging-shot.sh / staging-shots-v131.sh"
