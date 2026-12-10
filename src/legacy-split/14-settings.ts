import { shared } from '../state/shared';
import { esc } from '../utils/helpers';
import { root, view } from './01-shell';
import { api, setToolbar, url, loadError } from './04-utils';
import { wizardHtml } from './13-wizard';
import { bindMembers, bindSettings, healthHtml, impactHtml, l2Row, memberPane, refreshMem, syncSetHead, tagsBox, targetRow } from './15-members';

shared.SET = null;
shared.ROSTER = { members: [], stats: {} };

export var MEM = { tab: 'structure', q: '', filter: 'all', sel: {} as Record<string, boolean>, editing: '', msg: '', sort: 'name', page: 1 };
export var RECYCLE = { sort: 'newest', page: 1 };

interface MemberSortDef {
	label: string;
	cmp: (a: any, b: any) => number;
}

export var MEM_SORT: Record<string, MemberSortDef> = {
	name: { label: '姓名', cmp: function (a, b) { return String(a.name || '').localeCompare(String(b.name || ''), 'zh-CN'); } },
	role: { label: '岗位', cmp: function (a, b) { return String(a.roleName || '').localeCompare(String(b.roleName || ''), 'zh-CN'); } },
	dept: { label: '部门', cmp: function (a, b) { return String(a.deptLabel || '').localeCompare(String(b.deptLabel || ''), 'zh-CN'); } }
};

export var CAN_CONFIGURE: boolean = root?.dataset.canConfigure === '1';
export var CAN_EDIT_ROLES: boolean = root?.dataset.canEditRoles === '1';
shared.HEALTH = null;

export function renderSettings(): void {
	if (!view) { return; }
	view.innerHTML = '<div class="mrf-loading">正在读取配置…</div>';
	Promise.all([
		api('/api/v1/settings'),
		api('/api/v1/roster').catch(function () {
			return null;
		}),
		api('/api/v1/settings/health').catch(function () {
			return null;
		})
	]).then(function (res: [any, any, any]) {
		shared.SET = res[0];
		if (res[1]) {
			shared.ROSTER = res[1];
		}
		shared.HEALTH = res[2];
		MEM.tab = settingsTab();
		paintSettings();
	}).catch(function (err: unknown) {
		loadError(err, renderSettings);
	});
}

function settingsTab(): string {
	var m = /[?&]tab=([a-z]+)/.exec(window.location.search || '');
	if (m && (m[1] === 'members' || m[1] === 'audit')) {
		MEM.tab = m[1];
	}
	return (MEM.tab === 'members' || MEM.tab === 'audit') ? MEM.tab : 'structure';
}

export function leafTotal(tree: any[]): number {
	var n = 0;
	(tree || []).forEach(function (l2: any) {
		n += (l2.children || []).length;
	});
	return n;
}

