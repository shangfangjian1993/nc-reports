#!/bin/bash
# 静态自检：抓那些 php -l 抓不到、但会让线上 500 的问题。
# 全部在 fnOS 本机 / staging 容器里跑，不碰生产。
#
# 1. 类是否真的存在（php -l 只查语法，不查类）
# 2. 路由指向的方法是否都有 #[NoAdminRequired]
# 3. 控制器里用到的短类名是否都有对应的 use
# 4. 路由 → 控制器 → 方法 三者对得上
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
APPROOT="$(cd "$HERE/.." && pwd)"
APP="$APPROOT/reports"
FAIL=0

ok()  { printf '  \033[32m✓\033[0m %s\n' "$1"; }
bad() { printf '  \033[31m✗\033[0m %s\n' "$1"; FAIL=$((FAIL + 1)); }

echo "== 1. 控制器里的短类名都有 use 吗 =="
python3 - "$APP" <<'PYEOF'
import re, sys, os, glob
app = sys.argv[1]
fails = []
for path in glob.glob(os.path.join(app, 'lib', 'Controller', '*.php')):
    s = open(path, 'rb').read().decode('utf-8')
    body = s.split('class ', 1)[-1]
    imports = dict()
    for m in re.finditer(r'^use\s+([\w\\]+)(?:\s+as\s+(\w+))?;', s, re.M):
        fq = m.group(1)
        alias = m.group(2) or fq.split('\\')[-1]
        imports[alias] = fq
    # 找出参数/返回类型里的短类名
    types = set(re.findall(r'(?:\\?[\w\\]+\s+)?\b([A-Z]\w+)\s+\$', body))
    types |= set(re.findall(r'\)\s*:\s*([A-Z]\w+)', body))
    for t in sorted(types):
        if t in ('self', 'static', 'array', 'string', 'int', 'bool', 'float', 'void', 'mixed', 'null',
                 'Throwable', 'Exception', 'Error', 'DateTime', 'DateTimeImmutable', 'DateTimeZone',
                 'Closure', 'Generator', 'Traversable', 'Countable', 'JsonSerializable'):
            continue
        if t in imports:
            continue
        # 同命名空间下的类（Service / Db 下的）也要看
        hits = glob.glob(os.path.join(app, 'lib', '**', t + '.php'), recursive=True)
        if hits:
            # 同命名空间直接可见，不算错
            if not any(('/'.t+'.php') in h.replace('\\', '/') for h in hits):
                fails.append('%s: %s 没有 use（但同名类存在于 %s）' % (os.path.basename(path), t, hits[0]))
            continue
        if t == 'IRequest' or t == 'Controller' or t == 'Http':
            continue
        fails.append('%s: 类型 %s 既没有 use 也找不到类文件' % (os.path.basename(path), t))
if fails:
    for f in fails:
        print('    ' + f)
    sys.exit(1)
print('    全部短类名都有来源')
PYEOF
if [ $? -eq 0 ]; then ok "短类名检查通过"; else bad "短类名检查有遗漏"; fi

echo
echo "== 1b. 控制器引用的类真的存在吗（staging 容器）=="
# 在 fnOS 的 staging 容器里（app 挂到本工作副本的 reports/）用 PHP 反射把控制器类都加载一遍：
# 类不存在 / 类型提示指向不存在的类，这里就会炸。不碰生产。
# staging 多代理共用：持 ~/ncr-staging/.lock，在锁内先 staging-up.sh 改挂本工作副本，再检查。
# 环境变量：STAGING_UP（默认 scripts/staging-up.sh）、STAGING_DIR（默认 ~/ncr-staging）、
#   STAGING_CONTAINER（默认 ncr-staging-app-1）、SKIP_CLASS_CHECK=1 跳过
STAGING_DIR="${STAGING_DIR:-$HOME/ncr-staging}"
STAGING_UP="${STAGING_UP:-$HERE/staging-up.sh}"
APPC="${STAGING_CONTAINER:-ncr-staging-app-1}"
CLASS_PHP="$(cat <<'PHPEOF'
<?php
require_once '/var/www/html/lib/base.php';
$app = \OCP\Server::get(\OCP\App\IAppManager::class);
if (!in_array('reports', $app->getInstalledApps(), true)) {
	echo "加载失败: reports 应用没有安装\n";
	exit;
}
$n = 0;
foreach (glob('/var/www/html/custom_apps/reports/lib/Controller/*.php') as $f) {
	$cls = 'OCA\\MsflReport\\Controller\\' . basename($f, '.php');
	if (!class_exists($cls)) {
		if (trait_exists($cls) || interface_exists($cls)) { continue; }
		echo "加载失败: $cls\n";
		continue;
	}
	$n++;
	$rc = new ReflectionClass($cls);
	foreach ($rc->getMethods() as $m) {
		foreach ($m->getParameters() as $p) {
			$t = $p->getType();
			if (!$t) { continue; }
			$types = $t instanceof ReflectionNamedType ? [$t] : (($t instanceof ReflectionUnionType || $t instanceof ReflectionIntersectionType) ? $t->getTypes() : []);
			foreach ($types as $nt) {
				$name = $nt->getName();
				if ($nt->isBuiltin() || in_array($name, ['self', 'static', 'parent'], true)) { continue; }
				if (!class_exists($name) && !interface_exists($name)) {
					echo "类型不存在: {$cls}::{$m->getName()}() 参数 \${$p->getName()} -> {$name}\n";
				}
			}
		}
	}
}
echo "已检查 $n 个控制器类\n";
PHPEOF
)"
if [ "${SKIP_CLASS_CHECK:-0}" = 1 ]; then
  OUT="（跳过：SKIP_CLASS_CHECK=1）"
