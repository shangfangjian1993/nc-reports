<?php
/**
 * @var array $_ 模板变量
 */

use OCP\Util;

Util::addStyle('reports', 'style');
// 1.33 视觉风格层（1.33.3 起只管字号/颜色/标签/按钮/输入框/表头等风格，布局沿用 style.css 的 1.32.4 原生布局），最后加载
Util::addStyle('reports', 'ui');
// 1.33.4 飞书视觉层（配色 / 字体 / 标签 / 按钮 / 输入框 / 表头；B 版另加区块面板），最后加载
Util::addStyle('reports', 'feishu');
Util::addScript('reports', 'app');

// 飞书视觉开关：true = B 版（区块白底面板 + 浅灰内容区）；false = A 版（只换配色 / 字体 / 标签，不加面板）
$feishuPanels = true;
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
<div id="mrf" class="mrf fs-look<?php if ($feishuPanels) {
	p(' fs-panels');
} ?>"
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

	<?php /* 左侧导航：跟 Nextcloud 的 app-navigation 一样，白底 + 右侧细线 */ ?>
	<nav class="mrf-nav" aria-label="主导航">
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
						<svg class="mrf-nav-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor"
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
		</div>
	</nav>

	<?php /* 右侧内容区：自带滚动，白底 */ ?>
	<div class="mrf-main">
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