export function paintSettings(): void {
	if (!view) { return; }
	var cfg = (shared as any).SET.config;
	var imp = (shared as any).SET.impact || {};
	var warnings: string[] = (shared as any).SET.warnings || [];

	var html = '<div class="mrf-cols is-settings"><div class="mrf-set-main">';

	html += '<section class="mrf-panel">';
	var missingGroups = (shared as any).SET.missingGroups || [];
	html += '<div class="mrf-panel-head"><h2>部门结构<span class="mrf-count">'
		+ cfg.tree.length + ' 个二级 / ' + leafTotal(cfg.tree) + ' 个三级</span></h2>'
		+ '<span class="mrf-ph-right">'
		+ (missingGroups.length
			? '<button type="button" class="mrf-btn sm" id="set-syncgroups" title="按上面的部门结构在 Nextcloud 里补建缺失的组">创建缺失的组（' + missingGroups.length + '）</button>'
			: '')
		+ ((shared.HEALTH && (shared.HEALTH.emptyGroups || []).length)
			? '<button type="button" class="mrf-btn ghost sm" id="set-prunegroups" title="删除没有任何成员的部门组">删除空部门组（' + shared.HEALTH.emptyGroups.length + '）</button>'
			: '')
		+ '<span class="mrf-scopetag">' + ((shared as any).SET.custom ? '已自定义' : '出厂默认') + '</span></span></div>';
	html += '<div class="mrf-panel-body">';
	html += '<div class="mrf-field"><label for="set-root">一级部门名称</label>'
		+ '<input type="text" id="set-root" value="' + esc(cfg.root) + '" maxlength="40" placeholder="例如：华中业务部"></div>';
	html += '<section class="mrf-panel">';
	html += '<div class="mrf-panel-head"><h2>数据保留<span class="mrf-count">每天自动清理</span></h2></div>';
	html += '<div class="mrf-panel-body">';
	html += '<p class="mrf-hint">填 0 表示永久保留。清理只删过期的数据，不碰未删除的业务记录。</p>';
	var ret = cfg.retention || {};
	html += '<div class="mrf-three">';
	html += '<label class="mrf-field"><span>审计日志（天）</span><input type="number" min="0" max="3650" step="1" id="set-ret-audit" value="' + esc(String(ret.auditDays ?? 730)) + '"></label>';
	html += '<label class="mrf-field"><span>回收站（天）</span><input type="number" min="0" max="3650" step="1" id="set-ret-deleted" value="' + esc(String(ret.deletedDays ?? 90)) + '"></label>';
	html += '<label class="mrf-field"><span>阶段日志（天）</span><input type="number" min="0" max="3650" step="1" id="set-ret-stage" value="' + esc(String(ret.stageLogDays ?? 0)) + '"></label>';
	html += '</div></div></section>';

	html += '<div class="mrf-l2list">';
	cfg.tree.forEach(function (l2: any, i: number) {
		html += l2Row(l2, i, cfg.tree.length);
	});
	html += '</div>';
	html += '<button type="button" class="mrf-btn ghost sm" id="set-add-l2">添加二级部门</button>';
	html += '</div></section>';

	html += '<section class="mrf-panel">';
	html += '<div class="mrf-panel-head"><h2>成员池与信审组</h2>'
		+ '<span class="mrf-scopetag">岗位已改存岗位表</span></div>';
	html += '<div class="mrf-panel-body">';
	html += '<div class="mrf-three mrf-set-people">';
	html += '<div class="mrf-field"><label>成员池<span class="mrf-tip">谁能进应用</span></label>'
		+ tagsBox('staffGroups', cfg.staffGroups, '组名，回车添加') + '</div>';
	html += '<div class="mrf-field"><label for="set-credit">信审组<span class="mrf-tip">成员不参与本应用</span></label>'
		+ '<input type="text" id="set-credit" value="' + esc(cfg.creditDept) + '" maxlength="30" placeholder="留空 = 不排除任何组">'
		+ '<p class="mrf-hint">这个组的成员打不开应用、不计入汇报统计、不收催报。信审不走岗位体系。</p></div>';
	html += '</div>';
	html += '</div></section>';

	html += '<section class="mrf-panel">';
	html += '<div class="mrf-panel-head"><h2>周投放目标</h2>'
		+ '<span class="mrf-scopetag">按部门设，看板算达成率</span></div>';
	html += '<div class="mrf-panel-body">';
	html += '<div class="mrf-targets">';
	cfg.tree.forEach(function (l2: any) {
		var sum = 0;
		l2.children.forEach(function (l3: any) {
			sum += Number((cfg.targets || {})[l3.id] || 0);
		});
		html += targetRow(l2.id, l2.name, 2, '', sum, true);
		l2.children.forEach(function (l3: any) {
			html += targetRow(l3.id, l3.name, 3, l2.name, (cfg.targets || {})[l3.id], false);
		});
	});
	html += '</div>';
	html += '</div></section>';

	var healthN = (shared as any).HEALTH ? ((shared as any).HEALTH.total || 0) : 0;
	var diagBad = warnings.length > 0 || healthN > 0;
	html += '<details class="mrf-panel mrf-diagbox"' + (diagBad ? ' open' : '') + '>';
	html += '<summary class="mrf-diagbox-sum"><h2>配置体检'
		+ (diagBad ? '<span class="mrf-scopetag is-warn">' + (warnings.length + healthN) + ' 项待处理</span>'
			: '<span class="mrf-scopetag">通过</span>')
		+ '</h2><span class="mrf-diagbox-note">只读诊断，不影响编辑</span></summary>';

	html += '<div class="mrf-panel-body">';
	if (warnings.length) {
		html += '<ul class="mrf-warnlist">';
		warnings.forEach(function (w: string) {
			html += '<li>' + esc(w) + '</li>';
		});
		html += '</ul>';
	} else if (!healthN) {
		html += '<p class="mrf-hint">部门、组名都没问题。</p>';
	}
	html += healthHtml((shared as any).HEALTH);
	html += '</div>';

	html += '<section class="mrf-panel"><div class="mrf-panel-head"><h2>当前影响</h2>'
		+ '<a href="' + url('/team') + '">组织页</a></div><div class="mrf-panel-body">';
	html += impactHtml(imp);
	html += '</div></section>';

	html += '</details>';

	html += '</div><aside class="mrf-set-side">';

	html += '<section class="mrf-panel"><div class="mrf-panel-head"><h2>恢复默认</h2></div>'
		+ '<div class="mrf-panel-body"><p class="mrf-hint">回到出厂配置（华中业务部 / 4 省 9 部 / 信审组「信审经理」）。'
		+ '项目数据与岗位不受影响，当前配置会留一份备份。</p>'
		+ '<button type="button" class="mrf-btn ghost sm" id="set-reset">恢复出厂配置</button></div></section>';

	html += '</aside></div>';

	var nav = '<div class="mrf-setnav" role="tablist">'
		+ '<button type="button" class="mrf-setnav-btn' + (MEM.tab === 'structure' ? ' is-active' : '') + '" data-tab="structure">部门与岗位</button>'
		+ '<button type="button" class="mrf-setnav-btn' + (MEM.tab === 'members' ? ' is-active' : '') + '" data-tab="members">人员归属</button>'
		+ '<button type="button" class="mrf-setnav-btn' + (MEM.tab === 'audit' ? ' is-active' : '') + '" data-tab="audit">操作记录</button>'
		+ '</div>';

	var actions = '<div class="mrf-setact">'
		+ '<span id="set-msg" class="mrf-setmsg">改完点保存，保存后页面会自动刷新</span>'
		+ '<button type="button" class="mrf-btn ghost sm" id="set-cancel">放弃修改</button>'
		+ '<button type="button" class="mrf-btn sm" id="set-save">保存配置</button></div>';

	setToolbar('', '', '');
	view.innerHTML = '<div class="mrf-sethead">' + nav + actions + '</div>'
		+ wizardHtml()
		+ '<div class="mrf-setpane" data-pane="structure"' + (MEM.tab === 'structure' ? '' : ' hidden') + '>'
		+ html + '</div>'
		+ '<div class="mrf-setpane" data-pane="members"' + (MEM.tab === 'members' ? '' : ' hidden') + '>'
		+ memberPane() + '</div>'
		+ '<div class="mrf-setpane" data-pane="audit"' + (MEM.tab === 'audit' ? '' : ' hidden') + '>'
		+ auditPane() + '</div>';

	bindSetNav();
	syncSetHead();
	bindSettings();
	bindMembers();
	if (MEM.tab === 'audit') {
		loadAudit();
	}
	refreshMem();
}

