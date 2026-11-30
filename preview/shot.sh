#!/bin/bash
# 预览截图 + 溢出探针
# 用法: preview/shot.sh [输出目录]
# 依赖: chromium（/usr/bin/chromium），不需要网络
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
OUT="${1:-$HERE/shots}"
mkdir -p "$OUT"

PAGES="dashboard reports projects project team settings"
WIDTHS="768 1024 1440"
NARROW="390 420"
ROLES="gm am"

CHROME="${CHROME:-/usr/bin/chromium}"
if [ ! -x "$CHROME" ]; then
	echo "找不到 chromium：$CHROME" >&2
	exit 1
fi

# chromium 在这个沙箱里需要独立的 user-data-dir 和 HOME，
# 否则 crashpad 会报 "--database is required" 直接退出。
WORK="$(mktemp -d)"
export HOME="$WORK"
export XDG_CONFIG_HOME="$WORK/.config"
export XDG_CACHE_HOME="$WORK/.cache"
mkdir -p "$XDG_CONFIG_HOME" "$XDG_CACHE_HOME"
CHROME_FLAGS="--headless=new --disable-gpu --no-sandbox --disable-dev-shm-usage
	--disable-crash-reporter --disable-breakpad --no-first-run
	--user-data-dir=$WORK/c --force-device-scale-factor=1 --hide-scrollbars"

# 起一个静态文件服务（预览页用 file:// 打开也能跑，但 fetch 的相对路径更稳）
PORT="${PORT:-8899}"
if ! curl -s -o /dev/null "http://127.0.0.1:$PORT/preview/index.html"; then
	python3 -m http.server "$PORT" --directory "$(cd "$HERE/.." && pwd)" >/dev/null 2>&1 &
	SERVER_PID=$!
	trap 'kill $SERVER_PID 2>/dev/null' EXIT
	sleep 1
fi

shot() {
	local url="$1" file="$2" w="$3" h="$4"
	$CHROME $CHROME_FLAGS --virtual-time-budget=2500 \
		--window-size="$w,$h" --screenshot="$file" "$url" >/dev/null 2>&1
}

probe() {
	local url="$1" w="$2"
	$CHROME $CHROME_FLAGS --virtual-time-budget=2500 \
		--window-size="$w,900" --dump-dom "$url" 2>/dev/null \
		| python3 -c "
import sys, re, html
d = sys.stdin.read()
m = re.search(r'<pre id=\"mrf-probe\"[^>]*>(.*?)</pre>', d, re.S)
if not m:
    print('   (没有探针输出，DOM 长度 ' + str(len(d)) + ')')
else:
    for line in html.unescape(m.group(1)).strip().split(chr(10)):
        print('   ' + line)
"
}

# 窄屏走 iframe 壳：chromium headless 的最小视口是 500px，
# 直接设 --window-size=390 会被撑到 500，断点测试就不准了。
probe_narrow() {
	local page="$1" role="$2" w="$3" tab="$4"
	local url="http://127.0.0.1:$PORT/preview/mobile.html?w=$w&h=820&page=$page&role=$role&probe=1"
	[ -n "$tab" ] && url="$url&tab=$tab"
	$CHROME $CHROME_FLAGS --virtual-time-budget=4000 \
		--window-size=900,1000 --dump-dom "$url" 2>/dev/null \
		| python3 -c "
import sys, re, html
d = sys.stdin.read()
m = re.search(r'<pre id=\"mrf-probe\"[^>]*>(.*?)</pre>', d, re.S)
if not m:
    print('   (没有探针输出，DOM 长度 ' + str(len(d)) + ')')
else:
    for line in html.unescape(m.group(1)).strip().split(chr(10)):
        print('   ' + line)
"
}

FAIL=0
for role in $ROLES; do
	for page in $PAGES; do
		# 宽屏：直接开
		for w in $WIDTHS; do
			URL="http://127.0.0.1:$PORT/preview/index.html?page=$page&role=$role&probe=1"
			[ "$page" = "settings" ] && URL="$URL&tab=members"
			F="$OUT/${role}-${page}-${w}.png"
			shot "$URL" "$F" "$w" 900
			echo "== $role / $page / ${w}px =="
			probe "$URL" "$w" | tee /tmp/probe.txt
			if grep -q "OVF" /tmp/probe.txt; then
				FAIL=$((FAIL + 1))
				echo "   >>> 有溢出"
			fi
		done
		# 窄屏：走 iframe
		for w in $NARROW; do
			URL="http://127.0.0.1:$PORT/preview/mobile.html?w=$w&h=820&page=$page&role=$role&probe=1"
			[ "$page" = "settings" ] && URL="$URL&tab=members"
			F="$OUT/${role}-${page}-${w}.png"
			shot "$URL" "$F" 900 1000
			echo "== $role / $page / ${w}px (窄屏) =="
			probe_narrow "$page" "$role" "$w" "$( [ "$page" = "settings" ] && echo members )" | tee /tmp/probe.txt
			if grep -q "OVF" /tmp/probe.txt; then
				FAIL=$((FAIL + 1))
				echo "   >>> 有溢出"
			fi
		done
	done
done

echo
echo "截图目录：$OUT"
[ "$FAIL" -eq 0 ] && echo "全部宽度无横向溢出" || echo "有 $FAIL 处溢出"
exit $((FAIL > 0))
