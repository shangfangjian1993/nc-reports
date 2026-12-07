<?php
/**
 * @var array $_ 模板变量
 */

use OCP\Util;
use OCP\IConfig;
use OCP\Server;

// 前端资源：有 Vite 构建产物就用它，否则回退到源码版（js/app.js + css/style.css）。
//
// 两个坑：
// 1. Vite manifest 的 key 是入口文件名（app.js 或 app.ts 都可能），不要写死；
// 2. Util::addStyle()/addScript() 会自己补 .css/.js，参数必须是「不带扩展名的文件名」，
//    传 'app.css' 实际会去找 app.css.css。
$appDir = dirname(__DIR__);
$manifestPath = $appDir . '/manifest.json';
$manifest = file_exists($manifestPath) ? json_decode((string)file_get_contents($manifestPath), true) : [];

$entry = null;
if (is_array($manifest)) {
	foreach ($manifest as $item) {
		if (is_array($item) && !empty($item['isEntry'])) {
			$entry = $item;
			break;
		}
	}
}

$appJs = 'app';
$appCss = 'style';
if (is_array($entry)) {
	$jsFile = (string)($entry['file'] ?? '');
	if ($jsFile !== '' && is_file($appDir . '/' . $jsFile)) {
		$appJs = (string)preg_replace('/\.m?js$/', '', basename($jsFile));
	}
	$cssFile = (string)($entry['css'][0] ?? '');
	if ($cssFile !== '' && is_file($appDir . '/' . $cssFile)) {
		$appCss = (string)preg_replace('/\.css$/', '', basename($cssFile));
	}
}

// 1.33.9 起：设计令牌最先加载，style.css / ui.css 只引用 --mrf-* 令牌（见 docs/DESIGN.md）
Util::addStyle('reports', 'tokens');
Util::addStyle('reports', $appCss);
// 1.33.5 起：Nextcloud 原生外观层（字体 / 颜色 / 导航 / 按钮 / 输入框 / 标签 / 表格 / 弹窗全部取 NC 35 主题变量）
Util::addStyle('reports', 'ui');
Util::addScript('reports', $appJs);

// 安全相关：CSP nonce、Sentry DSN 注入
$config = Server::getContainer()->query(IConfig::class);
$cspNonce = base64_encode(random_bytes(16));
$_['cspNonce'] = $cspNonce;
$_['sentryDsn'] = $config->getAppValue('reports', 'sentry_dsn', '');

$page = $_['page'] ?? 'dashboard';
$allowed = (bool)($_['allowed'] ?? false);
$excluded = (bool)($_['excluded'] ?? false);
$urls = $_['urls'] ?? [];
$role = $_['myRole'] ?? [];
$unassigned = (string)($_['org']['unassigned'] ?? '未分配');
$tabs = [
	'dashboard' => '概览',
	'reports' => '每周汇报',
	'projects' => '项目',
	'team' => '组织',
];
// 1.32.1：只有客户经理、业务主管写周报；其他岗位这一页只看团队提交
if (empty($role['mustReport']) && !empty($_['canTeam'])) {
	$tabs['reports'] = '团队周报';
}
if (!empty($_['canConfigure'])) {
	$tabs['settings'] = '设置';
}
$active = $page === 'project' ? 'projects' : $page;