function auditPane(): string {
	return '<section class="mrf-panel"><div class="mrf-panel-head"><h2>操作记录<span class="mrf-count">谁、什么时候、改了什么</span></h2>'
		+ '<span class="mrf-ph-right"><button type="button" class="mrf-btn ghost sm" id="audit-more" hidden>更多</button></span></div>'
		+ '<div class="mrf-panel-body"><div id="mrf-audit" class="mrf-audit"><span class="mrf-muted">加载中…</span></div></div></section>';
}

var AUDIT_OFFSET = 0;

const AUDIT_ACTION_LABELS: Record<string, string> = {
	create: '新建', update: '修改', delete: '删除', restore: '恢复',
	submit: '提交', save: '保存', unlock: '退回', lock: '封存',
	reauth: '身份验证'
};

function auditActionLabel(action: string): string {
	return AUDIT_ACTION_LABELS[action] || action || '';
}

interface AuditRow {
	createdAt?: number;
	actorName?: string;
	actorId?: string;
	action?: string;
	target?: string;
	detail?: string;
}

function auditRowHtml(r: AuditRow): string {
	var t = new Date((r.createdAt || 0) * 1000);
	var when = t.toLocaleDateString('zh-CN', { month: '2-digit', day: '2-digit' }) + ' ' + t.toLocaleTimeString('zh-CN', { hour: '2-digit', minute: '2-digit' });
	var who = r.actorName || r.actorId || '—';
	return '<div class="mrf-auditrow">'
		+ '<span class="mrf-audit-when">' + esc(when) + '</span>'
		+ '<b class="mrf-audit-who">' + esc(who) + '</b>'
		+ '<span class="mrf-audit-act is-' + esc(r.action) + '">' + esc(auditActionLabel(r.action || '')) + '</span>'
		+ '<span class="mrf-audit-what">' + esc(r.target || '') + '</span>'
		+ (r.detail && r.detail !== r.target ? '<span class="mrf-audit-detail">' + esc(r.detail) + '</span>' : '')
		+ '</div>';
}

