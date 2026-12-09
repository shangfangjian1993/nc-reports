import { numUnit } from '../utils/format';
import { esc } from '../utils/helpers';
import { STAGES } from '../utils/stage';
import { emptyState } from '../utils/ui';
import { AREA_L2, AREA_L3, CAN, DEPT2, LEAVES, ME, MY_DEPT3, SCOPE, SEES_ALL, SELF_DEPT, dept2OfLeaf, leafNameOf, root, state, view } from './01-shell';
import { PAGE_SIZE, PROJ_SORT, matchSearch } from './03-project-tools';
import { api, setToolbar, toast, loadError } from './04-utils';
import { BIZ_TYPES, PROJ_STATUS } from './05-constants';
import { bindProjectRows, projectList } from './06-dashboard';
import { renderRecycle } from './07-audit-recycle';
import { field } from './08-weekly-report';
import { start } from './17-boot';
export function renderProjects() {
	const v = view;
	if (!v) { return; }
	v.innerHTML = '<div class="mrf-loading">正在加载…</div>';
	api('/api/v1/dashboard').then(function (data?: any) {
		var projects = data.projects || [];
		var port = data.portfolio || {};
		var fromUrl = new URLSearchParams(window.location.search).get('dept');
		state.deptFilter = fromUrl === null || fromUrl === '' ? 'all' : fromUrl;
		state.dept3Filter = '';
		// ?new=1：概览页的空状态点「新建项目」跳过来时，直接把新建表单打开
		state.projectFormOpen = new URLSearchParams(window.location.search).get('new') === '1';

		// 部门下拉：二级部门用 optgroup 分组，三级部门缩进在组内。
		// 值直接用部门 id —— matchDept 里靠 LEAVES 判断哪一级。
		// 部门筛选按各岗位范围的并集（1.32.3）：全辖看全部；区域总监看所辖省；
		// 兼两个以上三级部门（主管 A 部 + 主管 B 部 / 客户经理 B 部）也给筛选，只列这些部门
		var leafSet = {};
		Object.keys(AREA_L3).forEach(function (k?: any) { (leafSet as any)[k] = true; });
		if (SELF_DEPT) {
			(leafSet as any)[SELF_DEPT] = true;
		}
		var l2Groups = DEPT2.map(function (l2?: any) {
			var whole = SEES_ALL || !!AREA_L2[l2.id];
			return {
				l2: l2,
				whole: whole,
				children: (l2.children || []).filter(function (l3?: any) {
					return whole || !!(leafSet as any)[l3.id];
				})
			};
		}).filter(function (g?: any) {
			return g.children.length > 0;
		});
		var leafCount = 0;
		l2Groups.forEach(function (g?: any) { leafCount += g.children.length; });
		var canFilter = SEES_ALL || Object.keys(AREA_L2).length > 0 || leafCount > 1;
		var deptOpts = '<option value="all">全部部门</option>';
		if (canFilter) {
			l2Groups.forEach(function (g?: any) {
				deptOpts += '<optgroup label="' + esc(g.l2.name) + '">';
				if (g.whole) {
					deptOpts += '<option value="' + esc(g.l2.id) + '">' + esc(g.l2.name) + ' · 全部</option>';
				}
				g.children.forEach(function (l3?: any) {
					deptOpts += '<option value="' + esc(l3.id) + '">' + esc(l3.name) + '</option>';
				});
				deptOpts += '</optgroup>';
			});
			if (SEES_ALL) {
				deptOpts += '<option value="none">未分配</option>';
			}
		}

		var sortOpts = '';
		[['updated', '最近更新'], ['client', '按客户'], ['amount', '金额'], ['name', '名称'], ['stage', '阶段']].forEach(function (s?: any) {
			sortOpts += '<option value="' + s[0] + '"'
				+ (state.projSort === s[0] ? ' selected' : '') + '>' + s[1] + '</option>';
		});

		setToolbar(
			SCOPE === 'self' ? '我的租赁项目' : '租赁项目',
			'',
			CAN.create ? '新建项目' : '',
			projects.length + ' 个',
			'<input type="search" id="mrf-proj-q" class="mrf-tb-search" placeholder="搜索项目和客户"'
				+ ' value="' + esc(state.projQuery) + '" aria-label="搜索项目">'
			+ (canFilter
				? '<select id="mrf-proj-dept" class="mrf-tb-select" aria-label="按部门筛选">'
					+ deptOpts + '</select>'
				: '')
			+ '<select id="mrf-proj-sort" class="mrf-tb-select" aria-label="排序">'
				+ sortOpts + '</select>'
		);

		var html = '<section class="mrf-panel">';
		html += '<div class="mrf-sumbar">';
		html += '<div class="mrf-sum"><span>储备</span><b>' + numUnit(port.reserveCount, ' 个') + '</b><em>' + numUnit(port.reserveAmount, ' 万元') + '</em></div>';
		html += '<div class="mrf-sum"><span>推进中</span><b>' + numUnit(port.pipelineCount, ' 个') + '</b><em>' + numUnit(port.pipelineAmount, ' 万元') + '</em></div>';
		html += '<div class="mrf-sum"><span>在管</span><b>' + numUnit(port.activeCount, ' 个') + '</b><em>' + numUnit(port.activeAmount, ' 万元') + '</em></div>';
		html += '</div>';

		html += '<div id="mrf-project-form"></div>';
		if (CAN.manage) {
			html += '<details class="mrf-recycle" id="mrf-recycle-wrap"><summary>回收站</summary>'
				+ '<div id="mrf-recycle"></div></details>';
		}
		html += '<div class="mrf-panel-body" id="mrf-proj-wrap"></div>';
		html += '</section>';

		v.innerHTML = html;

		// 概览页的空状态点「新建项目」跳过来时（?new=1），直接把新建表单打开
		if (state.projectFormOpen && CAN.create) {
			state.projectFormOpen = false;
			var newSlot = document.getElementById('mrf-project-form') as HTMLElement;
			if (newSlot) {
				renderProjectForm(newSlot, null);
			}
		}

		function paintList() {
			var q = state.projQuery.trim();
			var list = projects.filter(matchDept).filter(function (p?: any) {
				return matchSearch(p, q);
			});
			var sort = (PROJ_SORT as any)[state.projSort] || PROJ_SORT.updated;
			list = list.slice().sort(sort.cmp);
			var total = list.length;
			var pages = Math.max(1, Math.ceil(total / PAGE_SIZE));
			if (state.projPage > pages) {
				state.projPage = pages;
			}
			var from = (state.projPage - 1) * PAGE_SIZE;
			var pageItems = list.slice(from, from + PAGE_SIZE);
			var wrap = document.getElementById('mrf-proj-wrap') as HTMLElement;
			if (!wrap) {
				return;
			}
			if (!total) {
				if (q) {
					wrap.innerHTML = emptyState('没找到匹配的项目', '换个关键词，或清掉搜索条件看看全部。', '清空搜索');
				} else if (projects.length) {
					wrap.innerHTML = emptyState('这个筛选下还没有项目', '换个部门，或点右上角新建。');
				} else {
					wrap.innerHTML = emptyState('还没有项目', '把正在跟进的客户项目建在这里：填客户名和金额，汇报时能直接带入进展。',
						CAN.create ? '新建第一个项目' : '');
				}
			} else if (state.projSort === 'client') {
				// 按客户归组：同一客户的项目下面，客户名作为小标题；没填客户的项目归到「未填客户」
				wrap.innerHTML = projectListByClient(pageItems);
				if (pages > 1) {
					wrap.innerHTML += '<div class="mrf-pager">'
						+ '<button type="button" class="mrf-btn ghost sm" data-page-no="1"'
						+ (state.projPage <= 1 ? ' disabled' : '') + '>上一页</button>'
						+ '<span>第 ' + state.projPage + ' / ' + pages + ' 页 · 共 ' + total + ' 个</span>'
						+ '<button type="button" class="mrf-btn ghost sm" data-page-no="' + (state.projPage + 1) + '"'
						+ (state.projPage >= pages ? ' disabled' : '') + '>下一页</button>'
						+ '</div>';
				}
			}
			var count = document.querySelector('#mrf-tb-start .mrf-toolbar-meta') as HTMLElement;
			if (count) {
				count.textContent = total === projects.length
					? projects.length + ' 个'
					: total + ' / ' + projects.length + ' 个';
			}
			bindProjectRows();
			bindPager();
		}

		function bindPager() {
			v!.querySelectorAll('[data-page-no]').forEach(function (btn?: any) {
				btn.addEventListener('click', function () {
					state.projPage = parseInt(btn.dataset.pageNo, 10) || 1;
					paintList();
				});
			});
			var emptyNew = v!.querySelector('#mrf-proj-wrap [data-empty-action]') as HTMLElement;
			if (emptyNew) {
				emptyNew.addEventListener('click', function () {
					// 「清空搜索」：把搜索框清掉重新列；其余空状态的动作是「新建」
					if (state.projQuery.trim()) {
						state.projQuery = '';
						state.projPage = 1;
						var q = document.getElementById('mrf-proj-q') as HTMLInputElement;
						if (q) {
							q.value = '';
						}
						paintList();
						return;
					}
					var slot = document.getElementById('mrf-project-form') as HTMLElement;
					state.projectFormOpen = true;
					renderProjectForm(slot, null);
				});
			}
		}

		/**
		 * 筛选与排序的控件已经移到工具栏（不再是页内的 chips）。
		 * 这里只负责把 state 同步回控件，并绑定变更事件。
		 */
		function bindToolbarFilters() {
			var qEl = document.getElementById('mrf-proj-q') as HTMLInputElement;
			if (qEl) {
				qEl.addEventListener('input', function () {
					state.projQuery = qEl.value;
					state.projPage = 1;
					paintList();
				});
			}
			var dEl = document.getElementById('mrf-proj-dept') as HTMLSelectElement;
			if (dEl) {
				// 当前筛选值回填（可能来自 ?dept= 参数）
				if (state.deptFilter && dEl.querySelector('option[value="' + state.deptFilter + '"]') as HTMLElement) {
					dEl.value = state.deptFilter;
				}
				dEl.addEventListener('change', function () {
					state.deptFilter = dEl.value;
					state.dept3Filter = '';
					state.projPage = 1;
					paintList();
				});
			}
			var sEl = document.getElementById('mrf-proj-sort') as HTMLSelectElement;
			if (sEl) {
				sEl.addEventListener('change', function () {
					state.projSort = sEl.value;
					state.projPage = 1;
					paintList();
				});
			}
		}



		bindToolbarFilters();
		paintList();


		var recycleWrap = document.getElementById('mrf-recycle-wrap') as HTMLDetailsElement;
		if (recycleWrap) {
			var recycleLoaded = false;
			recycleWrap.addEventListener('toggle', function () {
				if (recycleWrap.open && !recycleLoaded) {
					recycleLoaded = true;
					renderRecycle();
				}
			});
		}

		var newBtn = document.querySelector('[data-toolbar-action]') as HTMLElement;
		if (newBtn) {
			newBtn.addEventListener('click', function () {
				var slot = document.getElementById('mrf-project-form') as HTMLElement;
				if (state.projectFormOpen) {
					slot.innerHTML = '';
					state.projectFormOpen = false;
					return;
				}
				state.projectFormOpen = true;
				renderProjectForm(slot, null);
			});
		}
	}).catch(function (err?: any) {
		loadError(err, renderProjects);
	});
}
function matchDept(p?: any) {
	var f = state.deptFilter;
	if (f === 'all') {
		return true;
	}
	var d2 = dept2OfLeaf(p.deptId);
	if (f === 'none') {
		return d2 === '';
	}
	// 直接按三级部门筛（区域总监看本省各部的卡片会带这种参数）
	if (LEAVES[f]) {
		return p.deptId === f;
	}
	if (d2 !== f) {
		return false;
	}
	return state.dept3Filter ? p.deptId === state.dept3Filter : true;
}
/**
 * 按客户分组的项目列表：复用 projectList 的行，只是在客户切换处插一个小标题。
 * 分页边界处同一客户可能被切开，标题会重复出现——可以接受，比不分组清楚。
 */
