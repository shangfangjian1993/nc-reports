/* 周报与项目 · 前端（金融租赁版） */
(function () {
	'use strict';

	var root = document.getElementById('mrf');
	if (!root) {
		return;
	}

	var view = document.getElementById('mrf-view');
	if (!view) {
		return;
	}

	var state = {
		page: root.dataset.page || 'dashboard',
		projectId: root.dataset.projectId || '',
		manager: root.dataset.manager === '1',
		uid: root.dataset.uid || '',
		projectFormOpen: false,
		taskFormOpen: false,
		deptFilter: 'all',
		dept3Filter: '',
		projQuery: '',
		projSort: 'updated',
		projPage: 1
	};

	/* ---------- 组织架构 ---------- */

	var ORG = {};
	try {
		ORG = JSON.parse(root.dataset.org || '{}') || {};
	} catch (e) {
		ORG = {};
	}

	var ORG_ROOT = ORG.root || '华中业务部';
	var LEAVES = ORG.leaves || {};
	var DEPT2 = ORG.tree || [];
	var MY_DEPT3 = root.dataset.myDept || '';
	var MY_DEPT2 = root.dataset.myDept2 || '';
	var MY_DEPT_LABEL = root.dataset.myDeptLabel || '';

	function leafNameOf(id) {
		return LEAVES[id] ? LEAVES[id].name : '';
	}

	function dept2OfLeaf(id) {
		return LEAVES[id] ? LEAVES[id].dept2 : '';
	}

	function deptLabelOf(id) {
		return LEAVES[id] ? LEAVES[id].name : '未分配';
	}

	function dept2Name(id) {
		for (var i = 0; i < DEPT2.length; i++) {
			if (DEPT2[i].id === id) {
				return DEPT2[i].name;
			}
		}
		return '';
	}

	function myDeptPath() {
		if (!MY_DEPT2) {
			return '';
		}
		return ORG_ROOT + ' / ' + dept2Name(MY_DEPT2) + (MY_DEPT3 ? ' / ' + leafNameOf(MY_DEPT3) : '');
	}

	/* ---------- 我的岗位与权限 ---------- */

	var ME = {};
	try {
		ME = JSON.parse(root.dataset.role || '{}') || {};
	} catch (e) {
		ME = {};
	}
	ME.can = ME.can || {};

	var SCOPE = ME.scope || 'self';
	var IS_SYSADMIN = ME.id === 'sysadmin';
	var CAN = {
		team: !!ME.can.team,
		create: !!ME.can.create,
		edit: ME.can.edit || 'none',
		del: !!ME.can.delete,
		configure: !!ME.can.configure,
		manage: !!ME.can.manage
	};
	var ROLES = [];
	try {
		ROLES = JSON.parse(root.dataset.roles || '[]') || [];
	} catch (e) {
		ROLES = [];
	}
	var GROUP_PLAN = [];
	try {
		GROUP_PLAN = JSON.parse(root.dataset.groupPlan || '[]') || [];
	} catch (e) {
		GROUP_PLAN = [];
	}

	// 管理幅度由角色决定，不再看 managers 组
	state.manager = CAN.team;

	var SCOPE_WORD = { root: '全辖', dept2: '本省', dept3: '本部门', self: '我', none: '无' };

	function scopeWord() {
		return SCOPE_WORD[SCOPE] || '';
	}

	function roleName(id) {
		for (var i = 0; i < ROLES.length; i++) {
			if (ROLES[i].id === id) {
				return ROLES[i].name;
			}
		}
		return '';
	}

	function roleLevelName(level) {
		return { 1: '一级本部', 2: '二级省部', 3: '三级部门' }[level] || '其他';
	}

	/* ---------- 涨红跌绿 ---------- */

	/**
	 * 环比数字：涨红跌绿（中国习惯），0 视为持平。
	 * @param {number} cur 本期
	 * @param {number} prev 上期
	 * @param {string} unit 单位
	 */
	function delta(cur, prev, unit) {
		cur = Number(cur || 0);
		prev = Number(prev || 0);
		var diff = cur - prev;
		var cls = 'flat';
		if (diff > 0) {
			cls = 'up';
		} else if (diff < 0) {
			cls = 'down';
		}
		var pct = prev === 0 ? null : Math.round(diff * 100 / Math.abs(prev));
		var text = pct === null
			? (diff === 0 ? '持平' : (diff > 0 ? '+' : '') + num(diff))
			: (diff > 0 ? '+' : '') + pct + '%';
		var label = diff === 0 ? '与上周持平'
			: (diff > 0 ? '较上周增加 ' : '较上周减少 ') + num(Math.abs(diff)) + (unit || '');
		return '<span class="mrf-delta ' + cls + '" title="' + esc(label) + '" aria-label="' + esc(label) + '">'
			+ esc(text) + '</span>';
	}

	/* ---------- 确认对话框 ---------- */

	/**
	 * 设计系统内的确认框，替代原生 window.confirm。
	 * 返回 Promise<boolean>：确认 true，取消 false。
	 *
	 * @param {object} opt {title, body, okText, cancelText, danger}
	 */
	function confirmDialog(opt) {
		opt = opt || {};
		return new Promise(function (resolve) {
			var back = document.createElement('div');
			back.className = 'mrf-dialog-back';
			var field = '';
			if (opt.input) {
				field = '<label class="mrf-dialog-field">'
					+ '<span>' + esc(opt.input.label || '说明') + '</span>'
					+ '<textarea rows="3" data-input placeholder="' + esc(opt.input.placeholder || '') + '"></textarea>'
					+ '<em class="mrf-dialog-warn" data-warn></em>'
					+ '</label>';
			}
			back.innerHTML = '<div class="mrf-dialog" role="dialog" aria-modal="true">'
				+ '<h3>' + esc(opt.title || '确认操作') + '</h3>'
				+ (opt.body ? '<p>' + esc(opt.body) + '</p>' : '')
				+ field
				+ '<div class="mrf-dialog-foot">'
				+ '<button type="button" class="mrf-btn ghost" data-cancel>' + esc(opt.cancelText || '取消') + '</button>'
				+ '<button type="button" class="mrf-btn' + (opt.danger ? ' danger' : '') + '" data-ok>'
				+ esc(opt.okText || '确定') + '</button>'
				+ '</div></div>';
			document.body.appendChild(back);

			function close(v) {
				back.classList.add('is-out');
				window.setTimeout(function () {
					back.remove();
				}, 160);
				document.removeEventListener('keydown', onKey);
				resolve(v);
			}
			function onKey(e) {
				if (e.key === 'Escape') {
					close(false);
				}
			}
			document.addEventListener('keydown', onKey);
			back.querySelector('[data-ok]').addEventListener('click', function () {
				var box = back.querySelector('[data-input]');
				if (!box) {
					close(true);
					return;
				}
				var val = box.value.trim();
				if (opt.input.required && !val) {
					var warn = back.querySelector('[data-warn]');
					if (warn) {
						warn.textContent = opt.input.requiredText || '这一项必填。';
					}
					box.classList.add('is-bad');
					box.focus();
					return;
				}
				var out = {};
				out[opt.input.name || 'note'] = val;
				close(out);
			});
			back.querySelector('[data-cancel]').addEventListener('click', function () {
				close(false);
			});
			back.addEventListener('click', function (e) {
				if (e.target === back) {
					close(false);
				}
			});
			window.setTimeout(function () {
				var box = back.querySelector('[data-input]');
				if (box) {
					box.focus();
					return;
				}
				var ok = back.querySelector('[data-ok]');
				if (ok) {
					ok.focus();
				}
			}, 30);
		});
	}

	/* ---------- 带操作的提示条 ---------- */

	/**
	 * toast 的加强版：可以带一个动作按钮（比如「撤销」）。
	 * @param {string} message 文字
	 * @param {object} opt {error, actionText, onAction, ms}
	 */
	function toastAction(message, opt) {
		opt = opt || {};
		var el = document.createElement('div');
		el.className = 'mrf-toast' + (opt.error ? ' is-error' : '') + ' has-action';
		el.innerHTML = '<span>' + esc(message) + '</span>';
		var btn = null;
		if (opt.actionText && typeof opt.onAction === 'function') {
			btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'mrf-toast-action';
			btn.textContent = opt.actionText;
			btn.addEventListener('click', function () {
				opt.onAction();
				dismiss();
			});
			el.appendChild(btn);
		}
		var timer;
		function dismiss() {
			window.clearTimeout(timer);
			el.classList.add('is-out');
			window.setTimeout(function () {
				el.remove();
			}, 220);
		}
		document.body.appendChild(el);
		timer = window.setTimeout(dismiss, opt.ms || (btn ? 6000 : 2200));
		return dismiss;
	}

	/* ---------- 项目列表：搜索 / 排序 / 分页 ---------- */

	var PROJ_SORT = {
		updated: {label: '最近更新', cmp: function (a, b) { return (b.updatedAt || 0) - (a.updatedAt || 0); }},
		amount: {label: '金额从大到小', cmp: function (a, b) { return (b.amount || 0) - (a.amount || 0); }},
		name: {label: '按名称', cmp: function (a, b) { return String(a.name || '').localeCompare(String(b.name || ''), 'zh-CN'); }},
		stage: {label: '按阶段', cmp: function (a, b) { return (STAGE_INDEX[b.stage] || 0) - (STAGE_INDEX[a.stage] || 0); }}
	};

	var PAGE_SIZE = 20;

	function matchSearch(p, q) {
		if (!q) {
			return true;
		}
		var hay = [
			p.name, p.clientName, p.assetDesc, p.ownerName,
			p.description, deptLabelOf(p.deptId), BIZ_TYPES[p.bizType]
		].join(' ').toLowerCase();
		return hay.indexOf(q.toLowerCase()) >= 0;
	}

	function projSortButton(key, label) {
		return '<button type="button" class="mrf-fbtn' + (state.projSort === key ? ' is-on' : '') + '" data-sort="' + key + '">'
			+ esc(label) + '</button>';
	}

	/**
	 * 分页条。
	 *
	 * 项目列表、人员归属表、回收站共用一套，别再各写一遍。
	 *
	 * @param {number} page 当前页（从 1 开始）
	 * @param {number} pages 总页数
	 * @param {number} total 总条数
	 * @param {string} unit 条数单位（「个项目」「人」…）
	 * @param {string} attr 分页按钮的属性名，各处自己绑事件
	 */
	function pagerHtml(page, pages, total, unit, attr) {
		if (pages <= 1) {
			return '';
		}
		return '<div class="mrf-pager">'
			+ '<button type="button" class="mrf-btn ghost sm" data-' + attr + '="1"'
			+ (page <= 1 ? ' disabled' : '') + '>上一页</button>'
			+ '<span>第 ' + page + ' / ' + pages + ' 页 · 共 ' + total + ' ' + unit + '</span>'
			+ '<button type="button" class="mrf-btn ghost sm" data-' + attr + '="' + (page + 1) + '"'
			+ (page >= pages ? ' disabled' : '') + '>下一页</button>'
			+ '</div>';
	}

	/**
	 * 排序按钮组（复用项目列表那套 mrf-fbtn 样式）。
	 *
	 * @param {Array<{key: string, label: string}>} defs
	 * @param {string} current 当前排序 key
	 * @param {string} attr 按钮属性名
	 */
	function sortBarHtml(defs, current, attr) {
		var html = '<div class="mrf-sortbar">';
		defs.forEach(function (d) {
			html += '<button type="button" class="mrf-fbtn' + (current === d.key ? ' is-on' : '') + '"'
				+ ' data-' + attr + '="' + d.key + '">' + esc(d.label) + '</button>';
		});
		return html + '</div>';
	}

	/* ---------- 明细行关联项目 ---------- */

	/** 可关联的项目（当前用户可见的那些） */
	var LINK_PROJECTS = [];

	function projectOptions(current) {
		var html = '<option value="">不关联</option>';
		LINK_PROJECTS.forEach(function (p) {
			var label = p.name || ('项目 ' + p.id);
			if (p.clientName) {
				label += ' · ' + p.clientName;
			}
			html += '<option value="' + esc(p.id) + '"' + (String(current) === String(p.id) ? ' selected' : '') + '>'
				+ esc(label) + '</option>';
		});
		return html;
	}

	/* ---------- 项目导入面板 ---------- */

	var PROJ_IMPORT = {rows: [], fileName: ''};

	function projImportUi() {
		return '<div class="mrf-importbar">'
			+ '<button type="button" class="mrf-btn ghost sm" id="proj-imp-tpl">下载模板</button>'
			+ '<label class="mrf-btn ghost sm mrf-filelabel">选择 CSV 文件'
			+ '<input type="file" id="proj-imp-file" accept=".csv,text/csv" hidden></label>'
			+ '<span class="mrf-hint">按模板批量导入项目台账，逐行独立成败。</span>'
			+ '</div><div id="proj-imp-preview"></div>';
	}

	function bindProjImport() {
		var tpl = document.getElementById('proj-imp-tpl');
		if (tpl) {
			tpl.addEventListener('click', projImportTemplate);
		}
		var file = document.getElementById('proj-imp-file');
		if (file) {
			file.addEventListener('change', function () {
				var f = file.files && file.files[0];
				if (!f) {
					return;
				}
				PROJ_IMPORT.fileName = f.name;
				var reader = new FileReader();
				reader.onload = function () {
					var grid = csvParse(String(reader.result || ''));
					var out = projImportParse(grid);
					var box = document.getElementById('proj-imp-preview');
					if (out.error) {
						PROJ_IMPORT.rows = [];
						if (box) {
							box.innerHTML = '<div class="mrf-impbox"><div class="mrf-impbox-head"><b>'
								+ esc(f.name) + '</b><span class="mrf-minitag is-warn">' + esc(out.error)
								+ '</span></div></div>';
						}
						toast(out.error, true);
						return;
					}
					PROJ_IMPORT.rows = out.rows;
					if (box) {
						box.innerHTML = projImportPreviewHtml();
						bindProjImportPreview();
					}
				};
				reader.readAsText(f, 'UTF-8');
			});
		}
	}

	function bindProjImportPreview() {
		var apply = document.getElementById('proj-imp-apply');
		if (apply) {
			apply.addEventListener('click', function () {
				var rows = PROJ_IMPORT.rows.filter(function (r) {
					return r.status === 'ready';
				});
				if (!rows.length) {
					return;
				}
				apply.disabled = true;
				apply.textContent = '正在导入…';
				api('/api/project/import', 'POST', {rows: rows}).then(function (res) {
					var bad = (res.results || []).filter(function (r) {
						return !r.ok;
					});
					PROJ_IMPORT.rows = [];
					var box = document.getElementById('proj-imp-preview');
					if (box) {
						box.innerHTML = '';
					}
					toast('导入 ' + (res.done || 0) + ' 个' + (res.failed ? '，失败 ' + res.failed + ' 个' : ''), res.failed > 0);
					renderProjects();
				}).catch(function (err) {
					apply.disabled = false;
					apply.textContent = '导入';
					toast('导入失败：' + err.message, true);
				});
			});
		}
		var close = document.getElementById('proj-imp-close');
		if (close) {
			close.addEventListener('click', function () {
				PROJ_IMPORT.rows = [];
				var box = document.getElementById('proj-imp-preview');
				if (box) {
					box.innerHTML = '';
				}
			});
		}
	}

	/* ---------- 工具 ---------- */

	function esc(value) {
		return String(value === null || value === undefined ? '' : value)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;');
	}

	function api(path, method, body) {
		var opts = {
			method: method || 'GET',
			credentials: 'same-origin',
			headers: { requesttoken: OC.requestToken }
		};
		if (body) {
			opts.headers['Content-Type'] = 'application/json';
			opts.body = JSON.stringify(body);
		}
		return fetch(OC.generateUrl('/apps/reports' + path), opts).then(function (res) {
			return res.text().then(function (text) {
				var data = null;
				try {
					data = text ? JSON.parse(text) : null;
				} catch (e) {
					data = null;
				}
				if (!res.ok) {
					var detail = data && Array.isArray(data.messages) && data.messages.length
						? data.messages.join('；')
						: (data && (data.error || data.message));
					throw new Error(detail || ('HTTP ' + res.status));
				}
				return data;
			});
		});
	}

	function toast(message, isError) {
		var el = document.createElement('div');
		el.className = 'mrf-toast' + (isError ? ' is-error' : '');
		el.textContent = message;
		document.body.appendChild(el);
		window.setTimeout(function () {
			el.classList.add('is-out');
			window.setTimeout(function () {
				el.remove();
			}, 220);
		}, 2200);
	}

	function fmtDate(value) {
		if (!value) {
			return '';
		}
		var parts = String(value).slice(0, 10).split('-');
		if (parts.length !== 3) {
			return value;
		}
		return parts[1] + '/' + parts[2];
	}

	/** 秒级时间戳 → 2026-11-28 */
	function fmtStamp(ts) {
		if (!ts) {
			return '';
		}
		var d = new Date(ts * 1000);
		var m = ('0' + (d.getMonth() + 1)).slice(-2);
		var day = ('0' + d.getDate()).slice(-2);
		return d.getFullYear() + '-' + m + '-' + day;
	}

	function today() {
		var d = new Date();
		var m = ('0' + (d.getMonth() + 1)).slice(-2);
		var day = ('0' + d.getDate()).slice(-2);
		return d.getFullYear() + '-' + m + '-' + day;
	}

	function isOverdue(value) {
		return value && String(value).slice(0, 10) < today();
	}

	function url(path) {
		return OC.generateUrl('/apps/reports' + path);
	}

	/** 千分位，0 显示为 — */
	function num(value) {
		if (!value) {
			return '—';
		}
		return Number(value).toLocaleString('zh-CN');
	}

	function wan(value) {
		return num(value) === '—' ? '—' : num(value);
	}

	/* ---------- 业务常量 ---------- */

	var TASK_STATUS = { todo: '待办', doing: '进行中', done: '已完成' };
	var PROJ_STATUS = { planning: '规划中', active: '进行中', paused: '暂停', done: '已结清' };
	var PROJ_PILL = { planning: 'mute', active: 'info', paused: 'wait', done: 'ok' };

	var BIZ_TYPES = {
		direct: '直租',
		saleback: '回租',
		operating: '经营性租赁',
		sublease: '转租赁'
	};

	var STAGES = [
		{ key: 'reserve', label: '储备' },
		{ key: 'initiate', label: '立项' },
		{ key: 'dd', label: '尽调' },
		{ key: 'risk', label: '风审' },
		{ key: 'approve', label: '审批' },
		{ key: 'sign', label: '签约' },
		{ key: 'fund', label: '起租' },
		{ key: 'post', label: '租后' }
	];

	var STAGE_INDEX = {};
	STAGES.forEach(function (s, i) {
		STAGE_INDEX[s.key] = i;
	});

	var MOODS = ['顺利', '正常', '有风险', '受阻'];

	function stageIndex(key) {
		return STAGE_INDEX[key] === undefined ? 0 : STAGE_INDEX[key];
	}

	function stageLabel(key) {
		return STAGES[STAGE_INDEX[key] || 0].label;
	}

	function stagePill(key) {
		// 储备=灰 · 立项/尽调=蓝 · 风审/审批=橙 · 签约/起租=绿 · 租后=青
		var cls = 'stage-' + (STAGE_INDEX[key] !== undefined ? key : 'reserve');
		return '<span class="mrf-pill ' + cls + '">' + stageLabel(key) + '</span>';
	}

	function pill(status) {
		return '<span class="mrf-pill ' + (PROJ_PILL[status] || 'mute') + '">'
			+ esc(PROJ_STATUS[status] || status) + '</span>';
	}

	function projectTitle(p) {
		return p.clientName || p.name;
	}

	/* ---------- 概览 ---------- */

	function renderDashboard() {
		view.innerHTML = '<div class="mrf-loading">正在加载…</div>';
		api('/api/dashboard').then(function (data) {
			var report = data.myReport;
			var team = data.team || { total: 0, submitted: 0, pending: [] };
			var stats = data.weekStats || { invest: 0, lease: 0, approve: 0, visit: 0 };
			var port = data.portfolio || {};
			var projects = data.projects || [];
			var tasks = data.myTasks || [];
			var pct = team.total ? Math.round(team.submitted * 100 / team.total) : 0;

			var html = '';

			if (IS_SYSADMIN) {
				html += '<section class="mrf-hero">';
				html += '<div class="mrf-hero-text">';
				html += '<span class="mrf-eyebrow">' + esc(ME.name) + ' · ' + esc(data.week.label) + '</span>';
				html += '<h2>全辖概览</h2>';
				html += '<p>系统管理员不参与业务：这里只用于核对面板数据是否与配置一致，项目与周报由业务人员维护。</p>';
				html += '</div><div class="mrf-hero-actions">';
				html += '<a class="mrf-btn" href="' + url('/settings') + '">组织与人员配置</a>';
				html += '</div></section>';
			} else {
				html += '<section class="mrf-hero' + (report ? '' : ' is-todo') + '">';
				html += '<div class="mrf-hero-text">';
				html += '<span class="mrf-eyebrow">' + esc(data.week.label) + '</span>';
				html += '<h2>' + (report ? '本周汇报已提交' : '本周汇报还没提交') + '</h2>';
				html += '<p>' + (report
					? '投放 ' + num(report.investAmount) + ' 万元 · 起租 ' + num(report.leaseCount) + ' 笔 · 状态「' + esc(report.mood || '正常') + '」'
					: '请在本周五 17:00 前填写本周业绩与项目推进情况') + '</p>';
				html += '</div>';
				html += '<div class="mrf-hero-actions">';
				html += '<a class="mrf-btn" href="' + url('/report') + '">' + (report ? '查看 / 修改' : '去填写') + '</a>';
				html += '</div></section>';
			}
			var businessUser = !IS_SYSADMIN;

			var mine = SCOPE === 'self';
			if (ME.id === 'am' && !ME.dept3) {
				html += '<div class="mrf-notice">你还没有被分配到部门，当前只显示你本人主办的项目和周报。'
					+ '联系管理员把你的账号加入部门组（如「湖北一部」）和岗位组后即可看到本部门数据。</div>';
			}
			html += '<div class="mrf-kpis">';
			var tg = data.target || {};
			html += '<div class="mrf-kpi"><b>' + num(stats.invest) + '<small> 万</small></b>'
				+ '<span>' + (mine ? '我本周投放' : '本周' + scopeWord() + '投放')
				+ (stats.prev ? delta(stats.invest, stats.prev.invest, ' 万元') : '')
				+ '</span><em>起租 ' + num(stats.lease) + ' 笔</em>'
				+ (tg.hasTarget ? '<div class="mrf-target-rate' + (tg.rate >= 100 ? ' is-ok' : '') + '">'
					+ '<span class="mrf-tr-top"><b>目标达成 ' + tg.rate + '%</b>'
					+ '<em>目标 ' + num(tg.target) + ' 万</em></span>'
					+ '<i style="--mrf-rate:' + Math.min(100, Math.max(0, tg.rate)) + '%"></i>'
					+ '</div>' : '')
				+ '</div>';
			html += '<div class="mrf-kpi"><b>' + num(port.pipelineCount) + '<small> 个</small></b>'
				+ '<span>' + (mine ? '我在推进的项目' : '推进中的项目') + '</span><em>' + num(port.pipelineAmount) + ' 万元</em></div>';
			html += '<div class="mrf-kpi"><b>' + num(port.activeAmount) + '<small> 万</small></b>'
				+ '<span>' + (mine ? '我的在管资产' : '在管租赁资产') + '</span><em>' + num(port.activeCount) + ' 个项目</em></div>';
			if (CAN.team) {
				html += '<div class="mrf-kpi"><b>' + team.submitted + '<small> / ' + team.total + '</small></b>'
					+ '<span>本周汇报提交</span><div class="mrf-bar is-thin"><i style="width:' + pct + '%"></i></div></div>';
			} else if (businessUser) {
				html += '<div class="mrf-kpi"><b>' + (report ? '已提交' : '未提交') + '</b>'
					+ '<span>我的本周汇报</span><em>' + (report ? '可继续修改' : '点上方去填写') + '</em></div>';
			}
			html += '</div>';

			html += deptBoard(data.depts || []);

			html += '<div class="mrf-cols">';

			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>' + (mine ? '我的租赁项目' : '租赁项目') + '<span class="mrf-count">' + projects.length + '</span></h2>'
				+ '<a href="' + url('/projects') + '">全部项目</a></div>';
			html += '<div class="mrf-panel-body">';
			html += projects.length ? projectList(projects) : emptyState(
				'还没有项目',
				'项目台账是这里的核心，先建一个试试。',
				CAN.create ? '<button type="button" class="mrf-btn" id="mrf-dash-new-project">新建项目</button>' : ''
			);
			// 概览页的「新建项目」：跳到项目页并自动打开新建表单
			var dashNew = document.getElementById('mrf-dash-new-project');
			if (dashNew) {
				dashNew.addEventListener('click', function () {
					window.location.href = url('/projects') + '?new=1';
				});
			}
			html += '</div></section>';

			html += '<aside class="mrf-side">';

			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>我的任务<span class="mrf-count">' + tasks.length + '</span></h2></div>';
			html += '<div class="mrf-panel-body">';
			if (!tasks.length) {
				html += '<p class="mrf-muted">暂时没有指派给你的任务。</p>';
			} else {
				html += '<div class="mrf-simple">';
				tasks.slice(0, 6).forEach(function (t) {
					var over = isOverdue(t.dueDate);
					html += '<div class="mrf-simple-item"><div class="t">'
						+ '<b>' + esc(t.title) + '</b>'
						+ '<span>' + esc(t.projectName || '') + '</span></div>'
						+ (t.dueDate ? '<div class="when' + (over ? ' over' : '') + '">' + fmtDate(t.dueDate) + '</div>' : '')
						+ '</div>';
				});
				html += '</div>';
			}
			html += '</div></section>';

			html += stageSummary(port);
			if (CAN.team) {
				html += rolePanel(data.roleCounts || {});
			}

			if (CAN.team && (team.total - team.submitted) > 0) {
				html += '<section class="mrf-panel">';
				html += '<div class="mrf-panel-head"><h2>本周未提交<span class="mrf-count">' + (team.total - team.submitted) + '</span></h2></div>';
				html += '<div class="mrf-panel-body"><div class="mrf-chips">';
				(team.pending || []).slice(0, 12).forEach(function (m) {
					html += '<span class="mrf-chip">' + esc(m.name) + '</span>';
				});
				if ((team.total - team.submitted) > 12) {
					html += '<span class="mrf-chip">+' + (team.total - team.submitted - 12) + '</span>';
				}
				html += '</div></div></section>';
			}

			html += '</aside></div>';

			view.innerHTML = html;
			bindProjectRows();
		}).catch(function (err) {
			view.innerHTML = '<div class="mrf-empty">加载失败：' + esc(err.message) + '</div>';
		});
	}

	/** 0 也照常显示的数字（千分位） */
	function amt(value) {
		return Number(value || 0).toLocaleString('zh-CN');
	}

	/**
	 * 部门看板：华中业务部下属二级部门的项目组合与本周业绩。
	 * 点卡片跳到项目页并按该部门筛选。
	 */
	function deptBoard(depts) {
		if (!depts.length) {
			return '';
		}
		var rows = [];
		var title = '部门看板';
		var badge = ORG_ROOT;
		if (SCOPE === 'root') {
			rows = depts.filter(function (d) {
				return d.level === 2 && d.id !== '';
			});
		} else if (SCOPE === 'dept2') {
			rows = depts.filter(function (d) {
				return d.level === 3 && d.parent === MY_DEPT2;
			});
			title = '部门看板';
			badge = dept2Name(MY_DEPT2) || ORG_ROOT;
		} else {
			// 三级部门、客户经理没有向下看的必要
			return '';
		}
		if (!rows.length) {
			return '';
		}

		var html = '<section class="mrf-panel mrf-deptpanel">';
		html += '<div class="mrf-panel-head"><h2>' + esc(title) + '<span class="mrf-count">' + esc(badge) + '</span></h2>'
			+ '<a href="' + url('/projects') + '">项目明细</a></div>';
		html += '<div class="mrf-panel-body"><div class="mrf-deptboard">';
		rows.forEach(function (d) {
			var href = url('/projects') + '?dept=' + encodeURIComponent(d.id);
			html += '<a class="mrf-deptcard" href="' + href + '">';
			html += '<div class="mrf-deptcard-head"><b>' + esc(d.name) + '</b><em>' + d.members + ' 人</em></div>';
			html += '<div class="mrf-deptcard-main"><span>在管资产</span><b>' + amt(d.activeAmount) + '<em>万元</em></b></div>';
			html += '<div class="mrf-deptcard-meta">'
				+ '<span>推进 ' + amt(d.pipelineAmount) + ' 万 · ' + d.pipelineCount + ' 个</span>'
				+ '<span>储备 ' + amt(d.reserveAmount) + ' 万 · ' + d.reserveCount + ' 个</span>'
				+ '</div>';
			html += '<div class="mrf-deptcard-foot">'
				+ '<span>本周投放 ' + amt(d.weekInvest) + ' 万</span>'
				+ '<span class="' + (d.submitted < d.members ? 'is-warn' : '') + '">汇报 ' + d.submitted + '/' + d.members + '</span>'
				+ '</div>';
			html += '</a>';
		});
		html += '</div>';

		var un = depts.filter(function (d) {
			return !d.id;
		})[0];
		if (SCOPE === 'root' && un && un.projectCount) {
			html += '<div class="mrf-deptboard-foot"><span>还有 ' + un.projectCount + ' 个项目没归部门 · '
				+ amt(un.reserveAmount + un.pipelineAmount + un.activeAmount) + ' 万元</span>'
				+ '<a href="' + url('/projects') + '?dept=none">去分配</a></div>';
		}

		html += '</div></section>';
		return html;
	}

	function rolePanel(counts) {
		if (!counts) {
			return '';
		}
		var order = ['gm', 'gm_assist', 'channel', 'ops', 'director', 'supervisor', 'am'];
		var rows = '';
		order.forEach(function (id) {
			if (!counts[id]) {
				return;
			}
			rows += '<div class="mrf-dist-row"><span>' + esc(roleName(id) || id) + '</span>'
				+ '<b>' + counts[id] + '</b><em>人</em></div>';
		});
		if (!rows) {
			return '';
		}
		return '<section class="mrf-panel"><div class="mrf-panel-head"><h2>岗位构成</h2>'
			+ '<a href="' + url('/team') + '">组织架构</a></div>'
			+ '<div class="mrf-panel-body"><div class="mrf-dist">' + rows + '</div></div></section>';
	}

	function stageSummary(port) {
		var by = (port && port.byStage) || {};
		var total = 0;
		Object.keys(by).forEach(function (k) {
			total += by[k].count;
		});
		if (!total) {
			return '';
		}
		var html = '<section class="mrf-panel">';
		html += '<div class="mrf-panel-head"><h2>阶段分布</h2></div>';
		html += '<div class="mrf-panel-body"><div class="mrf-dist">';
		STAGES.forEach(function (s) {
			var item = by[s.key];
			if (!item || !item.count) {
				return;
			}
			html += '<div class="mrf-dist-row"><span>' + s.label + '</span>'
				+ '<b>' + item.count + '</b>'
				+ '<em>' + num(item.amount) + ' 万</em></div>';
		});
		html += '</div></div></section>';
		return html;
	}

	function projectList(projects) {
		var html = '<ul class="mrf-projlist">';
		projects.forEach(function (p) {
			html += '<li class="mrf-prow" data-project="' + p.id + '">';
			html += '<div class="mrf-prow-main">'
				+ '<span class="mrf-prow-name">' + esc(projectTitle(p)) + '</span>'
				+ '<span class="mrf-prow-desc">' + esc(p.name) + (p.assetDesc ? ' · ' + esc(p.assetDesc) : '') + '</span>'
				+ '<span class="mrf-prow-meta">'
				+ (BIZ_TYPES[p.bizType] ? '<em>' + esc(BIZ_TYPES[p.bizType]) + '</em>' : '')
				+ (p.deptId ? '<em>' + esc(deptLabelOf(p.deptId)) + '</em>' : '')
				+ (p.amount ? '<em>' + num(p.amount) + ' 万</em>' : '')
				+ (p.ownerName ? '<em>' + esc(p.ownerName) + '</em>' : '')
				+ '</span></div>';
			html += '<span class="mrf-prow-type">' + esc(BIZ_TYPES[p.bizType] || '') + '</span>';
			html += '<span class="mrf-prow-dept">' + esc(deptLabelOf(p.deptId)) + '</span>';
			html += '<span class="mrf-prow-amt">' + (p.amount ? num(p.amount) + '<em>万</em>' : '—') + '</span>';
			html += stagePill(p.stage);
			html += '<span class="mrf-prow-owner">' + esc(p.ownerName || '') + '</span>';
			html += '</li>';
		});
		return html + '</ul>';
	}

	function bindProjectRows() {
		view.querySelectorAll('[data-project]').forEach(function (el) {
			el.addEventListener('click', function () {
				window.location.href = url('/projects/' + el.dataset.project);
			});
		});
	}

	/* ---------- 操作留痕 / 回收站 / 周报锁定 ---------- */

	var AUDIT_LABEL = {
		create: '新建',
		update: '修改',
		delete: '删除',
		restore: '恢复',
		stage: '推进阶段',
		submit: '提交周报',
		unlock: '退回修改',
		lock: '封存周报'
	};

	function auditText(a) {
		var label = AUDIT_LABEL[a.action] || a.action;
		var who = a.actorName || a.actorId || '系统';
		var when = a.createdAt ? fmtStamp(a.createdAt) : '';
		return {
			label: label,
			who: who,
			when: when,
			detail: a.detail || '',
			full: label + ' · ' + who + (when ? ' · ' + when : '') + (a.detail ? ' · ' + a.detail : '')
		};
	}

	function auditListHtml(rows, emptyText) {
		if (!rows || !rows.length) {
			return '<p class="mrf-hint">' + esc(emptyText || '还没有操作记录。') + '</p>';
		}
		var html = '<ul class="mrf-auditlist">';
		rows.forEach(function (a) {
			var t = auditText(a);
			html += '<li><span class="mrf-audit-act">' + esc(t.label) + '</span>'
				+ '<span class="mrf-audit-who">' + esc(t.who) + '</span>'
				+ '<span class="mrf-audit-when">' + esc(t.when) + '</span>'
				+ (t.detail ? '<span class="mrf-audit-detail">' + esc(t.detail) + '</span>' : '')
				+ '</li>';
		});
		return html + '</ul>';
	}

	/**
	 * 阶段时间线：谁 · 什么时候 · 从哪到哪 · 为什么。
	 */
	function timelineHtml(rows) {
		if (!rows || !rows.length) {
			return '<p class="mrf-hint">还没有阶段推进记录。</p>';
		}
		var html = '<ul class="mrf-timeline">';
		rows.forEach(function (r) {
			var who = r.actorName || r.actorId || '系统';
			var when = r.createdAt ? fmtStamp(r.createdAt) : '';
			html += '<li><span class="mrf-tl-move">' + esc(stageLabel(r.fromStage))
				+ ' <i>→</i> ' + esc(stageLabel(r.toStage)) + '</span>'
				+ '<span class="mrf-audit-who">' + esc(who) + '</span>'
				+ '<span class="mrf-audit-when">' + esc(when) + '</span>'
				+ (r.note ? '<span class="mrf-tl-note">' + esc(r.note) + '</span>' : '')
				+ '</li>';
		});
		return html + '</ul>';
	}

	/* ---------- 回收站 ---------- */

	/** 回收站的排序口径 */
	var RECYCLE_SORT = {
		newest: {label: '删除时间（新→旧）', cmp: function (a, b) { return (b.deletedAt || 0) - (a.deletedAt || 0); }},
		oldest: {label: '删除时间（旧→新）', cmp: function (a, b) { return (a.deletedAt || 0) - (b.deletedAt || 0); }},
		name: {label: '名称', cmp: function (a, b) { return String(a.name || '').localeCompare(String(b.name || ''), 'zh-CN'); }}
	};

	function renderRecycle() {
		var box = document.getElementById('mrf-recycle');
		if (!box) {
			return;
		}
		api('/api/projects/deleted').then(function (data) {
			var list = data.projects || [];
			if (!list.length) {
				box.innerHTML = emptyState('回收站是空的', '删掉的项目会放到这里，随时可以恢复。');
				return;
			}
			var sort = RECYCLE_SORT[RECYCLE.sort] || RECYCLE_SORT.newest;
			list = list.slice().sort(sort.cmp);
			var total = list.length;
			var pages = Math.max(1, Math.ceil(total / PAGE_SIZE));
			if (RECYCLE.page > pages) {
				RECYCLE.page = pages;
			}
			var from = (RECYCLE.page - 1) * PAGE_SIZE;
			var pageItems = list.slice(from, from + PAGE_SIZE);

			var html = sortBarHtml([
				{key: 'newest', label: '删除时间（新→旧）'},
				{key: 'oldest', label: '删除时间（旧→新）'},
				{key: 'name', label: '名称'}
			], RECYCLE.sort, 'recsort');
			html += '<div class="mrf-mtable-wrap"><table class="mrf-mtable"><thead><tr>'
				+ '<th>项目</th><th>客户</th><th>金额</th><th>删除人</th><th>删除时间</th><th class="mrf-rowact"><span class="mrf-sronly">操作</span></th>'
				+ '</tr></thead><tbody>';
			pageItems.forEach(function (p) {
				html += '<tr data-uid="' + esc(p.id) + '">';
				html += '<td data-label="项目">' + esc(p.name) + '</td>';
				html += '<td data-label="客户">' + esc(p.clientName || '—') + '</td>';
				html += '<td data-label="金额">' + (p.amount ? num(p.amount) + ' 万' : '—') + '</td>';
				html += '<td data-label="删除人">' + esc(p.deletedByName || '—') + '</td>';
				html += '<td data-label="删除时间">' + esc(p.deletedAt ? fmtStamp(p.deletedAt) : '—') + '</td>';
				html += '<td class="mrf-rowact"><button type="button" class="mrf-btn sm" data-restore="' + esc(p.id) + '">恢复</button></td>';
				html += '</tr>';
			});
			html += '</tbody></table></div>';
			html += pagerHtml(RECYCLE.page, pages, total, '个项目', 'recpage');
			box.innerHTML = html;

			// 排序
			box.querySelectorAll('[data-recsort]').forEach(function (btn) {
				btn.addEventListener('click', function () {
					RECYCLE.sort = btn.dataset.recsort || 'newest';
					RECYCLE.page = 1;
					renderRecycle();
				});
			});
			// 分页
			box.querySelectorAll('[data-recpage]').forEach(function (btn) {
				btn.addEventListener('click', function () {
					RECYCLE.page = parseInt(btn.dataset.recpage, 10) || 1;
					renderRecycle();
				});
			});

			box.querySelectorAll('[data-restore]').forEach(function (btn) {
				btn.addEventListener('click', function () {
					btn.disabled = true;
					api('/api/project/' + btn.dataset.restore + '/restore', 'POST').then(function () {
						toast('已恢复');
						renderRecycle();
						if (state.page === 'projects') {
							renderProjects();
						}
					}).catch(function (err) {
						btn.disabled = false;
						toast('恢复失败：' + err.message, true);
					});
				});
			});
		}).catch(function (err) {
			box.innerHTML = '<p class="mrf-hint">回收站加载失败：' + esc(err.message) + '</p>';
		});
	}

	/* ---------- 每周汇报 ---------- */

	function renderReports() {
		view.innerHTML = '<div class="mrf-loading">正在加载…</div>';
		api('/api/dashboard').then(function (data) {
			var report = data.myReport || {};
			var week = data.week;
			var done = data.doneThisWeek || [];
			// 明细行要能选项目
			LINK_PROJECTS = (data.projects || []).slice(0, 200);

			var html = '<div class="mrf-cols">';

			html += '<section class="mrf-panel mrf-panel-form">';
			html += '<div id="mrf-report-locked"></div>';
			html += '<form class="mrf-form" id="mrf-report-form">';

			html += '<div class="mrf-form-head">';
			html += '<div><h2>' + esc(week.label)
				+ (MY_DEPT_LABEL && MY_DEPT_LABEL !== '未分配'
					? '<span class="mrf-deptchip" title="' + esc(myDeptPath()) + '">' + esc(MY_DEPT_LABEL) + '</span>'
					: '')
				+ (ME.name ? '<span class="mrf-deptchip is-role" title="' + esc(ME.hint || '') + '">' + esc(ME.name) + '</span>' : '')
				+ '</h2>'
+ '<p>按板块填，明细一行一条、可增删；周五 17:00 截止，草稿随时可存，提交后仍可改。</p></div>';
			html += '<div class="mrf-moods" id="mrf-moods">';
			MOODS.forEach(function (m) {
				var on = (report.mood || '正常') === m;
				html += '<button type="button" class="mrf-mood' + (on ? ' is-on' : '') + '" data-mood="' + m + '">' + m + '</button>';
			});
			html += '<input type="hidden" name="mood" value="' + esc(report.mood || '正常') + '">';
			html += '</div></div>';

			// 01 本周拜访
			html += block('01', '本周拜访', '走访了谁、谈到什么程度', false,
				'<div class="mrf-metrics is-2">'
				+ metric('visitCount', '拜访家数', report.visitCount, '家', 1)
				+ '</div>'
				+ rowsField('visitText', '拜访明细', report.visitText));

			// 02 本周起租
			var leaseBody = '<div class="mrf-metrics is-3">'
				+ metric('investAmount', '投放金额', report.investAmount, '万元', 10)
				+ metric('leaseCount', '起租笔数', report.leaseCount, '笔', 1)
				+ metric('approveCount', '批复 / 上会', report.approveCount, '笔', 1)
				+ '</div>'
				+ rowsField('leaseText', '起租明细', report.leaseText);
			if (done.length) {
				leaseBody += '<div class="mrf-pullbar"><span>本周在项目里完成 <b>' + done.length + '</b> 项，可带入「其他推进」</span>';
				leaseBody += '<button type="button" class="mrf-btn ghost sm" id="mrf-pull-all">全部带入</button>';
				leaseBody += '<div class="mrf-chips">';
				done.forEach(function (t, i) {
					leaseBody += '<button type="button" class="mrf-chip as-btn" data-pull="' + i + '">' + esc(t.title) + '</button>';
				});
				leaseBody += '</div></div>';
			}
			leaseBody += rowsField('doneText', '其他推进', report.doneText);
			html += block('02', '本周起租', '已落地的合同与投放', false, leaseBody);

			// 03 下周计划
			// 台账里「下一步动作」落在下周的，给一条提示 + 带入按钮。
			// 做成「建议」而不是自动填 —— 用户能改能删，不会把人填错的内容直接提交上去。
			var planBody = rowsField('planText', '计划事项', report.planText);
			var nextActs = nextWeekActions(data.projects || [], data.week);
			if (nextActs.length) {
				// 提示条单独拼，最后再放到编辑器上面。
				// 别写成 planBody += '...' + planBody —— 那样右侧读到的是已拼过 chips 的
				// planBody，提示条会被自己套自己，渲染两遍。
				var chips = '';
				nextActs.forEach(function (a, i) {
					chips += '<button type="button" class="mrf-chip as-btn" data-plan-pull="' + i + '">'
						+ esc(a.nextAction) + '</button>';
				});
				planBody = '<div class="mrf-pullbar">'
					+ '<span>台账里有 <b>' + nextActs.length + '</b> 个项目的下一步动作落在下周</span>'
					+ '<button type="button" class="mrf-btn ghost sm" id="mrf-plan-pull-all">带入</button>'
					+ '<div class="mrf-chips">' + chips + '</div></div>'
					+ planBody;
			}
			html += block('03', '下周计划', '拟上会、拟签约、拟投放', false, planBody);

			// 04 下周起租
			html += block('04', '下周起租', '预计下周落地的合同', false,
				'<div class="mrf-metrics is-2">'
				+ metric('nextLeaseCount', '预计笔数', report.nextLeaseCount, '笔', 1)
				+ metric('nextLeaseAmount', '预计金额', report.nextLeaseAmount, '万元', 10)
				+ '</div>'
				+ rowsField('nextLeaseText', '预计起租明细', report.nextLeaseText));

			// 补充：风险与协作（弱化，不占板块编号）
			html += block('', '补充：风险与协作', '选填', true,
				'<div class="mrf-two">'
				+ field('riskText', '风险与逾期', report.riskText, '客户、金额、逾期天数、处置进展', 'short')
				+ field('needText', '需协调支持', report.needText, '风控、法务、资金、审批', 'short')
				+ '</div>');

			html += '<div class="mrf-form-foot">';
			html += '<span class="mrf-save-hint" id="mrf-save-hint"></span>';
			html += '<button type="submit" class="mrf-btn ghost" data-submit="0">保存草稿</button>';
			html += '<button type="submit" class="mrf-btn" data-submit="1">提交汇报</button>';
			html += '</div>';

			html += '</form></section>';

			html += '<aside class="mrf-side">';
			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>历史汇报</h2></div>';
			html += '<div class="mrf-panel-body"><div id="mrf-history" class="mrf-hist">'
				+ '<span class="mrf-muted">加载中…</span></div></div></section>';

			if (CAN.team) {
				html += '<section class="mrf-panel">';
				html += '<div class="mrf-panel-head"><h2>团队提交</h2><span class="mrf-count">' + esc(ME.scopeLabel || '') + '</span></div>';
				html += '<div class="mrf-panel-body"><div id="mrf-team"><span class="mrf-muted">加载中…</span></div></div></section>';
			} else {
				html += '<section class="mrf-panel">';
				html += '<div class="mrf-panel-head"><h2>我的权限</h2></div>';
				html += '<div class="mrf-panel-body"><p class="mrf-rolecap">'
					+ '<b>' + esc(ME.name || '未分配角色') + '</b>'
					+ (ME.label ? '<span>' + esc(ME.label) + '</span>' : '')
					+ '</p><p class="mrf-hint">' + esc(ME.hint || '') + '</p>'
					+ '<p class="mrf-hint">'
					+ '· 业绩数字填本周实际发生额，没有就填 0<br>'
					+ '· 项目推进按客户写，写清阶段变化<br>'
					+ '· 逾期与风险事项务必写金额和天数</p></div></section>';
			}

			html += '</aside></div>';

			view.innerHTML = html;
			bindMoods();
			bindRows();
			bindReportForm(week.key, data.myLock);
			bindDoneTasks(done);
			bindPlanActions(nextActs);
			loadHistory();
			if (CAN.team) {
				loadTeam();
			}
		}).catch(function (err) {
			view.innerHTML = '<div class="mrf-empty">加载失败：' + esc(err.message) + '</div>';
		});
	}

	function metric(name, label, value, unit, step) {
		return '<label class="mrf-metric" for="f-' + name + '">'
			+ '<span class="mrf-metric-label">' + label + '</span>'
			+ '<span class="mrf-metric-input"><input type="number" min="0" step="' + step + '" id="f-' + name
			+ '" name="' + name + '" value="' + (parseInt(value, 10) || 0) + '"><em>' + unit + '</em></span>'
			+ '</label>';
	}

	function field(name, label, value, tip, size) {
		return '<div class="mrf-field"><label for="f-' + name + '">' + label
			+ (tip ? '<span class="mrf-tip">' + tip + '</span>' : '') + '</label>'
			+ '<textarea class="' + (size || '') + '" id="f-' + name + '" name="' + name + '">' + esc(value) + '</textarea></div>';
	}

	/* ---------- 行式明细：一行一条，可增删 ---------- */

	/* 哪些明细能反填上方数字 */
	var ROW_FILL = { visitText: 1, leaseText: 1, nextLeaseText: 1 };

	/* 第 4 列是「项目」下拉，存项目 id，用来把周报明细和台账对上。
	   老数据只有 3 列，读出来第 4 格为空，保存时尾部空值会被去掉，不影响兼容。 */
	var ROW_COLS = {
		visitText: ['客户', '对接人', '结论 / 下一步', {label: '项目', type: 'project'}],
		leaseText: ['客户', '金额（万）', '起租日', {label: '项目', type: 'project'}],
		doneText: ['项目', '进展'],
		planText: ['事项', '要做的事', '目标时间'],
		nextLeaseText: ['客户', '预计金额（万）', '预计起租日', {label: '项目', type: 'project'}]
	};

	/** 需要带项目列的明细 */
	var ROW_LINKED = {visitText: 1, leaseText: 1, nextLeaseText: 1};

	/** 老数据是纯文本（每行一条，可能用 / 分隔），统一转成单元格数组 */
	function splitRows(text) {
		var out = [];
		String(text || '').split(/\r?\n/).forEach(function (line) {
			var s = line.replace(/^\s*[-*·•]\s*/, '').trim();
			if (!s) {
				return;
			}
			if (s.indexOf('\t') >= 0) {
				out.push(s.split('\t'));
			} else if (/\s+[\/／]\s+/.test(s)) {
				out.push(s.split(/\s+[\/／]\s+/));
			} else {
				out.push([s]);
			}
		});
		return out;
	}

	function rowHtml(cols, cells) {
		var html = '<div class="mrf-row">';
		cols.forEach(function (c, i) {
			var spec = (typeof c === 'string') ? {label: c, type: 'text'} : c;
			if (spec.type === 'project') {
				html += '<label class="mrf-cellwrap is-select">'
					+ '<span class="mrf-cell-tag">' + esc(spec.label) + '</span>'
					+ '<select class="mrf-cell mrf-cell-select" data-project-ref aria-label="' + esc(spec.label) + '">'
					+ projectOptions((cells || [])[i] || '')
					+ '</select>'
					+ '</label>';
				return;
			}
			html += '<label class="mrf-cellwrap">'
				+ '<span class="mrf-cell-tag">' + esc(spec.label) + '</span>'
				+ '<input type="text" class="mrf-cell" value="' + esc((cells || [])[i] || '') + '"'
				+ ' placeholder="' + esc(spec.label) + '" aria-label="' + esc(spec.label) + '">'
				+ '</label>';
		});
		html += '<button type="button" class="mrf-row-del" title="删除这一行" aria-label="删除这一行">×</button>';
		return html + '</div>';
	}

	/** 行式明细字段：表头 + 若干行 + 添加按钮 + 行小计 */
	function rowsField(name, label, value) {
		var cols = ROW_COLS[name] || ['内容'];
		var rows = splitRows(value);
		if (!rows.length) {
			rows = [[]];
		}
		var html = '<div class="mrf-field mrf-field-rows">'
			+ '<label>' + esc(label) + '<span class="mrf-tip">一行一条</span></label>'
			+ '<div class="mrf-rows" data-rows="' + name + '" style="--n:' + cols.length + '">'
			+ '<div class="mrf-row is-head">'
			+ cols.map(function (c) { return '<span>' + esc(c) + '</span>'; }).join('')
			+ '<span></span></div>'
			+ '<div class="mrf-rows-body">'
			+ rows.map(function (cells) { return rowHtml(cols, cells); }).join('')
			+ '</div>'
			+ '<div class="mrf-rowfoot"><span class="mrf-rowstat" data-stat></span>'
			+ (ROW_FILL[name] ? '<button type="button" class="mrf-btn ghost sm mrf-rowfill" data-fill hidden></button>' : '')
			+ '</div>'
			+ '<button type="button" class="mrf-rowadd">+ 添加一行</button>'
			+ '</div></div>';
		return html;
	}

	function addRow(box, cells) {
		var cols = ROW_COLS[box.dataset.rows] || ['内容'];
		var body = box.querySelector('.mrf-rows-body');
		var tmp = document.createElement('div');
		tmp.innerHTML = rowHtml(cols, cells);
		var row = tmp.firstChild;
		body.appendChild(row);
		if (!REDUCE) {
			row.classList.add('is-new');
			window.setTimeout(function () {
				row.classList.remove('is-new');
			}, 260);
		}
	}

	function rowStats(box) {
		var name = box.dataset.rows;
		var n = 0;
		var sum = 0;
		box.querySelectorAll('.mrf-rows-body .mrf-row').forEach(function (row) {
			var cells = row.querySelectorAll('.mrf-cell');
			var filled = Array.prototype.some.call(cells, function (c) {
				return String(c.value).trim() !== '';
			});
			if (!filled) {
				return;
			}
			n++;
			if (name === 'leaseText' || name === 'nextLeaseText') {
				var amt = parseFloat(String(cells[1] ? cells[1].value : '').replace(/[^\d.]/g, ''));
				if (!isNaN(amt)) {
					sum += amt;
				}
			}
		});
		return { n: n, sum: sum };
	}

	function updateRowFoot(box) {
		var name = box.dataset.rows;
		var st = rowStats(box);
		var stat = box.querySelector('[data-stat]');
		var fill = box.querySelector('.mrf-rowfill');
		if (stat) {
			if (name === 'leaseText') {
				stat.textContent = '明细 ' + st.n + ' 笔 · 合计 ' + num(st.sum) + ' 万';
			} else if (name === 'nextLeaseText') {
				stat.textContent = '预计 ' + st.n + ' 笔 · 合计 ' + num(st.sum) + ' 万';
			} else {
				stat.textContent = st.n ? '已填 ' + st.n + ' 行' : '';
			}
		}
		if (fill) {
			fill.hidden = st.n === 0;
			fill.textContent = name === 'visitText' ? '按行数填入家数' : '按明细填入上方数字';
		}
	}

	function setMetric(name, value) {
		var el = document.getElementById('f-' + name);
		if (el) {
			el.value = value;
		}
	}

	function fillFromRows(box) {
		var name = box.dataset.rows;
		var st = rowStats(box);
		if (name === 'visitText') {
			setMetric('visitCount', st.n);
		} else if (name === 'leaseText') {
			setMetric('leaseCount', st.n);
			setMetric('investAmount', st.sum);
		} else if (name === 'nextLeaseText') {
			setMetric('nextLeaseCount', st.n);
			setMetric('nextLeaseAmount', st.sum);
		}
		toast('已按明细填入上方数字');
	}

	/** 提交时把每行拼回制表符分隔的文本，跳过空行 */
	function collectRows(form) {
		var out = {};
		form.querySelectorAll('.mrf-rows').forEach(function (box) {
			var lines = [];
			box.querySelectorAll('.mrf-rows-body .mrf-row').forEach(function (row) {
				var cells = Array.prototype.map.call(row.querySelectorAll('.mrf-cell'), function (c) {
					return String(c.value).replace(/[\t\r\n]+/g, ' ').trim();
				});
				if (!cells.some(function (v) { return v !== ''; })) {
					return;
				}
				while (cells.length && cells[cells.length - 1] === '') {
					cells.pop();
				}
				lines.push(cells.join('\t'));
			});
			out[box.dataset.rows] = lines.join('\n');
		});
		return out;
	}

	/** 回填某块的行（历史汇报用） */
	function fillRows(name, text) {
		var box = document.querySelector('.mrf-rows[data-rows="' + name + '"]');
		if (!box) {
			return;
		}
		var cols = ROW_COLS[name] || ['内容'];
		var rows = splitRows(text);
		if (!rows.length) {
			rows = [[]];
		}
		box.querySelector('.mrf-rows-body').innerHTML = rows.map(function (cells) {
			return rowHtml(cols, cells);
		}).join('');
		updateRowFoot(box);
	}

	function bindRows() {
		var form = document.getElementById('mrf-report-form');
		if (!form) {
			return;
		}
		form.querySelectorAll('.mrf-rows').forEach(function (box) {
			bindRowPaste(box);
		});
		form.addEventListener('click', function (e) {
			var add = e.target.closest('.mrf-rowadd');
			if (add) {
				var box = add.closest('.mrf-rows');
				addRow(box, []);
				updateRowFoot(box);
				var first = box.querySelector('.mrf-rows-body .mrf-row:last-child .mrf-cell');
				if (first) {
					first.focus();
				}
				return;
			}
			var del = e.target.closest('.mrf-row-del');
			if (del) {
				var box2 = del.closest('.mrf-rows');
				var row = del.closest('.mrf-row');
				var done = function () {
					if (!box2.querySelector('.mrf-rows-body .mrf-row')) {
						addRow(box2, []);
					}
					updateRowFoot(box2);
				};
				if (row && !REDUCE) {
					row.classList.add('is-out');
					window.setTimeout(function () {
						if (row.parentNode) {
							row.parentNode.removeChild(row);
						}
						done();
					}, 150);
				} else {
					if (row) {
						row.parentNode.removeChild(row);
					}
					done();
				}
				return;
			}
			var fill = e.target.closest('.mrf-rowfill');
			if (fill) {
				fillFromRows(fill.closest('.mrf-rows'));
			}
		});
		form.addEventListener('input', function (e) {
			var box = e.target.closest ? e.target.closest('.mrf-rows') : null;
			if (box) {
				updateRowFoot(box);
			}
		});
		form.addEventListener('keydown', function (e) {
			if (e.key !== 'Enter' || !e.target.classList || !e.target.classList.contains('mrf-cell')) {
				return;
			}
			e.preventDefault();
			var box = e.target.closest('.mrf-rows');
			var row = e.target.closest('.mrf-row');
			var cells = row.querySelectorAll('.mrf-cell');
			var idx = Array.prototype.indexOf.call(cells, e.target);
			if (idx === cells.length - 1) {
				addRow(box, []);
				updateRowFoot(box);
				var next = box.querySelector('.mrf-rows-body .mrf-row:last-child .mrf-cell');
				if (next) {
					next.focus();
				}
			} else if (cells[idx + 1]) {
				cells[idx + 1].focus();
			}
		});
		form.querySelectorAll('.mrf-rows').forEach(updateRowFoot);
	}

	/** 周报板块：序号 + 标题 + 右侧说明，正文由调用方拼 */
	function block(no, title, note, subtle, body) {
		return '<section class="mrf-blk' + (subtle ? ' is-subtle' : '') + '">'
			+ '<div class="mrf-blk-head">'
			+ (no ? '<span class="mrf-blk-no">' + no + '</span>' : '')
			+ '<h3>' + esc(title) + '</h3>'
			+ (note ? '<span class="mrf-blk-note">' + esc(note) + '</span>' : '')
			+ '</div>'
			+ '<div class="mrf-blk-body">' + body + '</div></section>';
	}

	function bindMoods() {
		var box = document.getElementById('mrf-moods');
		if (!box) {
			return;
		}
		var input = box.querySelector('input[name="mood"]');
		box.querySelectorAll('.mrf-mood').forEach(function (btn) {
			btn.addEventListener('click', function () {
				box.querySelectorAll('.mrf-mood').forEach(function (b) {
					b.classList.remove('is-on');
				});
				btn.classList.add('is-on');
				if (input) {
					input.value = btn.dataset.mood;
				}
			});
		});
	}

	/** 把项目任务带成「其他推进」的一行：项目 / 进展 */
	function pullLine(task) {
		var box = document.querySelector('.mrf-rows[data-rows="doneText"]');
		if (!box) {
			return;
		}
		addRow(box, [task.projectName || '', task.title || '']);
		updateRowFoot(box);
	}

	/**
	 * 下周动作 → 「下周计划」的一行：动作 / 项目名 / 日期。
	 */
	function planLine(a) {
		var box = document.querySelector('.mrf-rows[data-rows="planText"]');
		if (!box) {
			return;
		}
		addRow(box, [a.nextAction || '', a.name || '', a.nextDate ? fmtDate(a.nextDate) : '']);
		updateRowFoot(box);
	}

	/**
	 * 挑出「下一步动作落在下周」的项目。
	 *
	 * 下周 = 本周之后的那个自然周（周一起算），与后端 Week::range() 一致。
	 * 没有 nextDate 的不算 —— 不知道什么时候做，就不是「下周计划」。
	 */
	function nextWeekActions(projects, week) {
		var range = nextWeekRange();
		var out = [];
		projects.forEach(function (p) {
			if (!p.nextAction) {
				return;
			}
			if ((p.status || '') === 'done') {
				return;
			}
			if (!p.nextDate) {
				return;
			}
			var d = String(p.nextDate).slice(0, 10);
			if (d < range.from || d > range.to) {
				return;
			}
			out.push(p);
		});
		return out;
	}

	/**
	 * 下周的起止日期（YYYY-MM-DD）。
	 *
	 * 不用时区换算：项目里的 nextDate 是纯日期字符串，按字符串比较即可，
	 * 容器与浏览器时区不同也不会算错边界。
	 */
	function nextWeekRange() {
		var now = new Date();
		// getDay() 里 0 是周日，ISO 周以周一开头
		var dow = (now.getDay() + 6) % 7;
		var monday = new Date(now.getFullYear(), now.getMonth(), now.getDate() + (7 - dow));
		var sunday = new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + 6);
		return {from: ymd(monday), to: ymd(sunday)};
	}

	function ymd(d) {
		var m = String(d.getMonth() + 1);
		var day = String(d.getDate());
		if (m.length < 2) {
			m = '0' + m;
		}
		if (day.length < 2) {
			day = '0' + day;
		}
		return d.getFullYear() + '-' + m + '-' + day;
	}

	function bindPlanActions(actions) {
		var all = document.getElementById('mrf-plan-pull-all');
		if (all) {
			all.addEventListener('click', function () {
				actions.forEach(function (a) {
					planLine(a);
				});
				toast('已带入 ' + actions.length + ' 条，记得保存');
			});
		}
		view.querySelectorAll('[data-plan-pull]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var a = actions[parseInt(btn.dataset.planPull, 10)];
				if (a) {
					planLine(a);
					toast('已带入一条');
				}
			});
		});
	}

	function bindDoneTasks(tasks) {
		var all = document.getElementById('mrf-pull-all');
		if (all) {
			all.addEventListener('click', function () {
				tasks.forEach(function (t) {
					pullLine(t);
				});
				toast('已带入 ' + tasks.length + ' 条，记得保存');
			});
		}
		view.querySelectorAll('[data-pull]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var t = tasks[parseInt(btn.dataset.pull, 10)];
				if (t) {
					pullLine(t);
					toast('已带入一条');
				}
			});
		});
	}

	function bindReportForm(weekKey, lock) {
		var form = document.getElementById('mrf-report-form');
		if (!form) {
			return;
		}
		lock = lock || {};
		if (lock.locked) {
			var holder = document.getElementById('mrf-report-locked');
			if (holder) {
				holder.innerHTML = '<div class="mrf-notice is-lock"><b>' + esc(lock.label || '已锁定')
					+ '</b><span>' + esc(lock.hint || '') + '</span></div>';
			}
			form.querySelectorAll('input, select, textarea, button').forEach(function (el) {
				el.disabled = true;
			});
			return;
		}
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var submitter = e.submitter;
			var isSubmit = !!(submitter && submitter.dataset && submitter.dataset.submit === '1');
			var btn = submitter || form.querySelector('button[data-submit="1"]');
			btn.disabled = true;
			btn.textContent = '保存中…';
			var rows = collectRows(form);
			var payload = {
				weekKey: weekKey,
				doneText: rows.doneText || '',
				planText: rows.planText || '',
				riskText: form.riskText.value,
				needText: form.needText.value,
				mood: form.mood.value,
				investAmount: parseInt(form.investAmount.value, 10) || 0,
				leaseCount: parseInt(form.leaseCount.value, 10) || 0,
				approveCount: parseInt(form.approveCount.value, 10) || 0,
				visitCount: parseInt(form.visitCount.value, 10) || 0,
				visitText: rows.visitText || '',
				leaseText: rows.leaseText || '',
				nextLeaseCount: parseInt(form.nextLeaseCount.value, 10) || 0,
				nextLeaseAmount: parseInt(form.nextLeaseAmount.value, 10) || 0,
				nextLeaseText: rows.nextLeaseText || '',
				submit: isSubmit ? true : false
			};
			api('/api/report', 'POST', payload).then(function (res) {
				toast(isSubmit ? '已提交' : '已保存');
				var hint = document.getElementById('mrf-save-hint');
				if (hint) {
					hint.textContent = (isSubmit ? '已提交' : '已保存') + ' · ' + new Date().toLocaleTimeString();
				}
				btn.disabled = false;
				btn.textContent = isSubmit ? '提交汇报' : '保存草稿';
				var other = form.querySelector('button[data-submit="' + (isSubmit ? '0' : '1') + '"]');
				if (other) {
					other.disabled = false;
				}
				if (isSubmit && res && res.lock) {
					var holder = document.getElementById('mrf-report-locked');
					if (holder) {
						holder.innerHTML = '<div class="mrf-notice is-lock"><b>' + esc(res.lock.label)
							+ '</b><span>' + esc(res.lock.hint) + '</span></div>';
					}
				}
			}).catch(function (err) {
				toast('保存失败：' + err.message, true);
				btn.disabled = false;
				btn.textContent = isSubmit ? '提交汇报' : '保存草稿';
				var other = form.querySelector('button[data-submit="' + (isSubmit ? '0' : '1') + '"]');
				if (other) {
					other.disabled = false;
				}
			});
		});
	}

	function loadHistory() {
		var box = document.getElementById('mrf-history');
		if (!box) {
			return;
		}
		api('/api/reports?limit=60').then(function (data) {
			if (!data.reports.length) {
				box.innerHTML = '<span class="mrf-muted">还没有历史记录</span>';
				return;
			}
			box.innerHTML = data.reports.map(function (r) {
				var flag = r.weekKey === data.current ? ' <span class="mrf-pill info">本周</span>' : '';
				var amount = r.investAmount ? num(r.investAmount) + ' 万' : esc(r.mood);
				return '<button type="button" class="mrf-hist-item" data-week="' + esc(r.weekKey) + '">'
					+ '<span class="wk">' + esc(r.label) + flag + '</span>'
					+ '<span class="dt">' + amount + '</span></button>';
			}).join('');
			box.querySelectorAll('[data-week]').forEach(function (el) {
				el.addEventListener('click', function () {
					var target = data.reports.filter(function (r) {
						return r.weekKey === el.dataset.week;
					})[0];
					if (!target) {
						return;
					}
					var form = document.getElementById('mrf-report-form');
					if (!form) {
						return;
					}
					fillRows('doneText', target.doneText || '');
					fillRows('planText', target.planText || '');
					fillRows('visitText', target.visitText || '');
					fillRows('leaseText', target.leaseText || '');
					fillRows('nextLeaseText', target.nextLeaseText || '');
					form.riskText.value = target.riskText || '';
					form.needText.value = target.needText || '';
					form.investAmount.value = target.investAmount || 0;
					form.leaseCount.value = target.leaseCount || 0;
					form.approveCount.value = target.approveCount || 0;
					form.visitCount.value = target.visitCount || 0;
					form.nextLeaseCount.value = target.nextLeaseCount || 0;
					form.nextLeaseAmount.value = target.nextLeaseAmount || 0;
					form.mood.value = target.mood || '正常';
					var moods = document.getElementById('mrf-moods');
					if (moods) {
						moods.querySelectorAll('.mrf-mood').forEach(function (b) {
							b.classList.toggle('is-on', b.dataset.mood === (target.mood || '正常'));
						});
					}
					form.scrollIntoView({ behavior: 'smooth', block: 'center' });
					toast('已回填 ' + target.label + ' 的内容，修改后请重新保存');
				});
			});
		}).catch(function () {
			box.innerHTML = '<span class="mrf-muted">加载失败</span>';
		});
	}

	function loadTeam() {
		api('/api/team').then(function (data) {
			var box = document.getElementById('mrf-team');
			if (!box) {
				return;
			}
			var rows = data.rows || [];
			var pct = data.total ? Math.round(data.submitted * 100 / data.total) : 0;
			var invest = 0;
			var lease = 0;
			rows.forEach(function (r) {
				if (r.submitted && r.report) {
					invest += r.report.investAmount || 0;
					lease += r.report.leaseCount || 0;
				}
			});

			var html = '<div class="mrf-team-num"><b>' + data.submitted + '</b>'
				+ '<span>/ ' + data.total + ' 人已提交</span></div>';
			html += '<div class="mrf-bar"><i style="width:' + pct + '%"></i></div>';
			html += '<p class="mrf-hint" style="margin:8px 0 10px">本周' + esc(scopeWord() === '我' ? '' : scopeWord())
				+ '投放 ' + num(invest) + ' 万元 · 起租 ' + num(lease) + ' 笔</p>';

			// 全辖按二级部门分组；区域总监、业务主管按三级部门分组
			var byLeaf = SCOPE !== 'root';
			var keys = [];
			if (byLeaf) {
				DEPT2.forEach(function (l2) {
					if (MY_DEPT2 && l2.id !== MY_DEPT2) {
						return;
					}
					(l2.children || []).forEach(function (l3) {
						if (rows.some(function (r) {
							return (r.dept3 || '') === l3.id;
						})) {
							keys.push(l3.id);
						}
					});
				});
				if (rows.some(function (r) {
					return !r.dept3;
				})) {
					keys.push('');
				}
			} else {
				DEPT2.forEach(function (l2) {
					if (rows.some(function (r) {
						return (r.dept2 || '') === l2.id;
					})) {
						keys.push(l2.id);
					}
				});
				if (rows.some(function (r) {
					return !r.dept2;
				})) {
					keys.push('');
				}
			}

			keys.forEach(function (key) {
				var group = rows.filter(function (r) {
					return (byLeaf ? (r.dept3 || '') : (r.dept2 || '')) === key;
				});
				var done = group.filter(function (r) {
					return r.submitted;
				}).length;
				var lack = group.filter(function (r) {
					return !r.submitted;
				});
				var label = key ? (byLeaf ? leafNameOf(key) : dept2Name(key)) : '未分配部门';
				html += '<div class="mrf-teamdept">';
				html += '<div class="mrf-teamdept-head"><b>' + esc(label) + '</b>'
					+ '<span class="' + (done < group.length ? 'is-warn' : 'is-ok') + '">' + done + '/' + group.length + '</span></div>';
				if (!lack.length) {
					html += '<p class="mrf-teamdept-ok">全部已提交</p>';
				} else {
					html += '<div class="mrf-chips">';
					lack.forEach(function (r) {
						var title = (r.deptName || '') + (r.roleName ? ' · ' + r.roleName : '');
						html += '<span class="mrf-chip" title="' + esc(title) + '">' + esc(r.name) + '</span>';
					});
					html += '</div>';
				}
				if (CAN.manage) {
					html += '<div class="mrf-teamrows">';
					group.forEach(function (r) {
						var lk = r.lock || {};
						html += '<div class="mrf-teamrow">';
						html += '<span class="mrf-teamrow-name">' + esc(r.name) + '</span>';
						html += '<span class="mrf-teamrow-state is-' + esc(lk.state || 'open') + '">'
							+ esc(lk.label || (r.submitted ? '已提交' : '未提交')) + '</span>';
						if (lk.state === 1) {
							html += '<button type="button" class="mrf-btn ghost sm" data-return="' + esc(r.uid) + '">退回修改</button>';
						} else if (lk.state === 2) {
							html += '<span class="mrf-teamrow-note">已退回，等他补交</span>';
						}
						html += '</div>';
					});
					html += '</div>';
				}
				html += '</div>';
			});

			box.innerHTML = html;
			box.querySelectorAll('[data-return]').forEach(function (btn) {
				btn.addEventListener('click', function () {
					btn.disabled = true;
					api('/api/report/return', 'POST', {uid: btn.dataset.return, weekKey: data.week.key}).then(function () {
						toast('已退回，等他重新提交');
						loadTeam();
					}).catch(function (err) {
						btn.disabled = false;
						toast('退回失败：' + err.message, true);
					});
				});
			});
		}).catch(function () {
			var box = document.getElementById('mrf-team');
			if (box) {
				box.innerHTML = '<span class="mrf-muted">加载失败</span>';
			}
		});
	}

	/* ---------- 项目列表 ---------- */

	function renderProjects() {
		view.innerHTML = '<div class="mrf-loading">正在加载…</div>';
		api('/api/dashboard').then(function (data) {
			var projects = data.projects || [];
			var port = data.portfolio || {};
			var fromUrl = new URLSearchParams(window.location.search).get('dept');
			state.deptFilter = fromUrl === null || fromUrl === '' ? 'all' : fromUrl;
			state.dept3Filter = '';
			// ?new=1：概览页的空状态点「新建项目」跳过来时，直接把新建表单打开
			state.projectFormOpen = new URLSearchParams(window.location.search).get('new') === '1';

			var html = '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>' + (SCOPE === 'self' ? '我的租赁项目' : '租赁项目')
				+ '<span class="mrf-count" id="mrf-proj-count">' + projects.length + '</span></h2>'
				+ (CAN.create
					? '<button type="button" class="mrf-btn sm" id="mrf-new-project">新建项目</button>'
					: '<span class="mrf-scopetag">' + esc(ME.scopeLabel || '') + '</span>')
				+ '</div>';

			html += '<div class="mrf-sumbar">';
			html += '<div class="mrf-sum"><span>储备</span><b>' + num(port.reserveCount) + ' 个</b><em>' + num(port.reserveAmount) + ' 万元</em></div>';
			html += '<div class="mrf-sum"><span>推进中</span><b>' + num(port.pipelineCount) + ' 个</b><em>' + num(port.pipelineAmount) + ' 万元</em></div>';
			html += '<div class="mrf-sum"><span>在管</span><b>' + num(port.activeCount) + ' 个</b><em>' + num(port.activeAmount) + ' 万元</em></div>';
			html += '</div>';

			html += '<div id="mrf-project-form"></div>';
			if (CAN.create) {
				html += '<details class="mrf-recycle" id="proj-imp-wrap"><summary>批量导入项目</summary>'
					+ projImportUi() + '</details>';
			}
			html += '<div class="mrf-searchbar">'
				+ '<input type="search" id="mrf-proj-q" class="mrf-msearch" placeholder="搜项目名、客户、负责人" value="' + esc(state.projQuery) + '">'
				+ '<div class="mrf-sortbar">'
				+ projSortButton('updated', '最近更新')
				+ projSortButton('amount', '金额')
				+ projSortButton('name', '名称')
				+ projSortButton('stage', '阶段')
				+ '</div></div>';
			html += '<div id="mrf-dept-filter"></div>';
			if (CAN.manage) {
				html += '<details class="mrf-recycle" id="mrf-recycle-wrap"><summary>回收站</summary>'
					+ '<div id="mrf-recycle"></div></details>';
			}
			html += '<div class="mrf-panel-body" id="mrf-proj-wrap"></div>';
			html += '</section>';

			view.innerHTML = html;

			// 概览页的空状态点「新建项目」跳过来时（?new=1），直接把新建表单打开
			if (state.projectFormOpen && CAN.create) {
				state.projectFormOpen = false;
				var newSlot = document.getElementById('mrf-project-form');
				if (newSlot) {
					renderProjectForm(newSlot, null);
				}
			}

			function paintList() {
				var q = state.projQuery.trim();
				var list = projects.filter(matchDept).filter(function (p) {
					return matchSearch(p, q);
				});
				var sort = PROJ_SORT[state.projSort] || PROJ_SORT.updated;
				list = list.slice().sort(sort.cmp);
				var total = list.length;
				var pages = Math.max(1, Math.ceil(total / PAGE_SIZE));
				if (state.projPage > pages) {
					state.projPage = pages;
				}
				var from = (state.projPage - 1) * PAGE_SIZE;
				var pageItems = list.slice(from, from + PAGE_SIZE);
				var wrap = document.getElementById('mrf-proj-wrap');
				if (!wrap) {
					return;
				}
				if (!total) {
					if (q) {
						wrap.innerHTML = emptyState('没找到匹配的项目', '换个关键词，或清掉搜索条件看看全部。');
					} else if (projects.length) {
						wrap.innerHTML = emptyState('这个筛选下还没有项目', '换个部门，或点右上角新建。');
					} else {
						wrap.innerHTML = emptyState('还没有项目', '项目台账是这里的核心，先建一个试试。',
							CAN.create ? '<button type="button" class="mrf-btn" id="mrf-empty-new">新建第一个项目</button>' : '');
					}
				} else {
					wrap.innerHTML = projectList(pageItems);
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
				var count = document.getElementById('mrf-proj-count');
				if (count) {
					count.textContent = total === projects.length
						? String(projects.length)
						: total + ' / ' + projects.length;
				}
				bindProjectRows();
				bindPager();
			}

			function bindPager() {
				view.querySelectorAll('[data-page-no]').forEach(function (btn) {
					btn.addEventListener('click', function () {
						state.projPage = parseInt(btn.dataset.pageNo, 10) || 1;
						paintList();
					});
				});
				var emptyNew = document.getElementById('mrf-empty-new');
				if (emptyNew) {
					emptyNew.addEventListener('click', function () {
						var slot = document.getElementById('mrf-project-form');
						state.projectFormOpen = true;
						renderProjectForm(slot, null);
					});
				}
			}

			function paintFilter() {
				var box = document.getElementById('mrf-dept-filter');
				if (!box) {
					return;
				}
				// 客户经理、业务主管只有自己部门，不需要筛
				if (SCOPE === 'self' || SCOPE === 'dept3') {
					box.innerHTML = '';
					return;
				}
				if (SCOPE === 'dept2') {
					var mineDept = DEPT2.filter(function (l2) {
						return l2.id === MY_DEPT2;
					})[0];
					var row2 = '<div class="mrf-filter-row">' + filterBtn('all', '全部');
					((mineDept && mineDept.children) || []).forEach(function (l3) {
						row2 += filterBtn(l3.id, l3.name);
					});
					row2 += '</div>';
					box.innerHTML = row2;
					box.querySelectorAll('[data-d2]').forEach(function (btn) {
						btn.addEventListener('click', function () {
							state.deptFilter = btn.dataset.d2;
							state.dept3Filter = '';
							paintFilter();
							paintList();
						});
					});
					return;
				}

				var row = '<div class="mrf-filter-row">';
				row += filterBtn('all', '全部');
				DEPT2.forEach(function (l2) {
					row += filterBtn(l2.id, l2.name);
				});
				row += filterBtn('none', '未分配');
				row += '</div>';

				var sub = '';
				var current = DEPT2.filter(function (l2) {
					return l2.id === state.deptFilter;
				})[0];
				if (current && (current.children || []).length > 1) {
					sub = '<div class="mrf-filter-row is-sub">';
					sub += filterBtn3('', current.name + '全部');
					current.children.forEach(function (l3) {
						sub += filterBtn3(l3.id, l3.name);
					});
					sub += '</div>';
				}
				box.innerHTML = row + sub;

				box.querySelectorAll('[data-d2]').forEach(function (btn) {
					btn.addEventListener('click', function () {
						state.deptFilter = btn.dataset.d2;
						state.dept3Filter = '';
						paintFilter();
						paintList();
					});
				});
				box.querySelectorAll('[data-d3]').forEach(function (btn) {
					btn.addEventListener('click', function () {
						state.dept3Filter = btn.dataset.d3;
						paintFilter();
						paintList();
					});
				});
			}

			function filterBtn(key, label) {
				return '<button type="button" class="mrf-fbtn' + (state.deptFilter === key ? ' is-on' : '')
					+ '" data-d2="' + esc(key) + '">' + esc(label) + '</button>';
			}

			function filterBtn3(key, label) {
				return '<button type="button" class="mrf-fbtn' + (state.dept3Filter === key ? ' is-on' : '')
					+ '" data-d3="' + esc(key) + '">' + esc(label) + '</button>';
			}

			paintFilter();
			paintList();

			var impWrap = document.getElementById('proj-imp-wrap');
			if (impWrap) {
				impWrap.addEventListener('toggle', function () {
					if (impWrap.open) {
						bindProjImport();
					}
				});
			}

			var qInput = document.getElementById('mrf-proj-q');
			if (qInput) {
				qInput.addEventListener('input', function () {
					state.projQuery = qInput.value;
					state.projPage = 1;
					paintList();
				});
			}
			view.querySelectorAll('[data-sort]').forEach(function (btn) {
				btn.addEventListener('click', function () {
					state.projSort = btn.dataset.sort;
					state.projPage = 1;
					view.querySelectorAll('[data-sort]').forEach(function (b) {
						b.classList.toggle('is-on', b.dataset.sort === state.projSort);
					});
					paintList();
				});
			});

			var recycleWrap = document.getElementById('mrf-recycle-wrap');
			if (recycleWrap) {
				var recycleLoaded = false;
				recycleWrap.addEventListener('toggle', function () {
					if (recycleWrap.open && !recycleLoaded) {
						recycleLoaded = true;
						renderRecycle();
					}
				});
			}

			var newBtn = document.getElementById('mrf-new-project');
			if (newBtn) {
				newBtn.addEventListener('click', function () {
					var slot = document.getElementById('mrf-project-form');
					if (state.projectFormOpen) {
						slot.innerHTML = '';
						state.projectFormOpen = false;
						return;
					}
					state.projectFormOpen = true;
					renderProjectForm(slot, null);
				});
			}
		}).catch(function (err) {
			view.innerHTML = '<div class="mrf-empty">加载失败：' + esc(err.message) + '</div>';
		});
	}

	/** 项目是否命中当前部门筛选 */
	function matchDept(p) {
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

	function renderProjectForm(container, project) {
		var p = project || {};
		var html = '<div class="mrf-formbox"><form class="mrf-form" id="mrf-project-edit">';
		// 新建时默认带出自己所在的三级部门；编辑时保留原值（可能确实未分配）
		var dept = project ? (p.deptId || '') : (MY_DEPT3 || '');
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

		var form = document.getElementById('mrf-project-edit');
		document.getElementById('mrf-project-cancel').addEventListener('click', function () {
			container.innerHTML = '';
			state.projectFormOpen = false;
		});
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var payload = {
				name: form.querySelector('[name="name"]').value,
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
			api('/api/project', 'POST', payload).then(function () {
				toast(project ? '已保存' : '项目已创建');
				if (project) {
					window.location.reload();
				} else {
					renderProjects();
				}
			}).catch(function (err) {
				toast('操作失败：' + err.message, true);
			});
		});
	}

	function stageMap() {
		var map = {};
		STAGES.forEach(function (s) {
			map[s.key] = s.label;
		});
		return map;
	}

	function textInput(name, label, value, placeholder) {
		return '<div class="mrf-field"><label>' + label + '</label>'
			+ '<input type="text" name="' + name + '" value="' + esc(value) + '" placeholder="' + esc(placeholder || '') + '"></div>';
	}

	function numberInput(name, label, value, step) {
		return '<div class="mrf-field"><label>' + label + '</label>'
			+ '<input type="number" min="0" step="' + step + '" name="' + name + '" value="'
			+ (value === null || value === undefined ? '' : esc(value)) + '"></div>';
	}

	function selectInput(name, label, map, current) {
		var html = '<div class="mrf-field"><label>' + label + '</label><select name="' + name + '">';
		Object.keys(map).forEach(function (k) {
			html += '<option value="' + k + '"' + (current === k ? ' selected' : '') + '>' + esc(map[k]) + '</option>';
		});
		return html + '</select></div>';
	}

	/** 归属部门：按管理幅度给选项 */
	function deptSelect(current) {
		// 业务主管、客户经理：项目固定在自己部门
		if ((SCOPE === 'dept3' || SCOPE === 'self') && MY_DEPT3) {
			return '<div class="mrf-field"><label>归属部门</label>'
				+ '<input type="text" value="' + esc(leafNameOf(MY_DEPT3)) + '" disabled>'
				+ '<input type="hidden" name="deptId" value="' + esc(MY_DEPT3) + '"></div>';
		}
		var allowed = DEPT2.filter(function (l2) {
			return SCOPE === 'root' || (MY_DEPT2 && l2.id === MY_DEPT2);
		});
		var allowNone = SCOPE === 'root' || !MY_DEPT3;
		var html = '<div class="mrf-field"><label>归属部门<span class="mrf-tip">三级部门</span></label>'
			+ '<select name="deptId">' + (allowNone ? '<option value=""' + (current ? '' : ' selected') + '>未分配</option>' : '');
		allowed.forEach(function (l2) {
			var children = l2.children || [];
			if (!children.length) {
				return;
			}
			html += '<optgroup label="' + esc(l2.name) + '">';
			children.forEach(function (l3) {
				html += '<option value="' + l3.id + '"' + (current === l3.id ? ' selected' : '') + '>'
					+ esc(l3.name) + '</option>';
			});
			html += '</optgroup>';
		});
		return html + '</select></div>';
	}

	/* ---------- 项目详情 ---------- */

	function renderProject(id) {
		view.innerHTML = '<div class="mrf-loading">正在加载…</div>';
		api('/api/project/' + id).then(function (data) {
			var p = data.project;
			var tasks = data.tasks || [];
			// 周报里对这个项目的提及（单独拉，失败不影响页面）
			api('/api/project/' + id + '/mentions').then(function (m) {
				data.mentions = m.mentions || [];
				var box = document.getElementById('mrf-mentions');
				if (box) {
					box.innerHTML = mentionsHtml(data.mentions);
				}
			}).catch(function () {
				/* 拉不到就当没有 */
			});
			var html = '';

			html += '<section class="mrf-panel mrf-panel-form">';
			html += '<div class="mrf-projhead">';
			html += '<div><a class="mrf-back" href="' + url('/projects') + '">← 全部项目</a>';
			html += '<h2>' + esc(projectTitle(p)) + pill(p.status) + '</h2>';
			html += '<p class="mrf-desc">' + esc(p.name) + (p.assetDesc ? ' · ' + esc(p.assetDesc) : '') + '</p>';
			html += '<p class="mrf-meta"><span>' + esc(BIZ_TYPES[p.bizType] || '直租') + '</span>'
				+ '<span>' + esc(p.deptId ? deptLabelOf(p.deptId) : '未分配部门') + '</span>'
				+ '<span>主办 ' + esc(p.ownerName) + '</span>'
				+ (p.dueDate ? '<span>计划起租 ' + fmtDate(p.dueDate) + '</span>' : '')
				+ '<span>' + p.taskTotal + ' 个任务</span></p></div>';
			if (data.canEdit || data.canDelete) {
				html += '<div class="mrf-head-actions">';
				if (data.canEdit) {
					html += '<button type="button" class="mrf-btn ghost" id="mrf-edit-project">编辑</button>';
				}
				if (data.canDelete) {
					html += '<button type="button" class="mrf-btn danger" id="mrf-del-project">删除</button>';
				}
				html += '</div>';
			}
			html += '</div>';

			html += '<div class="mrf-facts">';
			html += fact('项目金额', p.amount ? num(p.amount) + ' 万元' : '—');
			html += fact('期限', p.termMonths ? p.termMonths + ' 个月' : '—');
			html += fact('综合收益率', p.rate ? Number(p.rate).toFixed(2) + '%' : '—');
			html += fact('当前阶段', stageLabel(p.stage));
			html += '</div>';

			html += '<div class="mrf-stagewrap">' + stageBar(p.stage, data.canEdit) + '</div>';

			if (p.nextAction) {
				var over = isOverdue(p.nextDate);
				html += '<div class="mrf-next' + (over ? ' is-over' : '') + '">'
					+ '<span>下一步</span><b>' + esc(p.nextAction) + '</b>'
					+ (p.nextDate ? '<em>' + fmtDate(p.nextDate) + (over ? ' · 已超期' : '') + '</em>' : '')
					+ '</div>';
			}

			html += '<div id="mrf-project-edit-slot"></div>';
			html += '</section>';

			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>被写进周报<span class="mrf-count">'
				+ (data.mentions || []).length + '</span></h2></div>';
			html += '<div class="mrf-panel-body" id="mrf-mentions">'
				+ mentionsHtml(data.mentions || []) + '</div>';
			html += '</section>';

			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>阶段时间线<span class="mrf-count">'
				+ (data.timeline || []).length + '</span></h2></div>';
			html += '<div class="mrf-panel-body">' + timelineHtml(data.timeline || []) + '</div>';
			html += '</section>';

			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>操作记录</h2></div>';
			html += '<div class="mrf-panel-body">' + auditListHtml(data.audit || [], '还没有操作记录。') + '</div>';
			html += '</section>';

			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>阶段任务<span class="mrf-count">' + tasks.length + '</span></h2>'
				+ '<button type="button" class="mrf-btn sm ghost" id="mrf-new-task">添加任务</button></div>';
			html += '<div id="mrf-task-form"></div>';
			html += '<div class="mrf-panel-body" id="mrf-tasks"></div>';
			html += '</section>';

			view.innerHTML = html;
			renderTaskList(tasks);
			bindProjectActions(p, data);
			bindStageBar(p, data.canEdit);
		}).catch(function (err) {
			view.innerHTML = '<div class="mrf-empty">加载失败：' + esc(err.message) + '</div>';
		});
	}

	function fact(label, value) {
		return '<div class="mrf-fact"><span>' + label + '</span><b>' + esc(value) + '</b></div>';
	}

	function stageBar(current, editable) {
		var idx = STAGE_INDEX[current] || 0;
		var html = '<div class="mrf-stagebar">';
		STAGES.forEach(function (s, i) {
			var cls = i < idx ? ' is-done' : (i === idx ? ' is-on' : '');
			html += '<button type="button" class="mrf-stage' + cls + '"' + (editable ? ' data-stage="' + s.key + '"' : ' disabled') + '>'
				+ '<i></i><b>' + s.label + '</b></button>';
		});
		return html + '</div>';
	}

	function bindStageBar(project, editable) {
		if (!editable) {
			return;
		}
		view.querySelectorAll('[data-stage]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var stage = btn.dataset.stage;
				if (stage === project.stage) {
					return;
				}
				var back = stageIndex(stage) < stageIndex(project.stage);
				confirmDialog({
					title: (back ? '回退到「' : '推进到「') + stageLabel(stage) + '」',
					body: back
						? '回退要写明原因，原因会记进阶段时间线。'
						: '推进理由会记进阶段时间线，方便以后回溯。',
					input: {
						name: 'note',
						label: '推进理由',
						placeholder: back ? '例如：尽调未通过，退回储备' : '例如：已收到近三年审计报告',
						required: back,
						requiredText: '回退阶段要写明原因。'
					},
					okText: back ? '确认回退' : '确认推进',
					danger: back
				}).then(function (v) {
					if (!v) {
						return;
					}
					api('/api/project/' + project.id + '/stage', 'POST', {
						stage: stage,
						note: v.note || ''
					}).then(function () {
						toast('已' + (back ? '回退到' : '推进到') + '「' + stageLabel(stage) + '」');
						renderProject(state.projectId);
					}).catch(function (err) {
						toast('操作失败：' + err.message, true);
					});
				});
			});
		});
	}

	function renderTaskList(tasks) {
		var box = document.getElementById('mrf-tasks');
		if (!box) {
			return;
		}
		if (!tasks.length) {
			// 这里只渲染，事件在 bindProjectActions 里绑 ——
			// renderTaskList 跑在它之前，那时拿不到 project 和成员列表。
			box.innerHTML = emptyState(
				'还没有任务',
				'把要跟的事拆成任务，汇报时能直接带进去。',
				'<button type="button" class="mrf-btn" id="mrf-empty-new-task">添加任务</button>'
			);
			return;
		}

		var groups = [
			{ key: 'doing', label: '进行中' },
			{ key: 'todo', label: '待办' },
			{ key: 'done', label: '已完成' }
		];
		var html = '';
		groups.forEach(function (g) {
			var list = tasks.filter(function (t) {
				return t.status === g.key;
			});
			if (!list.length) {
				return;
			}
			html += '<div class="mrf-taskgroup">';
			html += '<div class="mrf-taskgroup-title">' + g.label + '<em>' + list.length + '</em></div>';
			html += '<ul class="mrf-tasks">';
			list.forEach(function (t) {
				var done = t.status === 'done';
				var over = !done && isOverdue(t.dueDate);
				html += '<li class="mrf-trow">';
				html += '<button type="button" class="mrf-tick' + (done ? ' on' : '') + '"'
					+ ' data-task="' + t.id + '" data-status="' + t.status + '"'
					+ ' aria-label="' + (done ? '标记为未完成' : '标记为已完成') + '">✓</button>';
				html += '<div class="mrf-trow-main"><span class="mrf-trow-title' + (done ? ' done' : '') + '">'
					+ esc(t.title) + '</span></div>';
				var meta = [];
				if (t.assigneeName) {
					meta.push(esc(t.assigneeName));
				}
				if (t.dueDate) {
					meta.push(fmtDate(t.dueDate));
				}
				if (meta.length) {
					html += '<span class="mrf-trow-meta' + (over ? ' is-over' : '') + '">' + meta.join(' · ') + '</span>';
				}
				html += '<span class="mrf-dot' + (t.priority === 2 ? ' p2' : (t.priority === 1 ? ' p1' : ''))
					+ '" title="' + (t.priority === 2 ? '紧急' : (t.priority === 1 ? '重要' : '普通')) + '"></span>';
				html += '<button type="button" class="mrf-x" data-del-task="' + t.id + '" title="删除任务">×</button>';
				html += '</li>';
			});
			html += '</ul></div>';
		});
		box.innerHTML = html;

		box.querySelectorAll('[data-task]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var next = btn.dataset.status === 'done' ? 'todo' : 'done';
				api('/api/task/' + btn.dataset.task + '/status', 'POST', { status: next }).then(function () {
					reloadProject();
				}).catch(function (err) {
					toast('操作失败：' + err.message, true);
				});
			});
		});
		box.querySelectorAll('[data-del-task]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				confirmDialog({
					title: '删除任务',
					body: '删除后不能恢复，确定删除这一项任务？',
					okText: '删除',
					danger: true
				}).then(function (ok) {
					if (!ok) {
						return;
					}
					api('/api/task/' + btn.dataset.delTask, 'DELETE').then(function () {
						toast('已删除');
						reloadProject();
					}).catch(function (err) {
						toast('删除失败：' + err.message, true);
					});
				});
			});
		});
	}

	function reloadProject() {
		renderProject(state.projectId);
	}

	function bindProjectActions(project, data) {
		var editBtn = document.getElementById('mrf-edit-project');
		if (editBtn) {
			editBtn.addEventListener('click', function () {
				renderProjectForm(document.getElementById('mrf-project-edit-slot'), project);
			});
		}
		var delBtn = document.getElementById('mrf-del-project');
		if (delBtn) {
			delBtn.addEventListener('click', function () {
				confirmDialog({
					title: '移到回收站',
					body: '项目「' + projectTitle(project) + '」会移到回收站，任务一并保留，随时可以恢复。',
					okText: '移到回收站',
					danger: true
				}).then(function (ok) {
					if (!ok) {
						return;
					}
					api('/api/project/' + project.id, 'DELETE').then(function () {
						window.location.href = url('/projects');
						// 上一页加载完再挂撤销，避免跳转期间 toast 被刷掉
						window.setTimeout(function () {
							toastAction('已移到回收站', {
								actionText: '撤销',
								ms: 8000,
								onAction: function () {
									api('/api/project/' + project.id + '/restore', 'POST').then(function () {
										toast('已恢复');
										renderProjects();
									}).catch(function (err) {
										toast('恢复失败：' + err.message, true);
									});
								}
							});
						}, 260);
					}).catch(function (err) {
						toast('删除失败：' + err.message, true);
					});
				});
			});
		}

		var newTaskBtn = document.getElementById('mrf-new-task');
		if (newTaskBtn) {
			newTaskBtn.addEventListener('click', function () {
				var slot = document.getElementById('mrf-task-form');
				if (state.taskFormOpen) {
					slot.innerHTML = '';
					state.taskFormOpen = false;
					return;
				}
				state.taskFormOpen = true;
				renderTaskForm(slot, project.id, data.members || []);
			});
		}

		// 空状态里的「添加任务」：复用同一个表单，行为跟右上角那个按钮一致
		var emptyTaskBtn = document.getElementById('mrf-empty-new-task');
		if (emptyTaskBtn) {
			emptyTaskBtn.addEventListener('click', function () {
				if (newTaskBtn) {
					newTaskBtn.click();
					return;
				}
				state.taskFormOpen = true;
				renderTaskForm(document.getElementById('mrf-task-form'), project.id, data.members || []);
			});
		}
	}

	function renderTaskForm(container, projectId, members) {
		var html = '<form class="mrf-inline-form" id="mrf-task-edit">';
		html += '<input type="text" name="title" required placeholder="例如：补充近三年审计报告">';
		html += '<select name="assigneeId"><option value="">未指派</option>';
		members.forEach(function (m) {
			html += '<option value="' + esc(m.uid) + '">' + esc(m.name) + '</option>';
		});
		html += '</select>';
		html += '<select name="priority"><option value="0">普通</option><option value="1">重要</option><option value="2">紧急</option></select>';
		html += '<input type="date" name="dueDate">';
		html += '<button type="submit" class="mrf-btn sm">添加</button>';
		html += '<button type="button" class="mrf-btn ghost sm" id="mrf-task-cancel">取消</button>';
		html += '</form>';
		container.innerHTML = html;

		document.getElementById('mrf-task-cancel').addEventListener('click', function () {
			container.innerHTML = '';
			state.taskFormOpen = false;
		});
		var form = document.getElementById('mrf-task-edit');
		form.querySelector('input[name="title"]').focus();
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			api('/api/task', 'POST', {
				projectId: projectId,
				title: form.title.value,
				assigneeId: form.assigneeId.value,
				priority: parseInt(form.priority.value, 10),
				dueDate: form.dueDate.value,
				status: 'todo'
			}).then(function () {
				state.taskFormOpen = false;
				reloadProject();
			}).catch(function (err) {
				toast('添加失败：' + err.message, true);
			});
		});
	}

	/* ---------- 组织与角色 ---------- */

	function canText(can) {
		can = can || {};
		var out = [];
		if (can.team) {
			out.push('看团队汇报');
		}
		if (can.create) {
			out.push('新建项目');
		}
		var edit = { all: '改全辖项目', dept2: '改本省项目', dept3: '改本部门项目', own: '改本人项目', none: '不改项目' }[can.edit];
		if (edit) {
			out.push(edit);
		}
		if (can.delete) {
			out.push('删项目');
		}
		if (can.configure) {
			out.push('改配置');
		}
		return out.join(' · ');
	}

	function scopeText(scope) {
		return { root: '全辖', dept2: '本省', dept3: '本部门', self: '本人', none: '无' }[scope] || '无';
	}

	function personCard(p) {
		return '<span class="mrf-person"><b>' + esc(p.name) + '</b><em>' + esc(p.roleName) + '</em></span>';
	}

	function renderTeam() {
		view.innerHTML = '<div class="mrf-loading">正在加载…</div>';
		api('/api/org').then(function (data) {
			var html = '<div class="mrf-cols is-org">';

			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>组织架构<span class="mrf-count">' + esc(data.root) + '</span></h2>'
				+ '<span class="mrf-ph-right"><span class="mrf-scopetag">' + num(data.total) + ' 人</span>'
				+ (CAN_CONFIGURE ? '<a class="mrf-btn ghost sm" href="' + url('/settings') + '?tab=members">调整归属</a>' : '')
				+ '</span></div>';
			html += '<div class="mrf-panel-body mrf-orgbody">';

			html += '<div class="mrf-orglv">一级 · 本部<em>' + data.hq.length + ' 人</em></div>';
			html += '<div class="mrf-orgrow">' + (data.hq.length
				? data.hq.map(personCard).join('')
				: emptyState(
					'本部还没有人',
					'总经理、总经理助理、渠道经理、运营经理属于本部，在设置里归位。',
					CAN_CONFIGURE ? '<a class="mrf-btn" href="' + url('/settings') + '?tab=members">去设置</a>' : ''
				)) + '</div>';

			(data.depts || []).forEach(function (d) {
				var count = (d.directors || []).length + (d.members || []).length;
				(d.children || []).forEach(function (c) {
					count += (c.supervisors || []).length + (c.members || []).length;
				});
				html += '<div class="mrf-orgdept">';
				html += '<div class="mrf-orgdept-head"><b>' + esc(d.name) + '</b><span>' + count + ' 人</span></div>';
				html += '<div class="mrf-orgrow">' + ((d.directors || []).length
					? d.directors.map(personCard).join('')
					: '<span class="mrf-muted is-warn">未配区域总监</span>') + '</div>';

				(d.children || []).forEach(function (c) {
					html += '<div class="mrf-orgleaf">';
					html += '<div class="mrf-orgleaf-head"><b>' + esc(c.name) + '</b>';
					html += (c.supervisors || []).length
						? '<em>' + c.supervisors.map(function (s) {
							return esc(s.name);
						}).join('、') + ' · 业务主管</em>'
						: '<em class="is-warn">未配业务主管</em>';
					html += '<span>' + (c.members || []).length + ' 名客户经理</span></div>';
					if ((c.members || []).length) {
						html += '<div class="mrf-chips">';
						c.members.forEach(function (m) {
							html += '<span class="mrf-chip">' + esc(m.name) + '</span>';
						});
						html += '</div>';
					}
					html += '</div>';
				});

				if ((d.members || []).length) {
					html += '<p class="mrf-hint">省部直属：' + d.members.map(function (m) {
						return esc(m.name);
					}).join('、') + '</p>';
				}
				html += '</div>';
			});

			if ((data.unassigned || []).length) {
				html += '<div class="mrf-orgdept is-void">';
				html += '<div class="mrf-orgdept-head"><b>未配置部门 / 角色</b><span>' + data.unassigned.length + ' 人</span></div>';
				html += '<div class="mrf-orgrow">' + data.unassigned.map(function (p) {
					return '<span class="mrf-person is-void"><b>' + esc(p.name) + '</b><em>' + esc(p.roleName) + '</em></span>';
				}).join('') + '</div>';
				html += '<p class="mrf-hint">把他们加进部门组和岗位组后，才会进入上面的架构和各自的数据范围。'
					+ (CAN_CONFIGURE ? ' 现在可以直接在<a href="' + url('/settings') + '?tab=members">设置 → 人员归属</a>里一键调整。' : '')
					+ '</p>';
				html += '</div>';
			}

			html += '</div></section>';

			html += '<aside class="mrf-side mrf-roleside">';
			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>岗位与权限</h2><span class="mrf-scopetag">' + ROLES.length + ' 个岗位</span></div>';
			html += '<div class="mrf-panel-body"><div class="mrf-rolecards">';
			ROLES.forEach(function (r) {
				html += '<div class="mrf-rolecard">';
				html += '<div class="mrf-rolecard-head"><b>' + esc(r.name) + '</b><em>' + esc(roleLevelName(r.level)) + '</em></div>';
				html += '<p>' + esc(r.duty) + '</p>';
				html += '<div class="mrf-rolecard-foot"><span>' + esc(scopeText(r.scope)) + '</span>'
					+ '<span>' + esc(canText(r.can)) + '</span></div>';
				html += '</div>';
			});
			html += '</div></div></section>';

			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>组名对照</h2></div>';
			html += '<div class="mrf-panel-body"><details class="mrf-groupplan">'
				+ '<summary>在 Nextcloud 建这些组并把人放进去</summary><ul>';
			GROUP_PLAN.forEach(function (g) {
				html += '<li><b>' + esc(g.group) + '</b><span>' + esc(g.scope) + '</span></li>';
			});
			html += '</ul></details></div></section>';

			html += '</aside></div>';
			view.innerHTML = html;
		}).catch(function (err) {
			view.innerHTML = '<div class="mrf-empty">加载失败：' + esc(err.message) + '</div>';
		});
	}

	/* ---------- CSV 批量导入人员归属 ---------- */

	var IMPORT = {rows: [], ready: false, fileName: ''};

	var IMPORT_COLS = {
		uid: ['账号', '帐号', 'uid', '用户名', '登录名', '用户账号'],
		name: ['姓名', '名字', '名称', '显示名'],
		dept2: ['二级部门', '二级', '省', '省部', '所属省部', '所属二级部门'],
		dept3: ['三级部门', '三级', '科室', '三级部门名称'],
		role: ['岗位', '职位', '角色', '岗位名称']
	};

	/**
	 * CSV 解析：支持 BOM、引号转义（""）、字段内逗号、CRLF/LF。
	 */
	function csvParse(text) {
		if (text.charCodeAt(0) === 0xFEFF) {
			text = text.slice(1);
		}
		var rows = [];
		var row = [];
		var field = '';
		var quoted = false;
		for (var i = 0; i < text.length; i++) {
			var c = text.charAt(i);
			if (quoted) {
				if (c === '"') {
					if (text.charAt(i + 1) === '"') {
						field += '"';
						i++;
					} else {
						quoted = false;
					}
				} else {
					field += c;
				}
				continue;
			}
			if (c === '"') {
				quoted = true;
			} else if (c === ',') {
				row.push(field);
				field = '';
			} else if (c === '\n') {
				row.push(field);
				rows.push(row);
				row = [];
				field = '';
			} else if (c !== '\r') {
				field += c;
			}
		}
		if (field !== '' || row.length) {
			row.push(field);
			rows.push(row);
		}
		while (rows.length && rows[rows.length - 1].every(function (v) {
			return String(v || '').trim() === '';
		})) {
			rows.pop();
		}
		return rows;
	}

	function csvDownload(filename, text) {
		var blob = new Blob(['\uFEFF' + text], {type: 'text/csv;charset=utf-8'});
		var url = URL.createObjectURL(blob);
		var a = document.createElement('a');
		a.href = url;
		a.download = filename;
		a.style.display = 'none';
		document.body.appendChild(a);
		a.click();
		window.setTimeout(function () {
			a.remove();
			URL.revokeObjectURL(url);
		}, 1000);
	}

	/** 下载模板：带上当前名册里几个真实的人作为样例。 */
	function importTemplate() {
		var lines = ['账号,姓名,二级部门,三级部门,岗位'];
		var sample = (ROSTER && ROSTER.members) || [];
		var used = {};
		for (var i = 0; i < sample.length && lines.length < 6; i++) {
			var m = sample[i];
			if (m.isAdmin || used[m.uid]) {
				continue;
			}
			used[m.uid] = true;
			lines.push([
				m.uid,
				m.name || '',
				m.dept2 ? dept2Name(m.dept2) : '',
				m.dept3 ? leafNameOf(m.dept3) : '',
				m.roleName || '客户经理'
			].join(','));
		}
		if (lines.length < 3) {
			lines.push('zhangsan,张三,湖北业务部,湖北一部,客户经理');
			lines.push('lisi,李四,,,业务主管');
		}
		csvDownload('人员归属模板.csv', lines.join('\n'));
	}

	function importNorm(s) {
		return String(s || '').replace(/\s+/g, '').toLowerCase();
	}

	/** 三级部门名或 id → {id, dept2, dept2Name} */
	function importFindLeaf(name) {
		var tree = (SET.config && SET.config.tree) || [];
		for (var i = 0; i < tree.length; i++) {
			var l2 = tree[i];
			var kids = l2.children || [];
			for (var j = 0; j < kids.length; j++) {
				if (kids[j].id === name || kids[j].name === name) {
					return {id: kids[j].id, dept2: l2.id, dept2Name: l2.name};
				}
			}
		}
		return null;
	}

	/** 二级部门名或 id → {id, name} */
	function importFindDept2(name) {
		var tree = (SET.config && SET.config.tree) || [];
		for (var i = 0; i < tree.length; i++) {
			if (tree[i].id === name || tree[i].name === name) {
				return {id: tree[i].id, name: tree[i].name};
			}
		}
		return null;
	}

	/** 岗位名或岗位 id → role（系统管理员固定角色不可通过 CSV 指定） */
	function importFindRole(name) {
		var key = importNorm(name);
		if (!key) {
			return null;
		}
		for (var i = 0; i < ROLES.length; i++) {
			if (ROLES[i].fixed) {
				continue;
			}
			if (importNorm(ROLES[i].id) === key || importNorm(ROLES[i].name) === key) {
				return ROLES[i];
			}
		}
		return null;
	}

	/**
	 * 解析 CSV → 待应用行。每行独立成败，不合法的行只标记不应用。
	 */
	function importParse(grid) {
		if (!grid.length) {
			return {error: '文件是空的'};
		}
		var head = grid[0].map(function (h) {
			return String(h || '').replace(/^\uFEFF/, '').trim();
		});
		var idx = {};
		head.forEach(function (h, i) {
			if (h && idx[h] === undefined) {
				idx[h] = i;
			}
		});
		function findCol(names) {
			for (var i = 0; i < names.length; i++) {
				if (idx[names[i]] !== undefined) {
					return idx[names[i]];
				}
			}
			return -1;
		}
		var iUid = findCol(IMPORT_COLS.uid);
		var iRole = findCol(IMPORT_COLS.role);
		if (iUid < 0 || iRole < 0) {
			return {error: '表头缺少「账号」或「岗位」列，请用「下载模板」的格式'};
		}
		var iName = findCol(IMPORT_COLS.name);
		var iDept2 = findCol(IMPORT_COLS.dept2);
		var iDept3 = findCol(IMPORT_COLS.dept3);
		function cell(r, i) {
			return i < 0 ? '' : String(r[i] || '').trim();
		}
		var byUid = {};
		((ROSTER && ROSTER.members) || []).forEach(function (m) {
			byUid[m.uid] = m;
			byUid[m.uid.toLowerCase()] = m;
		});

		var rows = [];
		for (var r = 1; r < grid.length; r++) {
			var raw = grid[r];
			if (!raw || !raw.some(function (v) {
				return String(v || '').trim() !== '';
			})) {
				continue;
			}
			var uid = cell(raw, iUid);
			var name = cell(raw, iName);
			var row = {
				uid: uid,
				name: name,
				dept: '',
				deptLabel: '',
				roleId: '',
				roleName: '',
				status: 'error',
				error: '',
				note: ''
			};
			if (!uid) {
				row.error = '缺账号';
				rows.push(row);
				continue;
			}
			var known = byUid[uid] || byUid[uid.toLowerCase()];
			if (!name && known) {
				row.name = known.name;
				name = known.name;
			}
			var role = importFindRole(cell(raw, iRole));
			if (!role) {
				row.error = cell(raw, iRole) ? ('岗位「' + cell(raw, iRole) + '」不存在') : '缺岗位';
				rows.push(row);
				continue;
			}
			row.roleId = role.id;
			row.roleName = role.name;

			var d3 = cell(raw, iDept3);
			var d2 = cell(raw, iDept2);
			var leaf = d3 ? importFindLeaf(d3) : null;
			var d2o = d2 ? importFindDept2(d2) : null;

			if (role.scope === 'root') {
				row.dept = '';
				row.deptLabel = '不分部门';
			} else if (role.scope === 'dept2') {
				if (leaf) {
					row.dept = leaf.dept2;
					row.deptLabel = leaf.dept2Name;
				} else if (d2o) {
					row.dept = d2o.id;
					row.deptLabel = d2o.name;
				} else {
					row.error = '「' + role.name + '」要指定到哪个省';
					rows.push(row);
					continue;
				}
			} else {
				if (!leaf) {
					row.error = d3 ? ('三级部门「' + d3 + '」不存在') : ('「' + role.name + '」要指定到具体三级部门');
					rows.push(row);
					continue;
				}
				row.dept = leaf.id;
				row.deptLabel = leaf.dept2Name + ' · ' + (LEAVES[leaf.id] ? LEAVES[leaf.id].name : '');
			}
			row.status = 'ready';
			if (!known) {
				row.note = '不在当前名册，将新建归属';
			}
			rows.push(row);
		}
		return {rows: rows};
	}

	function importPreviewHtml() {
		if (!IMPORT.rows.length) {
			return '';
		}
		var ok = 0;
		IMPORT.rows.forEach(function (r) {
			if (r.status === 'ready') {
				ok++;
			}
		});
		var html = '<div class="mrf-impbox">';
		html += '<div class="mrf-impbox-head">';
		html += '<b>' + esc(IMPORT.fileName || '导入文件') + '</b>';
		html += '<span>' + IMPORT.rows.length + ' 行 · ' + ok + ' 条可应用</span>';
		if (ok) {
			html += '<button type="button" class="mrf-btn sm" id="mem-imp-apply">应用 ' + ok + ' 条</button>';
		}
		html += '<button type="button" class="mrf-icon" id="mem-imp-close" title="关闭">×</button>';
		html += '</div>';
		html += '<div class="mrf-mtable-wrap"><table class="mrf-mtable mrf-imptable"><thead><tr>'
			+ '<th>账号</th><th>姓名</th><th>部门</th><th>岗位</th><th>状态</th>'
			+ '</tr></thead><tbody>';
		IMPORT.rows.forEach(function (r) {
			html += '<tr class="' + (r.status === 'ready' ? '' : 'is-err') + '">';
			html += '<td data-label="账号">' + esc(r.uid) + '</td>';
			html += '<td data-label="姓名">' + esc(r.name || '—') + '</td>';
			html += '<td data-label="部门">' + esc(r.deptLabel || '—') + '</td>';
			html += '<td data-label="岗位">' + esc(r.roleName || '—') + '</td>';
			html += '<td data-label="状态">'
				+ (r.error
					? '<span class="mrf-minitag is-warn">' + esc(r.error) + '</span>'
					: '<span class="mrf-minitag">' + esc(r.note || '待应用') + '</span>')
				+ '</td>';
			html += '</tr>';
		});
		html += '</tbody></table></div></div>';
		return html;
	}

	/**
	 * 应用导入：按「岗位 + 部门」分组调用现有接口，逐人独立成败。
	 */
	function importApply() {
		var groups = {};
		var order = [];
		IMPORT.rows.forEach(function (r) {
			if (r.status !== 'ready') {
				return;
			}
			var key = r.roleId + '|' + r.dept;
			if (!groups[key]) {
				groups[key] = {roleId: r.roleId, dept: r.dept, uids: []};
				order.push(key);
			}
			groups[key].uids.push(r.uid);
		});
		var btn = document.getElementById('mem-imp-apply');
		if (btn) {
			btn.disabled = true;
			btn.textContent = '正在应用…';
		}
		var done = 0;
		var failed = 0;
		var notes = [];
		var chain = Promise.resolve();
		order.forEach(function (key) {
			var g = groups[key];
			chain = chain.then(function () {
				return api('/api/member/assign', 'POST', {uids: g.uids, roleId: g.roleId, dept: g.dept})
					.then(function (res) {
						(res.results || []).forEach(function (r) {
							if (r.ok) {
								done++;
							} else {
								failed++;
							}
							(r.notes || []).forEach(function (n) {
								notes.push(n);
							});
						});
					}).catch(function (err) {
						failed += g.uids.length;
						notes.push(err.message);
					});
			});
		});
		return chain.then(function () {
			IMPORT.rows = [];
			IMPORT.ready = false;
			var box = document.getElementById('mem-imp-preview');
			if (box) {
				box.innerHTML = '';
			}
			refreshMem();
			var msg = '已调整 ' + done + ' 人' + (failed ? '，失败 ' + failed + ' 人' : '');
			memMsg(msg + (notes.length ? '；' + notes.slice(0, 2).join('；') : ''));
			toast(failed ? (msg + '，看下面的提示') : msg, failed > 0);
			return {done: done, failed: failed};
		});
	}

	function bindImportPreview() {
		var apply = document.getElementById('mem-imp-apply');
		if (apply) {
			apply.addEventListener('click', function () {
				importApply();
			});
		}
		var close = document.getElementById('mem-imp-close');
		if (close) {
			close.addEventListener('click', function () {
				IMPORT.rows = [];
				var box = document.getElementById('mem-imp-preview');
				if (box) {
					box.innerHTML = '';
				}
			});
		}
	}

	function bindImport() {
		var tpl = document.getElementById('mem-imp-tpl');
		if (tpl) {
			tpl.addEventListener('click', importTemplate);
		}
		var file = document.getElementById('mem-imp-file');
		if (file) {
			file.addEventListener('change', function () {
				var f = file.files && file.files[0];
				if (!f) {
					return;
				}
				IMPORT.fileName = f.name;
				var reader = new FileReader();
				reader.onload = function () {
					var grid = csvParse(String(reader.result || ''));
					var out = importParse(grid);
					var box = document.getElementById('mem-imp-preview');
					if (out.error) {
						IMPORT.rows = [];
						if (box) {
							box.innerHTML = '<div class="mrf-impbox"><div class="mrf-impbox-head"><b>'
								+ esc(f.name) + '</b><span class="mrf-minitag is-warn">' + esc(out.error)
								+ '</span></div></div>';
						}
						toast(out.error, true);
						return;
					}
					IMPORT.rows = out.rows;
					if (box) {
						box.innerHTML = importPreviewHtml();
						bindImportPreview();
					}
				};
				reader.readAsText(f, 'UTF-8');
			});
		}
	}

	/**
	 * 粘贴多行多列：从 Excel / 表格里复制过来，直接拆成多行。
	 * 监听在行编辑器的输入框上，paste 时读剪贴板文本。
	 */
	function bindRowPaste(box) {
		var cols = ROW_COLS[box.dataset.rows] || ['内容'];
		box.addEventListener('paste', function (e) {
			var target = e.target;
			if (!target || !target.classList || !target.classList.contains('mrf-cell')) {
				return;
			}
			var text = (e.clipboardData || window.clipboardData || {}).getData
				? (e.clipboardData || window.clipboardData).getData('text/plain')
				: '';
			if (!text || text.indexOf('\n') < 0) {
				return;
			}
			var lines = text.replace(/\r\n/g, '\n').replace(/\r/g, '\n').split('\n');
			while (lines.length && lines[lines.length - 1].trim() === '') {
				lines.pop();
			}
			if (!lines.length) {
				return;
			}
			e.preventDefault();
			var row = target.closest('.mrf-row');
			if (!row) {
				return;
			}
			var body = box.querySelector('.mrf-rows-body');
			// 从当前行开始覆盖：先清掉当前行后面的内容
			var rows = Array.prototype.slice.call(body.querySelectorAll('.mrf-row'));
			var at = rows.indexOf(row);
			var cells = Array.prototype.slice.call(row.querySelectorAll('.mrf-cell'));
			var colIdx = cells.indexOf(target);
			if (colIdx < 0) {
				colIdx = 0;
			}
			lines.forEach(function (line, li) {
				var parts = line.split('\t');
				var r = body.querySelectorAll('.mrf-row')[at + li];
				if (!r) {
					addRow(box, []);
					r = body.querySelectorAll('.mrf-row')[at + li];
				}
				if (!r) {
					return;
				}
				var inputs = r.querySelectorAll('.mrf-cell');
				for (var ci = 0; ci < inputs.length; ci++) {
					// 粘贴起点之前的列保持原值，之后的列按粘贴内容填
					if (ci >= colIdx) {
						inputs[ci].value = parts[ci - colIdx] || '';
					}
				}
			});
			// 多余的旧行删掉
			var all = body.querySelectorAll('.mrf-row');
			for (var k = at + lines.length; k < all.length; k++) {
				all[k].remove();
			}
			updateRowFoot(box);
			toast('已粘贴 ' + lines.length + ' 行');
		});
	}

	/**
	 * 空状态：给一句话 + 一个明确的下一步。
	 */
	function emptyState(title, desc, actionHtml) {
		return '<div class="mrf-empty-state">'
			+ '<div class="mrf-empty-mark" aria-hidden="true">∅</div>'
			+ '<b>' + esc(title) + '</b>'
			+ (desc ? '<p>' + esc(desc) + '</p>' : '')
			+ (actionHtml ? '<div class="mrf-empty-act">' + actionHtml + '</div>' : '')
			+ '</div>';
	}

	/* ---------- 项目批量导入 ---------- */

	var PROJ_IMPORT_COLS = [
		{name: '项目名称', key: 'name', required: true},
		{name: '客户名称', key: 'clientName'},
		{name: '业务类型', key: 'bizType'},
		{name: '租赁物', key: 'assetDesc'},
		{name: '金额(万)', key: 'amount', type: 'num'},
		{name: '期限(月)', key: 'termMonths', type: 'num'},
		{name: '利率(%)', key: 'rate', type: 'num'},
		{name: '阶段', key: 'stage'},
		{name: '部门', key: 'dept'},
		{name: '负责人账号', key: 'ownerId'},
		{name: '计划起租日', key: 'dueDate'},
		{name: '下一步动作', key: 'nextAction'},
		{name: '下一步日期', key: 'nextDate'}
	];

	var PROJ_STAGE_BY_LABEL = {
		储备: 'reserve', 立项: 'initiate', 尽调: 'dd', 风审: 'risk',
		审批: 'approve', 签约: 'sign', 起租: 'fund', 租后: 'post'
	};

	function projImportTemplate() {
		var lines = ['账号,姓名,二级部门,三级部门,岗位'].slice(0, 0);
		lines = PROJ_IMPORT_COLS.map(function (c) {
			return c.name;
		}).join(',');
		var sample = [
			['数控加工中心直租', '华中精密制造', '直租', '五轴数控加工中心 3 台', 5000, 36, 4.85, '尽调', '湖北三部', 'liujun', '2026-12-20', '等待补充审计报告', '2026-12-05'],
			['医疗器械供应链回租', '康泰医疗', '回租', '医用影像设备', 3200, 24, 5.2, '储备', '湖北三部', 'liukang', '2026-12-28', '', '']
		];
		sample.forEach(function (r) {
			lines += '\n' + r.join(',');
		});
		csvDownload('项目导入模板.csv', lines);
	}

	/**
	 * 解析项目 CSV → 待导入行。部门填「省 / 部」或只填「部」都能认。
	 */
	function projImportParse(grid) {
		if (!grid.length) {
			return {error: '文件是空的'};
		}
		var head = grid[0].map(function (h) {
			return String(h || '').replace(/^\uFEFF/, '').trim();
		});
		var idx = {};
		head.forEach(function (h, i) {
			if (h && idx[h] === undefined) {
				idx[h] = i;
			}
		});
		var colOf = {};
		PROJ_IMPORT_COLS.forEach(function (c) {
			colOf[c.key] = idx[c.name] !== undefined ? idx[c.name] : -1;
		});
		if (colOf.name < 0) {
			return {error: '表头缺少「项目名称」列，请用「下载模板」的格式'};
		}
		var cell = function (r, i) {
			return i < 0 ? '' : String(r[i] || '').trim();
		};
		// 部门名 → id（支持「湖北业务部 / 湖北三部」和「湖北三部」）
		function deptOf(text) {
			text = String(text || '').trim();
			if (!text) {
				return {id: '', error: ''};
			}
			var parts = text.split(/[\/／>＞·]/).map(function (s) {
				return s.trim();
			}).filter(function (s) {
				return s !== '';
			});
			for (var i = 0; i < parts.length; i++) {
				var leaf = importFindLeaf(parts[i]);
				if (leaf) {
					return {id: leaf.id, error: ''};
				}
			}
			for (var j = 0; j < parts.length; j++) {
				var d2 = importFindDept2(parts[j]);
				if (d2) {
					return {id: d2.id, error: ''};
				}
			}
			return {id: '', error: '部门不存在：' + text};
		}

		var rows = [];
		for (var r = 1; r < grid.length; r++) {
			var raw = grid[r];
			if (!raw || !raw.some(function (v) {
				return String(v || '').trim() !== '';
			})) {
				continue;
			}
			var name = cell(raw, colOf.name);
			var row = {
				name: name, clientName: cell(raw, colOf.clientName),
				bizType: cell(raw, colOf.bizType), assetDesc: cell(raw, colOf.assetDesc),
				amount: parseFloat(cell(raw, colOf.amount)) || 0,
				termMonths: parseInt(cell(raw, colOf.termMonths), 10) || 0,
				rate: parseFloat(cell(raw, colOf.rate)) || 0,
				stage: cell(raw, colOf.stage), deptId: '', ownerId: cell(raw, colOf.ownerId),
				dueDate: cell(raw, colOf.dueDate), nextAction: cell(raw, colOf.nextAction),
				nextDate: cell(raw, colOf.nextDate),
				status: 'ready', error: ''
			};
			if (!name) {
				row.status = 'error';
				row.error = '缺项目名称';
				rows.push(row);
				continue;
			}
			var d = deptOf(cell(raw, colOf.dept));
			if (d.error) {
				row.status = 'error';
				row.error = d.error;
				rows.push(row);
				continue;
			}
			row.deptId = d.id;
			if (row.stage) {
				row.stage = PROJ_STAGE_BY_LABEL[row.stage] || row.stage;
			}
			rows.push(row);
		}
		return {rows: rows};
	}

	function projImportPreviewHtml() {
		if (!PROJ_IMPORT.rows.length) {
			return '';
		}
		var ok = 0;
		PROJ_IMPORT.rows.forEach(function (r) {
			if (r.status === 'ready') {
				ok++;
			}
		});
		var html = '<div class="mrf-impbox">';
		html += '<div class="mrf-impbox-head">';
		html += '<b>' + esc(PROJ_IMPORT.fileName || '导入文件') + '</b>';
		html += '<span>' + PROJ_IMPORT.rows.length + ' 行 · ' + ok + ' 条可导入</span>';
		if (ok) {
			html += '<button type="button" class="mrf-btn sm" id="proj-imp-apply">导入 ' + ok + ' 条</button>';
		}
		html += '<button type="button" class="mrf-icon" id="proj-imp-close" title="关闭">×</button>';
		html += '</div>';
		html += '<div class="mrf-mtable-wrap"><table class="mrf-mtable mrf-imptable"><thead><tr>'
			+ '<th>项目名称</th><th>客户</th><th>金额</th><th>阶段</th><th>状态</th>'
			+ '</tr></thead><tbody>';
		PROJ_IMPORT.rows.forEach(function (r) {
			html += '<tr class="' + (r.status === 'ready' ? '' : 'is-err') + '">';
			html += '<td data-label="项目名称">' + esc(r.name || '—') + '</td>';
			html += '<td data-label="客户">' + esc(r.clientName || '—') + '</td>';
			html += '<td data-label="金额">' + (r.amount ? num(r.amount) + ' 万' : '—') + '</td>';
			html += '<td data-label="阶段">' + esc(stageLabel(r.stage || 'reserve')) + '</td>';
			html += '<td data-label="状态">'
				+ (r.error
					? '<span class="mrf-minitag is-warn">' + esc(r.error) + '</span>'
					: '<span class="mrf-minitag">待导入</span>')
				+ '</td>';
			html += '</tr>';
		});
		html += '</tbody></table></div></div>';
		return html;
	}

	/* ---------- 项目被写进周报 ---------- */

	function mentionsHtml(list) {
		if (!list || !list.length) {
			return '<p class="mrf-hint">最近 12 周还没有周报明细提到这个项目。</p>';
		}
		var html = '<ul class="mrf-mentions">';
		list.forEach(function (m) {
			html += '<li><span class="mrf-mentions-who">' + esc(m.userName) + '</span>'
				+ '<span class="mrf-mentions-when">' + esc(m.weekLabel) + '</span>'
				+ '<span class="mrf-minitag">' + esc(m.fieldLabel) + '</span>'
				+ '<span class="mrf-mentions-text">' + esc(m.text) + '</span>'
				+ '</li>';
		});
		return html + '</ul>';
	}

	/* ---------- 配置向导 ---------- */

	function wizardHtml() {
		var cfg = SET.config || {};
		var tree = cfg.tree || [];
		var hasDept = tree.length > 0 && leafTotal(tree) > 0;
		var roleGroups = cfg.roleGroups || {};
		var roleOk = ROLES.every(function (r) {
			return r.fixed || (roleGroups[r.id] || []).length > 0;
		});
		var st = memStats();
		var peopleOk = (st.total || 0) > 0 && !st.noDept && !st.noRole;
		if (hasDept && roleOk && peopleOk) {
			return '';
		}
		var steps = [
			{
				ok: hasDept,
				title: '确认部门结构',
				desc: hasDept ? ('已配置 ' + tree.length + ' 省 / ' + leafTotal(tree) + ' 部') : '先把省与三级部门填好',
				tab: 'structure'
			},
			{
				ok: roleOk,
				title: '核对岗位组名',
				desc: roleOk ? '每个岗位都认得上组名' : '让岗位名对上 Nextcloud 里真实的组',
				tab: 'structure'
			},
			{
				ok: peopleOk,
				title: '归位人员',
				desc: peopleOk ? '每个人都已归部门、定岗位'
					: ((st.noDept || 0) + ' 人未归部门 · ' + (st.noRole || 0) + ' 人未定岗位'),
				tab: 'members'
			}
		];
		var html = '<div class="mrf-wizard">';
		html += '<div class="mrf-wizard-head"><b>三步把应用用起来</b>'
			+ '<span class="mrf-hint">前两步在这里改，第三步可以批量导入。</span></div>';
		html += '<ol class="mrf-wizard-steps">';
		steps.forEach(function (s) {
			html += '<li class="' + (s.ok ? 'is-ok' : '') + '">';
			html += '<span class="mrf-wizard-dot">' + (s.ok ? '✓' : '') + '</span>';
			html += '<div class="mrf-wizard-txt"><b>' + esc(s.title) + '</b><em>' + esc(s.desc) + '</em></div>';
			if (!s.ok) {
				html += '<button type="button" class="mrf-btn ghost sm" data-wizard-tab="' + s.tab + '">去处理</button>';
			}
			html += '</li>';
		});
		html += '</ol></div>';
		return html;
	}

	/* ---------- 设置：组织与岗位 / 人员归属 ---------- */

	var SET = null;
	var ROSTER = {members: [], stats: {}};
	var MEM = {tab: 'structure', q: '', filter: 'all', sel: {}, editing: '', msg: '', sort: 'name', page: 1};

	/** 回收站的排序与页码 */
	var RECYCLE = {sort: 'newest', page: 1};

	/** 人员归属表的排序口径 */
	var MEM_SORT = {
		name: {label: '姓名', cmp: function (a, b) { return String(a.name || '').localeCompare(String(b.name || ''), 'zh-CN'); }},
		role: {label: '岗位', cmp: function (a, b) { return String(a.roleName || '').localeCompare(String(b.roleName || ''), 'zh-CN'); }},
		dept: {label: '部门', cmp: function (a, b) { return String(a.deptLabel || '').localeCompare(String(b.deptLabel || ''), 'zh-CN'); }}
	};

	var CAN_CONFIGURE = root.dataset.canConfigure === '1';

	function renderSettings() {
		view.innerHTML = '<div class="mrf-loading">正在读取配置…</div>';
		Promise.all([
			api('/api/settings'),
			api('/api/roster').catch(function () {
				return null;
			})
		]).then(function (res) {
			SET = res[0];
			if (res[1]) {
				ROSTER = res[1];
			}
			MEM.tab = settingsTab();
			paintSettings();
		}).catch(function (err) {
			view.innerHTML = '<div class="mrf-empty">加载失败：' + esc(err.message) + '</div>';
		});
	}

	function settingsTab() {
		var m = /[?&]tab=([a-z]+)/.exec(window.location.search || '');
		if (m && m[1] === 'members') {
			MEM.tab = 'members';
		}
		return MEM.tab === 'members' ? 'members' : 'structure';
	}

	function leafTotal(tree) {
		var n = 0;
		(tree || []).forEach(function (l2) {
			n += (l2.children || []).length;
		});
		return n;
	}

	function paintSettings() {
		var cfg = SET.config;
		var imp = SET.impact || {};
		var warnings = SET.warnings || [];

		var html = '<div class="mrf-cols is-settings"><div class="mrf-set-main">';

		html += '<section class="mrf-panel">';
		html += '<div class="mrf-panel-head"><h2>部门结构<span class="mrf-count">'
			+ cfg.tree.length + ' 个二级 / ' + leafTotal(cfg.tree) + ' 个三级</span></h2>'
			+ '<span class="mrf-scopetag">' + (SET.custom ? '已自定义' : '出厂默认') + '</span></div>';
		html += '<div class="mrf-panel-body">';
		html += '<p class="mrf-hint">三级部门右侧的编码会写进项目数据，<b>改名安全、编码锁死</b>。新增部门编码留空会自动生成。'
			+ '组名里出现部门名（如「湖北一部」）就能自动把人归到该部门。</p>';
		html += '<div class="mrf-field"><label>一级部门名称</label>'
			+ '<input type="text" id="set-root" value="' + esc(cfg.root) + '" maxlength="40" placeholder="例如：华中业务部"></div>';
		html += '<div class="mrf-l2list">';
		cfg.tree.forEach(function (l2, i) {
			html += l2Row(l2, i, cfg.tree.length);
		});
		html += '</div>';
		html += '<button type="button" class="mrf-btn ghost sm" id="set-add-l2">添加二级部门</button>';
		html += '</div></section>';

		html += '<section class="mrf-panel">';
		html += '<div class="mrf-panel-head"><h2>岗位与组名</h2>'
			+ '<span class="mrf-scopetag">左边是你现在用的组名</span></div>';
		html += '<div class="mrf-panel-body">';
		html += '<p class="mrf-hint">Nextcloud 组名对上这里任意一个别名，这个人就被认成对应岗位；'
			+ '「区域总监」「业务主管」后面加 <code>-湖北业务部</code>、<code>-湖北一部</code> 可指定部门。'
			+ '英文 id（如 <code>director-hb1</code>）也能识别。</p>';
		html += '<div class="mrf-rolelines">';
		ROLES.forEach(function (r) {
			html += roleLine(r);
		});
		html += '</div>';
		html += '<div class="mrf-three mrf-set-people">';
		html += '<div class="mrf-field"><label>成员池<span class="mrf-tip">谁能进应用</span></label>'
			+ tagsBox('staffGroups', cfg.staffGroups, '组名，回车添加') + '</div>';
		html += '<div class="mrf-field"><label>信审组<span class="mrf-tip">成员不参与本应用</span></label>'
			+ '<input type="text" id="set-credit" value="' + esc(cfg.creditDept) + '" maxlength="30" placeholder="留空 = 不排除任何组">'
			+ '<p class="mrf-hint">这个组的成员打不开应用、不计入汇报统计、不收催报。信审不走岗位体系。</p></div>';
		html += '</div>';
		html += '</div></section>';

		html += '<section class="mrf-panel">';
		html += '<div class="mrf-panel-head"><h2>周投放目标</h2>'
			+ '<span class="mrf-scopetag">按部门设，看板算达成率</span></div>';
		html += '<div class="mrf-panel-body">';
		html += '<p class="mrf-hint">给每个三级部门设一个每周投放目标（万元），概览上会显示「本周投放 / 目标」的达成率。'
			+ '留空表示不设目标，不参与达成率计算。省那一行是本省合计，只读。</p>';
		html += '<div class="mrf-targets">';
		cfg.tree.forEach(function (l2) {
			var sum = 0;
			l2.children.forEach(function (l3) {
				sum += Number((cfg.targets || {})[l3.id] || 0);
			});
			html += targetRow(l2.id, l2.name, 2, '', sum, true);
			l2.children.forEach(function (l3) {
				html += targetRow(l3.id, l3.name, 3, l2.name, (cfg.targets || {})[l3.id], false);
			});
		});
		html += '</div>';
		html += '</div></section>';

		html += '</div><aside class="mrf-set-side">';

		html += '<section class="mrf-panel"><div class="mrf-panel-head"><h2>配置体检</h2>'
			+ (warnings.length ? '<span class="mrf-scopetag is-warn">' + warnings.length + ' 项</span>' : '<span class="mrf-scopetag">通过</span>')
			+ '</div><div class="mrf-panel-body">';
		if (warnings.length) {
			html += '<ul class="mrf-warnlist">';
			warnings.forEach(function (w) {
				html += '<li>' + esc(w) + '</li>';
			});
			html += '</ul>';
		} else {
			html += '<p class="mrf-hint">部门、组名都没问题。</p>';
		}
		html += '</div></section>';

		html += '<section class="mrf-panel"><div class="mrf-panel-head"><h2>当前影响</h2>'
			+ '<a href="' + url('/team') + '">组织页</a></div><div class="mrf-panel-body">';
		html += impactHtml(imp);
		html += '</div></section>';

		var missing = SET.missingGroups || [];
		html += '<section class="mrf-panel"><div class="mrf-panel-head"><h2>建议建的组</h2>'
			+ (missing.length ? '<span class="mrf-scopetag is-warn">缺 ' + missing.length + ' 个</span>' : '<span class="mrf-scopetag">齐全</span>')
			+ '</div>'
			+ '<div class="mrf-panel-body"><details class="mrf-groupplan"><summary>按当前配置应当建 '
			+ (SET.groupPlan || []).length + ' 个组</summary><ul>';
		(SET.groupPlan || []).forEach(function (g) {
			var missing = (SET.missingGroups || []).indexOf(g.group) >= 0;
			html += '<li><b>' + esc(g.group) + '</b><span class="' + (missing ? 'is-warn' : '') + '">'
				+ (missing ? '未建' : '已存在') + '</span></li>';
		});
		html += '</ul></details></div></section>';

		html += '<section class="mrf-panel"><div class="mrf-panel-head"><h2>恢复默认</h2></div>'
			+ '<div class="mrf-panel-body"><p class="mrf-hint">回到出厂配置（华中业务部 / 4 省 9 部 / 中文组名）。'
			+ '项目数据不受影响，只是部门与岗位的识别口径变了。</p>'
			+ '<button type="button" class="mrf-btn ghost sm" id="set-reset">恢复出厂配置</button></div></section>';

		html += '</aside></div>';

		var nav = '<div class="mrf-setnav" role="tablist">'
			+ '<button type="button" class="mrf-setnav-btn' + (MEM.tab === 'structure' ? ' is-active' : '') + '" data-tab="structure">部门与岗位</button>'
			+ '<button type="button" class="mrf-setnav-btn' + (MEM.tab === 'members' ? ' is-active' : '') + '" data-tab="members">人员归属'
			+ '<em id="nav-mem-n">' + num((ROSTER.stats || {}).total || 0) + '</em></button>'
			+ '</div>';

		// 二级标签与保存动作同一条工具条：避免页面顶部叠两条横幅
		var actions = '<div class="mrf-setact">'
			+ '<span id="set-msg" class="mrf-setmsg">改完点保存，保存后页面会自动刷新</span>'
			+ '<button type="button" class="mrf-btn ghost sm" id="set-cancel">放弃修改</button>'
			+ '<button type="button" class="mrf-btn sm" id="set-save">保存配置</button></div>';

		view.innerHTML = '<div class="mrf-sethead">' + nav + actions + '</div>'
			+ wizardHtml()
			+ '<div class="mrf-setpane" data-pane="structure"' + (MEM.tab === 'structure' ? '' : ' hidden') + '>'
			+ html + '</div>'
			+ '<div class="mrf-setpane" data-pane="members"' + (MEM.tab === 'members' ? '' : ' hidden') + '>'
			+ memberPane() + '</div>';

		bindSetNav();
		syncSetHead();
		bindSettings();
		bindMembers();
		bindImport();
		// 人员表初次渲染后画一次分页器（人数多才有分页器，人数少就留空）
		refreshMem();
	}

	if (window.addEventListener) {
		window.addEventListener('resize', function () {
			if (state.page === 'settings') {
				syncSetHead();
			}
		});
	}

	function switchSetTab(tab) {
		tab = tab === 'members' ? 'members' : 'structure';
		if (tab === MEM.tab) {
			return;
		}
		MEM.tab = tab;
		MEM.editing = '';
		view.querySelectorAll('.mrf-setnav-btn').forEach(function (b) {
			b.classList.toggle('is-active', b.dataset.tab === tab);
		});
		view.querySelectorAll('.mrf-setpane').forEach(function (pane) {
			pane.hidden = pane.dataset.pane !== tab;
		});
		try {
			var next = window.location.pathname + (tab === 'members' ? '?tab=members' : '');
			window.history.replaceState(null, '', next);
		} catch (e) {
			// 沙箱里改不了地址就算了
		}
	}

	function bindSetNav() {
		view.querySelectorAll('.mrf-setnav-btn').forEach(function (btn) {
			btn.addEventListener('click', function () {
				switchSetTab(btn.dataset.tab);
			});
		});
		view.querySelectorAll('[data-wizard-tab]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				switchSetTab(btn.dataset.wizardTab);
			});
		});
	}

	/* ---------- 人员归属 ---------- */

	function memStats() {
		return (ROSTER && ROSTER.stats) || {};
	}

	function memStatsHtml() {
		var st = memStats();
		return '<div><b>' + num(st.total || 0) + '</b><span>成员</span></div>'
			+ (st.sysadmin ? '<div><b>' + num(st.sysadmin) + '</b><span>系统管理员</span></div>' : '')
			+ '<div><b>' + num(st.assigned || 0) + '</b><span>已归部门</span></div>'
			+ '<div class="' + (st.noDept ? 'is-warn' : '') + '"><b>' + num(st.noDept || 0) + '</b><span>未归部门</span></div>'
			+ '<div class="' + (st.noRole ? 'is-warn' : '') + '"><b>' + num(st.noRole || 0) + '</b><span>未分岗位</span></div>'
			+ (st.noPool ? '<div class="is-warn"><b>' + num(st.noPool) + '</b><span>不在成员池</span></div>' : '');
	}

	function memberPane() {
		var st = memStats();
		var html = '<section class="mrf-panel">';
		html += '<div class="mrf-panel-head"><h2>人员归属<span class="mrf-count">谁能看到谁的数据，就靠这里定</span></h2>'
			+ '<span class="mrf-scopetag">' + num(st.total || 0) + ' 人</span></div>';
		html += '<div class="mrf-panel-body">';
		html += '<p class="mrf-hint">这里只动<b>部门组</b>和<b>岗位组</b>：成员池、信审组、管理员组和其他应用建的组都不会被改。'
			+ '「区域总监」只到省，「业务主管 / 客户经理」要到具体三级部门；「总经理 / 助理」是跨部门岗位，不需要选部门。'
			+ '系统管理员由 Nextcloud 管理员账号决定，不在这里调。</p>';

		html += '<div class="mrf-setstats is-mem" id="mem-stats">' + memStatsHtml() + '</div>';

		html += '<div class="mrf-importbar">'
			+ '<button type="button" class="mrf-btn ghost sm" id="mem-imp-tpl">下载模板</button>'
			+ '<label class="mrf-btn ghost sm mrf-filelabel">选择 CSV 文件'
			+ '<input type="file" id="mem-imp-file" accept=".csv,text/csv" hidden></label>'
			+ '<span class="mrf-hint">按模板批量调整部门与岗位，每人独立成败；也可以在上面逐条调整。</span>'
			+ '</div>';
		html += '<div id="mem-imp-preview"></div>';

		html += '<div class="mrf-membar">'
			+ '<input type="search" id="mem-q" class="mrf-msearch" placeholder="搜姓名或账号" value="' + esc(MEM.q) + '">'
			+ '<div class="mrf-memfilters">'
			+ memChip('all', '全部')
			+ memChip('nodept', '未归部门')
			+ memChip('norole', '未分岗位')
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

	function memChip(key, label) {
		var st = memStats();
		var n = key === 'all' ? st.total : key === 'nodept' ? st.noDept : key === 'norole' ? st.noRole : st.noPool;
		return '<button type="button" class="mrf-memchip' + (MEM.filter === key ? ' is-active' : '') + '" data-f="'
			+ key + '">' + esc(label) + (n ? '<em>' + num(n) + '</em>' : '') + '</button>';
	}

	function memMatch(m) {
		var cross = m.scope === 'root';
		if (MEM.filter === 'nodept' && (m.dept3 !== '' || m.dept2 !== '' || cross)) {
			return false;
		}
		if (MEM.filter === 'norole' && m.roleId !== 'none') {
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

	/** 筛选后的总人数（不分页） */
	function memFilteredCount() {
		return ((ROSTER && ROSTER.members) || []).filter(memMatch).length;
	}

	/** 总页数 */
	function memPageCount() {
		return Math.max(1, Math.ceil(memFilteredCount() / PAGE_SIZE));
	}

	function memberRows() {
		var rows = (ROSTER && ROSTER.members) || [];
		var list = rows.filter(memMatch);
		if (!list.length) {
			return '<tr><td colspan="6" class="mrf-mtable-empty">没有符合条件的人</td></tr>';
		}
		var sort = MEM_SORT[MEM.sort] || MEM_SORT.name;
		list = list.slice().sort(sort.cmp);
		// 页码越界时（比如筛选后人数变少）拉回来
		var pages = memPageCount();
		if (MEM.page > pages) {
			MEM.page = pages;
		}
		var from = (MEM.page - 1) * PAGE_SIZE;
		return list.slice(from, from + PAGE_SIZE).map(memberRow).join('');
	}

	function memberRow(m) {
		var editing = MEM.editing === m.uid;
		var fixed = !!m.isAdmin;
		if (fixed) {
			editing = false;
		}
		var html = '<tr data-uid="' + esc(m.uid) + '"' + (editing ? ' class="is-edit"' : '') + '>';
		html += '<td class="mrf-ck"><input type="checkbox" class="mem-ck"' + (MEM.sel[m.uid] ? ' checked' : '')
			+ (fixed ? ' disabled' : '') + ' aria-label="选择 ' + esc(m.name) + '"></td>';
		html += '<td class="mrf-mwho"><b>' + esc(m.name) + '</b><em>' + esc(m.uid) + '</em>'
			+ (m.inPool ? '' : '<i class="mrf-minitag is-warn">不在成员池</i>')
			+ (fixed ? '<i class="mrf-minitag">Nextcloud 管理员</i>' : '') + '</td>';
		if (editing) {
			html += '<td data-label="部门"><select class="mrf-mselect" data-dept>'
				+ deptOptions(m.dept3 || m.dept2 || '', false) + '</select></td>';
			html += '<td data-label="岗位"><select class="mrf-mselect" data-role>'
				+ roleOptions(m.roleId, false) + '</select></td>';
		} else {
			html += '<td data-label="部门">' + deptCell(m) + '</td>';
			html += '<td data-label="岗位"><span class="mrf-mrole">' + esc(m.roleName) + '</span></td>';
		}
		html += '<td data-label="范围"><span class="mrf-scopetag">' + esc(m.scopeLabel || '无') + '</span></td>';
		html += '<td class="mrf-rowact">' + (editing
			? '<button type="button" class="mrf-btn sm" data-save>保存</button>'
			+ '<button type="button" class="mrf-icon" data-cancel title="取消">×</button>'
			: (fixed ? '<span class="mrf-muted" title="岗位由 Nextcloud 管理员身份决定">固定</span>'
				: '<button type="button" class="mrf-btn ghost sm" data-edit>调整</button>')) + '</td>';
		return html + '</tr>';
	}

	function deptCell(m) {
		var cross = m.scope === 'root';
		var title = (m.groups && m.groups.length) ? '所属组：' + m.groups.join(' / ') : '';
		if (m.dept3 === '' && m.dept2 === '') {
			return cross
				? '<span class="mrf-muted" title="' + esc(title) + '">' + esc(m.deptLabel || '跨部门') + '</span>'
				: '<span class="mrf-muted is-warn">未分配</span>';
		}
		return '<span title="' + esc(title) + '">' + esc(m.deptLabel) + '</span>';
	}

	/**
	 * 部门下拉：省部（给区域总监）在前，下面是省内部；「不分部门」在最前。
	 */
	function deptOptions(current, keep) {
		var html = keep ? '<option value="__keep">保持不动</option>' : '';
		html += '<option value=""' + (current === '' && !keep ? ' selected' : '') + '>不分部门</option>';
		DEPT2.forEach(function (l2) {
			html += '<optgroup label="' + esc(l2.name) + '">';
			html += '<option value="' + esc(l2.id) + '"' + (current === l2.id ? ' selected' : '')
				+ '>' + esc(l2.name) + '（省部 · 总监）</option>';
			(l2.children || []).forEach(function (l3) {
				html += '<option value="' + esc(l3.id) + '"' + (current === l3.id ? ' selected' : '')
					+ '>' + esc(l3.name) + '</option>';
			});
			html += '</optgroup>';
		});
		return html;
	}

	function roleOptions(current, keep) {
		var groups = [
			['一级本部', ['gm', 'gm_assist', 'channel', 'ops']],
			['二级省部', ['director']],
			['三级部门', ['supervisor', 'am']]
		];
		var html = keep ? '<option value="__keep">保持不动</option>' : '';
		groups.forEach(function (row) {
			html += '<optgroup label="' + esc(row[0]) + '">';
			row[1].forEach(function (id) {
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
			+ '<label class="mrf-bulklabel">岗位<select id="bulk-role" class="mrf-mselect">' + roleOptions('', true) + '</select></label>'
			+ '<button type="button" class="mrf-btn" id="bulk-apply">应用调整</button>'
			+ '<button type="button" class="mrf-btn ghost sm" id="bulk-clear">取消选择</button>'
			+ '</div>';
	}

	function refreshMem() {
		var body = document.getElementById('mem-body');
		if (!body) {
			return;
		}
		body.innerHTML = memberRows();
		// 分页器跟 tbody 一起重建：人数变了、排序变了都要重画
		var pager = document.getElementById('mem-pager');
		if (pager) {
			pager.innerHTML = pagerHtml(MEM.page, memPageCount(), memFilteredCount(), '人', 'mempage');
		}
		view.querySelectorAll('[data-memsort]').forEach(function (b) {
			b.classList.toggle('is-on', b.dataset.memsort === MEM.sort);
		});
		var stats = document.getElementById('mem-stats');
		if (stats) {
			stats.innerHTML = memStatsHtml();
		}
		var navN = document.getElementById('nav-mem-n');
		if (navN) {
			navN.textContent = num(memStats().total || 0);
		}
		var all = document.getElementById('mem-all');
		if (all) {
			var list = ((ROSTER && ROSTER.members) || []).filter(memMatch);
			all.checked = list.length > 0 && list.every(function (m) {
				return !!MEM.sel[m.uid];
			});
		}
		syncBulk();
	}

	function syncBulk() {
		var bar = view.querySelector('.mrf-bulkbar');
		if (!bar) {
			return;
		}
		var n = Object.keys(MEM.sel).length;
		bar.hidden = n === 0;
		var el = document.getElementById('bulk-n');
		if (el) {
			el.textContent = n;
		}
	}

	function memMsg(text) {
		MEM.msg = text;
		var el = document.getElementById('mem-msg');
		if (el) {
			el.textContent = text;
		}
	}

	function assignMembers(uids, roleId, dept) {
		var body = {uids: uids};
		if (roleId !== null) {
			body.roleId = roleId;
		}
		if (dept !== null) {
			body.dept = dept;
		}
		return api('/api/member/assign', 'POST', body).then(function (res) {
			if (res && res.roster) {
				ROSTER = {
					members: res.roster,
					stats: res.stats || {},
					creditDept: (ROSTER || {}).creditDept,
					unassigned: (ROSTER || {}).unassigned
				};
			}
			if (res && res.impact && SET) {
				SET.impact = res.impact;
			}
			var notes = [];
			(res.results || []).forEach(function (r) {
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

	function bindMembers() {
		var q = document.getElementById('mem-q');
		if (q) {
			q.addEventListener('input', function () {
				MEM.q = q.value.trim();
				MEM.page = 1;
				refreshMem();
			});
		}

		view.querySelectorAll('.mrf-memchip').forEach(function (btn) {
			btn.addEventListener('click', function () {
				MEM.filter = btn.dataset.f || 'all';
				// 筛选变了要回到第一页，否则会停在一个空页上
				MEM.page = 1;
				view.querySelectorAll('.mrf-memchip').forEach(function (b) {
					b.classList.toggle('is-active', b === btn);
				});
				refreshMem();
			});
		});

		// 排序与分页用事件委托：分页器每次 refreshMem 都会重建，
		// 直接给按钮绑事件的话，第二页就点不动了。
		var memBar = document.querySelector('.mrf-membar');
		if (memBar) {
			memBar.addEventListener('click', function (e) {
				var btn = e.target.closest('[data-memsort]');
				if (!btn) {
					return;
				}
				MEM.sort = btn.dataset.memsort || 'name';
				MEM.page = 1;
				refreshMem();
			});
		}
		var memPager = document.getElementById('mem-pager');
		if (memPager) {
			memPager.addEventListener('click', function (e) {
				var btn = e.target.closest('[data-mempage]');
				if (!btn) {
					return;
				}
				MEM.page = parseInt(btn.dataset.mempage, 10) || 1;
				refreshMem();
			});
		}

		var all = document.getElementById('mem-all');
		if (all) {
			all.addEventListener('change', function () {
				var list = ((ROSTER && ROSTER.members) || []).filter(function (m) {
						return memMatch(m) && !m.isAdmin;
					});
					list.forEach(function (m) {
						if (all.checked) {
						MEM.sel[m.uid] = true;
					} else {
						delete MEM.sel[m.uid];
					}
				});
				refreshMem();
			});
		}

		var body = document.getElementById('mem-body');
		if (body) {
			body.addEventListener('change', function (e) {
				if (!e.target.classList.contains('mem-ck')) {
					return;
				}
				var tr = e.target.closest('tr');
				var uid = tr ? tr.dataset.uid : '';
				if (!uid) {
					return;
				}
				if (e.target.checked) {
					MEM.sel[uid] = true;
				} else {
					delete MEM.sel[uid];
				}
				syncBulk();
			});

			// 换岗位时联动部门：跨部门岗位不需要选部门
			body.addEventListener('change', function (e) {
				if (!e.target.classList.contains('mrf-mselect') || !e.target.hasAttribute('data-role')) {
					return;
				}
				var tr = e.target.closest('tr');
				var deptSel = tr ? tr.querySelector('[data-dept]') : null;
				if (!deptSel) {
					return;
				}
				var scope = roleScope(e.target.value);
				var cross = scope === 'root';
				deptSel.disabled = cross;
				if (cross) {
					deptSel.value = '';
				} else if (scope === 'dept2') {
					var cur = deptSel.value;
					if (cur && LEAVES[cur]) {
						deptSel.value = LEAVES[cur].dept2;
					}
				}
			});

			body.addEventListener('click', function (e) {
				var tr = e.target.closest('tr');
				if (!tr) {
					return;
				}
				var uid = tr.dataset.uid;
				if (e.target.hasAttribute('data-edit')) {
					MEM.editing = uid;
					refreshMem();
					var sel = view.querySelector('tr[data-uid="' + uid + '"] [data-role]');
					if (sel) {
						sel.focus();
					}
					return;
				}
				if (e.target.hasAttribute('data-cancel')) {
					closeEdit();
					return;
				}
				if (!e.target.hasAttribute('data-save')) {
					return;
				}
				var roleSel = tr.querySelector('[data-role]');
				var deptSel = tr.querySelector('[data-dept]');
				var roleId = roleSel ? roleSel.value : '';
				var dept = deptSel && !deptSel.disabled ? deptSel.value : '';
				if (!roleId) {
					toast('先选一个岗位', true);
					return;
				}
				e.target.disabled = true;
				assignMembers([uid], roleId, dept).then(function (out) {
					var res = out.res || {};
					var bad = (res.results || []).filter(function (r) {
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
						+ ' · ' + ((res.results[0] || {}).roleName || '')
						+ (out.notes.length ? '（' + out.notes.join('；') + '）' : ''));
					toast('已保存');
				}).catch(function (err) {
					e.target.disabled = false;
					toast(err.message, true);
					memMsg('保存失败：' + err.message);
				});
			});
		}

		var apply = document.getElementById('bulk-apply');
		if (apply) {
			apply.addEventListener('click', function () {
				var deptSel = document.getElementById('bulk-dept');
				var roleSel = document.getElementById('bulk-role');
				var dept = deptSel ? deptSel.value : '__keep';
				var roleId = roleSel ? roleSel.value : '__keep';
				if (dept === '__keep' && roleId === '__keep') {
					toast('部门和岗位至少选一项', true);
					return;
				}
				var uids = Object.keys(MEM.sel);
				if (!uids.length) {
					return;
				}
				apply.disabled = true;
				memMsg('正在调整 ' + uids.length + ' 人…');
				assignMembers(uids, roleId === '__keep' ? null : roleId, dept === '__keep' ? null : dept)
					.then(function (out) {
						apply.disabled = false;
						var res = out.res || {};
						var bad = (res.results || []).filter(function (r) {
							return !r.ok;
						});
						MEM.sel = {};
						if (deptSel) {
							deptSel.value = '__keep';
						}
						if (roleSel) {
							roleSel.value = '__keep';
						}
						refreshMem();
						if (bad.length) {
							toast(bad.length + ' 人没调成功，看表格里的提示', true);
							memMsg('失败 ' + bad.length + ' 人：' + bad.slice(0, 3).map(function (r) {
								return r.name + '（' + r.error + '）';
							}).join('；'));
						} else {
							toast('已调整 ' + res.done + ' 人');
							memMsg('已调整 ' + res.done + ' 人' + (out.notes.length ? '；' + out.notes.slice(0, 2).join('；') : ''));
						}
					}).catch(function (err) {
						apply.disabled = false;
						toast(err.message, true);
						memMsg('调整失败：' + err.message);
					});
			});
		}

		var clear = document.getElementById('bulk-clear');
		if (clear) {
			clear.addEventListener('click', function () {
				MEM.sel = {};
				refreshMem();
			});
		}
	}

	function roleScope(id) {
		for (var i = 0; i < ROLES.length; i++) {
			if (ROLES[i].id === id) {
				return ROLES[i].scope;
			}
		}
		return '';
	}

	function l2Row(l2, i, total) {
		var used = (SET.lockedIds || {})[l2.id] || 0;
		var html = '<div class="mrf-l2" data-id="' + esc(l2.id) + '">';
		html += '<div class="mrf-l2-head">';
		html += '<input type="text" class="mrf-l2-name" value="' + esc(l2.name) + '" maxlength="30" placeholder="二级部门名称">';
		html += '<code class="mrf-id"' + (used ? ' title="已有 ' + used + ' 个项目在用这个编码"' : '') + '>'
			+ esc(l2.id) + (used ? ' · ' + used + ' 项目' : '') + '</code>';
		html += '<span class="mrf-l2-act">';
		html += '<button type="button" class="mrf-icon" data-act="up"' + (i === 0 ? ' disabled' : '') + ' title="上移">↑</button>';
		html += '<button type="button" class="mrf-icon" data-act="down"' + (i === total - 1 ? ' disabled' : '') + ' title="下移">↓</button>';
		html += '<button type="button" class="mrf-icon is-del" data-act="del" title="删除">×</button>';
		html += '</span></div>';
		html += '<div class="mrf-l3list">';
		(l2.children || []).forEach(function (l3) {
			var used3 = (SET.lockedIds || {})[l3.id] || 0;
			html += '<div class="mrf-l3" data-id="' + esc(l3.id) + '">';
			html += '<input type="text" class="mrf-l3-name" value="' + esc(l3.name) + '" maxlength="30" placeholder="三级部门名称">';
			html += '<code class="mrf-id">' + esc(l3.id) + (used3 ? ' · ' + used3 + ' 项目' : '') + '</code>';
			html += '<button type="button" class="mrf-icon is-del" data-act="del" title="删除">×</button>';
			html += '</div>';
		});
		html += '<button type="button" class="mrf-add-l3" data-act="add-l3">+ 三级部门</button>';
		html += '</div></div>';
		return html;
	}

	function scopeWordJs(scope) {
		return {root: '全辖', dept2: '本省', dept3: '本部门', self: '本人', none: '无'}[scope] || '无';
	}

	/**
	 * 周目标的一行：一个部门 + 一个金额输入框。
	 */
	function targetRow(id, name, level, parent, value, readonly) {
		var cur = value === undefined || value === null ? '' : value;
		var cls = 'mrf-targetrow' + (level === 3 ? ' is-leaf' : ' is-sum')
			+ (readonly ? ' is-readonly' : '');
		var input = readonly
			? '<span class="mrf-target-sum">' + (cur ? num(cur) : '—') + '</span>'
			: '<input type="number" class="mrf-target-input" min="0" step="1" placeholder="不设" value="' + esc(cur) + '">';
		return '<div class="' + cls + '" data-id="' + esc(id) + '">'
			+ '<span class="mrf-target-name">' + (parent ? esc(parent) + ' · ' : '') + esc(name) + '</span>'
			+ input
			+ '<span class="mrf-target-unit">万</span>'
			+ '</div>';
	}

	function roleLine(r) {
		if (r.fixed) {
			return '<div class="mrf-roleline is-fixed" data-role="' + esc(r.id) + '">'
				+ '<div class="mrf-roleline-head"><b>' + esc(r.name) + '</b><span>' + esc(scopeWordJs(r.scope)) + '</span></div>'
				+ '<p class="mrf-hint">由 Nextcloud 管理员（admin）账号决定，不看组名。在 Nextcloud「用户」里设为管理员即是。</p>'
				+ '</div>';
		}
		var withDept = r.id === 'director' || r.id === 'supervisor';
		var html = '<div class="mrf-roleline" data-role="' + esc(r.id) + '">';
		html += '<div class="mrf-roleline-head"><b>' + esc(r.name) + '</b>'
			+ '<span>' + esc(scopeWordJs(r.scope))
			+ (withDept ? ' · 可加 <code>-' + (r.id === 'director' ? '湖北业务部' : '湖北一部') + '</code>' : '')
			+ '</span></div>';
		html += tagsBox(r.id, (SET.config.roleGroups || {})[r.id] || [], '加组名后回车');
		html += '</div>';
		return html;
	}

	function tagsBox(name, list, placeholder) {
		var html = '<div class="mrf-tags" data-name="' + esc(name) + '">';
		(list || []).forEach(function (g) {
			html += '<span class="mrf-tag" data-g="' + esc(g) + '">' + esc(g) + '<i class="mrf-tagx" title="移除">×</i></span>';
		});
		html += '<input type="text" class="mrf-taginput" placeholder="' + esc(placeholder || '回车添加') + '">';
		return html + '</div>';
	}

	function impactHtml(imp) {
		if (!imp || !imp.total) {
			return '<p class="mrf-hint">成员池里还没有人。先把人加进「成员池」里的组，或改这里的组名去对上已有的组。</p>';
		}
		var html = '<div class="mrf-setstats">'
			+ '<div><b>' + imp.total + '</b><span>成员</span></div>'
			+ '<div><b>' + imp.assigned + '</b><span>已归部门</span></div>'
			+ '<div class="' + (imp.noDept ? 'is-warn' : '') + '"><b>' + imp.noDept + '</b><span>未归部门</span></div>'
			+ '</div>';

		var rows = '';
		ROLES.forEach(function (r) {
			var n = (imp.byRole || {})[r.id] || 0;
			if (!n) {
				return;
			}
			rows += '<div class="mrf-dist-row"><span>' + esc(r.name) + '</span><b>' + n + ' 人</b></div>';
		});
		if (rows) {
			html += '<div class="mrf-dist">' + rows + '</div>';
		}
		if (imp.noRole) {
			html += '<p class="mrf-warnline">有 ' + imp.noRole + ' 人没匹配到任何岗位，会按「未分配角色」处理。</p>';
		}
		if (imp.orphanProjects && imp.orphanProjects.length) {
			html += '<p class="mrf-warnline">有 ' + imp.orphanProjects.length + ' 个项目的部门编码已不在配置里，'
				+ '这些项目会从部门看板掉到「未分配」：'
				+ esc(imp.orphanProjects.slice(0, 3).map(function (p) {
					return p.name;
				}).join('、')) + (imp.orphanProjects.length > 3 ? ' 等' : '') + '。</p>';
		}
		if (imp.noDeptMembers && imp.noDeptMembers.length) {
			html += '<details class="mrf-setdetails"><summary>未归部门的人（' + imp.noDeptMembers.length + '）</summary>'
				+ '<div class="mrf-chips">';
			imp.noDeptMembers.slice(0, 40).forEach(function (m) {
				html += '<span class="mrf-chip" title="' + esc(m.roleName) + '">' + esc(m.name) + '</span>';
			});
			html += '</div></details>';
		}
		return html;
	}

	function collectSettings() {
		var cfg = {
			root: '',
			creditDept: '',
			staffGroups: [],
			tree: [],
			targets: {},
			roleGroups: {}
		};
		var rootInput = view.querySelector('#set-root');
		if (rootInput) {
			cfg.root = rootInput.value.trim();
		}
		var creditInput = view.querySelector('#set-credit');
		if (creditInput) {
			cfg.creditDept = creditInput.value.trim();
		}
		var staffBox = view.querySelector('.mrf-tags[data-name="staffGroups"]');
		if (staffBox) {
			cfg.staffGroups = tagsOf(staffBox);
		}
	view.querySelectorAll('.mrf-l2').forEach(function (n) {
			var l2 = {
				id: n.dataset.id || '',
				name: (n.querySelector('.mrf-l2-name').value || '').trim(),
				children: []
			};
			n.querySelectorAll('.mrf-l3').forEach(function (m) {
				l2.children.push({
					id: m.dataset.id || '',
					name: (m.querySelector('.mrf-l3-name').value || '').trim()
				});
			});
			cfg.tree.push(l2);
		});
		view.querySelectorAll('.mrf-roleline').forEach(function (n) {
			cfg.roleGroups[n.dataset.role] = tagsOf(n.querySelector('.mrf-tags'));
		});
		// 周目标：空值表示这个部门不设目标，不提交这一项
		view.querySelectorAll('.mrf-targetrow').forEach(function (n) {
			var input = n.querySelector('.mrf-target-input');
			var v = input ? input.value.trim() : '';
			if (v === '' || Number(v) <= 0) {
				return;
			}
			cfg.targets[n.dataset.id] = Math.round(Number(v));
		});
		return cfg;
	}

	function tagsOf(box) {
		var out = [];
		if (!box) {
			return out;
		}
		box.querySelectorAll('.mrf-tag').forEach(function (t) {
			if (t.dataset.g) {
				out.push(t.dataset.g);
			}
		});
		return out;
	}

	function newId(prefix) {
		return prefix + Date.now().toString(36).slice(-5) + Math.floor(Math.random() * 9);
	}

	function addTagTo(box, text) {
		text = String(text || '').trim();
		if (!text) {
			return false;
		}
		var dup = false;
		box.querySelectorAll('.mrf-tag').forEach(function (t) {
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
		box.insertBefore(span, box.querySelector('.mrf-taginput'));
		return true;
	}

	function setMsg(text, isError) {
		var el = document.getElementById('set-msg');
		if (!el) {
			return;
		}
		el.textContent = text;
		el.className = 'mrf-setmsg' + (isError ? ' is-error' : (text ? ' is-ok' : ''));
	}

	/** 工具条是吸顶的，批量条要正好落在它下面 */
	function syncSetHead() {
		var head = view.querySelector('.mrf-sethead');
		if (!head) {
			return;
		}
		view.style.setProperty('--mrf-sethead-h', (head.offsetHeight + 8) + 'px');
	}

	function bindSettings() {
		var addL2 = document.getElementById('set-add-l2');
		if (addL2) {
			addL2.addEventListener('click', function () {
				SET.config = collectSettings();
				SET.config.tree.push({id: newId('n'), name: '', children: []});
				paintSettings();
			});
		}

		view.querySelectorAll('.mrf-l2').forEach(function (node) {
			node.querySelectorAll('[data-act]').forEach(function (btn) {
				btn.addEventListener('click', function () {
					var act = btn.dataset.act;
					SET.config = collectSettings();
					var id = node.dataset.id;
					var idx = SET.config.tree.findIndex(function (x) {
						return x.id === id;
					});
					if (idx < 0) {
						return;
					}
					if (act === 'add-l3') {
						SET.config.tree[idx].children.push({id: newId('n'), name: ''});
					} else if (act === 'del') {
						var used = (SET.lockedIds || {})[id] || 0;
						var msg = '删除二级部门「' + SET.config.tree[idx].name + '」，它下面的三级部门也会一起删掉。';
						if (used) {
							msg += '有 ' + used + ' 个项目挂在这个部门上，删除后会掉到「未分配」。';
						}
						confirmDialog({
							title: '删除二级部门',
							body: msg,
							okText: '删除',
							danger: true
						}).then(function (ok) {
							if (!ok) {
								return;
							}
							SET.config = collectSettings();
							var i = SET.config.tree.findIndex(function (x) {
								return x.id === id;
							});
							if (i >= 0) {
								SET.config.tree.splice(i, 1);
							}
							paintSettings();
						});
						return;
					} else if (act === 'up' && idx > 0) {
						var tmp = SET.config.tree[idx - 1];
						SET.config.tree[idx - 1] = SET.config.tree[idx];
						SET.config.tree[idx] = tmp;
					} else if (act === 'down' && idx < SET.config.tree.length - 1) {
						var tmp2 = SET.config.tree[idx + 1];
						SET.config.tree[idx + 1] = SET.config.tree[idx];
						SET.config.tree[idx] = tmp2;
					}
					paintSettings();
				});
			});
		});

		view.querySelectorAll('.mrf-l3').forEach(function (node) {
			var del = node.querySelector('[data-act="del"]');
			if (!del) {
				return;
			}
			del.addEventListener('click', function () {
				SET.config = collectSettings();
				var id = node.dataset.id;
				var used = (SET.lockedIds || {})[id] || 0;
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
				}).then(function (ok) {
					if (!ok) {
						return;
					}
					SET.config = collectSettings();
					SET.config.tree.forEach(function (l2) {
						l2.children = l2.children.filter(function (l3) {
							return l3.id !== id;
						});
					});
					paintSettings();
				});
				return;
			});
		});

		view.querySelectorAll('.mrf-tags').forEach(function (box) {
			var input = box.querySelector('.mrf-taginput');
			if (input) {
				input.addEventListener('keydown', function (e) {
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
			box.addEventListener('click', function (e) {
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

		var save = document.getElementById('set-save');
		if (save) {
			save.addEventListener('click', function () {
				var cfg = collectSettings();
				save.disabled = true;
				setMsg('正在保存…');
				api('/api/settings', 'POST', cfg).then(function () {
					setMsg('已保存，正在刷新…');
					window.setTimeout(function () {
						window.location.reload();
					}, 700);
				}).catch(function (err) {
					save.disabled = false;
					setMsg('保存失败：' + err.message, true);
				});
			});
		}

		var cancel = document.getElementById('set-cancel');
		if (cancel) {
			cancel.addEventListener('click', function () {
				renderSettings();
			});
		}

		var reset = document.getElementById('set-reset');
		if (reset) {
			reset.addEventListener('click', function () {
				confirmDialog({
					title: '恢复出厂配置',
					body: '当前的部门结构与组名映射会被覆盖，项目数据不受影响。',
					okText: '恢复默认',
					danger: true
				}).then(function (ok) {
					if (!ok) {
						return;
					}
					api('/api/settings/reset', 'POST', {}).then(function () {
						setMsg('已恢复出厂配置，正在刷新…');
						window.setTimeout(function () {
							window.location.reload();
						}, 700);
					}).catch(function (err) {
						setMsg('恢复失败：' + err.message, true);
					});
				});
			});
		}
	}

	/* ---------- 动效层：整页进入、数字滚动、进度条 ---------- */

	var REDUCE = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

	/** 把一个数字从 0 滚到目标值；只处理「纯数字 + 单位」的文本节点 */
	function countUp(el) {
		var node = el.firstChild;
		if (!node || node.nodeType !== 3) {
			return;
		}
		var raw = node.nodeValue;
		var m = /^(\s*)([\d,]+)([\s\S]*)$/.exec(raw);
		if (!m) {
			return;
		}
		var target = parseInt(m[2].replace(/,/g, ''), 10);
		if (!isFinite(target) || target < 100) {
			return;
		}
		var start = 0;
		var dur = 520;
		node.nodeValue = m[1] + '0' + m[3];
		function frame(now) {
			if (!start) {
				start = now;
			}
			var p = Math.min(1, (now - start) / dur);
			var eased = 1 - Math.pow(1 - p, 3);
			node.nodeValue = m[1] + num(Math.round(target * eased)) + m[3];
			if (p < 1) {
				window.requestAnimationFrame(frame);
			} else {
				node.nodeValue = raw;
			}
		}
		window.requestAnimationFrame(frame);
	}

	/** 首屏进入：错峰上浮 + 数字滚动 + 进度条从 0 长出 */
	function decorateView() {
		if (REDUCE) {
			return;
		}
		Array.prototype.forEach.call(view.children, function (el, i) {
			el.style.setProperty('--i', String(Math.min(i, 6)));
		});
		view.classList.add('is-enter');

		view.querySelectorAll('.mrf-kpi > b, .mrf-deptcard-main b, .mrf-setstats b, .mrf-sumbar b').forEach(countUp);

		view.querySelectorAll('.mrf-bar i').forEach(function (bar) {
			var target = bar.style.width;
			if (!target) {
				return;
			}
			bar.style.width = '0%';
			window.requestAnimationFrame(function () {
				window.requestAnimationFrame(function () {
					bar.style.width = target;
				});
			});
		});

		// 动画结束后摘掉标记，后续局部重绘不再整页闪一下
		window.setTimeout(function () {
			view.classList.remove('is-enter');
		}, 900);
	}

	if (window.MutationObserver) {
		var entered = false;
		var observer = new MutationObserver(function () {
			if (entered || view.querySelector('.mrf-loading')) {
				return;
			}
			entered = true;
			decorateView();
		});
		observer.observe(view, {childList: true});
	}

	/* ---------- 启动 ---------- */

	function start() {
		if (state.page === 'dashboard') {
			renderDashboard();
		} else if (state.page === 'reports') {
			renderReports();
		} else if (state.page === 'projects') {
			renderProjects();
		} else if (state.page === 'project') {
			renderProject(state.projectId);
		} else if (state.page === 'team') {
			renderTeam();
		} else if (state.page === 'settings') {
			renderSettings();
		}
	}

	start();
})();
