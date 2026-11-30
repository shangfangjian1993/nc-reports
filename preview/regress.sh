#!/bin/bash
# 密集宽度回归：在每个断点两侧与常见设备宽度上跑溢出探针
# 用法: preview/regress.sh [角色]
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
ROLE="${1:-gm}"
PAGES="dashboard reports projects project team settings"
WIDTHS="320 360 375 390 414 420 480 500 520 540 600 620 640 700 760 780 800 820 860 900 960 1023 1024 1100 1280 1440"

CHROME="${CHROME:-/usr/bin/chromium}"
WORK="$(mktemp -d)"
export HOME="$WORK" XDG_CONFIG_HOME="$WORK/.config" XDG_CACHE_HOME="$WORK/.cache"
mkdir -p "$XDG_CONFIG_HOME" "$XDG_CACHE_HOME"
FLAGS="--headless=new --disable-gpu --no-sandbox --disable-dev-shm-usage
	--disable-crash-reporter --disable-breakpad --no-first-run
	--user-data-dir=$WORK/c --force-device-scale-factor=1 --hide-scrollbars"

PORT="${PORT:-8898}"
python3 -m http.server "$PORT" --directory "$(cd "$HERE/.." && pwd)" >/dev/null 2>&1 &
SRV=$!
trap 'kill $SRV 2>/dev/null; rm -rf "$WORK"' EXIT
sleep 1

# 窄于 500 时走 iframe 壳（chromium headless 最小视口 500）
run() {
	local page="$1" role="$2" w="$3" tab="$4"
	local url flags
	if [ "$w" -lt 500 ]; then
		url="http://127.0.0.1:$PORT/preview/mobile.html?w=$w&h=900&page=$page&role=$role&probe=1"
		[ -n "$tab" ] && url="$url&tab=$tab"
		flags="--window-size=900,1000"
	else
		url="http://127.0.0.1:$PORT/preview/index.html?page=$page&role=$role&probe=1"
		[ -n "$tab" ] && url="$url&tab=$tab"
		flags="--window-size=$w,900"
	fi
	$CHROME $FLAGS --virtual-time-budget=3500 $flags --dump-dom "$url" 2>/dev/null \
		| python3 -c "
import sys, re, html
d = sys.stdin.read()
m = re.search(r'<pre id=\"mrf-probe\"[^>]*>(.*?)</pre>', d, re.S)
if not m:
    print('NOPROBE')
else:
    t = html.unescape(m.group(1))
    bad = [l for l in t.split(chr(10)) if 'OVF' in l]
    if bad:
        print('OVF | ' + ' ;; '.join(bad[:3]))
    else:
        g = [l for l in t.split(chr(10)) if l.startswith('GRID')]
        print('OK | ' + ' ;; '.join(g))
"
}

echo "角色: $ROLE"
BAD=0
for page in $PAGES; do
	TAB=""
	[ "$page" = "settings" ] && TAB="members"
	for w in $WIDTHS; do
		OUT="$(run "$page" "$ROLE" "$w" "$TAB")"
		if [ "$OUT" = "NOPROBE" ]; then
			echo "  $page/${w}px  NOPROBE（探针没跑起来）"
			BAD=$((BAD + 1))
		elif [[ "$OUT" == OVF* ]]; then
			echo "  $page/${w}px  ${OUT:0:150}"
			BAD=$((BAD + 1))
		fi
	done
	echo "  $page 完成"
done

echo
if [ "$BAD" -eq 0 ]; then
	echo "全部宽度 × $PAGES 页：无溢出"
else
	echo "$BAD 处问题"
fi
exit $((BAD > 0))