function projectListByClient(items?: any) {
	var html = '';
	var last: string | null = null;
	var buf: any[] = [];
	function flush() {
		if (buf.length) {
			html += projectList(buf);
			buf = [];
		}
	}
	items.forEach(function (p?: any) {
		var c = String(p.clientName || '').trim() || '';
		if (c !== last) {
			flush();
			last = c;
			var n = items.filter(function (x?: any) { return (String(x.clientName || '').trim() || '') === c; }).length;
			html += '<div class="mrf-grouphead"><b>' + (c ? esc(c) : '<span class="mrf-muted">未填客户</span>') + '</b><span>' + n + ' 个项目</span></div>';
		}
		buf.push(p);
	});
	flush();
	return html;
}

/**
 * 项目表单前端校验：必填与长度（与后端 validated() 的规则一致）。
 * 有错时标红 + 聚焦第一个出错字段，返回 false 拦截提交。
 */
function validateProjectForm(form?: any): boolean {
	var rules: any = {
		name: { required: true, max: 190, label: '项目名称' },
		clientName: { max: 190, label: '客户名称' },
		assetDesc: { max: 190, label: '租赁物' },
		nextAction: { max: 190, label: '下一步动作' },
		description: { max: 65535, label: '备注' }
	};
	var firstBad = null as HTMLInputElement | null;
	Object.keys(rules).forEach(function (name?: any) {
		var rule = rules[name];
		var el = form.querySelector('[name="' + name + '"]') as HTMLInputElement;
		if (!el) {
			return;
		}
		var v = String(el.value || '');
		var bad = (rule.required && v.trim() === '') || (rule.max && v.length > rule.max);
		el.classList.toggle('is-bad', bad);
		if (bad && !firstBad) {
			firstBad = el;
		}
	});
	if (firstBad) {
		firstBad.focus();
		toast('请检查标红的字段', true);
		return false;
	}
	return true;
}

