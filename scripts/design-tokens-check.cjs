// 设计令牌门禁（scripts/test.sh 第 2/3+ 步调用；node，无依赖）。规则见 docs/DESIGN.md §5。
//   1. style.css / ui.css 里不得写死颜色（#hex / rgb() / rgba() / hsl()），只能 var(--mrf-*)；
//      例外写在下面的 ALLOW 里（精确到文件 + 片段），新增例外要在评审里说明理由。
//   2. style.css / ui.css / app.js / main.php 用到的 var(--mrf-*) 必须在 tokens.css 里定义
//      （组件内部的局部变量写在 LOCAL 里）。
//   3. main.php 先加载 tokens 再加载 style、ui。
//   4. docs/design-tokens.json 与 tokens.css 的令牌名一一对应。
'use strict';
const fs = require('fs');
const path = require('path');
const root = path.resolve(__dirname, '..');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '');

// 允许清单：令牌作用域外的 NC 外框（.mrf-scroll 在 #mrf 外面）
const ALLOW = [
	['reports/css/style.css', 'var(--color-main-background, #fff)'],
];
// 组件局部变量（不是令牌）：部门看板列宽、目标完成率、阶段色点当前色
const LOCAL = new Set(['--mrf-dtab-cols', '--mrf-rate', '--mrf-st']);

let bad = 0;
const fail = (msg) => { bad++; console.log('  ✗ ' + msg); };

const tokensCss = read('reports/css/tokens.css');
const defined = new Set([...strip(tokensCss).matchAll(/(--mrf-[\w-]+)\s*:/g)].map((m) => m[1]));

// 1. 写死颜色
for (const f of ['reports/css/style.css', 'reports/css/ui.css']) {
	let css = strip(read(f));
	for (const [af, snip] of ALLOW) if (af === f) css = css.split(snip).join('');
	const lines = css.split('\n');
	lines.forEach((ln, i) => {
		const hits = ln.match(/#[0-9a-fA-F]{3,8}\b(?![\w-])|\b(?:rgba?|hsla?)\(/g);
		// 选择器里的 #mrf / #content 不是颜色：只看声明值（冒号之后）
		if (!hits) return;
		const decl = ln.indexOf(':') >= 0 && /;\s*$|:\s*[^{]*$/.test(ln) ? ln.slice(ln.indexOf(':') + 1) : '';
		const real = (decl.match(/#[0-9a-fA-F]{3,8}\b(?![\w-])|\b(?:rgba?|hsla?)\(/g) || []);
		if (real.length) fail(`${f} 第 ${i + 1} 行写死颜色：${ln.trim()}（改用 tokens.css 的令牌，或先加令牌）`);
	});
}

// 2. 未定义的令牌
const appSources = fs.readdirSync('src/legacy-split').filter((f) => f.endsWith('.js')).map((f) => path.join('src/legacy-split', f));
for (const f of ['reports/css/style.css', 'reports/css/ui.css', ...appSources, 'reports/templates/main.php']) {
	const src = f.endsWith('.css') ? strip(read(f)) : read(f);
	const used = new Set([...src.matchAll(/var\((--mrf-[\w-]+)/g)].map((m) => m[1]));
	for (const n of used) if (!defined.has(n) && !LOCAL.has(n)) fail(`${f} 用了未定义的令牌 ${n}`);
	// 旧前缀不得再出现
	const old = src.match(/var\(--ds-[\w-]+/g);
	if (old) fail(`${f} 还在用旧前缀 --ds-*：${[...new Set(old)].join(' ')}`);
}

// 3. 加载顺序：tokens → (style|app-*.css) → ui
const tpl = read('reports/templates/main.php');
const it = tpl.indexOf("addStyle('reports', 'tokens')");
const is = tpl.indexOf("addStyle('reports', 'style')");
const iu = tpl.indexOf("addStyle('reports', 'ui')");

// 查找所有 addStyle 调用
const addStyleCalls = [];
let idx = tpl.indexOf("addStyle('reports',");
while (idx >= 0) {
	const lineEnd = tpl.indexOf('\n', idx);
	const line = tpl.substring(idx, lineEnd >= 0 ? lineEnd : tpl.length).trim();
	if (line.includes("addStyle('reports',")) {
		addStyleCalls.push({ pos: idx, line });
	}
	idx = tpl.indexOf("addStyle('reports',", idx + 1);
}

// 检查顺序：第一个必须是 tokens，第二个是 style 或 app-*.css，第三个是 ui
if (addStyleCalls.length < 3) {
	fail('main.php 至少需要 3 个 addStyle 调用：tokens, (style|app-*.css), ui');
} else {
	const first = addStyleCalls[0].line;
	const second = addStyleCalls[1].line;
	const third = addStyleCalls[2].line;

	if (!first.includes("'tokens'")) {
		fail('main.php 第一个 addStyle 必须是 tokens');
	}
	if (!third.includes("'ui'")) {
		fail('main.php 第三个 addStyle 必须是 ui');
	}
	// 第二个可以是 style 或 app-*.css（动态生成的）
	const secondOk = second.includes("'style'") || second.includes('app-') || second.includes('basename($appCss)') || second.includes('$appCss');
	if (!secondOk) {
		fail('main.php 第二个 addStyle 必须是 style 或 app-*.css (当前: ' + second + ')');
	}
	// 顺序检查
	if (!(addStyleCalls[0].pos < addStyleCalls[1].pos && addStyleCalls[1].pos < addStyleCalls[2].pos)) {
		fail('main.php 必须按 tokens → (style|app-*.css) → ui 顺序加载样式');
	}
}

// 4. 文档同步
try {
	const doc = JSON.parse(read('docs/design-tokens.json'));
	const names = new Set(doc.tokens.map((t) => t.name));
	const base = new Set([...strip(tokensCss.split('\n/* 深色：')[0]).matchAll(/(--mrf-[\w-]+)\s*:/g)].map((m) => m[1]));
	for (const n of base) if (!names.has(n)) fail(`docs/design-tokens.json 缺令牌 ${n}`);
	for (const n of names) if (!base.has(n)) fail(`docs/design-tokens.json 多出 tokens.css 没有的令牌 ${n}`);
} catch (e) {
	fail('读不了 docs/design-tokens.json：' + e.message);
}

console.log(`设计令牌：tokens.css 定义 ${defined.size} 个；检查失败 ${bad} 项`);
process.exit(bad ? 1 : 0);
