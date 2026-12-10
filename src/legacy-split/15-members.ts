import { shared } from '../state/shared';
import { num } from '../utils/format';
import { esc } from '../utils/helpers';
import { pagerHtml, sortBarHtml } from '../utils/ui';
import { DEPT2, ROLES, roleName, root, view } from './01-shell';
import { confirmDialog } from './02-dialogs';
import { PAGE_SIZE } from './03-project-tools';
import { api, toast } from './04-utils';
import { CAN_EDIT_ROLES, MEM, MEM_SORT, paintSettings, renderSettings } from './14-settings';
export function memStats() {
	return (shared.ROSTER && shared.ROSTER.stats) || {};
}
export function memberPane() {
	var st = memStats();
	var html = '<section class="mrf-panel">';
	html += '<div class="mrf-panel-head"><h2>人员归属<span class="mrf-count">谁能看到谁的数据，就靠这里定</span></h2></div>';
	html += '<div class="mrf-panel-body">';

	// 统计条去掉（1.32.4）：总数 / 未归部门 / 未分岗位 / 不在成员池 就是下面筛选按钮上的数字，只留那一处


	html += '<div class="mrf-membar">'
		+ '<input type="search" id="mem-q" class="mrf-msearch" placeholder="搜姓名或账号" value="' + esc(MEM.q) + '">'
		+ '<div class="mrf-memfilters">'
		+ memChip('all', '全部')
		+ memChip('nodept', '未归部门')
		+ memChip('norole', '未分岗位（默认客户经理）')
		+ memChip('nopool', '不在成员池')
		+ '</div>'
		+ sortBarHtml([
			{key: 'name', label: '姓名'},
			{key: 'role', label: '岗位'},
			{key: 'dept', label: '部门'}
		], MEM.sort, 'memsort')
		+ '</div>';

	html += bulkBar();

	html += '<div class="mrf-mtable-wrap"><table class="mrf-mtable"><thead><tr>'
		+ '<th class="mrf-ck"><input type="checkbox" id="mem-all" aria-label="全选当前筛选"></th>'
		+ '<th>姓名</th><th>部门</th><th>岗位</th><th>数据范围</th>'
		+ '<th class="mrf-rowact"><span class="mrf-sronly">操作</span></th>'
		+ '</tr></thead><tbody id="mem-body">' + memberRows() + '</tbody></table></div>';
	// 分页器放在独立容器里，由 refreshMem 统一重画
	html += '<div id="mem-pager"></div>';

	html += '<p class="mrf-hint" id="mem-msg">' + (MEM.msg ? esc(MEM.msg) : '') + '</p>';
	html += '</div></section>';
	return html;
}
function memChipCount(key?: any) {
	var st = memStats();
	return key === 'all' ? st.total : key === 'nodept' ? st.noDept : key === 'norole' ? st.noRole : st.noPool;
}
function memChip(key?: any, label?: any) {
	var n = memChipCount(key);
	return '<button type="button" class="mrf-memchip' + (MEM.filter === key ? ' is-active' : '') + '" data-f="'
		+ key + '">' + esc(label) + (n ? '<em>' + num(n) + '</em>' : '') + '</button>';
}
function memMatch(m?: any) {
	// 「未归部门」用后端 Membership::needsDept 的结果，与统计、体检一致（1.32.4）
	if (MEM.filter === 'nodept' && !m.needsDept) {
		return false;
	}
	if (MEM.filter === 'norole' && (m.isAdmin || explicitRoles(m).length > 0)) {
		return false;
	}
	if (MEM.filter === 'nopool' && m.inPool) {
		return false;
	}
	if (MEM.q) {
		var q = MEM.q.toLowerCase();
		var hay = String(m.name || '') + ' ' + String(m.uid || '');
		if (hay.toLowerCase().indexOf(q) < 0) {
			return false;
		}
	}
	return true;
}
function memFilteredCount() {
	return ((shared.ROSTER && shared.ROSTER.members) || []).filter(memMatch).length;
}
function memPageCount() {
	return Math.max(1, Math.ceil(memFilteredCount() / PAGE_SIZE));
}
function memberRows() {
	var rows = (shared.ROSTER && shared.ROSTER.members) || [];
	var list = rows.filter(memMatch);
	if (!list.length) {
		return '<tr><td colspan="6" class="mrf-mtable-empty">没有符合条件的人</td></tr>';
	}
	var sort = (MEM_SORT as any)[MEM.sort] || MEM_SORT.name;
	list = list.slice().sort(sort.cmp);
	// 页码越界时（比如筛选后人数变少）拉回来
	var pages = memPageCount();
	if (MEM.page > pages) {
		MEM.page = pages;
	}
	var from = (MEM.page - 1) * PAGE_SIZE;
	return list.slice(from, from + PAGE_SIZE).map(memberRow).join('');
}
function memberRow(m?: any) {
	var editing = MEM.editing === m.uid;
	var fixed = !!m.isAdmin;
	if (fixed) {
		editing = false;
	}
	var html = '<tr data-uid="' + esc(m.uid) + '"' + (editing ? ' class="is-edit"' : '') + '>';
	html += '<td class="mrf-ck"><input type="checkbox" class="mem-ck"' + ((MEM.sel as any)[m.uid] ? ' checked' : '')
		+ (fixed ? ' disabled' : '') + ' aria-label="选择 ' + esc(m.name) + '"></td>';
	html += '<td class="mrf-mwho"><b>' + esc(m.name) + '</b><em>' + esc(m.uid) + '</em>'
		+ (m.inPool ? '' : '<i class="mrf-minitag is-warn">不在成员池</i>')
		+ (m.isEnabled === false ? '<i class="mrf-minitag is-warn">已停用</i>' : '')
		+ (fixed ? '<i class="mrf-minitag">Nextcloud 管理员</i>' : '') + '</td>';
	if (editing) {
		html += '<td data-label="部门"><select class="mrf-mselect" data-dept>'
			+ deptOptions(m.dept3 || m.dept2 || '', false) + '</select></td>';
		html += '<td data-label="岗位">' + roleChips(m, true)
			+ (CAN_EDIT_ROLES ? roleAddForm() : '<p class="mrf-hint">岗位只有系统管理员能改</p>') + '</td>';
	} else {
		html += '<td data-label="部门">' + deptCell(m) + '</td>';
		html += '<td data-label="岗位">' + roleChips(m, false) + '</td>';
	}
	html += '<td data-label="范围"><span class="mrf-scopetag">' + esc(m.scopeLabel || '无') + '</span></td>';
	html += '<td class="mrf-rowact">' + (editing
		? '<button type="button" class="mrf-btn sm" data-save title="只保存部门；岗位增删即时生效">保存部门</button>'
		+ '<button type="button" class="mrf-icon" data-cancel title="取消">×</button>'
		: (fixed ? '<span class="mrf-muted" title="岗位由 Nextcloud 管理员身份决定">固定</span>'
			: '<button type="button" class="mrf-btn ghost sm" data-edit>调整</button>'
				+ '<button type="button" class="mrf-btn ghost sm" data-handover title="把他名下的项目与未完成任务转给别人">交接</button>')) + '</td>';
	return html + '</tr>';
}
function explicitRoles(m?: any) {
	return (m.roles || []).filter(function (r?: any) {
		return !r.implicit && r.rowId;
	});
}
function roleChips(m?: any, editable?: any) {
	var list = m.roles || [];
	if (!list.length) {
		return '<span class="mrf-muted is-warn">' + esc(m.roleName || '未分配角色') + '</span>';
	}
	return '<span class="mrf-rolechips">' + list.map(function (r?: any) {
		var del = editable && CAN_EDIT_ROLES && !r.implicit && r.rowId
			? '<button type="button" class="mrf-rolechip-x" data-delrole="' + esc(String(r.rowId)) + '" title="删除这条岗位" aria-label="删除 '
				+ esc(r.label) + '">×</button>'
			: '';
		return '<span class="mrf-rolechip' + (r.implicit ? ' is-implicit' : '') + '">' + esc(r.label) + del + '</span>';
	}).join('') + '</span>';
}
function roleAddForm() {
	return '<div class="mrf-roleadd">'
		+ '<select class="mrf-mselect" data-newrole aria-label="岗位">' + roleOptions('am', false) + '</select>'
		+ '<select class="mrf-mselect" data-newscope aria-label="范围">' + scopeOptions('am') + '</select>'
		+ '<button type="button" class="mrf-btn ghost sm" data-addrole>加岗位</button>'
		+ '</div>';
}
function scopeOptions(roleId?: any) {
	var sc = roleScope(roleId);
	if (sc === 'root') {
		return '<option value="">全辖</option>';
	}
	var html = '';
	DEPT2.forEach(function (l2?: any) {
		if (sc === 'dept2') {
			html += '<option value="' + esc(l2.id) + '">' + esc(l2.name) + '</option>';
			return;
		}
		html += '<optgroup label="' + esc(l2.name) + '">';
		(l2.children || []).forEach(function (l3?: any) {
			html += '<option value="' + esc(l3.id) + '">' + esc(l3.name) + '</option>';
		});
		html += '</optgroup>';
	});
	return html;
}
function applyRoster(res?: any) {
	if (res && res.roster) {
		shared.ROSTER = {
			members: res.roster,
			stats: res.stats || {},
			creditDept: (shared.ROSTER || {}).creditDept,
			unassigned: (shared.ROSTER || {}).unassigned,
			canEditRoles: (shared.ROSTER || {}).canEditRoles
		};
	}
	if (res && res.impact && shared.SET) {
		shared.SET.impact = res.impact;
	}
}
export function healthHtml(h?: any) {
	if (!h) {
		return '';
	}
	var blocks = [
		['missingGroups', '配置里写了、Nextcloud 里不存在的组', function (x?: any) { return x.group + '（' + x.kind + '）'; }],
		['noDept', '成员池里没有部门组的人', function (x?: any) { return x.name + '（' + x.roleLabel + '）'; }],
		['noSupervisor', '有成员但没有业务主管的三级部门', function (x?: any) { return x.name + '（' + x.members + ' 人）'; }],
		['scopeMismatch', '岗位范围与部门组不一致（兼岗时属正常，请核对）', function (x?: any) { return x.name + '：' + x.role + ' / 部门组 ' + x.deptLabel; }],
		['badRoles', '失效的岗位记录（账号不存在或范围已失效）', function (x?: any) { return x.uid + '：' + x.role + '（' + x.reason + '）'; }],
		['disabledAccounts', '已停用的账号（离职）：名下的项目与周报需要交接', function (x?: any) { return x.name + '（' + x.uid + '）' + (x.roleLabel ? ' · ' + x.roleLabel : ''); }],
		['strayRoles', '有岗位记录但已不在成员池（权限已失效，建议删除岗位）', function (x?: any) { return x.uid + '：' + x.rows + ' 条 · ' + x.label; }],
		['multiDeptGroups', '属于多个部门组（归属不确定，只保留一个）', function (x?: any) { return x.name + '：' + x.groups; }],
		['emptyGroups', '空的部门组（没有任何成员）', function (x?: any) { return x.group + '（' + x.kind + '）'; }]
	];
	var html = '<div class="mrf-health">';
	blocks.forEach(function (b?: any) {
		var list = h[b[0]] || [];
		html += '<details class="mrf-setdetails"' + (list.length ? ' open' : '') + '>'
			+ '<summary>' + esc(b[1]) + ' <span class="mrf-scopetag' + (list.length ? ' is-warn' : '') + '">' + list.length + '</span></summary>';
		if (list.length) {
			html += '<div class="mrf-chips">' + list.slice(0, 60).map(function (x?: any) {
				return '<span class="mrf-chip">' + esc(b[2](x)) + '</span>';
			}).join('') + (list.length > 60 ? '<span class="mrf-chip">… 共 ' + list.length + ' 项</span>' : '') + '</div>';
		}
		html += '</details>';
	});
	return html + '</div>';
}
function deptCell(m?: any) {
	var cross = m.scope === 'root';
	var title = (m.groups && m.groups.length) ? '所属组：' + m.groups.join(' / ') : '';
	if (m.dept3 === '' && m.dept2 === '') {
		return cross
			? '<span class="mrf-muted" title="' + esc(title) + '">' + esc(m.deptLabel || '跨部门') + '</span>'
			: '<span class="mrf-muted is-warn">未分配</span>';
	}
	return '<span title="' + esc(title) + '">' + esc(m.deptLabel) + '</span>';
}
function deptOptions(current?: any, keep?: any) {
	var html = keep ? '<option value="__keep">保持不动</option>' : '';
	html += '<option value=""' + (current === '' && !keep ? ' selected' : '') + '>不分部门</option>';
	DEPT2.forEach(function (l2?: any) {
		html += '<optgroup label="' + esc(l2.name) + '">';
		html += '<option value="' + esc(l2.id) + '"' + (current === l2.id ? ' selected' : '')
			+ '>' + esc(l2.name) + '（省部 · 总监）</option>';
		(l2.children || []).forEach(function (l3?: any) {
			html += '<option value="' + esc(l3.id) + '"' + (current === l3.id ? ' selected' : '')
				+ '>' + esc(l3.name) + '</option>';
		});
		html += '</optgroup>';
	});
	return html;
}
function roleOptions(current?: any, keep?: any) {
	var groups = [
		['一级本部', ['gm', 'gm_assist', 'channel', 'ops']],
		['二级省部', ['director']],
		['三级部门', ['supervisor', 'am']]
	];
	var html = keep ? '<option value="__keep">保持不动</option>' : '';
	groups.forEach(function (row?: any) {
		html += '<optgroup label="' + esc(row[0]) + '">';
		row[1].forEach(function (id?: any) {
			var name = roleName(id);
			if (!name) {
				return;
			}
			html += '<option value="' + esc(id) + '"' + (current === id ? ' selected' : '') + '>' + esc(name) + '</option>';
		});
		html += '</optgroup>';
	});
	return html;
}
function bulkBar() {
	var n = Object.keys(MEM.sel).length;
	return '<div class="mrf-bulkbar"' + (n ? '' : ' hidden') + '>'
		+ '<b>已选 <span id="bulk-n">' + n + '</span> 人</b>'
		+ '<label class="mrf-bulklabel">部门<select id="bulk-dept" class="mrf-mselect">' + deptOptions('', true) + '</select></label>'
		+ '<button type="button" class="mrf-btn" id="bulk-apply">应用调整</button>'
		+ '<button type="button" class="mrf-btn ghost sm" id="bulk-clear">取消选择</button>'
		+ '</div>';
}
/**
 * 人员交接对话框：选接手人 → 调 /api/v1/member/handover。
 * 接手人只能是成员池里、非信审、非管理员的在职账号。
 */
