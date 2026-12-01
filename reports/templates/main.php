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
	<nav class="mrf-side" aria-label="主导航">
		<div class="mrf-side-head">
			<span class="mrf-side-title">周报与项目</span>
			<span class="mrf-side-sub"><?php p($_['weekLabel'] ?? ''); ?></span>
		</div>

		<ul class="mrf-side-nav">
			<?php foreach ($tabs as $key => $label): ?>
				<li>
					<a href="<?php p($urls[$key] ?? '#'); ?>"
					   class="mrf-side-link<?php if ($active === $key) {
					   	p(' is-active');
					   } ?>"
					   <?php if ($active === $key) {
					   	echo 'aria-current="page"';
					   } ?>><?php p($label); ?></a>
				</li>
			<?php endforeach; ?>
		</ul>

		<div class="mrf-side-foot">
			<?php if (!empty($role['name'])): ?>
				<span class="mrf-side-role" title="<?php p($role['hint'] ?? ''); ?>">
					<b><?php p($role['name']); ?></b>
					<em><?php p($role['scopeLabel'] ?? ''); ?></em>
				</span>
			<?php endif; ?>
			<?php if (!empty($role['deptLabel']) && $role['deptLabel'] !== $unassigned): ?>
				<span class="mrf-side-dept"><?php p($role['deptLabel']); ?></span>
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