function loadAudit(): void {
	var box = document.getElementById('mrf-audit') as HTMLElement | null;
	if (!box) {
		return;
	}
	api('/api/v1/audit/recent?limit=50&offset=' + AUDIT_OFFSET).then(function (data: any) {
		var rows: AuditRow[] = data.rows || [];
		if (!rows.length && AUDIT_OFFSET === 0) {
			box!.innerHTML = '<span class="mrf-muted">还没有操作记录。</span>';
			return;
		}
		var html = rows.map(auditRowHtml).join('');
		if (AUDIT_OFFSET === 0) {
			box!.innerHTML = html;
		} else {
			box!.insertAdjacentHTML('beforeend', html);
		}
		var more = document.getElementById('audit-more') as HTMLButtonElement | null;
		if (more) {
			more.hidden = !data.hasMore;
			more.onclick = function () {
				AUDIT_OFFSET += 50;
				loadAudit();
			};
		}
	}).catch(function (err: Error) {
		box!.innerHTML = '<span class="mrf-muted">加载失败：' + esc(err.message) + '</span>';
	});
}

function switchSetTab(tab: string): void {
	tab = (tab === 'members' || tab === 'audit') ? tab : 'structure';
	if (tab === MEM.tab) {
		return;
	}
	MEM.tab = tab;
	MEM.editing = '';
	if (!view) { return; }
	view.querySelectorAll('.mrf-setnav-btn').forEach(function (b) {
		b.classList.toggle('is-active', (b as HTMLElement).dataset.tab === tab);
	});
	view.querySelectorAll('.mrf-setpane').forEach(function (pane) {
		(pane as HTMLElement).hidden = (pane as HTMLElement).dataset.pane !== tab;
	});
	try {
		var next = window.location.pathname + (tab === 'structure' ? '' : '?tab=' + tab);
		window.history.replaceState(null, '', next);
	} catch (e) {
		// 沙箱里改不了地址就算了
	}
}

function bindSetNav(): void {
	if (!view) { return; }
	view.querySelectorAll('.mrf-setnav-btn').forEach(function (btn) {
		btn.addEventListener('click', function () {
			switchSetTab((btn as HTMLElement).dataset.tab || 'structure');
			if ((btn as HTMLElement).dataset.tab === 'audit') {
				loadAudit();
			}
		});
	});
	view.querySelectorAll('[data-wizard-tab]').forEach(function (btn) {
		btn.addEventListener('click', function () {
			switchSetTab((btn as HTMLElement).dataset.wizardTab || 'structure');
		});
	});
}