function handoverDialog(fromUid?: any) {
	var all = (shared.ROSTER && shared.ROSTER.members) || [];
	var from = all.filter(function (m?: any) { return m.uid === fromUid; })[0] || { name: fromUid };
	var options = all.filter(function (m?: any) {
		return m.uid !== fromUid && !m.isAdmin && m.inPool && m.isEnabled !== false;
	}).map(function (m?: any) {
		return '<option value="' + esc(m.uid) + '">' + esc(m.name) + (m.deptLabel ? ' · ' + esc(m.deptLabel) : '') + '</option>';
	}).join('');
	if (!options) {
		toast('没有可选的接手人（需要成员池里的在职账号）', true);
		return;
	}
	var back = document.createElement('div');
	back.className = 'mrf-dialog-back';
	back.innerHTML = '<div class="mrf-dialog" role="dialog" aria-modal="true">'
		+ '<h2 class="mrf-dialog-title">交接 ' + esc(from.name) + ' 的工作</h2>'
		+ '<div class="mrf-dialog-body">'
		+ '<p class="mrf-dialog-text">他名下的项目负责人、以及未完成任务的指派人，会转给下面这个人。周报历史不转移。</p>'
		+ '<label class="mrf-dialog-field"><span>接手人</span>'
		+ '<select data-to>' + options + '</select></label>'
		+ '<p class="mrf-hint" data-msg></p></div>'
		+ '<div class="mrf-dialog-foot">'
		+ '<button type="button" class="mrf-btn ghost" data-cancel>取消</button>'
		+ '<button type="button" class="mrf-btn" data-ok>确认交接</button>'
		+ '</div></div>';
	document.body.appendChild(back);
	function close() {
		back.remove();
	}
	(back.querySelector('[data-cancel]') as HTMLElement).addEventListener('click', close);
	back.addEventListener('click', function (e?: any) {
		if (e.target === back) {
			close();
		}
	});
	(back.querySelector('[data-ok]') as HTMLElement).addEventListener('click', function (e?: any) {
		var to = (back.querySelector('[data-to]') as HTMLSelectElement).value;
		var msg = back.querySelector('[data-msg]') as HTMLElement;
		e.target.disabled = true;
		api('/api/v1/member/handover', 'POST', {fromUid: fromUid, toUid: to}).then(function (res?: any) {
			close();
			toast('已把 ' + res.projects + ' 个项目、' + res.tasks + ' 个任务转给 ' + res.to);
			renderSettings();
		}).catch(function (err?: any) {
			e.target.disabled = false;
			msg.textContent = err.message;
		});
	});
}