elif [ -w "$STAGING_DIR" ] && [ -f "$STAGING_UP" ]; then
  UPLOG="$(mktemp /tmp/msfl-sanity-up.XXXXXX)"
  # 首选：锁内改挂本工作副本 → 确认挂载源 → 跑反射检查
  OUT="$(printf '%s\n' "$CLASS_PHP" | flock "$STAGING_DIR/.lock" bash -c '
    set -e
    bash "$1" "$2" </dev/null >"$3" 2>&1 || { echo "加载失败: staging-up.sh 失败，日志 $3"; exit 0; }
    src="$(docker inspect -f "{{range .Mounts}}{{if eq .Destination \"/var/www/html/custom_apps/reports\"}}{{.Source}}{{end}}{{end}}" "$4")"
    [ "$(cd "$src" && pwd -P)" = "$(cd "$2" && pwd -P)" ] || { echo "加载失败: staging 挂载的是 $src，不是 $2"; exit 0; }
    docker exec -i "$4" php
  ' _ "$STAGING_UP" "$APP" "$UPLOG" "$APPC" 2>&1)"
  echo "$OUT" | grep -q "staging-up.sh 失败" || rm -f "$UPLOG"
elif docker inspect "$APPC" >/dev/null 2>&1; then
  # 退路：staging 目录不可写时，把当前代码送进容器 /tmp 跑反射。
  # 不改共享 staging 状态、不需要 flock，多代理可并行。
  CLASS_FILE="$(mktemp /tmp/msfl-class.XXXXXX.php)"
  printf '%s\n' "$CLASS_PHP" > "$CLASS_FILE"
  OUT="$(bash "$HERE/class-check-standalone.sh" "$APP" "$APPC" "$CLASS_FILE" 2>&1)"
  rm -f "$CLASS_FILE"
else
  OUT="加载失败: 找不到 $STAGING_UP，且容器 $APPC 不在运行（设 STAGING_UP / STAGING_DIR，或 SKIP_CLASS_CHECK=1 跳过）"
fi
if echo "$OUT" | grep -qE "加载失败|类型不存在"; then
  echo "$OUT" | grep -E "加载失败|类型不存在" | sed 's/^/    /'
  bad "类 / 类型提示有问题"
elif [ "$OUT" = "（跳过：SKIP_CLASS_CHECK=1）" ]; then
  ok "类检查跳过（SKIP_CLASS_CHECK=1）"
elif echo "$OUT" | grep -q "已检查"; then
  ok "所有控制器类与参数类型都能加载（$(echo "$OUT" | grep -o '已检查 [0-9]* 个控制器类')）"
else
  echo "$OUT" | tail -5 | sed 's/^/    /'
  bad "类检查没有跑完"
fi

echo
echo "== 2. 路由 → 控制器 → 方法 对得上吗 =="
python3 - "$APP" <<'PYEOF'
import re, sys, os
app = sys.argv[1]
routes = open(os.path.join(app, 'appinfo', 'routes.php'), 'rb').read().decode('utf-8')
pairs = re.findall(r"'name'\s*=>\s*'([a-z_]+)#(\w+)'", routes)
cache = {}
fails = []
for ctrl, method in pairs:
    key = ctrl
    if key not in cache:
        # 控制器名 → 文件名（snake_case → CamelCase + Controller）
        camel = ''.join(p.capitalize() for p in ctrl.split('_'))
        path = os.path.join(app, 'lib', 'Controller', camel + 'Controller.php')
        if not os.path.exists(path):
            path = os.path.join(app, 'lib', 'Controller', camel + '.php')
        cache[key] = (path, open(path, 'rb').read().decode('utf-8') if os.path.exists(path) else '')
    path, src = cache[key]
    if not path or not os.path.exists(path):
        fails.append('找不到控制器文件 %s' % path)
        continue
    if 'function %s(' % method not in src:
        fails.append('%s 里没有方法 %s' % (os.path.basename(path), method))
if fails:
    for f in sorted(set(fails)):
        print('    ' + f)
    sys.exit(1)
print('    %d 条路由全部对得上' % len(pairs))
PYEOF
if [ $? -eq 0 ]; then ok "路由映射通过"; else bad "路由映射有错"; fi

echo
echo "== 2b. 有没有跨控制器调用（该搬进 Base 的没搬）==="
python3 - "$APP" <<'PYEOF2'
import re, sys, os, glob
app = sys.argv[1]
defined = {}
for p in glob.glob(os.path.join(app, 'lib', 'Controller', '*ApiController.php')):
    s = open(p, 'rb').read().decode('utf-8')
    defined[os.path.basename(p)] = set(re.findall(r'function (\w+)\(', s))
base_path = os.path.join(app, 'lib', 'Controller', 'BaseApiController.php')
base_methods = set(re.findall(r'function (\w+)\(', open(base_path, 'rb').read().decode('utf-8')))
# trait 里的方法（如 Transactional::transactional）也是各控制器共用的
for tp in glob.glob(os.path.join(app, 'lib', 'Controller', '*.php')):
    src = open(tp, 'rb').read().decode('utf-8')
    if re.search(r'^trait \w+', src, re.M):
        base_methods |= set(re.findall(r'function (\w+)\(', src))
bad = []
for name, own in defined.items():
    s = open(os.path.join(app, 'lib', 'Controller', name), 'rb').read().decode('utf-8')
    for c in sorted(set(re.findall(r'\$this->(\w+)\(', s))):
        if c in own or c in base_methods:
            continue
        bad.append('%s 调用了 %s（它不在本类，也不在 Base）' % (name, c))
if bad:
    for b in bad:
        print('    ' + b)
    sys.exit(1)
print('    没有跨控制器调用')
PYEOF2
if [ $? -eq 0 ]; then ok "跨控制器检查通过"; else bad "有方法该搬进 Base 却没搬"; fi

echo
echo "== 3. 每个业务方法都有 #[NoAdminRequired] 吗 =="
python3 - "$APP" <<'PYEOF'
import re, sys, os, glob
app = sys.argv[1]
fails = []
total = 0
for path in glob.glob(os.path.join(app, 'lib', 'Controller', '*ApiController.php')):
    s = open(path, 'rb').read().decode('utf-8')
    # 找每个 public function，往上找最近的 #[NoAdminRequired]
    lines = s.split('\n')
    for i, ln in enumerate(lines):
        m = re.match(r'\tpublic function (\w+)', ln)
        if not m or m.group(1) == '__construct':
            continue
        total += 1
        attrs = []
        j = i - 1
        while j >= 0:
            t = lines[j].strip()
            if t.startswith('#['):
                attrs.append(t)
                j -= 1
                continue
            if t.startswith('*') or t.startswith('/*') or t.startswith('//') or t == '':
                j -= 1
                continue
            break
        if not any('NoAdminRequired' in a for a in attrs):
            fails.append('%s::%s 缺 #[NoAdminRequired]' % (os.path.basename(path), m.group(1)))
if fails:
    for f in fails:
        print('    ' + f)
    sys.exit(1)
print('    %d 个方法都带 #[NoAdminRequired]' % total)
PYEOF
if [ $? -eq 0 ]; then ok "方法特性检查通过"; else bad "方法特性有遗漏"; fi

echo
echo "== 3b. 用真实 RouteParser 解析路由（v1 能命中、旧路径不能）=="
# 前面的检查都是「读文本」；这里把 routes.php 交给 Nextcloud 自己的解析器，
# 实际匹配几个 URL，确保注册出来的路由真的能路由到。
ROUTE_PHP="$(cat <<'PHPEOF'
<?php
require '/var/www/html/3rdparty/autoload.php';
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'OCP\\')) {
        $f = '/var/www/html/lib/public/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($f)) { require_once $f; }
    } elseif (str_starts_with($class, 'OC\\')) {
        $f = '/var/www/html/lib/private/' . str_replace('\\', '/', substr($class, 3)) . '.php';
        if (is_file($f)) { require_once $f; }
    }
});
$routes = require getenv('RC_ROUTES');
$parser = new OC\AppFramework\Routing\RouteParser();
$collection = $parser->parseDefaultRoutes($routes, 'reports');
$match = static function ($c, string $path, string $method): ?array {
    $ctx = (new Symfony\Component\Routing\RequestContext())->setMethod($method);
    try {
        return (new Symfony\Component\Routing\Matcher\UrlMatcher($c, $ctx))->match($path);
    } catch (Symfony\Component\Routing\Exception\ResourceNotFoundException) {
        return null;
    }
};
$cases = [
    ['/apps/reports/api/v1/dashboard', 'GET', true],
    ['/apps/reports/api/v1/report', 'POST', true],
    ['/apps/reports/api/v1/projects/deleted', 'GET', true],
    ['/apps/reports/api/dashboard', 'GET', false],
    ['/apps/reports/api/report', 'POST', false],
];
$bad = 0;
foreach ($cases as [$path, $method, $should]) {
    $hit = $match($collection, $path, $method);
    if (($hit !== null) !== $should) {
        printf("    ROUTE-FAIL %s %s 预期%s，实际%s\n", $method, $path, $should ? '命中' : '无匹配',
            $hit ? (string)$hit['_route'] : '无匹配');
        $bad++;
    }
}
if ($bad > 0) {
    exit(1);
}
printf("    %d 条 URL 全部符合预期（共解析 %d 条路由）\n", count($cases), count($collection));
PHPEOF
)"
if docker inspect "$APPC" >/dev/null 2>&1; then
  docker exec -i "$APPC" sh -c 'cat > /tmp/msfl-rc-routes.php' < "$APP/appinfo/routes.php"
  ROUTE_OUT="$(printf '%s\n' "$ROUTE_PHP" | docker exec -i -e RC_ROUTES=/tmp/msfl-rc-routes.php "$APPC" php 2>&1)"
  docker exec "$APPC" rm -f /tmp/msfl-rc-routes.php 2>/dev/null
  ROUTE_RC=$?
