<?php
/**
 * @var array $_ 模板变量
 */

use OCP\Util;

Util::addStyle('reports', 'style');
Util::addScript('reports', 'app');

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
if (!empty($_['canConfigure'])) {
	$tabs['settings'] = '设置';
}
$active = $page === 'project' ? 'projects' : $page;

// 导航图标：16px 线性图标，描边用 currentColor，选中时自动跟着变色
$icons = [
	'dashboard' => '<rect x="2" y="2" width="5" height="5" rx="1"/><rect x="9" y="2" width="5" height="5" rx="1"/>'
		. '<rect x="2" y="9" width="5" height="5" rx="1"/><rect x="9" y="9" width="5" height="5" rx="1"/>',
	'reports' => '<path d="M4 2h5l3 3v9H4z"/><path d="M9 2v3h3"/><path d="M6 8.5h4M6 11h4"/>',
	'projects' => '<path d="M2 5V3.5A1.5 1.5 0 0 1 3.5 2h3L8 4h4.5A1.5 1.5 0 0 1 14 5.5v7a1.5 1.5 0 0 1-1.5 1.5h-9A1.5 1.5 0 0 1 2 12.5z"/>',
	'team' => '<circle cx="6" cy="5.5" r="2.5"/><path d="M2 13c0-2.2 1.8-4 4-4s4 1.8 4 4"/>'
		. '<path d="M11 4.5a2 2 0 0 1 0 4"/><path d="M12 13c0-1.7-.7-3.2-1.8-4.2"/>',
	'settings' => '<circle cx="8" cy="8" r="2.4"/><path d="M8 1.6v1.8M8 12.6v1.8M1.6 8h1.8M12.6 8h1.8'
		. 'M3.5 3.5l1.3 1.3M11.2 11.2l1.3 1.3M12.5 3.5l-1.3 1.3M4.8 11.2l-1.3 1.3"/>',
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
	 data-group-plan="<?php p(json_encode($_['groupPlan'] ?? [], JSON_UNESCAPED_UNICODE)); ?>"
	 data-my-dept="<?php p($_['myDept3'] ?? ''); ?>"
	 data-my-dept2="<?php p($_['myDept2'] ?? ''); ?>"
	 data-my-dept-label="<?php p($_['myDeptLabel'] ?? ''); ?>"
	 data-can-configure="<?php p(!empty($_['canConfigure']) ? '1' : '0'); ?>">

	<?php /* 左侧导航：跟 Nextcloud 的 app-navigation 一样，白底 + 右侧细线 */ ?>
	<nav class="mrf-nav" aria-label="主导航">
		<div class="mrf-nav-head">
			<span class="mrf-nav-title">周报与项目</span>
			<span class="mrf-nav-sub"><?php p($_['weekLabel'] ?? ''); ?></span>
		</div>

		<ul class="mrf-nav-nav">
			<?php foreach ($tabs as $key => $label): ?>
				<li>
					<a href="<?php p($urls[$key] ?? '#'); ?>"
					   class="mrf-nav-link<?php if ($active === $key) {
					   	p(' is-active');
					   } ?>"
					   <?php if ($active === $key) {
					   	echo 'aria-current="page"';
					   } ?>>
						<svg class="mrf-nav-icon" viewBox="0 0 16 16" fill="none" stroke="currentColor"
						     stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"
						     aria-hidden="true"><?php
							echo $icons[$key] ?? '';
						?></svg>
						<span><?php p($label); ?></span>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>

		<div class="mrf-nav-foot">
			<?php if (!empty($role['name'])): ?>
				<span class="mrf-nav-role" title="<?php p($role['hint'] ?? ''); ?>">
					<b><?php p($role['name']); ?></b>
					<em><?php p($role['scopeLabel'] ?? ''); ?></em>
				</span>
			<?php endif; ?>
			<?php if (!empty($role['deptLabel']) && $role['deptLabel'] !== $unassigned): ?>
				<span class="mrf-nav-dept"><?php p($role['deptLabel']); ?></span>
			<?php endif; ?>
		</div>
	</nav>

	<?php /* 右侧内容区：自带滚动，白底 */ ?>
	<div class="mrf-main">
	<?php if ($excluded): ?>
	<div class="mrf-empty">
		<p>这个应用只给业务人员使用，你所在的 <strong><?php p($_['creditDept'] ?? '信审'); ?></strong> 组不参与周报与项目流程。</p>
		<p class="mrf-hint">如果你实际在做业务，请联系管理员把你移出该组，并加入部门组和岗位组。</p>
	</div>
	<?php elseif (!$allowed): ?>
		<div class="mrf-empty">
			<p>这个应用只对 <strong><?php p(implode(' / ', \OCA\MsflReport\Service\Settings::staffGroups())); ?></strong> 组成员开放。</p>
			<p class="mrf-hint">如需使用，请联系管理员把你加进上面这些组（管理员可在「设置 → 成员池」里调整）。</p>
		</div>
	<?php else: ?>
		<main id="mrf-view" class="mrf-view">
			<div class="mrf-loading">正在加载…</div>
		</main>
	<?php endif; ?>
	</div>
</div>
</div>