// 导航图标：16px 线性图标，描边用 currentColor，选中时自动跟着变色
$icons = [
	// 20x20 viewBox + stroke 1.5，跟 Nextcloud 原生图标的网格一致
	// （之前用 16 viewBox 缩放到 18px，stroke 被放大约 12%，线条偏粗）
	'dashboard' => '<rect x="3" y="3" width="5.5" height="5.5" rx="1"/>'
		. '<rect x="11.5" y="3" width="5.5" height="5.5" rx="1"/>'
		. '<rect x="3" y="11.5" width="5.5" height="5.5" rx="1"/>'
		. '<rect x="11.5" y="11.5" width="5.5" height="5.5" rx="1"/>',
	'reports' => '<path d="M5 2.5h6.5L16 7v10.5H5z"/><path d="M11.5 2.5V7H16"/>'
		. '<path d="M8 11h5M8 14h5"/>',
	'projects' => '<path d="M2.5 6V4.6A1.6 1.6 0 0 1 4.1 3H7.4L9.5 5h6.4A1.6 1.6 0 0 1 17.5 6.6v8.8'
		. 'A1.6 1.6 0 0 1 15.9 17H4.1a1.6 1.6 0 0 1-1.6-1.6z"/>',
	'team' => '<circle cx="7.5" cy="7" r="3"/><path d="M2.5 16.5c0-2.8 2.2-5 5-5s5 2.2 5 5"/>'
		. '<path d="M13.5 4.6a2.6 2.6 0 0 1 0 5"/><path d="M15 16.5c0-2.1-.8-4-2.2-5.3"/>',
	'settings' => '<circle cx="10" cy="10" r="3"/><path d="M10 2.2v2.2M10 15.6v2.2M2.2 10h2.2M15.6 10h2.2'
		. 'M4.5 4.5l1.6 1.6M13.9 13.9l1.6 1.6M15.5 4.5l-1.6 1.6M6.1 13.9l-1.6 1.6"/>',
];
?>
<div id="mrf-scroll" class="mrf-scroll">
<div id="mrf" class="mrf"
	 data-page="<?php p($page); ?>"
	 data-project-id="<?php p((string)($_['projectId'] ?? '')); ?>"
	 data-manager="<?php p(($_['isManager'] ?? false) ? '1' : '0'); ?>"
	 data-uid="<?php p($_['uid'] ?? ''); ?>"
	 data-week="<?php p($_['weekKey'] ?? ''); ?>"
	 data-org="<?php p(json_encode($_['org'] ?? [], JSON_UNESCAPED_UNICODE)); ?>"
	 data-role="<?php p(json_encode($role, JSON_UNESCAPED_UNICODE)); ?>"
	 data-roles="<?php p(json_encode($_['roles'] ?? [], JSON_UNESCAPED_UNICODE)); ?>"
	 data-my-dept="<?php p($_['myDept3'] ?? ''); ?>"
	 data-my-dept2="<?php p($_['myDept2'] ?? ''); ?>"
	 data-my-dept-label="<?php p($_['myDeptLabel'] ?? ''); ?>"
	 data-can-configure="<?php p(!empty($_['canConfigure']) ? '1' : '0'); ?>"
	 data-can-edit-roles="<?php p(!empty($_['canEditRoles']) ? '1' : '0'); ?>">

	<?php /* 左侧导航：跟 Nextcloud 的 app-navigation 一样。
	          1.33.6：窄屏（< 1024，NC 35 的 --breakpoint-mobile）改成 NcAppNavigation 的抽屉 ——
	          结构和类名照原生（app-navigation / app-navigation-toggle-wrapper / app-navigation-toggle /
	          app-navigation__content / app-navigation-entry…），左上角 dock-left 图标按钮开合，
	          底部（app-navigation-entry__settings）放岗位信息和「设置」入口。宽屏外观不变。 */ ?>
	<nav class="mrf-nav app-navigation" id="mrf-nav" aria-label="主导航">
		<div class="mrf-nav-content app-navigation__content" id="mrf-nav-content">
		<ul class="mrf-nav-nav app-navigation__list">
			<?php foreach ($tabs as $key => $label): ?>
				<li class="app-navigation-entry-wrapper<?php if ($key === 'settings') {
					p(' mrf-nav-li-settings');
				} ?>">
					<a href="<?php p($urls[$key] ?? '#'); ?>"
					   class="mrf-nav-link app-navigation-entry-link<?php if ($active === $key) {
					   	p(' is-active');
					   } ?>"
					   <?php if ($active === $key) {
					   	echo 'aria-current="page"';
					   } ?>>
						<svg class="mrf-nav-icon app-navigation-entry-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor"
						     stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"
						     aria-hidden="true"><?php
							echo $icons[$key] ?? '';
						?></svg>
						<span class="app-navigation-entry__name"><?php p($label); ?></span>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>

		<div class="mrf-nav-foot app-navigation-entry__settings">
			<?php
			// 1.32.3：兼岗的人每个岗位各列一行（岗位 + 管辖范围），与后端 Policy 的并集一致；单岗位保持原样
			$navRoles = is_array($role['roles'] ?? null) ? $role['roles'] : [];
			?>
			<?php if (count($navRoles) > 1): ?>
				<?php foreach ($navRoles as $nr): ?>
					<span class="mrf-nav-role is-multi" title="<?php p($role['hint'] ?? ''); ?>">
						<b><?php p($nr['name'] ?? ''); ?></b>
						<em><?php p(($nr['scopeLabel'] ?? '') . ((($nr['deptLabel'] ?? '') !== '' && ($nr['deptLabel'] ?? '') !== $unassigned) ? ' · ' . $nr['deptLabel'] : '')); ?></em>
					</span>
				<?php endforeach; ?>
			<?php else: ?>
				<?php if (!empty($role['name'])): ?>
					<span class="mrf-nav-role" title="<?php p($role['hint'] ?? ''); ?>">
						<b><?php p($role['name']); ?></b>
						<em><?php p($role['scopeLabel'] ?? ''); ?></em>
					</span>
				<?php endif; ?>
				<?php if (!empty($role['deptLabel']) && $role['deptLabel'] !== $unassigned): ?>
					<span class="mrf-nav-dept"><?php p($role['deptLabel']); ?></span>
				<?php endif; ?>
			<?php endif; ?>
			<?php if (isset($tabs['settings'])): ?>
				<?php /* 手机抽屉底部的「设置」入口（照文件应用的「文件设置」放在最底下）；宽屏隐藏，宽屏仍在上面列表里 */ ?>
				<a href="<?php p($urls['settings'] ?? '#'); ?>"
				   class="mrf-nav-link mrf-nav-foot-settings app-navigation-entry-link<?php if ($active === 'settings') {
				   	p(' is-active');
				   } ?>"
				   <?php if ($active === 'settings') {
				   	echo 'aria-current="page"';
				   } ?>>
					<svg class="mrf-nav-icon app-navigation-entry-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor"
					     stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"
					     aria-hidden="true"><?php
						echo $icons['settings'];
					?></svg>
					<span class="app-navigation-entry__name"><?php p($tabs['settings']); ?></span>
				</a>
			<?php endif; ?>
		</div>
		</div>

		<?php /* NcAppNavigationToggle：窄屏才显示；关着时停在内容区左上角，打开后贴在抽屉右边。图标 = MDI dock-left（原生同款） */ ?>
		<div class="mrf-nav-toggle-wrap app-navigation-toggle-wrapper">
			<button type="button" id="mrf-nav-toggle"
			        class="mrf-nav-toggle app-navigation-toggle button-vue button-vue--size-normal button-vue--icon-only button-vue--vue-tertiary button-vue--tertiary"
			        aria-controls="mrf-nav-content" aria-expanded="false" aria-keyshortcuts="n"
			        aria-label="打开导览[n]" title="打开导览[n]">
				<svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M20 4H4A2 2 0 0 0 2 6V18A2 2 0 0 0 4 20H20A2 2 0 0 0 22 18V6A2 2 0 0 0 20 4M20 18H9V6H20Z"/></svg>
			</button>
		</div>
	</nav>

	<?php /* 右侧内容区：自带滚动，白底 */ ?>
	<div class="mrf-main">

	<?php /* CSP + Sentry 初始化：必须在任何内联脚本之前 */ ?>
	<script nonce="<?php p($_['cspNonce']); ?>">
		window.CSP_NONCE = '<?php p($_['cspNonce']); ?>';
		<?php if (!empty($_['sentryDsn'])): ?>
		window.SENTRY_DSN = '<?php p($_['sentryDsn']); ?>';
		<?php endif; ?>
		// 全局错误捕获上报
		window.addEventListener('error', function(e) { reportError(e.error, 'global'); });
		window.addEventListener('unhandledrejection', function(e) { reportError(e.reason, 'promise'); });
		function reportError(err, source) {
			if (!err) return;
			console.error(err);
			if (window.SENTRY_DSN) {
				fetch(window.SENTRY_DSN, {
					method: 'POST',
					body: JSON.stringify({
						err: err.stack || err.message || String(err),
						src: source,
						u: document.querySelector('#mrf')?.dataset?.uid || '',
						url: location.href,
						ua: navigator.userAgent
					}),
					keepalive: true
				}).catch(function() {});
			}
		}
	</script>
	<?php /* 工具栏：照原生 .files-list__header —— 34px 高、上下留 8px、
	          左边跟内容区对齐。左半放当前上下文，右半放页面主操作。 */ ?>
	<div class="mrf-toolbar" id="mrf-toolbar">
		<div class="mrf-toolbar-start" id="mrf-tb-start"></div>
		<div class="mrf-toolbar-mid" id="mrf-tb-mid"></div>
		<div class="mrf-toolbar-end" id="mrf-tb-end"></div>
	</div>
	<?php if ($excluded): ?>
	<div class="mrf-empty">
		<p>这个应用只给业务人员使用，你所在的 <strong><?php p($_['creditDept'] ?? '信审'); ?></strong> 组不参与周报与项目流程。</p>
		<p class="mrf-hint">如果你实际在做业务，请联系管理员把你移出该组并归到部门组；岗位由系统管理员在应用设置里添加。</p>
	</div>
	<?php elseif (!$allowed): ?>
		<div class="mrf-empty">
			<p>这个应用只对 <strong><?php p(implode(' / ', \OCA\MsflReport\Service\Settings::staffGroups())); ?></strong> 组成员开放。</p>
			<p class="mrf-hint">如需使用，请联系管理员把你加进上面这些组（管理员可在「设置 → 成员池」里调整）。</p>
		</div>
	<?php else: ?>
		<?php /* 滚动容器：工具栏固定在它上面，只有这块滚，
		          列表里的 sticky 表头才能相对它定位 */ ?>
		<div class="mrf-scroller">
			<main id="mrf-view" class="mrf-view">
				<div class="mrf-loading">正在加载…</div>
			</main>
		</div>
	<?php endif; ?>
	</div>
</div>
</div>