else
  ROUTE_OUT="（跳过：容器 $APPC 不在运行）"
  ROUTE_RC=0
fi
if echo "$ROUTE_OUT" | grep -q "ROUTE-FAIL"; then
  echo "$ROUTE_OUT" | sed 's/^/  /'
  bad "路由解析结果不符合预期"
elif [ "$ROUTE_RC" -ne 0 ]; then
  echo "$ROUTE_OUT" | tail -5 | sed 's/^/    /'
  bad "路由解析脚本出错"
else
  echo "$ROUTE_OUT" | sed 's/^/  /'
  ok "真实路由解析通过"
fi

echo
echo "== 4. 运行时路由名唯一吗 =="
# 同一个 controller#method 不能注册两次（例如旧路径 + /api/v1 新路径），
# 否则 Symfony 的 RouteCollection 会按名字覆盖，前一条 URL 静默失效。
# 同一方法要多路径时，给其中一条加 'postfix' => 'v1'（RouteParser 会把 postfix 拼进路由名）。
python3 - "$APP" <<'PYEOF'
import re, sys, os
app = sys.argv[1]
s = open(os.path.join(app, 'appinfo', 'routes.php'), encoding='utf-8').read()
runtime = []
for m in re.finditer(r"\['name'\s*=>\s*'([^']+)'([^\]]*)\]", s):
    name, rest = m.group(1), m.group(2)
    post = re.search(r"'postfix'\s*=>\s*'([^']*)'", rest)
    ctrl, _, act = name.partition('#')
    runtime.append(ctrl + '.' + act + (post.group(1) if post else ''))
