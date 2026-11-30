#!/bin/bash
# 静态自检：抓那些 php -l 抓不到、但会让线上 500 的问题。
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
echo "== 1b. 控制器引用的类真的存在吗 =="
# 在容器里用 PHP 反射把控制器类都加载一遍：
# 类不存在 / 类型提示指向不存在的类，这里就会炸。
NAS="${NAS:-shangfangjian@10.0.0.8}"
DOCKER="${DOCKER:-/share/ZFS1_DATA/.qpkg/container-station/bin/docker}"
if [ -n "${NAS_PASS:-}" ]; then
  OUT="$(sshpass -p "$NAS_PASS" ssh -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null \
    -o LogLevel=ERROR -o PreferredAuthentications=password -o PubkeyAuthentication=no \
    -o ConnectTimeout=15 "$NAS" "$DOCKER exec nextcloud php -r '
      require_once \"/var/www/html/lib/base.php\";
      \$app = \OCP\Server::get(\OCP\App\IAppManager::class);
      foreach (\$app->getInstalledApps() as \$id) {
        if (\$id !== \"reports\") { continue; }
        foreach (glob(\"/var/www/html/custom_apps/reports/lib/Controller/*.php\") as \$f) {
          \$cls = \"OCA\\\\MsflReport\\\\Controller\\\\\" . basename(\$f, \".php\");
          if (!class_exists(\$cls)) {
            if (trait_exists(\$cls) || interface_exists(\$cls)) { continue; }
            echo \"加载失败: \$cls\n\";
            continue;
          }
          \$rc = new ReflectionClass(\$cls);
          foreach (\$rc->getMethods() as \$m) {
            foreach (\$m->getParameters() as \$p) {
              \$t = \$p->getType();
              if (!\$t) { continue; }
              \$names = \$t instanceof ReflectionNamedType ? [\$t->getName()] : (\$t instanceof ReflectionUnionType ? \$t->getTypes() : []);
              foreach (\$names as \$n) {
                \$n = \$n instanceof ReflectionNamedType ? \$n->getName() : (string)\$n;
                if (\$n === \"self\" || \$n === \"static\" || \$n === \"parent\") { continue; }
                if (in_array(\$n, ["string", "int", "float", "bool", "array", "void", "mixed", "null", "iterable", "callable", "object", "never", "false", "true"], true)) { continue; }
                if (!class_exists(\$n) && !interface_exists(\$n)) {
                  echo \"类型不存在: {\$cls}::{\$m->getName()}() 参数 \\\${\$p->getName()} -> {\$n}\n\";
                }
              }
            }
          }
        }
      }
    '" 2>&1)"
else
  OUT="（跳过：没有 NAS_PASS）"
fi
if echo "$OUT" | grep -qE "加载失败|类型不存在"; then
  echo "$OUT" | grep -E "加载失败|类型不存在" | sed 's/^/    /'
  bad "类 / 类型提示有问题"
elif [ "$OUT" = "（跳过：没有 NAS_PASS）" ]; then
  ok "类检查跳过（未设 NAS_PASS）"
else
  ok "所有控制器类与参数类型都能加载"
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
if [ "$FAIL" -eq 0 ]; then
	echo "静态自检全部通过"
else
	echo "$FAIL 项有问题"
fi
exit $((FAIL > 0))