export function renderProjectForm(container?: any, project?: any) {
	var p = project || {};
	var html = '<div class="mrf-formbox"><form class="mrf-form" id="mrf-project-edit">';
	// 新建时默认带出自己所在的三级部门；编辑时保留原值（可能确实未分配）
	var dept = project ? (p.deptId || '') : (MY_DEPT3 || SELF_DEPT || Object.keys(AREA_L3)[0] || '');
	html += '<div class="mrf-three">';
	html += textInput('clientName', '客户名称', p.clientName, '例如：华远重工股份有限公司');
	html += textInput('name', '项目名称', p.name, '例如：数控设备直租 5000 万元');
	html += deptSelect(dept);
	html += '</div>';

	html += '<div class="mrf-three">';
	html += selectInput('bizType', '业务类型', BIZ_TYPES, p.bizType || 'direct');
	html += textInput('assetDesc', '租赁物', p.assetDesc, '例如：五轴加工中心 12 台');
	html += numberInput('amount', '项目金额（万元）', p.amount, 10);
	html += '</div>';

	html += '<div class="mrf-three">';
	html += numberInput('termMonths', '期限（月）', p.termMonths, 1);
	html += numberInput('rate', '综合收益率（%）', p.rate, 0.01);
	html += selectInput('stage', '当前阶段', stageMap(), p.stage || 'reserve');
	html += '</div>';

	html += '<div class="mrf-three">';
	html += selectInput('status', '项目状态', PROJ_STATUS, p.status || 'active');
	html += '<div class="mrf-field"><label>下一步日期</label><input type="date" name="nextDate" value="' + esc((p.nextDate || '').slice(0, 10)) + '"></div>';
	html += '<div class="mrf-field"><label>计划起租日</label><input type="date" name="dueDate" value="' + esc((p.dueDate || '').slice(0, 10)) + '"></div>';
	html += '</div>';

	html += textInput('nextAction', '下一步动作', p.nextAction, '例如：补充近三年审计报告');

	html += '<div class="mrf-field"><label>备注<span class="mrf-tip">担保方式、资金来源、特殊条款</span></label>'
		+ '<textarea class="short" name="description">' + esc(p.description) + '</textarea></div>';
	html += '<input type="hidden" name="startDate" value="' + esc((p.startDate || '').slice(0, 10)) + '">';

	html += '<div class="mrf-form-foot"><button type="button" class="mrf-btn ghost" id="mrf-project-cancel">取消</button>'
		+ '<button type="submit" class="mrf-btn">' + (project ? '保存修改' : '创建项目') + '</button></div>';
	html += '</form></div>';
	container.innerHTML = html;

	var form = document.getElementById('mrf-project-edit') as HTMLFormElement;
	// 改对了就清红色：输入时去掉 is-bad
	form.addEventListener('input', function (e?: any) {
		var el = e.target;
		if (el && el.classList && el.classList.contains('is-bad')) {
			el.classList.remove('is-bad');
		}
	});
	document.getElementById('mrf-project-cancel')!.addEventListener('click', function () {
		container.innerHTML = '';
		state.projectFormOpen = false;
	});
	form.addEventListener('submit', function (e?: any) {
		e.preventDefault();
		// 前端先校验：标红 + 定位到第一个出错的字段，不等后端 400
		if (!validateProjectForm(form)) {
			return;
		}
		var payload: Record<string, any> = {
			name: (form!.querySelector('[name="name"]') as HTMLInputElement).value,
			clientName: form.clientName.value,
			bizType: form.bizType.value,
			deptId: form.deptId.value,
			assetDesc: form.assetDesc.value,
			amount: parseInt(form.amount.value, 10) || 0,
			termMonths: parseInt(form.termMonths.value, 10) || 0,
			rate: parseFloat(form.rate.value) || 0,
			stage: form.stage.value,
			status: form.status.value,
			nextAction: form.nextAction.value,
			nextDate: form.nextDate.value,
			dueDate: form.dueDate.value,
			startDate: form.startDate.value,
			description: form.description.value
		};
		if (project) {
			payload.id = project.id;
		}
		var submitBtn = form.querySelector('button[type="submit"]') as HTMLButtonElement;
		var wasText = submitBtn ? submitBtn.textContent : '';
		if (submitBtn) {
			submitBtn.disabled = true;
			submitBtn.textContent = project ? '保存中…' : '创建中…';
		}
		api('/api/v1/project', 'POST', payload).then(function () {
			toast(project ? '已保存' : '项目已创建');
			if (project) {
				window.location.reload();
			} else {
				renderProjects();
			}
		}).catch(function (err?: any) {
			if (submitBtn) {
				submitBtn.disabled = false;
				submitBtn.textContent = wasText;
			}
			toast('操作失败：' + err.message, true);
		});
	});
}
function stageMap() {
	var map = {};
	STAGES.forEach(function (s?: any) {
		(map as any)[s.key] = s.label;
	});
	return map;
}
function textInput(name?: any, label?: any, value?: any, placeholder?: any) {
	return '<div class="mrf-field"><label for="pf-' + name + '">' + label + '</label>'
		+ '<input type="text" id="pf-' + name + '" name="' + name + '" value="' + esc(value) + '" placeholder="' + esc(placeholder || '') + '"></div>';
}
function numberInput(name?: any, label?: any, value?: any, step?: any) {
	return '<div class="mrf-field"><label>' + label + '</label>'
		+ '<input type="number" min="0" step="' + step + '" name="' + name + '" value="'
		+ (value === null || value === undefined ? '' : esc(value)) + '"></div>';
}
function selectInput(name?: any, label?: any, map?: any, current?: any) {
	var html = '<div class="mrf-field"><label>' + label + '</label><select name="' + name + '">';
	Object.keys(map).forEach(function (k?: any) {
		html += '<option value="' + k + '"' + (current === k ? ' selected' : '') + '>' + esc(map[k]) + '</option>';
	});
	return html + '</select></div>';
}
function deptSelect(current?: any) {
	// 可选部门 = 各岗位能放项目的部门的并集（兼岗时多个岗位一起算）
	var roles = (ME.roles && ME.roles.length) ? ME.roles : [ME];
	var all = false;
	var leafOk = {};
	var allowNone = false;
	roles.forEach(function (r?: any) {
		if (r.scope === 'root') {
			all = true;
			allowNone = true;
		} else if (r.scope === 'dept2' && r.dept2) {
			DEPT2.forEach(function (l2?: any) {
				if (l2.id === r.dept2) {
					(l2.children || []).forEach(function (l3?: any) {
						(leafOk as any)[l3.id] = true;
					});
				}
			});
		} else if (r.scope === 'dept3' && r.dept3) {
			(leafOk as any)[r.dept3] = true;
		} else if (r.scope === 'self') {
			if (r.dept3) {
				(leafOk as any)[r.dept3] = true;
			} else {
				allowNone = true;
			}
		}
	});
	var leafIds = Object.keys(leafOk);
	// 只有一个可选部门：固定显示
	if (!all && !allowNone && leafIds.length === 1) {
		return '<div class="mrf-field"><label>归属部门</label>'
			+ '<input type="text" value="' + esc(leafNameOf(leafIds[0]!)) + '" disabled>'
			+ '<input type="hidden" name="deptId" value="' + esc(leafIds[0]!) + '"></div>';
	}
	var allowed = DEPT2.map(function (l2?: any) {
		return {id: l2.id, name: l2.name, children: (l2.children || []).filter(function (l3?: any) {
			return all || (leafOk as any)[l3.id];
		})};
	});
	var html = '<div class="mrf-field"><label>归属部门<span class="mrf-tip">三级部门</span></label>'
		+ '<select name="deptId">' + (allowNone ? '<option value=""' + (current ? '' : ' selected') + '>未分配</option>' : '');
	allowed.forEach(function (l2?: any) {
		var children = l2.children || [];
		if (!children.length) {
			return;
		}
		html += '<optgroup label="' + esc(l2.name) + '">';
		children.forEach(function (l3?: any) {
			html += '<option value="' + l3.id + '"' + (current === l3.id ? ' selected' : '') + '>'
				+ esc(l3.name) + '</option>';
		});
		html += '</optgroup>';
	});
	return html + '</select></div>';
}