dup = sorted({n for n in runtime if runtime.count(n) > 1})
if dup:
    for d in dup:
        print('    运行时路由名重复: ' + d)
    sys.exit(1)
print('    %d 条路由，运行时名字都唯一' % len(runtime))
PYEOF
if [ $? -eq 0 ]; then ok "路由名唯一"; else bad "有路由名冲突（后注册的会覆盖前一个 URL）"; fi

echo
echo "== 5. 前端入口没有同时接两套实现 =="
# legacy-split 是当前实现，src/components 是迁移中的重写版；
# 同时初始化会双重渲染（见 HANDOFF §48）。
if grep -qE "from \"./components/" src/app.ts 2>/dev/null && grep -q "legacy-split" src/app.ts 2>/dev/null; then
  bad "src/app.ts 同时引入了 legacy-split 与 components（会双重渲染）"
else
  ok "前端入口只接一套实现"
fi

# manifest.json 一旦存在，main.php 会加载 Vite bundle（app.css）而不是维护中的 style.css，
# 整站样式会被半成品样式表遮蔽（发生过两次，见 HANDOFF §63）。
if [ -f reports/manifest.json ] || [ -f reports/css/app.css ]; then
  bad "reports/manifest.json 或 reports/css/app.css 存在：main.php 会加载 bundle，style.css 不生效。删掉它们（vite.config 已设 manifest:false）"
else
  ok "没有遮蔽 style.css 的 bundle 产物"
fi

echo
if [ "$FAIL" -eq 0 ]; then
	echo "静态自检全部通过"
else
	echo "$FAIL 项有问题"
fi
exit $((FAIL > 0))