export function refreshMem() {
	if (!view) { return; }
	var body = document.getElementById('mem-body') as HTMLElement;
	if (!body) {
		return;
	}
	body.innerHTML = memberRows();
	// 分页器跟 tbody 一起重建：人数变了、排序变了都要重画
	var pager = document.getElementById('mem-pager') as HTMLElement;
	if (pager) {
		pager.innerHTML = pagerHtml(MEM.page, memPageCount(), memFilteredCount(), '人', 'mempage');
	}
	view.querySelectorAll('[data-memsort]').forEach(function (b?: any) {
		b.classList.toggle('is-on', b.dataset.memsort === MEM.sort);
	});
	// 岗位 / 部门调整后筛选按钮上的计数跟着变
	view.querySelectorAll('.mrf-memchip').forEach(function (b?: any) {
		var n = memChipCount(b.dataset.f);
		var em = b.querySelector('em') as HTMLElement;
		if (n && !em) {
			em = document.createElement('em');
			b.appendChild(em);
		}
		if (em) {
			em.textContent = n ? num(n) : '';
			em.hidden = !n;
		}
	});
	var all = document.getElementById('mem-all') as HTMLInputElement;
	if (all) {
		var list = ((shared.ROSTER && shared.ROSTER.members) || []).filter(memMatch);
		all.checked = list.length > 0 && list.every(function (m?: any) {
			return !!(MEM.sel as any)[m.uid];
		});
	}
	syncBulk();
}
function syncBulk() {
	if (!view) { return; }
	var bar = view.querySelector('.mrf-bulkbar') as HTMLElement;
	if (!bar) {
		return;
	}
	var n = Object.keys(MEM.sel).length;
	bar.hidden = n === 0;
	var el = document.getElementById('bulk-n') as HTMLElement;
	if (el) {
		el.textContent = String(n);
	}
}
function memMsg(text?: any) {
	MEM.msg = text;
	var el = document.getElementById('mem-msg') as HTMLElement;
	if (el) {
		el.textContent = text;
	}
}
function assignMembers(uids?: any, roleId?: any, dept?: any) {
	var body: Record<string, any> = {uids: uids};
	if (roleId !== null) {
		body.roleId = roleId;
	}
	if (dept !== null) {
		body.dept = dept;
	}
	return api('/api/v1/member/assign', 'POST', body).then(function (res?: any) {
		if (res && res.roster) {
			shared.ROSTER = {
				members: res.roster,
				stats: res.stats || {},
				creditDept: (shared.ROSTER || {}).creditDept,
				unassigned: (shared.ROSTER || {}).unassigned
			};
		}
		if (res && res.impact && shared.SET) {
			shared.SET.impact = res.impact;
		}
		var notes: any = [];
		(res.results || []).forEach(function (r?: any) {
			notes = notes.concat(r.notes || []);
		});
		refreshMem();
		return {res: res, notes: notes};
	});
}
function closeEdit() {
	MEM.editing = '';
	refreshMem();
}
export function bindMembers() {
	const v = view;
	if (!v) { return; }
	var q = document.getElementById('mem-q') as HTMLInputElement;
	if (q) {
		q.addEventListener('input', function () {
			MEM.q = q.value.trim();
			MEM.page = 1;
			refreshMem();
		});
	}

	v.querySelectorAll('.mrf-memchip').forEach(function (btn?: any) {
		btn.addEventListener('click', function () {
			MEM.filter = btn.dataset.f || 'all';
			// 筛选变了要回到第一页，否则会停在一个空页上
			MEM.page = 1;
			v.querySelectorAll('.mrf-memchip').forEach(function (b?: any) {
				b.classList.toggle('is-active', b === btn);
			});
			refreshMem();
		});
	});

	// 排序与分页用事件委托：分页器每次 refreshMem 都会重建，
	// 直接给按钮绑事件的话，第二页就点不动了。
	var memBar = document.querySelector('.mrf-membar') as HTMLElement;
	if (memBar) {
		memBar.addEventListener('click', function (e?: any) {
			var btn = e.target.closest('[data-memsort]');
			if (!btn) {
				return;
			}
			MEM.sort = btn.dataset.memsort || 'name';
			MEM.page = 1;
			refreshMem();
		});
	}
	var memPager = document.getElementById('mem-pager') as HTMLElement;
	if (memPager) {
		memPager.addEventListener('click', function (e?: any) {
			var btn = e.target.closest('[data-mempage]');
			if (!btn) {
				return;
			}
			MEM.page = parseInt(btn.dataset.mempage, 10) || 1;
			refreshMem();
		});
	}

	var all = document.getElementById('mem-all') as HTMLInputElement;
	if (all) {
		all.addEventListener('change', function () {
			var list = ((shared.ROSTER && shared.ROSTER.members) || []).filter(function (m?: any) {
					return memMatch(m) && !m.isAdmin;
				});
				list.forEach(function (m?: any) {
					if (all.checked) {
					(MEM.sel as any)[m.uid] = true;
				} else {
					delete (MEM.sel as any)[m.uid];
				}
			});
			refreshMem();
		});
	}

	var body = document.getElementById('mem-body') as HTMLElement;
	if (body) {
		body.addEventListener('change', function (e?: any) {
			if (!e.target.classList.contains('mem-ck')) {
				return;
			}
			var tr = e.target.closest('tr');
			var uid = tr ? tr.dataset.uid : '';
			if (!uid) {
				return;
			}
			if (e.target.checked) {
				(MEM.sel as any)[uid] = true;
			} else {
				delete (MEM.sel as any)[uid];
			}
			syncBulk();
		});

		// 加岗位时：范围选项跟着岗位变（全辖 / 省 / 三级部门）
		body.addEventListener('change', function (e?: any) {
			if (!e.target.hasAttribute('data-newrole')) {
				return;
			}
			var tr = e.target.closest('tr');
			var scopeSel = tr ? tr.querySelector('[data-newscope]') as HTMLSelectElement : null;
			if (!scopeSel) {
				return;
			}
			scopeSel.innerHTML = scopeOptions(e.target.value);
			var row = ((shared.ROSTER && shared.ROSTER.members) || []).filter(function (m?: any) {
				return m.uid === tr.dataset.uid;
			})[0];
			// 默认选此人的部门（或其所在省）
			var want = row ? (roleScope(e.target.value) === 'dept2' ? row.dept2 : row.dept3) : '';
			if (want && scopeSel.querySelector('option[value="' + want + '"]') as HTMLElement) {
				scopeSel.value = want;
			}
		});

		body.addEventListener('click', function (e?: any) {
			var tr = e.target.closest('tr');
			if (!tr) {
				return;
			}
			var uid = tr.dataset.uid;
			if (e.target.hasAttribute('data-handover')) {
				handoverDialog(uid);
				return;
			}
			if (e.target.hasAttribute('data-edit')) {
				MEM.editing = uid;
				refreshMem();
				var sel = v.querySelector('tr[data-uid="' + uid + '"] [data-dept]') as HTMLElement;
				if (sel) {
					sel.focus();
				}
				return;
			}
			if (e.target.hasAttribute('data-cancel')) {
				closeEdit();
				return;
			}
			if (e.target.hasAttribute('data-addrole')) {
				var nr = tr.querySelector('[data-newrole]') as HTMLSelectElement;
				var ns = tr.querySelector('[data-newscope]') as HTMLSelectElement;
				e.target.disabled = true;
				api('/api/v1/member/role', 'POST', {uid: uid, roleId: nr ? nr.value : '', dept: ns ? ns.value : ''}).then(function (res?: any) {
					applyRoster(res);
					refreshMem();
					memMsg(uid + ' + ' + ((res.result || {}).label || ''));
					toast('已加岗位');
				}).catch(function (err?: any) {
					e.target.disabled = false;
					toast(err.message, true);
					memMsg('加岗位失败：' + err.message);
				});
				return;
			}
			if (e.target.hasAttribute('data-delrole')) {
				var rid = e.target.getAttribute('data-delrole');
				// 1.33.5：原生 window.confirm 换成与其他确认一致的 Nextcloud 风格弹窗（取消 = 不删，行为不变）
				var delBtn = e.target;
				confirmDialog({
					title: '删除岗位',
					body: '删除这条岗位？',
					okText: '删除',
					danger: true
				}).then(function (ok?: any) {
					if (!ok) {
						return;
					}
					delBtn.disabled = true;
					api('/api/v1/member/role/' + encodeURIComponent(rid), 'DELETE').then(function (res?: any) {
						applyRoster(res);
						refreshMem();
						memMsg(uid + ' − ' + ((res.result || {}).label || ''));
						toast('已删除岗位');
					}).catch(function (err?: any) {
						delBtn.disabled = false;
						toast(err.message, true);
						memMsg('删除岗位失败：' + err.message);
					});
				});
				return;
			}
			if (!e.target.hasAttribute('data-save')) {
				return;
			}
			var deptSel = tr.querySelector('[data-dept]') as HTMLSelectElement;
			var dept = deptSel ? deptSel.value : '';
			e.target.disabled = true;
			assignMembers([uid], null, dept).then(function (out?: any) {
				var res = out.res || {};
				var bad = (res.results || []).filter(function (r?: any) {
					return !r.ok;
				});
				MEM.editing = '';
				refreshMem();
				if (bad.length) {
					toast(bad[0].name + '：' + bad[0].error, true);
					memMsg(bad[0].error);
					return;
				}
				var name = (res.results && res.results[0] && res.results[0].name) || '已保存';
				memMsg(name + ' → ' + ((res.results[0] || {}).deptLabel || '')
					+ (out.notes.length ? '（' + out.notes.join('；') + '）' : ''));
				toast('已保存');
			}).catch(function (err?: any) {
				e.target.disabled = false;
				toast(err.message, true);
				memMsg('保存失败：' + err.message);
			});
		});
	}

	var apply = document.getElementById('bulk-apply') as HTMLButtonElement;
	if (apply) {
		apply.addEventListener('click', function () {
			var deptSel = document.getElementById('bulk-dept') as HTMLSelectElement;
			var dept = deptSel ? deptSel.value : '__keep';
			if (dept === '__keep') {
				toast('先选部门', true);
				return;
			}
			var uids = Object.keys(MEM.sel);
			if (!uids.length) {
				return;
			}
			apply.disabled = true;
			memMsg('正在调整 ' + uids.length + ' 人…');
			assignMembers(uids, null, dept)
				.then(function (out?: any) {
					apply.disabled = false;
					var res = out.res || {};
					var bad = (res.results || []).filter(function (r?: any) {
						return !r.ok;
					});
					MEM.sel = {};
					if (deptSel) {
						deptSel.value = '__keep';
					}
					refreshMem();
					if (bad.length) {
						toast(bad.length + ' 人没调成功，看表格里的提示', true);
						memMsg('失败 ' + bad.length + ' 人：' + bad.slice(0, 3).map(function (r?: any) {
							return r.name + '（' + r.error + '）';
						}).join('；'));
					} else {
						toast('已调整 ' + res.done + ' 人');
						memMsg('已调整 ' + res.done + ' 人' + (out.notes.length ? '；' + out.notes.slice(0, 2).join('；') : ''));
					}
				}).catch(function (err?: any) {
					apply.disabled = false;
					toast(err.message, true);
					memMsg('调整失败：' + err.message);
				});
		});
	}

	var clear = document.getElementById('bulk-clear') as HTMLElement;
	if (clear) {
		clear.addEventListener('click', function () {
			MEM.sel = {};
			refreshMem();
		});
	}
}
function roleScope(id?: any) {
	for (const r of ROLES) {
		if (r.id === id) {
			return r.scope;
		}
	}
	return '';
}
export function l2Row(l2?: any, i?: any, total?: any) {
	var used = (shared!.SET.lockedIds || {})[l2.id] || 0;
	var html = '<div class="mrf-l2" data-id="' + esc(l2.id) + '">';
	html += '<div class="mrf-l2-head">';
	html += '<input type="text" class="mrf-l2-name" value="' + esc(l2.name) + '" maxlength="30" placeholder="二级部门名称" aria-label="二级部门 ' + esc(l2.id) + ' 的名称">';
	html += '<code class="mrf-id"' + (used ? ' title="已有 ' + used + ' 个项目在用这个编码"' : '') + '>'
		+ esc(l2.id) + (used ? ' · ' + used + ' 项目' : '') + '</code>';
	html += '<span class="mrf-l2-act">';
	html += '<button type="button" class="mrf-icon" data-act="up"' + (i === 0 ? ' disabled' : '') + ' title="上移">↑</button>';
	html += '<button type="button" class="mrf-icon" data-act="down"' + (i === total - 1 ? ' disabled' : '') + ' title="下移">↓</button>';
	html += '<button type="button" class="mrf-icon is-del" data-act="del" title="删除">×</button>';
	html += '</span></div>';
	html += '<div class="mrf-l3list">';
	(l2.children || []).forEach(function (l3?: any) {
		var used3 = (shared!.SET.lockedIds || {})[l3.id] || 0;
		html += '<div class="mrf-l3" data-id="' + esc(l3.id) + '">';
		html += '<input type="text" class="mrf-l3-name" value="' + esc(l3.name) + '" maxlength="30" placeholder="三级部门名称" aria-label="三级部门 ' + esc(l3.id) + ' 的名称">';
		html += '<code class="mrf-id">' + esc(l3.id) + (used3 ? ' · ' + used3 + ' 项目' : '') + '</code>';
		html += '<button type="button" class="mrf-icon is-del" data-act="del" title="删除">×</button>';
		html += '</div>';
	});
	html += '<button type="button" class="mrf-add-l3" data-act="add-l3">+ 三级部门</button>';
	html += '</div></div>';
	return html;
}
const SCOPE_WORDS_JS: Record<string, string> = {root: '全辖', dept2: '本省', dept3: '本部门', self: '本人', none: '无'};
function scopeWordJs(scope?: any) {
	return SCOPE_WORDS_JS[scope] || '无';
}
export function targetRow(id?: any, name?: any, level?: any, parent?: any, value?: any, readonly?: any) {
	var cur = value === undefined || value === null ? '' : value;
	var cls = 'mrf-targetrow' + (level === 3 ? ' is-leaf' : ' is-sum')
		+ (readonly ? ' is-readonly' : '');
	var input = readonly
		? '<span class="mrf-target-sum">' + (cur ? num(cur) : '—') + '</span>'
		: '<input type="number" class="mrf-target-input" min="0" step="1" placeholder="不设" value="' + esc(cur) + '" aria-label="' + esc(parent ? parent + ' ' : '') + esc(name) + ' 的周投放目标（万元）">';
	return '<div class="' + cls + '" data-id="' + esc(id) + '">'
		+ '<span class="mrf-target-name">' + (parent ? esc(parent) + ' · ' : '') + esc(name) + '</span>'
		+ input
		+ '<span class="mrf-target-unit">万</span>'
		+ '</div>';
}
export function tagsBox(name?: any, list?: any, placeholder?: any) {
	var html = '<div class="mrf-tags" data-name="' + esc(name) + '">';
	(list || []).forEach(function (g?: any) {
		html += '<span class="mrf-tag" data-g="' + esc(g) + '">' + esc(g) + '<i class="mrf-tagx" title="移除">×</i></span>';
	});
	html += '<input type="text" class="mrf-taginput" placeholder="' + esc(placeholder || '回车添加') + '" aria-label="' + esc(name === 'staffGroups' ? '成员池组名' : '组名') + '">';
	return html + '</div>';
}
export function impactHtml(imp?: any) {
	// 1.32.4：人数、未归部门、没有岗位的人只在「人员归属」与体检里出现；这里只留按岗位人数与失效部门编码的项目
	var rows = '';
	ROLES.forEach(function (r?: any) {
		var n = ((imp || {}).byRole || {})[r.id] || 0;
		if (!n) {
			return;
		}
		rows += '<div class="mrf-dist-row"><span>' + esc(r.name) + '</span><b>' + n + ' 人</b></div>';
	});
	var html = rows ? '<div class="mrf-dist">' + rows + '</div>'
		: '<p class="mrf-hint">成员池里还没有人。先把人加进「成员池」里的组，或改这里的组名去对上已有的组。</p>';
	if (imp && imp.orphanProjects && imp.orphanProjects.length) {
		html += '<p class="mrf-warnline">有 ' + imp.orphanProjects.length + ' 个项目的部门编码已不在配置里，'
			+ '这些项目会从部门看板掉到「未分配」：'
			+ esc(imp.orphanProjects.slice(0, 3).map(function (p?: any) {
				return p.name;
			}).join('、')) + (imp.orphanProjects.length > 3 ? ' 等' : '') + '。</p>';
	}
	return html;
}
function collectSettings() {
	var cfg: Record<string, any> = {
		root: '',
		creditDept: '',
		staffGroups: [],
		tree: [],
		targets: {}
	};
	if (!view) { return cfg; }
	var rootInput = view.querySelector('#set-root') as HTMLInputElement;
	if (rootInput) {
		cfg.root = rootInput.value.trim();
	}
	var creditInput = view.querySelector('#set-credit') as HTMLInputElement;
	if (creditInput) {
		cfg.creditDept = creditInput.value.trim();
	}
	var staffBox = view.querySelector('.mrf-tags[data-name="staffGroups"]') as HTMLElement;
	if (staffBox) {
		cfg.staffGroups = tagsOf(staffBox);
	}
	var retAudit = view.querySelector('#set-ret-audit') as HTMLInputElement;
	var retDel = view.querySelector('#set-ret-deleted') as HTMLInputElement;
	var retStage = view.querySelector('#set-ret-stage') as HTMLInputElement;
	if (retAudit) {
		cfg.retention = {
			auditDays: parseInt(retAudit.value, 10) || 0,
			deletedDays: parseInt(retDel ? retDel.value : '0', 10) || 0,
			stageLogDays: parseInt(retStage ? retStage.value : '0', 10) || 0
		};
	}
view.querySelectorAll('.mrf-l2').forEach(function (n?: any) {
		var l2 = {
			id: n.dataset.id || '',
			name: (n.querySelector('.mrf-l2-name').value || '').trim(),
			children: [] as any[]
		};
		n.querySelectorAll('.mrf-l3').forEach(function (m?: any) {
			l2.children.push({
				id: m.dataset.id || '',
				name: (m.querySelector('.mrf-l3-name').value || '').trim()
			});
		});
		cfg.tree.push(l2);
	});
	// 周目标：空值表示这个部门不设目标，不提交这一项
	view.querySelectorAll('.mrf-targetrow').forEach(function (n?: any) {
		var input = n.querySelector('.mrf-target-input') as HTMLInputElement;
		var v = input ? input.value.trim() : '';
		if (v === '' || Number(v) <= 0) {
			return;
		}
		(cfg.targets as any)[n.dataset.id] = Math.round(Number(v));
	});
	return cfg;
}
function tagsOf(box?: any) {
	var out: any = [];
	if (!box) {
		return out;
	}
	box.querySelectorAll('.mrf-tag').forEach(function (t?: any) {
		if (t.dataset.g) {
			out.push(t.dataset.g);
		}
	});
	return out;
}
function newId(prefix?: any) {
	return prefix + Date.now().toString(36).slice(-5) + Math.floor(Math.random() * 9);
}
function addTagTo(box?: any, text?: any) {
	text = String(text || '').trim();
	if (!text) {
		return false;
	}
	var dup = false;
	box.querySelectorAll('.mrf-tag').forEach(function (t?: any) {
		if (t.dataset.g === text) {
			dup = true;
		}
	});
	if (dup) {
		return false;
	}
	var span = document.createElement('span');
	span.className = 'mrf-tag';
	span.dataset.g = text;
	span.innerHTML = esc(text) + '<i class="mrf-tagx" title="移除">×</i>';
	box.insertBefore(span, box.querySelector('.mrf-taginput') as HTMLElement);
	return true;
}
function setMsg(text?: any, isError?: any) {
	var el = document.getElementById('set-msg') as HTMLElement;
	if (!el) {
		return;
	}
	el.textContent = text;
	el.className = 'mrf-setmsg' + (isError ? ' is-error' : (text ? ' is-ok' : ''));
}
export function syncSetHead() {
	if (!view) { return; }
	var head = view.querySelector('.mrf-sethead') as HTMLElement;
	if (!head) {
		return;
	}
	view.style.setProperty('--mrf-sethead-h', (head.offsetHeight + 8) + 'px');
}
export function bindSettings() {
	if (!view) { return; }
	var addL2 = document.getElementById('set-add-l2') as HTMLElement;
	if (addL2) {
		addL2.addEventListener('click', function () {
			shared!.SET.config = collectSettings();
			shared!.SET.config.tree.push({id: newId('n'), name: '', children: []});
			paintSettings();
		});
	}

	view.querySelectorAll('.mrf-l2').forEach(function (node?: any) {
		node.querySelectorAll('[data-act]').forEach(function (btn?: any) {
			btn.addEventListener('click', function () {
				var act = btn.dataset.act;
				shared!.SET.config = collectSettings();
				var id = node.dataset.id;
				var idx = shared!.SET.config.tree.findIndex(function (x?: any) {
					return x.id === id;
				});
				if (idx < 0) {
					return;
				}
				if (act === 'add-l3') {
					shared!.SET.config.tree[idx].children.push({id: newId('n'), name: ''});
				} else if (act === 'del') {
					var used = (shared!.SET.lockedIds || {})[id] || 0;
					var msg = '删除二级部门「' + shared!.SET.config.tree[idx].name + '」，它下面的三级部门也会一起删掉。';
					if (used) {
						msg += '有 ' + used + ' 个项目挂在这个部门上，删除后会掉到「未分配」。';
					}
					confirmDialog({
						title: '删除二级部门',
						body: msg,
						okText: '删除',
						danger: true
					}).then(function (ok?: any) {
						if (!ok) {
							return;
						}
						shared!.SET.config = collectSettings();
						var i = shared!.SET.config.tree.findIndex(function (x?: any) {
							return x.id === id;
						});
						if (i >= 0) {
							shared!.SET.config.tree.splice(i, 1);
						}
						paintSettings();
					});
					return;
				} else if (act === 'up' && idx > 0) {
					var tmp = shared!.SET.config.tree[idx - 1];
					shared!.SET.config.tree[idx - 1] = shared!.SET.config.tree[idx];
					shared!.SET.config.tree[idx] = tmp;
				} else if (act === 'down' && idx < shared!.SET.config.tree.length - 1) {
					var tmp2 = shared!.SET.config.tree[idx + 1];
					shared!.SET.config.tree[idx + 1] = shared!.SET.config.tree[idx];
					shared!.SET.config.tree[idx] = tmp2;
				}
				paintSettings();
			});
		});
	});

	view.querySelectorAll('.mrf-l3').forEach(function (node?: any) {
		var del = node.querySelector('[data-act="del"]') as HTMLElement;
		if (!del) {
			return;
		}
		del.addEventListener('click', function () {
			shared!.SET.config = collectSettings();
			var id = node.dataset.id;
			var used = (shared!.SET.lockedIds || {})[id] || 0;
			var name = node.querySelector('.mrf-l3-name').value || '';
			var msg = '删除三级部门「' + name + '」？';
			if (used) {
				msg += '有 ' + used + ' 个项目挂在这个部门上，删除后会掉到「未分配」。';
			}
			confirmDialog({
				title: '删除三级部门',
				body: msg,
				okText: '删除',
				danger: true
			}).then(function (ok?: any) {
				if (!ok) {
					return;
				}
				shared!.SET.config = collectSettings();
				shared!.SET.config.tree.forEach(function (l2?: any) {
					l2.children = l2.children.filter(function (l3?: any) {
						return l3.id !== id;
					});
				});
				paintSettings();
			});
			return;
		});
	});

	view.querySelectorAll('.mrf-tags').forEach(function (box?: any) {
		var input = box.querySelector('.mrf-taginput') as HTMLInputElement;
		if (input) {
			input.addEventListener('keydown', function (e?: any) {
				if (e.key === 'Enter' || e.key === ',' || e.key === '，') {
					e.preventDefault();
					if (addTagTo(box, input.value)) {
						input.value = '';
					}
				} else if (e.key === 'Backspace' && input.value === '') {
					var tags = box.querySelectorAll('.mrf-tag');
					if (tags.length) {
						tags[tags.length - 1].remove();
					}
				}
			});
			input.addEventListener('blur', function () {
				if (addTagTo(box, input.value)) {
					input.value = '';
				}
			});
		}
		box.addEventListener('click', function (e?: any) {
			if (e.target.classList.contains('mrf-tagx')) {
				var tag = e.target.closest('.mrf-tag');
				if (tag) {
					tag.remove();
				}
				return;
			}
			if (e.target === box && input) {
				input.focus();
			}
		});
	});

	// 一键补建缺失的部门组：建完后刷新页面，体检和下拉都会跟着更新
	var syncGroups = document.getElementById('set-syncgroups') as HTMLButtonElement;
	if (syncGroups) {
		syncGroups.addEventListener('click', function () {
			syncGroups.disabled = true;
			syncGroups.textContent = '正在创建…';
			api('/api/v1/groups/sync', 'POST', {}).then(function (res?: any) {
				var n = (res.created || []).length;
				toast(n ? '已创建 ' + n + ' 个部门组' : '没有需要创建的组');
				renderSettings();
			}).catch(function (err?: any) {
				syncGroups.disabled = false;
				syncGroups.textContent = '创建缺失的组';
				toast(err.message, true);
			});
		});
	}

	// 删除空的部门组：确认后调用，完成后刷新
	var pruneGroups = document.getElementById('set-prunegroups') as HTMLButtonElement;
	if (pruneGroups) {
		pruneGroups.addEventListener('click', function () {
			confirmDialog({
				title: '删除空的部门组',
				body: '这些组在组织树里存在，但一个成员都没有。删除后如果以后有人要用，可以再点「创建缺失的组」建回来。',
				okText: '删除',
				danger: true
			}).then(function (ok?: any) {
				if (!ok) {
					return;
				}
				pruneGroups.disabled = true;
				api('/api/v1/groups/prune-empty', 'POST', {}).then(function (res?: any) {
					var n = (res.removed || []).length;
					toast(n ? '已删除 ' + n + ' 个空组' : '没有可删除的空组');
					renderSettings();
				}).catch(function (err?: any) {
					pruneGroups.disabled = false;
					toast(err.message, true);
				});
			});
		});
	}

	var save = document.getElementById('set-save') as HTMLButtonElement;	var save = document.getElementById('set-save') as HTMLButtonElement;
	if (save) {
		save.addEventListener('click', function () {
			var cfg = collectSettings();
			// 乐观锁：带上本页 GET /api/v1/settings 时的 updatedAt。他人先保存过，
			// 后端会拒绝这次整份覆盖，避免静默丢掉对方的改动（1.33.8）。
			cfg.expectedAt = (shared.SET && shared.SET.updatedAt) || 0;
			save.disabled = true;
			setMsg('正在保存…');
			api('/api/v1/settings', 'POST', cfg).then(function () {
				setMsg('已保存，正在刷新…');
				window.setTimeout(function () {
					window.location.reload();
				}, 700);
			}).catch(function (err?: any) {
				save.disabled = false;
				if (String(err.message).indexOf('已被他人修改') !== -1) {
					setMsg('保存失败：配置已被他人修改，本次未保存。', true);
					confirmDialog({
						title: '配置已被他人修改',
						body: '刚才有其他人保存了配置，本次保存没有生效。你的改动还在页面上；'
							+ '请先复制需要保留的内容，再重新载入最新配置。',
						okText: '重新载入',
						cancelText: '留在当前页'
					}).then(function (reload?: any) {
						if (reload) {
							renderSettings();
						}
					});
					return;
				}
				setMsg('保存失败：' + err.message, true);
			});
		});
	}

	var cancel = document.getElementById('set-cancel') as HTMLElement;
	if (cancel) {
		cancel.addEventListener('click', function () {
			renderSettings();
		});
	}

	var reset = document.getElementById('set-reset') as HTMLElement;
	if (reset) {
		reset.addEventListener('click', function () {
			confirmDialog({
				title: '恢复出厂配置',
				body: '当前的部门结构、成员池与信审组会恢复为出厂值（当前配置会留一份备份），项目数据与岗位不受影响。',
				okText: '恢复默认',
				danger: true
			}).then(function (ok?: any) {
				if (!ok) {
					return;
				}
				api('/api/v1/settings/reset', 'POST', {}).then(function () {
					setMsg('已恢复出厂配置，正在刷新…');
					window.setTimeout(function () {
						window.location.reload();
					}, 700);
				}).catch(function (err?: any) {
					setMsg('恢复失败：' + err.message, true);
				});
			});
		});
	}
}
