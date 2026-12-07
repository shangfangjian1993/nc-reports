/* 周报与项目 · 前端（金融租赁版） */
(function () {
	'use strict';

	var root = document.getElementById('mrf');
	if (!root) {
		return;
	}

	/* ---------- 手机应用导航：NcAppNavigation 抽屉（1.33.6） ----------
	 * 照 NC 35 文件 / 设置在手机上的行为（staging 390 宽实测）：
	 *  - < 1024（--breakpoint-mobile）默认收起；左上角 dock-left 按钮开合，aria-expanded / 文案「打开导览[n]」「关闭导航」同原生；
	 *  - 点导航条目、点抽屉外、按 Esc 都收起；快捷键 n 开合（焦点在输入框里时不响应）；
	 *  - 从屏幕左侧往右滑打开、往左滑收起（原生 useSwipe：横向超过 70px，起点在左侧 150px 内才算打开手势；
	 *    这里另外跳过可横向滚动的表格，免得滑表格时误开）；
	 *  - 收起时抽屉内容 inert + aria-hidden，键盘和读屏都进不去；≥ 1024 恢复宽屏左栏，不受影响。
	 * 没有遮罩：原生抽屉就是毛玻璃盖在内容上，不压暗。 */
	(function initNavDrawer() {
		var nav = document.getElementById('mrf-nav');
		var btn = document.getElementById('mrf-nav-toggle');
		var content = document.getElementById('mrf-nav-content');
		if (!nav || !btn || !content || !window.matchMedia) {
			return;
		}
		var mq = window.matchMedia('(max-width: 1023px)');
		var open = false;

		function apply() {
			var mobile = mq.matches;
			var shown = !mobile || open;
			nav.classList.toggle('mrf-nav--open', mobile && open);
			nav.classList.toggle('app-navigation--close', !shown);
			btn.setAttribute('aria-expanded', shown ? 'true' : 'false');
			var label = shown ? '关闭导航' : '打开导览[n]';
			btn.setAttribute('aria-label', label);
			btn.setAttribute('title', label);
			if (shown) {
				content.removeAttribute('inert');
				content.removeAttribute('aria-hidden');
				content.inert = false;
			} else {
				content.setAttribute('inert', '');
				content.setAttribute('aria-hidden', 'true');
				content.inert = true;
			}
		}
		function setOpen(v) {
			open = !!v;
			apply();
		}

		btn.addEventListener('click', function (e) {
			e.stopPropagation();
			setOpen(!open);
		});
		Array.prototype.forEach.call(nav.querySelectorAll('.mrf-nav-link'), function (a) {
			a.addEventListener('click', function () {
				if (mq.matches) {
					setOpen(false);
				}
			});
		});
		document.addEventListener('click', function (e) {
			if (mq.matches && open && !nav.contains(e.target)) {
				setOpen(false);
			}
		});
		document.addEventListener('keydown', function (e) {
			if (!mq.matches) {
				return;
			}
			if (e.key === 'Escape' && open && !document.querySelector('.mrf-dialog-back')) {
				setOpen(false);
				btn.focus();
				return;
			}
			var t = e.target;
			var typing = t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName));
			if ((e.key === 'n' || e.key === 'N') && !typing && !e.ctrlKey && !e.metaKey && !e.altKey
				&& !document.querySelector('.mrf-dialog-back')) {
				setOpen(!open);
			}
		});

		function inXScroll(el) {
			for (var n = el; n && n !== document.body; n = n.parentElement) {
				if (n.scrollWidth > n.clientWidth + 1) {
					var ox = window.getComputedStyle(n).overflowX;
					if (ox === 'auto' || ox === 'scroll') {
						return true;
					}
				}
			}
			return false;
		}
		var sx = null;
		var sy = 0;
		var sScroll = false;
		document.addEventListener('touchstart', function (e) {
			if (!mq.matches || e.touches.length !== 1) {
				sx = null;
				return;
			}
			sx = e.touches[0].clientX;
			sy = e.touches[0].clientY;
			sScroll = inXScroll(e.target);
		}, {passive: true});
		document.addEventListener('touchend', function (e) {
			if (sx === null || !e.changedTouches.length) {
				return;
			}
			var dx = e.changedTouches[0].clientX - sx;
			var dy = e.changedTouches[0].clientY - sy;
			var startX = sx;
			sx = null;
			if (Math.abs(dx) < 70 || Math.abs(dx) < Math.abs(dy)) {
				return;
			}
			if (dx > 0 && !open && startX < 150 && !sScroll) {
				setOpen(true);
			} else if (dx < 0 && open) {
				setOpen(false);
			}
		}, {passive: true});

		var onChange = function () {
			open = false;
			apply();
		};
		if (mq.addEventListener) {
			mq.addEventListener('change', onChange);
		} else if (mq.addListener) {
			mq.addListener(onChange);
		}
		apply();
	})();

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

	// 1.32.3 显示层并集：兼岗的人按各岗位范围的并集显示入口与范围（与后端 Policy「任一岗位允许即允许」一致），
	// 不再只看主岗。MY_ROLES 是各岗位；AREA_L2 / AREA_L3 是各岗位覆盖的省 / 三级部门；SEES_ALL = 有全辖岗位。
	var MY_ROLES = (ME.roles && ME.roles.length) ? ME.roles : [ME];
	var MULTI = MY_ROLES.length > 1;
	var SEES_ALL = false;
	var AREA_L2 = {};
	var AREA_L3 = {};
	var SELF_DEPT = '';
	var HAS_SELF = false;
	var SCOPE_RANK = { none: 0, self: 1, dept3: 2, dept2: 3, root: 4 };
	var widest = 'none';
	MY_ROLES.forEach(function (r) {
		var sc = r.scope || 'none';
		if ((SCOPE_RANK[sc] || 0) > (SCOPE_RANK[widest] || 0)) {
			widest = sc;
		}
		if (sc === 'root') {
			SEES_ALL = true;
		} else if (sc === 'dept2' && r.dept2) {
			AREA_L2[r.dept2] = true;
		} else if (sc === 'dept3' && r.dept3) {
			AREA_L3[r.dept3] = true;
		} else if (sc === 'self') {
			HAS_SELF = true;
			if (!SELF_DEPT && r.dept3) {
				SELF_DEPT = r.dept3;
			}
		}
	});
	// SCOPE = 各岗位里最宽的范围（决定「全辖 / 本省 / 本部门 / 本人」这类版式）；具体覆盖哪些省、部看 AREA_*
	var SCOPE = ME.scopeAll || (widest !== 'none' ? widest : (ME.scope || 'self'));
	var IS_SYSADMIN = ME.id === 'sysadmin';
	var CAN = {
		team: !!ME.can.team,
		create: !!ME.can.create,
		edit: ME.can.edit || 'none',
		del: !!ME.can.delete,
		configure: !!ME.can.configure,
		manage: !!ME.can.manage
	};
	// 1.32.1：只有客户经理、业务主管需要写周报（后端口径 Role::mustReport，随 data-role 下发）
	var MUST_REPORT = ME.mustReport === undefined ? !IS_SYSADMIN : !!ME.mustReport;
	var ROLES = [];
	try {
		ROLES = JSON.parse(root.dataset.roles || '[]') || [];
	} catch (e) {
		ROLES = [];
	}

	// 管理幅度由角色决定，不再看 managers 组
	state.manager = CAN.team;

	var SCOPE_WORD = { root: '全辖', dept2: '本省', dept3: '本部门', self: '我', none: '无' };

	function scopeWord() {
		// 兼岗且没有全辖岗位：说清楚覆盖了哪些省 / 部（如「湖北一部 + 本人」），而不是只说主岗的「本部门」
		if (MULTI && !SEES_ALL && ME.areaLabel) {
			return ME.areaLabel;
		}
		return SCOPE_WORD[SCOPE] || '';
	}

	/** 范围标签（面板角标）：单岗位用原来的「本部门」等，兼岗用范围并集 */
	function scopeTag() {
		if (MULTI && ME.areaLabel) {
			return ME.areaLabel;
		}
		return ME.scopeLabel || '';
	}

	/** 岗位名：兼岗时全部列出（「业务主管 + 客户经理」） */
	function roleNames() {
		return ME.names || ME.name || '未分配角色';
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
			// 1.33.5：结构照 Nextcloud 的 NcDialog / NcModal —— 标题居中、右上角关闭键、正文、按钮区右对齐
			// （取消 = tertiary，确定 = primary，危险操作 = error）。行为与之前完全相同。
			var titleId = 'mrf-dialog-title-' + Date.now();
			back.innerHTML = '<div class="mrf-dialog" role="dialog" aria-modal="true" aria-labelledby="' + titleId + '">'
				+ '<button type="button" class="mrf-dialog-close" data-cancel aria-label="关闭" title="关闭">'
				+ '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19,6.41L17.59,5L12,10.59L6.41,5L5,6.41L10.59,12L5,17.59L6.41,19L12,13.41L17.59,19L19,17.59L13.41,12L19,6.41Z"/></svg>'
				+ '</button>'
				+ '<h2 class="mrf-dialog-title" id="' + titleId + '">' + esc(opt.title || '确认操作') + '</h2>'
				+ '<div class="mrf-dialog-body">'
				+ (opt.body ? '<p class="mrf-dialog-text">' + esc(opt.body) + '</p>' : '')
				+ field
				+ '</div>'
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
			Array.prototype.forEach.call(back.querySelectorAll('[data-cancel]'), function (el) {
				el.addEventListener('click', function () {
					close(false);
				});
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
		// 1.33.5：优先用 Nextcloud 原生提示条（@nextcloud/dialogs，OCP.Toast），撤销按钮照原生 showUndo 的样子
		if (window.OCP && window.OCP.Toast && typeof window.OCP.Toast.message === 'function') {
			try {
				var node = document.createElement('span');
				node.className = 'mrf-toast-node';
				var txt = document.createElement('span');
				txt.textContent = message;
				node.appendChild(txt);
				var ncToast = null;
				var hasAction = opt.actionText && typeof opt.onAction === 'function';
				if (hasAction) {
					var undo = document.createElement('button');
					undo.type = 'button';
					undo.className = 'toast-undo-button';
					undo.textContent = opt.actionText;
					undo.addEventListener('click', function (ev) {
						ev.stopPropagation();
						opt.onAction();
						if (ncToast && ncToast.hideToast) {
							ncToast.hideToast();
						}
					});
					node.appendChild(undo);
				}
				ncToast = window.OCP.Toast.message(node, {
					type: opt.error ? 'toast-error' : (hasAction ? 'toast-undo' : 'toast-success'),
					timeout: opt.ms || (hasAction ? 6000 : 7000)
				});
				return function () {
					if (ncToast && ncToast.hideToast) {
						ncToast.hideToast();
					}
				};
			} catch (e) {
				// 原生接口异常时退回下面的自绘提示条
			}
		}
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
	/** 概览「最近更新的项目」只列这么多，其余去项目页看 */
	var DASH_PROJECTS = 8;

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

	function emptyState(title, desc, actionLabel) {
		var html = '<div class="mrf-empty-state">'
			+ '<div class="mrf-empty-mark" aria-hidden="true">∅</div>'
			+ '<b>' + esc(title) + '</b>'
			+ (desc ? '<p>' + esc(desc) + '</p>' : '');
		if (actionLabel) {
			html += '<div class="mrf-empty-act"><button type="button" class="mrf-btn" data-empty-action>' + esc(actionLabel) + '</button></div>';
		}
		html += '</div>';
		return html;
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

	/* ---------- 工具 ---------- */

	function esc(value) {
		return String(value === null || value === undefined ? '' : value)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;');
	}

	/**
	 * 填充右上角的工具栏（照原生 .files-list__header）。
	 * 左边放当前页面的上下文，右边放页面级主操作。
	 * 页面切换时必须重置，否则上一页的按钮会残留。
	 */
	function setToolbar(title, meta, actionLabel, metaText, midHtml) {
		var start = document.getElementById('mrf-tb-start');
		var mid = document.getElementById('mrf-tb-mid');
		var end = document.getElementById('mrf-tb-end');
		var bar = document.getElementById('mrf-toolbar');
		if (!start || !end) {
			return;
		}
		// 页面自带工具栏时（如设置页的 .mrf-sethead）传空，
		// 整个工具栏隐藏，避免叠两层。
		// actionLabel / metaText 为纯文本，内部自动 esc()；
		// midHtml 为工具栏中间的搜索/筛选控件，仅允许已转义的静态片段。
		if (bar) {
			bar.classList.toggle('is-empty',
				!title && !meta && !actionLabel && !metaText && !midHtml);
		}
		// 1.33.6：手机上导航收进抽屉，标题栏得一直告诉用户「现在在哪页」——页面自己不给标题时（设置页），
		// 用左栏当前项的名字补一个，只在窄屏显示（宽屏这行仍按原样隐藏，外观不变）
		var navCur = document.querySelector('#mrf-nav .mrf-nav-nav .mrf-nav-link.is-active .app-navigation-entry__name');
		var fallback = !title && navCur ? navCur.textContent.trim() : '';
		start.innerHTML = (title
			? '<span class="mrf-toolbar-title">' + esc(title) + '</span>'
			: (fallback ? '<span class="mrf-toolbar-title mrf-only-narrow">' + esc(fallback) + '</span>' : ''))
			+ (meta ? '<span class="mrf-toolbar-meta">' + esc(meta) + '</span>' : '')
			+ (metaText ? '<span class="mrf-toolbar-meta">' + esc(metaText) + '</span>' : '');
		if (mid) {
			mid.innerHTML = midHtml || '';
		}
		end.innerHTML = (actionLabel
			? '<button type="button" class="mrf-btn sm" data-toolbar-action>' + esc(actionLabel) + '</button>'
			: '');
	}

	function api(path, method, body, retried) {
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
					// 敏感操作需要重新验证密码：弹框 → 验证 → 自动重试一次
					if (res.status === 403 && data && data.error === 'reauth-required' && !retried) {
						return askPassword().then(function (ok) {
							if (!ok) {
								throw new Error('已取消');
							}
							return api(path, method, body, true);
						});
					}
					var detail = data && Array.isArray(data.messages) && data.messages.length
						? data.messages.join('；')
						: (data && (data.error || data.message));
					throw new Error(detail || ('HTTP ' + res.status));
				}
				return data;
			});
		});
	}

	/**
	 * 弹出密码框做二次认证。返回 Promise<boolean>。
	 */
	function askPassword() {
		return new Promise(function (resolve) {
			var back = document.createElement('div');
			back.className = 'mrf-dialog-back';
			back.innerHTML = '<form class="mrf-dialog" role="dialog" aria-modal="true">'
				+ '<h3>确认身份</h3>'
				+ '<p>这个操作会改配置或删除数据，请再输入一次登录密码。</p>'
				+ '<input type="password" name="password" autocomplete="current-password" placeholder="登录密码" required>'
				+ '<p class="mrf-hint" data-msg></p>'
				+ '<div class="mrf-dialog-foot">'
				+ '<button type="button" class="mrf-btn ghost" data-cancel>取消</button>'
				+ '<button type="submit" class="mrf-btn">确认</button>'
				+ '</div></form>';
			document.body.appendChild(back);
			var form = back.querySelector('form');
			var msg = back.querySelector('[data-msg]');
			function close(v) {
				back.classList.add('is-out');
				window.setTimeout(function () {
					back.remove();
				}, 160);
				resolve(v);
			}
			back.querySelector('[data-cancel]').addEventListener('click', function () {
				close(false);
			});
			back.addEventListener('click', function (e) {
				if (e.target === back) {
					close(false);
				}
			});
			form.addEventListener('submit', function (e) {
				e.preventDefault();
				var btn = form.querySelector('button[type="submit"]');
				var pwd = form.password.value;
				if (!pwd) {
					return;
				}
				btn.disabled = true;
				msg.textContent = '正在验证…';
				fetch(OC.generateUrl('/apps/reports/api/v1/reauth'), {
					method: 'POST',
					credentials: 'same-origin',
					headers: { requesttoken: OC.requestToken, 'Content-Type': 'application/json' },
					body: JSON.stringify({ password: pwd })
				}).then(function (res) {
					return res.json().then(function (data) {
						if (!res.ok) {
							throw new Error((data && data.message) || ('HTTP ' + res.status));
						}
						close(true);
					});
				}).catch(function (err) {
					btn.disabled = false;
					msg.textContent = err.message || '验证失败';
				});
			});
			window.setTimeout(function () {
				var inp = form.password;
				if (inp) {
					inp.focus();
				}
			}, 30);
		});
	}

	function toast(message, isError) {
		// 1.33.5：Nextcloud 原生提示条（OCP.Toast = @nextcloud/dialogs 的 showSuccess / showError）
		if (window.OCP && window.OCP.Toast) {
			try {
				if (isError) {
					window.OCP.Toast.error(String(message));
				} else {
					window.OCP.Toast.success(String(message));
				}
				return;
			} catch (e) {
				// 退回自绘
			}
		}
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

	/** 带单位的数字：空值只写「—」，不再出现「— 万」「— 笔」（1.33 空值统一） */
	function numUnit(value, unit) {
		return value ? num(value) + unit : '—';
	}

	function wan(value) {
		return num(value) === '—' ? '—' : num(value);
	}

	/**
	 * KPI 主数字。有真实数据才用大字号；空值统一写「—」（1.33：全站空值只有这一种写法）。
	 * 满屏的 0 和「—」会把真正有数的项淹掉，这是概览页最大的噪音源。
	 */
	function kpiNum(value, unit) {
		var v = Number(value || 0);
		if (!v) {
			return '<b class="is-empty">—</b>';
		}
		return '<b>' + num(v) + (unit ? '<small>' + unit + '</small>' : '') + '</b>';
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
		api('/api/v1/dashboard').then(function (data) {
			var report = data.myReport;
			var team = data.team || { total: 0, submitted: 0, pending: [] };
			var stats = data.weekStats || { invest: 0, lease: 0, approve: 0, visit: 0 };
			var port = data.portfolio || {};
			var projects = data.projects || [];
			var tasks = data.myTasks || [];

			var html = '';

			if (IS_SYSADMIN) {
				html += '<section class="mrf-hero">';
				html += '<div class="mrf-hero-text">';
				// 周次在工具栏、岗位在侧栏，这里不再重复（1.32.4）
				html += '<h2>全辖概览</h2>';
				html += '<p>系统管理员不参与业务：这里只用于核对面板数据是否与配置一致，项目与周报由业务人员维护。</p>';
				html += '</div><div class="mrf-hero-actions">';
				html += '<a class="mrf-btn" href="' + url('/settings') + '">组织与人员配置</a>';
				html += '</div></section>';
			} else if (!MUST_REPORT) {
				// 不需要写周报的岗位（1.32.4）：不再单独出 hero —— 原来「本周团队汇报 5 / 13」与下面「提交进度」
				// 面板同一组数字出现三次；「查看团队周报」挪到提交进度面板头。范围内没有应交的人时给一句说明。
				if (!CAN.team) {
					html += '<div class="mrf-notice">你的岗位不需要填写周报（只有客户经理、业务主管需要）。</div>';
				} else if (!team.total) {
					html += '<div class="mrf-notice">你的岗位不需要填写周报；' + esc(scopeWord()) + '范围内也没有需要写周报的人（只有客户经理、业务主管需要）。</div>';
				}
			} else {
				// 已交只认正式提交过（后端 myLock.handedIn）；只存了草稿仍是「未提交」，
				// 草稿被封存或过了截止就作废（myLock.status === 'missing'），显示成没写（1.32.2）
				var myLock = data.myLock || {};
				var handedIn = myLock.handedIn !== undefined ? !!myLock.handedIn : !!(report && report.submittedAt);
				var isDraft = myLock.status ? myLock.status === 'draft' : (!!report && !handedIn);
				html += '<section class="mrf-hero' + (handedIn ? '' : ' is-todo') + '">';
				html += '<div class="mrf-hero-text">';
				html += '<h2>' + (handedIn ? '本周汇报已提交' : (isDraft ? '本周汇报只存了草稿，还没提交' : '本周汇报还没提交')) + '</h2>';
				// 已提交：只说状态（后端 myLock.hint），业绩数字只在下面 KPI 出现，不再重复（1.32.4）
				html += '<p>' + (handedIn
					? esc(myLock.hint || '已正式提交，截止前仍可修改。')
					: (isDraft ? '草稿不算已交，请在本周五 17:00 前正式提交' : '请在本周五 17:00 前填写本周业绩与项目推进情况')) + '</p>';
				html += '</div>';
				html += '<div class="mrf-hero-actions">';
				html += '<a class="mrf-btn" href="' + url('/report') + '">' + (handedIn ? '查看 / 修改' : (isDraft ? '继续填写并提交' : '去填写')) + '</a>';
				html += '</div></section>';
			}
			var businessUser = !IS_SYSADMIN;

			var mine = SCOPE === 'self';
			if (MY_ROLES.every(function (r) { return r.id === 'am' && !r.dept3; })) {
				html += '<div class="mrf-notice">你还没有被分配到部门，当前只显示你本人主办的项目和周报。'
					+ '请联系管理员在「设置 → 人员归属」里把你归到部门（如「湖北一部」）；岗位由系统管理员添加。</div>';
			}

			/* ---- 业务 KPI：只放业务指标（金额/个数），不放进度类 ----
			   进度类（谁没交）已合并进「提交进度」板块，不再占 KPI 位。
			   空值不占位：全空就整格不出现，避免两个「—」占着最贵的视觉位置。 */
			var tg = data.target || {};
			var kpiCells = '';
			/* 顺序：先金额后个数 —— 两格金额并排，个数格单独收尾，
			   避免「万 / 个 / 万」交替出现读着跳 */
			if (stats.invest || tg.hasTarget) {
				kpiCells += '<div class="mrf-kpi">' + kpiNum(stats.invest, ' 万')
					+ '<span>' + (mine ? '我本周投放' : '本周' + scopeWord() + '投放')
					+ (stats.prev && stats.invest ? delta(stats.invest, stats.prev.invest, ' 万元') : '')
					+ '</span>' + (stats.lease ? '<em>起租 ' + num(stats.lease) + ' 笔</em>' : '')
					+ (tg.hasTarget ? '<div class="mrf-target-rate' + (tg.rate >= 100 ? ' is-ok' : '') + '">'
						// 分子写出来（1.32.4）：达成率按整个部门的已提交投放算，与上面「我 / 本省…投放」不一定是同一个数
						+ '<span class="mrf-tr-top"><b>目标达成 ' + tg.rate + '%</b>'
						+ '<em' + (tg.label ? ' title="达成率口径：' + esc(tg.label) + '"' : '') + '>'
						+ (mine && !MULTI ? '本部门' : '') + '已投 ' + amt(tg.actual) + ' / 目标 ' + num(tg.target) + ' 万</em></span>'
						+ '<i style="--mrf-rate:' + Math.min(100, Math.max(0, tg.rate)) + '%"></i>'
						// 兼岗（无全辖岗）：在进度条下单独一行写清口径覆盖哪些部门，避免和标题挤在一行
						+ (MULTI && !SEES_ALL && tg.label ? '<span class="mrf-tr-scope">口径：' + esc(tg.label) + '</span>' : '')
						+ '</div>' : '')
					+ '</div>';
			}
			if (port.activeAmount || port.activeCount) {
				kpiCells += '<div class="mrf-kpi">' + kpiNum(port.activeAmount, ' 万')
					+ '<span>' + (mine ? '我的在管资产' : '在管租赁资产') + '</span>'
					+ (port.activeCount ? '<em>' + num(port.activeCount) + ' 个项目</em>' : '') + '</div>';
			}
			if (port.pipelineCount) {
				kpiCells += '<div class="mrf-kpi">' + kpiNum(port.pipelineCount, ' 个')
					+ '<span>' + (mine ? '我在推进的项目' : '推进中的项目') + '</span>'
					+ (port.pipelineAmount ? '<em>' + num(port.pipelineAmount) + ' 万元</em>' : '') + '</div>';
			}
			if (kpiCells) {
				html += '<div class="mrf-kpis">' + kpiCells + '</div>';
			}

			/* ---- 管理视角：提交进度是一个完整板块（进度+部门分布+未提交名单） ---- */
			if (CAN.team) {
				html += submitProgress(team, data.depts || [], data.submitGaps);
			} else if (businessUser) {
				/* ---- 员工视角：唯一需要「我做动作」的板块提到最前 ---- */
				html += '<section class="mrf-panel mrf-taskpanel">';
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
			}

			html += deptBoard(data.depts || []);

			html += '<div class="mrf-cols">';

			html += '<section class="mrf-panel">';
			// 概览只列最近更新的 8 个（1.32.4）：原来把可见项目全部再列一遍，与项目页完全重复
			var recent = projects.slice().sort(PROJ_SORT.updated.cmp).slice(0, DASH_PROJECTS);
			html += '<div class="mrf-panel-head"><h2>' + (projects.length > DASH_PROJECTS ? '最近更新的项目' : (mine ? '我的租赁项目' : '租赁项目'))
				+ '</h2><a href="' + url('/projects') + '">全部项目（' + projects.length + '）</a></div>';
			html += '<div class="mrf-panel-body">';
			html += projects.length ? projectList(recent) : emptyState(
				'还没有项目',
				'项目台账是这里的核心，先建一个试试。',
				CAN.create ? '新建项目' : ''
			);
			html += '</div></section>';

			html += '<aside class="mrf-side">';

			/* ---- 阶段分布：管理视角看盘子，员工视角看自己的项目结构 ---- */
			html += stageSummary(port);

			/* ---- 岗位构成：只在管理视角出现（员工看这个没有意义） ---- */
			if (CAN.team) {
				html += rolePanel(data.roleCounts || {});
			}

			html += '</aside></div>';

			setToolbar('概览', data.week ? data.week.label : '');
			view.innerHTML = html;
			bindProjectRows();
			// 概览页的「新建项目」：跳到项目页并自动打开新建表单（emptyState 按钮已 esc，此处绑定点击）
			var dashNew = view.querySelector('[data-empty-action]');
			if (dashNew) {
				dashNew.addEventListener('click', function () {
					window.location.href = url('/projects') + '?new=1';
				});
			}
		}).catch(function (err) {
			view.innerHTML = '<div class="mrf-empty">加载失败：' + esc(err.message) + '</div>';
		});
	}

	/** 0 也照常显示的数字（千分位） */
	function amt(value) {
		return Number(value || 0).toLocaleString('zh-CN');
	}

	/**
	 * 提交进度：一个板块说清「谁还没交」。
	 * 合并前这块信息散在三处 —— KPI 第4格、部门看板每行的「汇报 x/y」、
	 * 页面底部的「本周未提交」名单。现在只留这里一处。
	 */
	/**
	 * 「按部门看」的分组：优先用后端 submitGaps（ReportDuty::deptGaps）；
	 * 老接口没有时按同样规则在前端算 —— 省行独立、三级部门只作省下明细，不相加。
	 */
	function gapsOf(depts, gapData) {
		if (gapData && gapData.groups) {
			return gapData;
		}
		var groups = [];
		var byId = {};
		var row = function (d) {
			var due = d.due === undefined ? d.members : d.due;
			var sub = Math.min(due, d.submitted || 0);
			return { id: d.id, name: d.name, due: due, submitted: sub, gap: due - sub, children: [] };
		};
		(depts || []).forEach(function (d) {
			if (d.level === 2) {
				byId[d.id] = row(d);
				groups.push(byId[d.id]);
			}
		});
		(depts || []).forEach(function (d) {
			if (d.level === 3 && byId[d.parent]) {
				var c = row(d);
				if (c.gap > 0) {
					byId[d.parent].children.push(c);
				}
			}
		});
		groups = groups.filter(function (g) {
			return g.gap > 0;
		});
		var gap = 0;
		groups.forEach(function (g) { gap += g.gap; });
		return { gap: gap, groups: groups };
	}

	function submitProgress(team, depts, gapData) {
		var total = (team && team.total) || 0;
		var done = (team && team.submitted) || 0;
		if (!total) {
			return '';
		}
		var pct = Math.round(done * 100 / total);
		var pending = (team && team.pending) || [];
		var html = '<section class="mrf-panel mrf-submitpanel">';
		// 面板头就是唯一的「已交 / 应交 · 还差」（1.32.4：不再在 hero 和正文句子里重复这组数字）
		html += '<div class="mrf-panel-head"><h2>提交进度<span class="mrf-count">'
			+ done + ' / ' + total + '</span></h2>'
			+ '<span class="mrf-ph-right">'
			+ (pending.length ? '<span class="mrf-panel-sub">还差 ' + pending.length + ' 人</span>' : '')
			+ (!MUST_REPORT && CAN.team ? '<a href="' + url('/report') + '">团队周报</a>' : '')
			+ '</span></div>';
		html += '<div class="mrf-panel-body">';
		html += '<div class="mrf-bar"><i style="width:' + pct + '%"></i></div>';
		if (done === total) {
			html += '<p class="mrf-hint mrf-sp-hint">全部已提交，本周汇报收齐了。</p>';
		}

		// 部门维度：谁没交，按省分组、省下列三级部门（1.32.2）。
		// 省行就是本省合计（已含下属各部），三级部门只是明细，两层不相加；
		// 总差额 = 应交 - 已交（team，mustReport 口径），不再把省、部两层的差加在一起（以前会重复计数）。
		var gaps = gapsOf(depts, gapData);
		// 省下只有一个部、且数字和省一样：只留省一行；整个明细只有一行、且就是总数：不列（与面板头重复）
		gaps.groups.forEach(function (g) {
			if (g.children.length === 1 && g.children[0].due === g.due && g.children[0].submitted === g.submitted) {
				g.children = [];
			}
		});
		var single = gaps.groups.length === 1 && !gaps.groups[0].children.length
			&& gaps.groups[0].due === total && gaps.groups[0].submitted === done;
		if (gaps.groups.length && !single) {
			var leafCount = 0;
			gaps.groups.forEach(function (g) { leafCount += g.children.length; });
			var gapRows = '<div class="mrf-dist mrf-dist-gap">';
			gaps.groups.forEach(function (g) {
				gapRows += '<div class="mrf-dist-row is-l2"><span>' + esc(g.name || '未分配部门')
					+ (g.children.length ? '<small>本省合计</small>' : '') + '</span>'
					+ '<b>' + g.submitted + ' / ' + g.due + '</b>'
					+ '<em class="is-warn">差 ' + g.gap + ' 人</em></div>';
				g.children.forEach(function (c) {
					gapRows += '<div class="mrf-dist-row is-l3"><span>' + esc(c.name) + '</span>'
						+ '<b>' + c.submitted + ' / ' + c.due + '</b>'
						+ '<em class="is-warn">差 ' + c.gap + ' 人</em></div>';
				});
			});
			gapRows += '</div>';
			if (gaps.groups.length + leafCount > 4) {
				html += '<details class="mrf-pendingfold"><summary>按部门看（' + gaps.groups.length + ' 个省/部门）</summary>'
					+ gapRows + '</details>';
			} else {
				html += gapRows;
			}
		}

		// 人名清单收进折叠：默认看到「谁还没交」在哪个部门，
		// 需要具体人名时再展开，避免 50 个名字把板块撑成一面墙
		if (pending.length) {
			html += '<details class="mrf-pendingfold"><summary>查看未提交的人名（' + pending.length + '）</summary>';
			html += '<div class="mrf-chips">';
			pending.slice(0, 24).forEach(function (m) {
				html += '<span class="mrf-chip">' + esc(m.name) + '</span>';
			});
			if (pending.length > 24) {
				html += '<span class="mrf-chip">+' + (pending.length - 24) + '</span>';
			}
			html += '</div></details>';
		}
		html += '</div></section>';
		return html;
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
		var myL2 = Object.keys(AREA_L2);
		if (SEES_ALL) {
			rows = depts.filter(function (d) {
				return d.level === 2 && d.id !== '';
			});
		} else if (myL2.length) {
			// 区域总监（含兼岗）：所辖各省的三级部门
			rows = depts.filter(function (d) {
				return d.level === 3 && !!AREA_L2[d.parent];
			});
			title = '部门看板';
			badge = myL2.map(dept2Name).filter(Boolean).join('、') || ORG_ROOT;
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
		// 1.33.7：固定列「部门｜在管｜推进｜储备」，列头一次，数字右对齐等宽；无值写「—」
		var showWeek = rows.some(function (d) {
			return !!d.weekInvest || !!d.prevInvest;
		});
		var cols = [
			['在管', 'activeAmount', 'activeCount'],
			['推进', 'pipelineAmount', 'pipelineCount'],
			['储备', 'reserveAmount', 'reserveCount']
		];
		html += '<div class="mrf-panel-body"><div class="mrf-dtab' + (showWeek ? ' has-week' : '') + '" role="table" aria-label="' + esc(title) + '">';
		html += '<div class="mrf-dtab-head" role="row"><span role="columnheader">部门</span>';
		cols.forEach(function (c) {
			html += '<span role="columnheader">' + c[0] + '</span>';
		});
		if (showWeek) {
			html += '<span role="columnheader">本周投放</span>';
		}
		html += '</div>';
		rows.forEach(function (d) {
			var href = url('/projects') + '?dept=' + encodeURIComponent(d.id);
			// 人数只在组织页展示（1.32.4）：这里按主岗每人一次，组织页按岗位位置，两处数字对不上
			html += '<a class="mrf-dtab-row" role="row" href="' + href + '">'
				+ '<span class="mrf-dtab-name" role="cell">' + esc(d.name) + '</span>';
			cols.forEach(function (c) {
				var a = d[c[1]] || 0;
				var n = d[c[2]] || 0;
				html += '<span class="mrf-dtab-num" role="cell">';
				if (a || n) {
					html += '<b>' + amt(a) + ' 万</b><i> · </i><em>' + n + ' 个</em>';
				} else {
					html += '<b class="is-empty">—</b>';
				}
				// 手机上数字下面的小标签（桌面隐藏，列头已说明）
				html += '<small>' + c[0] + (a || n ? ' · ' + n + ' 个' : '') + '</small></span>';
			});
			if (showWeek) {
				// 只有真有过投放数据才显示环比，避免「上周 0、本周 0」也冒出一个「持平」
				var cmp = (d.weekInvest || d.prevInvest)
					? delta(d.weekInvest || 0, d.prevInvest || 0, ' 万元')
					: '';
				html += '<span class="mrf-dtab-num" role="cell">'
					+ (d.weekInvest ? '<b>' + amt(d.weekInvest) + ' 万</b>' : '<b class="is-empty">—</b>')
					+ (cmp ? '<span class="mrf-dtab-cmp">' + cmp + '</span>' : '')
					+ '<small>本周投放</small></span>';
			}
			html += '</a>';
		});
		html += '</div>';

		var un = depts.filter(function (d) {
			return !d.id;
		})[0];
		if (SEES_ALL && un && un.projectCount) {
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
			rows += '<div class="mrf-dist-row is-unit"><span>' + esc(roleName(id) || id) + '</span>'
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
		// 1.33.7：每行加一条 NC 原生进度条外观的条，长度 = 金额 / 各阶段最大金额
		var maxAmt = 0;
		Object.keys(by).forEach(function (k) {
			maxAmt = Math.max(maxAmt, by[k].count ? (by[k].amount || 0) : 0);
		});
		html += '<div class="mrf-panel-body"><div class="mrf-dist has-bar">';
		STAGES.forEach(function (s) {
			var item = by[s.key];
			if (!item || !item.count) {
				return;
			}
			var pct = maxAmt > 0 ? Math.round((item.amount || 0) / maxAmt * 1000) / 10 : 0;
			html += '<div class="mrf-dist-row is-stage-' + s.key + '"><span>' + s.label + '</span>'
				+ '<b>' + item.count + '</b>'
				+ '<em>' + num(item.amount) + ' 万</em>'
				+ '<span class="mrf-dist-bar" role="presentation"><i style="width:' + pct + '%"></i></span></div>';
		});
		html += '</div></div></section>';
		return html;
	}

	function projectList(projects) {
		// 表头：照原生 .files-list__thead —— sticky 固定在滚动区顶部，
		// 列宽跟 .mrf-prow 的 grid 完全一致
		var html = '<div class="mrf-pthead" aria-hidden="true">'
			+ '<span>名称</span><span>类型</span><span>部门</span>'
			+ '<span>金额</span><span>阶段</span><span>负责人</span>'
			+ '</div>';
		html += '<ul class="mrf-projlist">';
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
		api('/api/v1/projects/deleted').then(function (data) {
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
					api('/api/v1/project/' + btn.dataset.restore + '/restore', 'POST').then(function () {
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
		api('/api/v1/dashboard').then(function (data) {
			if (!MUST_REPORT) {
				renderTeamReports(data);
				return;
			}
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
			html += '<div><h2><span class="mrf-form-week">' + esc(week.label) + '</span>'
				+ (MULTI && ME.areaLabel
					? '<span class="mrf-deptchip" title="' + esc(ME.label || '') + '">' + esc(ME.areaLabel) + '</span>'
					: (MY_DEPT_LABEL && MY_DEPT_LABEL !== '未分配'
						? '<span class="mrf-deptchip" title="' + esc(myDeptPath()) + '">' + esc(MY_DEPT_LABEL) + '</span>'
						: ''))
				+ (ME.name ? '<span class="mrf-deptchip is-role" title="' + esc(ME.hint || '') + '">' + esc(roleNames()) + '</span>' : '')
				+ '</h2>'
+ '<p>按 3 步填写，最后预览确认；步骤条可点、可前后跳。周五 17:00 截止，提交后仍可改。</p></div></div>';

			html += reportStepsHtml();
			html += '<div class="mrf-autosave" id="mrf-autosave" role="status" aria-live="polite"></div>';

			// ① 本周拜访
			html += '<div class="mrf-step-panel" data-step-panel="1" tabindex="-1" aria-label="第 1 步：本周拜访">';
			html += block('01', '本周拜访', '走访了谁、谈到什么程度', false,
				'<div class="mrf-metrics is-2">'
				+ metric('visitCount', '拜访家数', report.visitCount, '家', 1)
				+ '</div>'
				+ rowsField('visitText', '拜访明细', report.visitText));
			html += '</div>';

			// ② 项目进度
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
			html += '<div class="mrf-step-panel" data-step-panel="2" tabindex="-1" aria-label="第 2 步：项目进度" hidden>';
			html += block('02', '项目进度', '已落地的合同、投放与其他推进', false, leaseBody);
			html += '</div>';

			// ③ 下周计划（含下周起租）
			var planBody = rowsField('planText', '计划事项', report.planText);
			var nextActs = nextWeekActions(data.projects || [], data.week);
			if (nextActs.length) {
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
			var nextLeaseBody = '<div class="mrf-subblk">'
				+ '<h4>下周起租</h4>'
				+ '<p class="mrf-subblk-note">预计下周落地的合同</p>'
				+ '<div class="mrf-metrics is-2">'
				+ metric('nextLeaseCount', '预计笔数', report.nextLeaseCount, '笔', 1)
				+ metric('nextLeaseAmount', '预计金额', report.nextLeaseAmount, '万元', 10)
				+ '</div>'
				+ rowsField('nextLeaseText', '预计起租明细', report.nextLeaseText)
				+ '</div>';
			html += '<div class="mrf-step-panel" data-step-panel="3" tabindex="-1" aria-label="第 3 步：下周计划" hidden>';
			html += block('03', '下周计划', '拟上会、拟签约、拟投放', false, planBody + nextLeaseBody);

			// 补充：风险与协作（弱化，不占板块编号）
			html += block('', '补充：风险与协作', '选填', true,
				'<div class="mrf-two">'
				+ field('riskText', '风险与逾期', report.riskText, '客户、金额、逾期天数、处置进展', 'short')
				+ field('needText', '需协调支持', report.needText, '风控、法务、资金、审批', 'short')
				+ '</div>');
			html += '</div>';

			// 预览
			html += '<div class="mrf-step-panel is-preview" data-step-panel="4" tabindex="-1" aria-label="预览并提交" hidden>';
			html += '<div id="mrf-report-preview"></div>';
			html += '</div>';

			html += '<div class="mrf-form-foot mrf-wizard-foot" id="mrf-wizard-foot">';
			html += '<span class="mrf-save-hint" id="mrf-save-hint"></span>';
			html += '<div class="mrf-foot-actions">';
			html += '<button type="button" class="mrf-btn ghost" data-step-prev hidden>上一步</button>';
			html += '<button type="button" class="mrf-btn" data-step-next>下一步</button>';
			html += '<button type="submit" class="mrf-btn ghost" data-submit="0" hidden>保存草稿</button>';
			html += '<button type="submit" class="mrf-btn" data-submit="1" hidden>提交汇报</button>';
			html += '</div></div>';

			html += '</form></section>';

			html += '<aside class="mrf-side">';
			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>历史汇报</h2></div>';
			html += '<div class="mrf-panel-body"><div id="mrf-history" class="mrf-hist">'
				+ '<span class="mrf-muted">加载中…</span></div></div></section>';

			if (CAN.team) {
				html += '<section class="mrf-panel">';
				html += '<div class="mrf-panel-head"><h2>团队提交</h2><span class="mrf-count">' + esc(scopeTag()) + '</span></div>';
				html += '<div class="mrf-panel-body"><div id="mrf-team"><span class="mrf-muted">加载中…</span></div></div></section>';
			} else {
				// 岗位与部门已在表单标题的标签上（手机上侧栏岗位块隐藏，那里是唯一位置），这里只留可见范围与填写要点（1.32.4）
				html += '<section class="mrf-panel">';
				html += '<div class="mrf-panel-head"><h2>填写说明</h2></div>';
				html += '<div class="mrf-panel-body">'
					+ (ME.hint ? '<p class="mrf-hint">' + esc(ME.hint) + '</p>' : '')
					+ '<p class="mrf-hint">'
					+ '· 业绩数字填本周实际发生额，没有就填 0<br>'
					+ '· 项目推进按客户写，写清阶段变化<br>'
					+ '· 逾期与风险事项务必写金额和天数</p></div></section>';
			}

			html += '</aside></div>';

			// 周次只写在表单标题上（1.32.4），工具栏不重复
			setToolbar('每周汇报', '');
			view.innerHTML = html;
			bindRows();
			bindReportForm(week.key, data.myLock, report, week);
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

	/**
	 * 不需要写周报的岗位（总经理、总监、渠道、运营、系统管理员…）的「每周汇报」页：
	 * 不出填写表单，只看团队提交；自己以前交过的周报只读列在旁边。
	 */
	function renderTeamReports(data) {
		var week = data.week;
		var html = '<div class="mrf-cols">';
		html += '<div class="mrf-teamrep">';
		// 范围由「团队提交」面板角标给出，岗位在侧栏，这里一句话说明为什么没有填写表单（1.32.4）
		html += '<div class="mrf-notice">只有客户经理、业务主管需要每周汇报，你的岗位'
			+ (CAN.team ? '只看团队提交' : '不需要填写') + '。</div>';
		if (CAN.team) {
			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>团队提交</h2><span class="mrf-count">' + esc(scopeTag()) + '</span></div>';
			html += '<div class="mrf-panel-body"><div id="mrf-team"><span class="mrf-muted">加载中…</span></div></div></section>';
		}
		html += '</div>';
		html += '<aside class="mrf-side">';
		html += '<section class="mrf-panel" id="mrf-history-panel" hidden>';
		html += '<div class="mrf-panel-head"><h2>我以前的周报</h2>'
			+ '<span class="mrf-recycle-toggle"><label><input type="checkbox" id="mrf-show-deleted"> 回收站</label></span>'
			+ '</div>';
		html += '<div class="mrf-panel-body"><div id="mrf-history-ro" class="mrf-hist"></div>'
			+ '<div id="mrf-history-view"></div>'
			+ '<div id="mrf-history-deleted" class="mrf-hist" hidden></div></div></section>';
		html += '</aside></div>';

		// 周次以「团队提交」面板里的周次下拉为准，工具栏不重复（1.32.4）
		setToolbar(CAN.team ? '团队周报' : '每周汇报', CAN.team ? '' : (week ? week.label : ''));
		view.innerHTML = html;
		if (CAN.team) {
			loadTeam();
		}
		loadHistoryReadonly();
		bindHistoryRecycle();
	}

	/* 周报历史分页：每页 20 条 */
	var HIST = {
		main: { page: 1, size: 20, total: 0 },
		ro: { page: 1, size: 20, total: 0 }
	};

	/**
	 * 历史列表的翻页条。
	 * @param {string} kind main | ro
	 */
	function histPager(kind) {
		var st = HIST[kind];
		var pages = Math.max(1, Math.ceil((st.total || 0) / st.size));
		if (pages <= 1) {
			return '';
		}
		return '<div class="mrf-histpager">'
			+ '<button type="button" class="mrf-btn ghost sm" data-hist-page="' + (st.page - 1) + '"'
			+ (st.page <= 1 ? ' disabled' : '') + '>上一页</button>'
			+ '<span>第 ' + st.page + ' / ' + pages + ' 页 · 共 ' + st.total + ' 份</span>'
			+ '<button type="button" class="mrf-btn ghost sm" data-hist-page="' + (st.page + 1) + '"'
			+ (st.page >= pages ? ' disabled' : '') + '>下一页</button>'
			+ '</div>';
	}

	/**
	 * 绑定翻页按钮：换页后重新加载。
	 * @param {string} kind main | ro
	 * @param {Function} reload
	 */
	function bindHistPager(box, kind, reload) {
		if (!box) {
			return;
		}
		box.querySelectorAll('[data-hist-page]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var next = parseInt(btn.dataset.histPage, 10) || 1;
				if (next < 1 || next === HIST[kind].page) {
					return;
				}
				HIST[kind].page = next;
				reload();
			});
		});
	}

	/** 只读的历史周报（不需要写周报的人以前交过的，照常能看） */
	function loadHistoryReadonly() {
		var showDeleted = document.getElementById('mrf-show-deleted')?.checked;
		var st = HIST.ro;
		var url = (showDeleted ? '/api/v1/report/deleted' : '/api/v1/reports')
			+ '?limit=' + st.size + '&offset=' + (st.page - 1) * st.size;
		api(url).then(function (data) {
			var list = (data && data.reports) || [];
			st.total = (data && data.total) || 0;
			var panel = document.getElementById('mrf-history-panel');
			var box = document.getElementById(showDeleted ? 'mrf-history-deleted' : 'mrf-history-ro');
			var otherBox = document.getElementById(showDeleted ? 'mrf-history-ro' : 'mrf-history-deleted');
			var viewBox = document.getElementById('mrf-history-view');
			if (!panel) {
				return;
			}
			if (otherBox) {
				otherBox.hidden = true;
			}
			if (!list.length || !box) {
				if (box) {
					box.innerHTML = '<span class="mrf-muted">' + (showDeleted ? '回收站是空的' : '还没有历史记录') + '</span>';
				}
				if (viewBox) {
					viewBox.innerHTML = '';
				}
				return;
			}
			panel.hidden = false;
			box.hidden = false;
			box.innerHTML = list.map(function (r) {
				var amount = r.investAmount ? num(r.investAmount) + ' 万' : '—';
				var deletedInfo = showDeleted ? (' <span class="mrf-pill wait">已删除 ' + timeAgo(r.deletedAt || 0) + '</span>') : '';
				return '<button type="button" class="mrf-hist-item" data-week="' + esc(r.weekKey) + '" data-id="' + esc(r.id) + '">'
					+ '<span class="wk">' + esc(r.label) + deletedInfo + '</span>'
					+ '<span class="dt">' + amount + '</span></button>';
			}).join('') + histPager('ro');
			bindHistPager(box, 'ro', loadHistoryReadonly);
			if (viewBox) {
				viewBox.innerHTML = '';
			}
			box.querySelectorAll('[data-week]').forEach(function (el) {
				el.addEventListener('click', function () {
					var r = list.filter(function (x) {
						return x.weekKey === el.dataset.week;
					})[0];
					if (!r) {
						return;
					}
					if (showDeleted) {
						// 回收站模式：显示详情并提供恢复按钮
						var out = viewBox;
						if (!out) {
							return;
						}
						var parts = [
							['本周拜访', r.visitText], ['起租明细', r.leaseText], ['其他推进', r.doneText],
							['下周计划', r.planText], ['预计起租', r.nextLeaseText],
							['风险与逾期', r.riskText], ['需协调支持', r.needText]
						];
						var body = '<h3>' + esc(r.label) + '</h3>'
							+ '<p class="mrf-hint">投放 ' + num(r.investAmount || 0)
							+ ' 万元 · 起租 ' + num(r.leaseCount || 0) + ' 笔</p>'
							+ '<p class="mrf-hint wait">删除于 ' + new Date((r.deletedAt || 0) * 1000).toLocaleString() + '</p>';
						parts.forEach(function (p) {
							if (p[1]) {
								body += '<p><b>' + p[0] + '</b><br>' + esc(p[1]).replace(/\n/g, '<br>') + '</p>';
							}
						});
						body += '<div class="mrf-recycle-actions">'
							+ '<button type="button" class="mrf-btn" data-restore="' + esc(r.id) + '">恢复</button>'
							+ '</div>';
						out.innerHTML = body;
						out.querySelector('[data-restore]').addEventListener('click', function () {
							api('/api/v1/report/restore', 'POST', { id: r.id }).then(function () {
								toast('已恢复');
								loadHistoryReadonly();
							}).catch(function (err) {
								toast('恢复失败：' + err.message, true);
							});
						});
					} else {
						// 正常模式：回填表单
						var form = document.getElementById('mrf-report-form');
						if (!form) {
							return;
						}
						fillRows('doneText', r.doneText || '');
						fillRows('planText', r.planText || '');
						fillRows('visitText', r.visitText || '');
						fillRows('leaseText', r.leaseText || '');
						fillRows('nextLeaseText', r.nextLeaseText || '');
						form.riskText.value = r.riskText || '';
						form.needText.value = r.needText || '';
						form.investAmount.value = r.investAmount || 0;
						form.leaseCount.value = r.leaseCount || 0;
						form.approveCount.value = r.approveCount || 0;
						form.visitCount.value = r.visitCount || 0;
						form.nextLeaseCount.value = r.nextLeaseCount || 0;
						form.nextLeaseAmount.value = r.nextLeaseAmount || 0;
						form.dispatchEvent(new Event('mrf:changed', { bubbles: true }));
						form.scrollIntoView({ behavior: 'smooth', block: 'center' });
						toast('已回填 ' + r.label + ' 的内容，修改后请重新保存');
					}
				});
			});
		}).catch(function () {
			// 历史只是附带信息，读不到就不显示
		});
	}

	/** 绑定回收站切换 */
	function bindHistoryRecycle() {
		var toggle = document.getElementById('mrf-show-deleted');
		if (!toggle) {
			return;
		}
		toggle.addEventListener('change', function () {
			HIST.ro.page = 1;
			loadHistoryReadonly();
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
			+ cols.map(function (c) {
				// 列定义可以是对象（{label, type}），直接 esc 会显示 [object Object]
				return '<span>' + esc(typeof c === 'string' ? c : (c.label || '')) + '</span>';
			}).join('')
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
				stat.textContent = '明细 ' + st.n + ' 笔 · 合计 ' + numUnit(st.sum, ' 万');
			} else if (name === 'nextLeaseText') {
				stat.textContent = '预计 ' + st.n + ' 笔 · 合计 ' + numUnit(st.sum, ' 万');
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

	/** 三步 + 预览的顶部步骤条；最后一项不是编号步骤 */
	function reportStepsHtml() {
		var steps = [
			{ no: '01', label: '本周拜访' },
			{ no: '02', label: '项目进度' },
			{ no: '03', label: '下周计划' }
		];
		var html = '<nav class="mrf-steps" id="mrf-report-steps" aria-label="周报填报步骤">';
		steps.forEach(function (s, i) {
			html += '<button type="button" class="mrf-step' + (i === 0 ? ' is-active' : '') + '"'
				+ ' data-step-go="' + (i + 1) + '"' + (i === 0 ? ' aria-current="step"' : '') + '>'
				+ '<span class="mrf-step-no">' + s.no + '</span>'
				+ '<span class="mrf-step-name">' + s.label + '</span></button>';
		});
		html += '<button type="button" class="mrf-step is-preview" data-step-go="4">'
			+ '<span class="mrf-step-name">预览</span></button>';
		html += '</nav>';
		return html;
	}

	function projectNameById(id) {
		if (!id) {
			return '';
		}
		for (var i = 0; i < LINK_PROJECTS.length; i++) {
			if (String(LINK_PROJECTS[i].id) === String(id)) {
				return LINK_PROJECTS[i].name || '';
			}
		}
		return '';
	}

	/** 预览里的明细表：只读，手机上按卡片展开 */
	function previewRowsHtml(name, text) {
		var rows = splitRows(text || '');
		if (!rows.length) {
			return '<p class="mrf-preview-empty">未填写</p>';
		}
		var cols = ROW_COLS[name] || ['内容'];
		var html = '<table class="mrf-preview-table"><thead><tr>';
		cols.forEach(function (c) {
			var spec = typeof c === 'string' ? { label: c, type: 'text' } : c;
			html += '<th>' + esc(spec.label) + '</th>';
		});
		html += '</tr></thead><tbody>';
		rows.forEach(function (cells) {
			html += '<tr>';
			cols.forEach(function (c, i) {
				var spec = typeof c === 'string' ? { label: c, type: 'text' } : c;
				var value = (cells && cells[i]) || '';
				var textValue = '—';
				if (value) {
					textValue = spec.type === 'project'
						? esc(projectNameById(value) || '—')
						: esc(value);
				}
				html += '<td data-label="' + esc(spec.label) + '">' + textValue + '</td>';
			});
			html += '</tr>';
		});
		return html + '</tbody></table>';
	}

	function previewMetricHtml(label, value) {
		return '<div class="mrf-preview-metric"><span>' + esc(label) + '</span><b>' + value + '</b></div>';
	}

	function previewTextHtml(label, value) {
		return '<div class="mrf-preview-text"><span>' + esc(label) + '</span><p>'
			+ esc(value).replace(/\n/g, '<br>') + '</p></div>';
	}

	function previewBlockHtml(step, no, title, body, lock) {
		var action = lock && lock.locked
			? '<span class="mrf-preview-readonly">只读</span>'
			: '<button type="button" class="mrf-btn ghost sm" data-step-edit="' + step + '">修改</button>';
		return '<section class="mrf-preview-block">'
			+ '<div class="mrf-preview-head"><span class="mrf-blk-no">' + no + '</span>'
			+ '<h3>' + esc(title) + '</h3>' + action + '</div>'
			+ body + '</section>';
	}

	/** 预览页：只读展示三步内容，数据直接读当前表单，未保存的修改也能看到 */
	function reportPreviewHtml(form, week, lock) {
		var rows = collectRows(form);
		var status = (lock && lock.status) || '';
		var pill = 'mute';
		if (status === 'submitted' || status === 'closed') {
			pill = 'ok';
		} else if (status === 'returned') {
			pill = 'wait';
		} else if (status === 'draft') {
			pill = 'info';
		}
		var label = (lock && lock.label) || (status === 'submitted' ? '已提交' : '预览');
		var hint = (lock && lock.hint) || '请确认以下内容，确认无误后提交。';
		var visitCount = parseInt(form.visitCount.value, 10) || 0;
		var investAmount = parseInt(form.investAmount.value, 10) || 0;
		var leaseCount = parseInt(form.leaseCount.value, 10) || 0;
		var approveCount = parseInt(form.approveCount.value, 10) || 0;
		var nextLeaseCount = parseInt(form.nextLeaseCount.value, 10) || 0;
		var nextLeaseAmount = parseInt(form.nextLeaseAmount.value, 10) || 0;

		var html = '<div class="mrf-preview-status">'
			+ '<span class="mrf-pill ' + pill + '">' + esc(label) + '</span>'
			+ '<p>' + esc(hint) + '</p>'
			+ '<span class="mrf-preview-week">' + esc(week && week.label ? week.label : '') + '</span></div>';

		html += previewBlockHtml(1, '01', '本周拜访',
			'<div class="mrf-preview-metrics is-2">'
			+ previewMetricHtml('拜访家数', numUnit(visitCount, ' 家'))
			+ '</div>'
			+ '<h4 class="mrf-preview-sub">拜访明细</h4>'
			+ previewRowsHtml('visitText', rows.visitText),
			lock);

		html += previewBlockHtml(2, '02', '项目进度',
			'<div class="mrf-preview-metrics">'
			+ previewMetricHtml('投放金额', numUnit(investAmount, ' 万元'))
			+ previewMetricHtml('起租笔数', numUnit(leaseCount, ' 笔'))
			+ previewMetricHtml('批复 / 上会', numUnit(approveCount, ' 笔'))
			+ '</div>'
			+ '<h4 class="mrf-preview-sub">起租明细</h4>'
			+ previewRowsHtml('leaseText', rows.leaseText)
			+ '<h4 class="mrf-preview-sub">其他推进</h4>'
			+ previewRowsHtml('doneText', rows.doneText),
			lock);

		var plan = '<h4 class="mrf-preview-sub">计划事项</h4>'
			+ previewRowsHtml('planText', rows.planText)
			+ '<h4 class="mrf-preview-sub">下周起租</h4>'
			+ '<div class="mrf-preview-metrics is-2">'
			+ previewMetricHtml('预计笔数', numUnit(nextLeaseCount, ' 笔'))
			+ previewMetricHtml('预计金额', numUnit(nextLeaseAmount, ' 万元'))
			+ '</div>'
			+ previewRowsHtml('nextLeaseText', rows.nextLeaseText);
		var risk = form.riskText ? form.riskText.value : '';
		var need = form.needText ? form.needText.value : '';
		if (risk || need) {
			plan += '<h4 class="mrf-preview-sub">补充：风险与协作</h4>';
			if (risk) {
				plan += previewTextHtml('风险与逾期', risk);
			}
			if (need) {
				plan += previewTextHtml('需协调支持', need);
			}
		}
		html += previewBlockHtml(3, '03', '下周计划', plan, lock);

		return html;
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

	/** 进页面时停在哪一步：已提交 / 已封存 / 已截止 → 预览；已退回 → 回第一步改 */
	function reportInitialStep(lock, report) {
		lock = lock || {};
		if (lock.status === 'returned') {
			return 1;
		}
		if (lock.status === 'submitted' || lock.status === 'closed' || lock.status === 'locked') {
			return 4;
		}
		if (lock.locked || lock.submitted) {
			return 4;
		}
		if (report && report.submittedAt && lock.status !== 'returned') {
			return 4;
		}
		return 1;
	}

	function bindReportForm(weekKey, lock, report, week) {
		var form = document.getElementById('mrf-report-form');
		if (!form) {
			return;
		}
		lock = lock || {};
		report = report || {};
		var state = { step: 1, lock: lock };
		var hint = document.getElementById('mrf-save-hint');
		var saveBtn = form.querySelector('button[data-submit="0"]');
		var submitBtn = form.querySelector('button[data-submit="1"]');
		var prevBtn = form.querySelector('[data-step-prev]');
		var nextBtn = form.querySelector('[data-step-next]');
		var autoBox = document.getElementById('mrf-autosave');
		var autoTimer = 0;
		var autoSaving = false;
		var autoDirty = false;
		var autoErrorShown = false;
		var manualQueue = null;
		var AUTOSAVE_DELAY = 1800;

		function applyLock() {
			if (!state.lock.locked) {
				return;
			}
			var holder = document.getElementById('mrf-report-locked');
			if (holder) {
				holder.innerHTML = '<div class="mrf-notice is-lock"><b>' + esc(state.lock.label || '已锁定')
					+ (state.lock.closed ? '<small class="mrf-closed">' + esc(state.lock.closedLabel || '已截止') + '</small>' : '')
					+ '</b><span>' + esc(state.lock.hint || '') + '</span></div>';
			}
			form.querySelectorAll('input, select, textarea').forEach(function (el) {
				el.disabled = true;
			});
			form.querySelectorAll('button').forEach(function (btn) {
				// 步骤条和上一页/下一页仍然可用，锁定只读也能翻看
				if (btn.matches('[data-step-go], [data-step-prev], [data-step-next]')) {
					return;
				}
				btn.disabled = true;
			});
		}

		function refreshPreview() {
			var box = document.getElementById('mrf-report-preview');
			if (box) {
				box.innerHTML = reportPreviewHtml(form, week, state.lock);
			}
		}

		function scrollToForm() {
			var scroller = document.querySelector('.mrf-scroller');
			if (!scroller) {
				form.scrollIntoView({ block: 'start' });
				return;
			}
			var offset = form.getBoundingClientRect().top - scroller.getBoundingClientRect().top;
			var top = Math.max(0, scroller.scrollTop + offset - 8);
			if (typeof scroller.scrollTo === 'function') {
				scroller.scrollTo({ top: top, behavior: REDUCE ? 'auto' : 'smooth' });
			} else {
				scroller.scrollTop = top;
			}
		}

		function setStep(step, opts) {
			opts = opts || {};
			step = Math.max(1, Math.min(4, parseInt(step, 10) || 1));
			state.step = step;

			form.querySelectorAll('[data-step-panel]').forEach(function (panel) {
				panel.hidden = String(panel.dataset.stepPanel) !== String(step);
			});
			form.querySelectorAll('[data-step-go]').forEach(function (btn) {
				var on = String(btn.dataset.stepGo) === String(step);
				btn.classList.toggle('is-active', on);
				if (on) {
					btn.setAttribute('aria-current', 'step');
				} else {
					btn.removeAttribute('aria-current');
				}
			});

			if (prevBtn) {
				prevBtn.hidden = step === 1;
			}
			if (nextBtn) {
				nextBtn.hidden = step === 4;
				nextBtn.textContent = step === 3 ? '预览' : '下一步';
			}

			var onPreview = step === 4 && !state.lock.locked;
			if (saveBtn) {
				saveBtn.hidden = !onPreview;
				saveBtn.disabled = !onPreview;
			}
			if (submitBtn) {
				submitBtn.hidden = !onPreview;
				submitBtn.disabled = !onPreview;
			}
			if (step === 4) {
				refreshPreview();
			}

			if (hint && !opts.keepHint) {
				if (step === 4 && state.lock.locked) {
					hint.textContent = '只读预览 · 该周已锁定';
				} else if (step === 4) {
					hint.textContent = '请确认内容后提交';
				} else if (state.lock.locked) {
					hint.textContent = '第 ' + step + ' / 3 步 · 只读';
				} else {
					hint.textContent = '第 ' + step + ' / 3 步 · 内容将在预览页一次性提交';
				}
			}

			if (opts.focus !== false) {
				var panel = form.querySelector('[data-step-panel="' + step + '"]');
				if (panel && typeof panel.focus === 'function') {
					panel.focus({ preventScroll: true });
				}
			}
			if (opts.scroll !== false) {
				scrollToForm();
			}
		}

		function stamp() {
			return new Date().toLocaleTimeString();
		}

		function timeAgo(ts) {
			if (!ts) {
				return '未知时间';
			}
			var diff = Math.floor(Date.now() / 1000 - ts);
			if (diff < 60) {
				return diff + ' 秒前';
			}
			if (diff < 3600) {
				return Math.floor(diff / 60) + ' 分钟前';
			}
			if (diff < 86400) {
				return Math.floor(diff / 3600) + ' 小时前';
			}
			if (diff < 604800) {
				return Math.floor(diff / 86400) + ' 天前';
			}
			return new Date(ts * 1000).toLocaleDateString();
		}

		function setAuto(text, cls) {
			if (!autoBox) {
				return;
			}
			var body = text || '';
			var next = 'mrf-autosave' + (cls ? ' ' + cls : '');
			if (autoBox.textContent === body && autoBox.className === next) {
				return;
			}
			autoBox.textContent = body;
			autoBox.className = next;
		}

		function autosaveAllowed() {
			if (state.lock.locked) {
				return false;
			}
			// 没有记录 + 已过截止时间：不自动造一份会被作废的草稿；仍可手动保存 / 补交
			if (state.lock.status === 'missing' && state.lock.deadline
				&& Date.now() / 1000 > state.lock.deadline) {
				return false;
			}
			return true;
		}

		function autoBase() {
			if (!autoBox) {
				return;
			}
			if (state.lock.locked) {
				setAuto('', '');
			} else if (!autosaveAllowed()) {
				setAuto('已过截止时间，自动保存已停止', 'is-error');
			} else if (state.lock.submitted) {
				setAuto('修改会自动保存', 'is-on');
			} else {
				setAuto('草稿自动保存已开启', 'is-on');
			}
		}

		function clearAutoTimer() {
			if (autoTimer) {
				window.clearTimeout(autoTimer);
				autoTimer = 0;
			}
		}

		function payloadFor(isSubmit) {
			var rows = collectRows(form);
			return {
				weekKey: weekKey,
				doneText: rows.doneText || '',
				planText: rows.planText || '',
				riskText: form.riskText.value,
				needText: form.needText.value,
				investAmount: parseInt(form.investAmount.value, 10) || 0,
				leaseCount: parseInt(form.leaseCount.value, 10) || 0,
				approveCount: parseInt(form.approveCount.value, 10) || 0,
				visitCount: parseInt(form.visitCount.value, 10) || 0,
				visitText: rows.visitText || '',
				leaseText: rows.leaseText || '',
				nextLeaseCount: parseInt(form.nextLeaseCount.value, 10) || 0,
				nextLeaseAmount: parseInt(form.nextLeaseAmount.value, 10) || 0,
				nextLeaseText: rows.nextLeaseText || '',
				submit: isSubmit,
				expectedAt: parseInt(form.dataset.updatedAt || '0', 10) || 0
			};
		}

		/** 手动保存 / 提交；自动保存在飞时先排队，避免两个请求互相覆盖 */
		function runManual(isSubmit, btn) {
			clearAutoTimer();
			autoDirty = false;
			autoErrorShown = false;
			manualQueue = null;
			if (btn) {
				btn.disabled = true;
				btn.textContent = isSubmit ? '提交中…' : '保存中…';
			}
			var other = form.querySelector('button[data-submit="' + (isSubmit ? '0' : '1') + '"]');
			if (other) {
				other.disabled = true;
			}
			api('/api/v1/report', 'POST', payloadFor(isSubmit)).then(function (res) {
				var time = stamp();
				toast(isSubmit ? '已提交' : '已保存');
				if (btn) {
					btn.disabled = false;
					btn.textContent = isSubmit ? '提交汇报' : '保存草稿';
				}
				if (other) {
					other.disabled = false;
				}
				// 更新乐观锁版本号
				if (res && res.updatedAt) {
					form.dataset.updatedAt = res.updatedAt;
				}
				if (res && res.lock) {
					state.lock = res.lock;
				}
				if (state.lock.locked) {
					applyLock();
					setStep(state.step, { focus: false, scroll: false });
					setAuto('该周已锁定，自动保存已停止', 'is-error');
					return;
				}
				if (isSubmit) {
					applyLock();
					setStep(4, { keepHint: true, focus: false, scroll: false });
					if (hint) {
						hint.textContent = '已提交 · ' + time;
					}
					autoBase();
				} else {
					if (state.step === 4) {
						refreshPreview();
					}
					if (hint) {
						hint.textContent = '已保存 · ' + time;
					}
					autoBase();
					if (autosaveAllowed()) {
						setAuto('已保存 · ' + time, 'is-saved');
					}
				}
			}).catch(function (err) {
				var msg = String(err.message || '');
				// 乐观锁冲突 409
				if (msg.indexOf('conflict') >= 0 || msg.indexOf('已被他人修改') >= 0) {
					if (btn) {
						btn.disabled = false;
						btn.textContent = isSubmit ? '提交汇报' : '保存草稿';
					}
					if (other) {
						other.disabled = false;
					}
					if (confirm('该汇报已被他人修改（' + time + '）。\n点击「确定」重新载入最新内容（丢弃本页改动），\n点击「取消」保留本页改动，稍后再试。')) {
						location.reload();
					}
					if (hint) {
						hint.textContent = '版本冲突，请重新载入';
					}
					if (autosaveAllowed()) {
						setAuto('版本冲突，请重新载入', 'is-error');
					}
					return;
				}
				toast('保存失败：' + msg, true);
				if (btn) {
					btn.disabled = false;
					btn.textContent = isSubmit ? '提交汇报' : '保存草稿';
				}
				if (other) {
					other.disabled = false;
				}
				if (msg.indexOf('锁定') >= 0) {
					state.lock.locked = true;
					state.lock.status = 'locked';
					state.lock.label = state.lock.label || '已锁定';
					state.lock.hint = msg;
					applyLock();
					setStep(state.step, { focus: false, scroll: false });
					setAuto('该周已锁定，自动保存已停止', 'is-error');
					return;
				}
				if (hint) {
					hint.textContent = '保存失败，请重试';
				}
				if (autosaveAllowed()) {
					setAuto('保存失败，请重试', 'is-error');
				} else {
					autoBase();
				}
			});
		}

		function scheduleAuto() {
			if (!autosaveAllowed()) {
				autoBase();
				return;
			}
			autoDirty = true;
			if (autoSaving) {
				setAuto('有修改未保存，等待当前保存完成…', 'is-pending');
				return;
			}
			clearAutoTimer();
			setAuto('有未保存修改，稍后自动保存…', 'is-pending');
			autoTimer = window.setTimeout(runAuto, AUTOSAVE_DELAY);
		}

		function runAuto() {
			autoTimer = 0;
			if (!autosaveAllowed()) {
				autoBase();
				return;
			}
			if (autoSaving || !autoDirty) {
				return;
			}
			autoSaving = true;
			autoDirty = false;
			setAuto('正在自动保存…', 'is-saving');
			api('/api/v1/report', 'POST', payloadFor(false)).then(function (res) {
				autoSaving = false;
				// 更新乐观锁版本号
				if (res && res.updatedAt) {
					form.dataset.updatedAt = res.updatedAt;
				}
				if (res && res.lock) {
					state.lock = res.lock;
				}
				if (state.lock.locked) {
					manualQueue = null;
					applyLock();
					setStep(state.step, { focus: false, scroll: false });
					setAuto('该周已锁定，自动保存已停止', 'is-error');
					return;
				}
				if (state.step === 4) {
					refreshPreview();
				}
				if (manualQueue) {
					var queued = manualQueue;
					manualQueue = null;
					setAuto('自动保存完成，正在继续提交…', 'is-saving');
					runManual(queued.isSubmit, queued.btn);
					return;
				}
				if (autoDirty) {
					scheduleAuto();
					return;
				}
				autoErrorShown = false;
				setAuto('已自动保存 · ' + stamp(), 'is-saved');
			}).catch(function (err) {
				autoSaving = false;
				autoDirty = true;
				var msg = String(err.message || '');
				// 乐观锁冲突：自动保存时静默重试一次（用最新表单内容）
				if (msg.indexOf('conflict') >= 0 || msg.indexOf('已被他人修改') >= 0) {
					if (manualQueue) {
						// 有手动排队，让手动操作处理冲突
						var queued = manualQueue;
						manualQueue = null;
						runManual(queued.isSubmit, queued.btn);
					} else {
						// 纯自动保存冲突：重新载入页面（避免覆盖他人改动）
						toast('检测到并发修改，正在重新载入…', true);
						setTimeout(function () { location.reload(); }, 800);
					}
					return;
				}
				if (msg.indexOf('锁定') >= 0) {
					state.lock.locked = true;
					state.lock.status = 'locked';
					state.lock.label = state.lock.label || '已锁定';
					state.lock.hint = msg;
					manualQueue = null;
					applyLock();
					setStep(state.step, { focus: false, scroll: false });
					setAuto('该周已锁定，自动保存已停止', 'is-error');
					return;
				}
				if (manualQueue) {
					var queued = manualQueue;
					manualQueue = null;
					runManual(queued.isSubmit, queued.btn);
					return;
				}
				setAuto('自动保存失败，请手动保存', 'is-error');
				if (!autoErrorShown) {
					toast('自动保存失败：' + msg, true);
					autoErrorShown = true;
				}
			});
		}

		form.addEventListener('mrf:changed', function () {
			if (state.step === 4) {
				refreshPreview();
			}
			scheduleAuto();
		});
		form.addEventListener('input', scheduleAuto);
		form.addEventListener('change', scheduleAuto);
		form.addEventListener('paste', function (e) {
			// 多行粘贴由 bindRowPaste 直接写 value，不会触发 input
			if (e.target.closest && e.target.closest('.mrf-cell')) {
				scheduleAuto();
			}
		});

		form.addEventListener('click', function (e) {
			var go = e.target.closest('[data-step-go]');
			if (go) {
				setStep(parseInt(go.dataset.stepGo, 10), {});
				return;
			}
			var edit = e.target.closest('[data-step-edit]');
			if (edit) {
				setStep(parseInt(edit.dataset.stepEdit, 10), {});
				return;
			}
			var prev = e.target.closest('[data-step-prev]');
			if (prev) {
				setStep(state.step - 1, {});
				return;
			}
			var next = e.target.closest('[data-step-next]');
			if (next) {
				setStep(state.step + 1, {});
				return;
			}
			// 加行、删行、按行数回填、带入项目动作都不触发 input，单独安排自动保存
			if (e.target.closest('.mrf-rowadd, .mrf-row-del, .mrf-rowfill, [data-pull], [data-plan-pull], #mrf-pull-all, #mrf-plan-pull-all')) {
				scheduleAuto();
			}
		});

		applyLock();
		autoBase();

		if (!state.lock.locked) {
			form.addEventListener('submit', function (e) {
				e.preventDefault();
				// 前 3 步没有提交按钮；回车也不能偷偷提交
				if (state.step !== 4) {
					return;
				}
				var submitter = e.submitter;
				if (!submitter || !submitter.dataset
					|| (submitter.dataset.submit !== '0' && submitter.dataset.submit !== '1')) {
					return;
				}
				var isSubmit = submitter.dataset.submit === '1';
				var btn = submitter;
				if (manualQueue) {
					return;
				}
				if (autoSaving) {
					manualQueue = { isSubmit: isSubmit, btn: btn };
					form.querySelectorAll('button[data-submit]').forEach(function (b) {
						b.disabled = true;
					});
					btn.textContent = '等待自动保存…';
					setAuto('正在自动保存，随后继续…', 'is-saving');
					return;
				}
				runManual(isSubmit, btn);
			});
		}

		setStep(reportInitialStep(state.lock, report), { focus: false, scroll: false });
	}

	function loadHistory() {
		var box = document.getElementById('mrf-history');
		if (!box) {
			return;
		}
		var st = HIST.main;
		api('/api/v1/reports?limit=' + st.size + '&offset=' + (st.page - 1) * st.size).then(function (data) {
			st.total = data.total || 0;
			if (!data.reports.length) {
				box.innerHTML = '<span class="mrf-muted">还没有历史记录</span>';
				return;
			}
			box.innerHTML = data.reports.map(function (r) {
				var flag = r.weekKey === data.current ? ' <span class="mrf-pill info">本周</span>' : '';
				var amount = r.investAmount ? num(r.investAmount) + ' 万' : '—';
				return '<button type="button" class="mrf-hist-item" data-week="' + esc(r.weekKey) + '">'
					+ '<span class="wk">' + esc(r.label) + flag + '</span>'
					+ '<span class="dt">' + amount + '</span></button>';
			}).join('') + histPager('main');
			bindHistPager(box, 'main', loadHistory);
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
					form.dispatchEvent(new Event('mrf:changed', { bubbles: true }));
					form.scrollIntoView({ behavior: 'smooth', block: 'center' });
					toast('已回填 ' + target.label + ' 的内容，修改后请重新保存');
				});
			});
		}).catch(function () {
			box.innerHTML = '<span class="mrf-muted">加载失败</span>';
		});
	}

	/* 团队周报切周（1.32.3）：URL 参数 ?week=2026-W48，复用 /api/v1/team 的 weekKey；未来周后端 400，这里也不给选 */
	state.teamWeek = (function () {
		var w = new URLSearchParams(window.location.search).get('week') || '';
		return /^\d{4}-W\d{2}$/.test(w) ? w : '';
	})();

	function syncWeekUrl(key, isCurrent) {
		if (!window.history || !window.history.replaceState) {
			return;
		}
		var u = new URL(window.location.href);
		if (isCurrent || !key) {
			u.searchParams.delete('week');
		} else {
			u.searchParams.set('week', key);
		}
		window.history.replaceState(null, '', u.pathname + u.search + u.hash);
	}

	function weekNav(data) {
		var nav = data.nav || {};
		var cur = data.week ? data.week.key : '';
		var html = '<div class="mrf-weeknav" role="group" aria-label="切换周次">';
		html += '<button type="button" class="mrf-btn ghost sm" data-teamweek="' + esc(nav.prev || '') + '"'
			+ (nav.prev ? '' : ' disabled') + ' title="上一周">‹ 上一周</button>';
		html += '<select class="mrf-tb-select mrf-weeknav-sel" id="mrf-team-week" aria-label="选择周次">';
		(nav.weeks || []).forEach(function (w) {
			html += '<option value="' + esc(w.key) + '"' + (w.key === cur ? ' selected' : '') + '>'
				+ esc(w.label) + (w.key === nav.current ? '（本周）' : '') + '</option>';
		});
		html += '</select>';
		html += '<button type="button" class="mrf-btn ghost sm" data-teamweek="' + esc(nav.next || '') + '"'
			+ (nav.next ? '' : ' disabled') + ' title="' + (nav.next ? '下一周' : '已经是本周，不能看未来的周') + '">下一周 ›</button>';
		if (nav.current && !nav.isCurrent) {
			html += '<button type="button" class="mrf-btn ghost sm" data-teamweek="' + esc(nav.current) + '">回到本周</button>';
		}
		html += '</div>';
		return html;
	}

	function loadTeam(weekKey) {
		if (weekKey !== undefined) {
			state.teamWeek = weekKey;
		}
		var q = state.teamWeek ? '?weekKey=' + encodeURIComponent(state.teamWeek) : '';
		api('/api/v1/team' + q).then(function (data) {
			var box = document.getElementById('mrf-team');
			if (!box) {
				return;
			}
			var nav = data.nav || {};
			var isCur = nav.isCurrent !== false;
			syncWeekUrl(data.week ? data.week.key : '', isCur);
			var allRows = data.rows || [];
			// 应交名单只含需要写周报的人（r.due）；不需要写但这周交过的人单独列一行，不计入统计
			var rows = allRows.filter(function (r) {
				return r.due !== false;
			});
			var extra = allRows.filter(function (r) {
				return r.due === false && !!r.submitted;
			});
			var pct = data.total ? Math.round(data.submitted * 100 / data.total) : 0;
			// 该周业绩由后端 ReportDuty::weekStats 算（与概览同一函数、同一成员口径，1.32.4）
			var ws = data.weekStats || {};
			var invest = ws.invest || 0;
			var lease = ws.lease || 0;

			var html = weekNav(data);
			if (!isCur && data.week) {
				html += '<p class="mrf-hint mrf-weeknav-hint">历史周</p>';
			}
			html += '<div class="mrf-team-num"><b>' + data.submitted + '</b>'
				+ '<span>/ ' + data.total + ' 人已提交</span></div>';
			html += '<div class="mrf-bar"><i style="width:' + pct + '%"></i></div>';
			html += '<p class="mrf-hint" style="margin:var(--mrf-sp-2) 0 10px">' + (isCur ? '本周' : '该周') + esc(scopeWord() === '我' ? '' : scopeWord())
				+ '投放 ' + numUnit(invest, ' 万元') + ' · 起租 ' + numUnit(lease, ' 笔') + '</p>';

			// 全辖按二级部门分组；区域总监、业务主管按三级部门分组（兼岗：各岗位覆盖的部门都列，名单由后端按并集给出）
			var byLeaf = !SEES_ALL;
			var keys = [];
			if (byLeaf) {
				DEPT2.forEach(function (l2) {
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
				} else if (!CAN.manage) {
					// 有逐人状态行（manage）时名单已在下面，不再先列一排未提交人名（1.32.4）
					html += '<div class="mrf-chips">';
					lack.forEach(function (r) {
						var title = (r.deptName || '') + (r.roleName ? ' · ' + r.roleName : '');
						// 只存了草稿的人也在未交名单里，名字后标「草稿」以区分没写的人
						var draft = r.lock && r.lock.status ? r.lock.status === 'draft' : (r.hasReport && !r.submitted);
						html += '<span class="mrf-chip' + (draft ? ' is-draft' : '') + '" title="' + esc(title) + '">' + esc(r.name)
							+ (draft ? '<small>草稿</small>' : '') + '</span>';
					});
					html += '</div>';
				}
				if (CAN.manage) {
					html += '<div class="mrf-teamrows">';
					group.forEach(function (r) {
						var lk = r.lock || {};
						html += '<div class="mrf-teamrow">';
						html += '<span class="mrf-teamrow-name">' + esc(r.name) + '</span>';
						html += '<span class="mrf-teamrow-state is-' + esc(lk.state || 'open')
							+ (lk.status ? ' is-' + esc(lk.status) : '') + '">'
							+ esc(lk.label || (r.submitted ? '已提交' : (r.hasReport ? '草稿（未提交）' : '未提交')))
							+ (lk.closed ? '<small class="mrf-closed">' + esc(lk.closedLabel || '已截止') + '</small>' : '') + '</span>';
						// 已封存的、以及作废的草稿（lk.discarded）都可以退回让本人补交
						if (lk.state === 1 || lk.discarded) {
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

			if (extra.length) {
				html += '<div class="mrf-teamdept"><div class="mrf-teamdept-head"><b>无需汇报但本周有周报</b>'
					+ '<span>' + extra.length + '</span></div><div class="mrf-chips">';
				extra.forEach(function (r) {
					html += '<span class="mrf-chip" title="' + esc((r.deptName || '') + (r.roleName ? ' · ' + r.roleName : '')) + '">' + esc(r.name) + '</span>';
				});
				html += '</div></div>';
			}
			if (!rows.length) {
				html += '<p class="mrf-muted">' + esc(scopeWord()) + '范围内没有需要写周报的人（只有客户经理、业务主管需要）。</p>';
			}

			box.innerHTML = html;
			box.querySelectorAll('[data-teamweek]').forEach(function (btn) {
				btn.addEventListener('click', function () {
					var k = btn.getAttribute('data-teamweek');
					if (k) {
						box.querySelectorAll('[data-teamweek], #mrf-team-week').forEach(function (el) { el.disabled = true; });
						loadTeam(k === nav.current ? '' : k);
					}
				});
			});
			var wkSel = document.getElementById('mrf-team-week');
			if (wkSel) {
				wkSel.addEventListener('change', function () {
					wkSel.disabled = true;
					loadTeam(wkSel.value === nav.current ? '' : wkSel.value);
				});
			}
			box.querySelectorAll('[data-return]').forEach(function (btn) {
				btn.addEventListener('click', function () {
					btn.disabled = true;
					api('/api/v1/report/return', 'POST', {uid: btn.dataset.return, weekKey: data.week.key}).then(function () {
						toast('已退回，等他重新提交');
						loadTeam();
					}).catch(function (err) {
						btn.disabled = false;
						toast('退回失败：' + err.message, true);
					});
				});
			});
		}).catch(function (err) {
			// URL 里带了未来周 / 非法周：提示后回到本周
			if (state.teamWeek) {
				toast('不能查看这一周（' + err.message + '），已回到本周', true);
				syncWeekUrl('', true);
				loadTeam('');
				return;
			}
			var box = document.getElementById('mrf-team');
			if (box) {
				box.innerHTML = '<span class="mrf-muted">加载失败</span>';
			}
		});
	}

	/* ---------- 项目列表 ---------- */

	function renderProjects() {
		view.innerHTML = '<div class="mrf-loading">正在加载…</div>';
		api('/api/v1/dashboard').then(function (data) {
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
			Object.keys(AREA_L3).forEach(function (k) { leafSet[k] = true; });
			if (SELF_DEPT) {
				leafSet[SELF_DEPT] = true;
			}
			var l2Groups = DEPT2.map(function (l2) {
				var whole = SEES_ALL || !!AREA_L2[l2.id];
				return {
					l2: l2,
					whole: whole,
					children: (l2.children || []).filter(function (l3) {
						return whole || !!leafSet[l3.id];
					})
				};
			}).filter(function (g) {
				return g.children.length > 0;
			});
			var leafCount = 0;
			l2Groups.forEach(function (g) { leafCount += g.children.length; });
			var canFilter = SEES_ALL || Object.keys(AREA_L2).length > 0 || leafCount > 1;
			var deptOpts = '<option value="all">全部部门</option>';
			if (canFilter) {
				l2Groups.forEach(function (g) {
					deptOpts += '<optgroup label="' + esc(g.l2.name) + '">';
					if (g.whole) {
						deptOpts += '<option value="' + esc(g.l2.id) + '">' + esc(g.l2.name) + ' · 全部</option>';
					}
					g.children.forEach(function (l3) {
						deptOpts += '<option value="' + esc(l3.id) + '">' + esc(l3.name) + '</option>';
					});
					deptOpts += '</optgroup>';
				});
				if (SEES_ALL) {
					deptOpts += '<option value="none">未分配</option>';
				}
			}

			var sortOpts = '';
			[['updated', '最近更新'], ['amount', '金额'], ['name', '名称'], ['stage', '阶段']].forEach(function (s) {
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
							CAN.create ? '新建第一个项目' : '');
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
				var count = document.querySelector('#mrf-tb-start .mrf-toolbar-meta');
				if (count) {
					count.textContent = total === projects.length
						? projects.length + ' 个'
						: total + ' / ' + projects.length + ' 个';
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
				var emptyNew = view.querySelector('#mrf-proj-wrap [data-empty-action]');
				if (emptyNew) {
					emptyNew.addEventListener('click', function () {
						var slot = document.getElementById('mrf-project-form');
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
				var qEl = document.getElementById('mrf-proj-q');
				if (qEl) {
					qEl.addEventListener('input', function () {
						state.projQuery = qEl.value;
						state.projPage = 1;
						paintList();
					});
				}
				var dEl = document.getElementById('mrf-proj-dept');
				if (dEl) {
					// 当前筛选值回填（可能来自 ?dept= 参数）
					if (state.deptFilter && dEl.querySelector('option[value="' + state.deptFilter + '"]')) {
						dEl.value = state.deptFilter;
					}
					dEl.addEventListener('change', function () {
						state.deptFilter = dEl.value;
						state.dept3Filter = '';
						state.projPage = 1;
						paintList();
					});
				}
				var sEl = document.getElementById('mrf-proj-sort');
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

			var newBtn = document.querySelector('[data-toolbar-action]');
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
			api('/api/v1/project', 'POST', payload).then(function () {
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
		// 可选部门 = 各岗位能放项目的部门的并集（兼岗时多个岗位一起算）
		var roles = (ME.roles && ME.roles.length) ? ME.roles : [ME];
		var all = false;
		var leafOk = {};
		var allowNone = false;
		roles.forEach(function (r) {
			if (r.scope === 'root') {
				all = true;
				allowNone = true;
			} else if (r.scope === 'dept2' && r.dept2) {
				DEPT2.forEach(function (l2) {
					if (l2.id === r.dept2) {
						(l2.children || []).forEach(function (l3) {
							leafOk[l3.id] = true;
						});
					}
				});
			} else if (r.scope === 'dept3' && r.dept3) {
				leafOk[r.dept3] = true;
			} else if (r.scope === 'self') {
				if (r.dept3) {
					leafOk[r.dept3] = true;
				} else {
					allowNone = true;
				}
			}
		});
		var leafIds = Object.keys(leafOk);
		// 只有一个可选部门：固定显示
		if (!all && !allowNone && leafIds.length === 1) {
			return '<div class="mrf-field"><label>归属部门</label>'
				+ '<input type="text" value="' + esc(leafNameOf(leafIds[0])) + '" disabled>'
				+ '<input type="hidden" name="deptId" value="' + esc(leafIds[0]) + '"></div>';
		}
		var allowed = DEPT2.map(function (l2) {
			return {id: l2.id, name: l2.name, children: (l2.children || []).filter(function (l3) {
				return all || leafOk[l3.id];
			})};
		});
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
		api('/api/v1/project/' + id).then(function (data) {
			var p = data.project;
			var tasks = data.tasks || [];
			// 周报里对这个项目的提及（单独拉，失败不影响页面）
			api('/api/v1/project/' + id + '/mentions').then(function (m) {
				data.mentions = m.mentions || [];
				var box = document.getElementById('mrf-mentions');
				if (box) {
					box.innerHTML = mentionsHtml(data.mentions);
					var cnt = document.getElementById('mrf-mentions-count');
					if (cnt) {
						cnt.textContent = String(data.mentions.length);
					}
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
				+ '</p></div>';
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
			// 当前阶段看下面的阶段条（1.32.4：不再另占一格重复）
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
			html += '<div class="mrf-panel-head"><h2>被写进周报<span class="mrf-count" id="mrf-mentions-count">'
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
			// 阶段推进已在「阶段时间线」里（带中文阶段名与原因），操作记录不再重复列（1.32.4）；
			// 没有时间线的老项目（1.19 以前）仍在这里看阶段推进
			var auditRows = (data.timeline || []).length
				? (data.audit || []).filter(function (a) { return a.action !== 'stage'; })
				: (data.audit || []);
			html += '<div class="mrf-panel-body">' + auditListHtml(auditRows, '还没有操作记录。') + '</div>';
			html += '</section>';

			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>阶段任务<span class="mrf-count">' + tasks.length + '</span></h2>'
				+ '<button type="button" class="mrf-btn sm ghost" id="mrf-new-task">添加任务</button></div>';
			html += '<div id="mrf-task-form"></div>';
			html += '<div class="mrf-panel-body" id="mrf-tasks"></div>';
			html += '</section>';

			// 项目名在页头（手机上工具栏标题隐藏，页头是唯一位置），工具栏只写页面名（1.32.4）
			setToolbar('项目详情', '');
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
					api('/api/v1/project/' + project.id + '/stage', 'POST', {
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
				'添加任务'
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
				api('/api/v1/task/' + btn.dataset.task + '/status', 'POST', { status: next }).then(function () {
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
					api('/api/v1/task/' + btn.dataset.delTask, 'DELETE').then(function () {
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
					api('/api/v1/project/' + project.id, 'DELETE').then(function () {
						window.location.href = url('/projects');
						// 上一页加载完再挂撤销，避免跳转期间 toast 被刷掉
						window.setTimeout(function () {
							toastAction('已移到回收站', {
								actionText: '撤销',
								ms: 8000,
								onAction: function () {
									api('/api/v1/project/' + project.id + '/restore', 'POST').then(function () {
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
		var emptyTaskBtn = document.querySelector('[data-empty-action]');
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
			api('/api/v1/task', 'POST', {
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

	/** 几组人员里一共几个人（按 uid 去重；兼岗的人只算一次） */
	function distinctCount(lists) {
		var seen = {};
		var n = 0;
		lists.forEach(function (list) {
			(list || []).forEach(function (p) {
				var k = p.uid || p.name;
				if (!seen[k]) {
					seen[k] = true;
					n++;
				}
			});
		});
		return n;
	}

	function personCard(p) {
		return '<span class="mrf-person"><b>' + esc(p.name) + '</b><em>' + esc(p.roleName) + '</em></span>';
	}

	function renderTeam() {
		view.innerHTML = '<div class="mrf-loading">正在加载…</div>';
		api('/api/v1/org').then(function (data) {
			var html = '<div class="mrf-cols is-org">';

			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>组织架构<span class="mrf-count">' + esc(data.root) + '</span></h2>'
				+ '<span class="mrf-ph-right">'
				+ (CAN_CONFIGURE ? '<a class="mrf-btn ghost sm" href="' + url('/settings') + '?tab=members">调整归属</a>' : '')
				+ '</span></div>';
			html += '<div class="mrf-panel-body mrf-orgbody">';

			// 人数按人去重（1.32.4）：兼岗的人在几个岗位位置上都出现，但只算一个人
			html += '<div class="mrf-orglv">一级 · 本部<em>' + distinctCount([data.hq]) + ' 人</em></div>';
			html += '<div class="mrf-orgrow">' + (data.hq.length
				? data.hq.map(personCard).join('')
				: emptyState(
					'本部还没有人',
					'总经理、总经理助理、渠道经理、运营经理属于本部，在设置里归位。',
					CAN_CONFIGURE ? '去设置' : ''
				)) + '</div>';

			(data.depts || []).forEach(function (d) {
				var lists = [d.directors, d.members];
				(d.children || []).forEach(function (c) {
					lists.push(c.supervisors, c.members);
				});
				var count = distinctCount(lists);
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
				html += '<p class="mrf-hint">把他们归到部门（部门组）后，才会进入上面的架构和各自的数据范围；岗位由系统管理员添加。'
					+ (CAN_CONFIGURE ? ' 在<a href="' + url('/settings') + '?tab=members">设置 → 人员归属</a>里调整。' : '')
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

			// 「组名对照」去掉（1.32.4）：面向配置人员、1.32 起已无岗位组，缺哪些部门组看设置页的配置体检
			html += '</aside></div>';
			setToolbar('组织', num(data.total) + ' 人');
			view.innerHTML = html;
			// 组织页空状态「去设置」按钮（emptyState 已 esc 文本，此处绑定跳转）
			var emptyOrgAct = view.querySelector('[data-empty-action]');
			if (emptyOrgAct) {
				emptyOrgAct.addEventListener('click', function () {
					window.location.href = url('/settings') + '?tab=members';
				});
			}
		}).catch(function (err) {
			view.innerHTML = '<div class="mrf-empty">加载失败：' + esc(err.message) + '</div>';
		});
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
		var st = memStats();
		// 1.32：岗位存表，第二步改为「至少有人分了岗位」
		var roleOk = (st.total || 0) > (st.noRole || 0);
		var peopleOk = (st.total || 0) > 0 && !st.noDept;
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
				title: '分配岗位',
				desc: roleOk ? '已有人分了岗位（可兼岗）' : '由系统管理员在「人员归属」里给人加岗位',
				tab: 'members'
			},
			{
				ok: peopleOk,
				title: '归位人员',
				desc: peopleOk ? '每个人都已归部门'
					: ((st.noDept || 0) + ' 人未归部门'),
				tab: 'members'
			}
		];
		var html = '<div class="mrf-wizard">';
		html += '<div class="mrf-wizard-head"><b>三步把应用用起来</b>'
			+ '<span class="mrf-hint">第一步在这里改，后两步在「人员归属」里逐人处理。</span></div>';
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
	/** 岗位（岗位表，可兼岗）只有系统管理员能增删；后端同样 403 把关 */
	var CAN_EDIT_ROLES = root.dataset.canEditRoles === '1';
	/** 体检结果（/api/v1/settings/health） */
	var HEALTH = null;

	function renderSettings() {
		view.innerHTML = '<div class="mrf-loading">正在读取配置…</div>';
		Promise.all([
			api('/api/v1/settings'),
			api('/api/v1/roster').catch(function () {
				return null;
			}),
			api('/api/v1/settings/health').catch(function () {
				return null;
			})
		]).then(function (res) {
			SET = res[0];
			if (res[1]) {
				ROSTER = res[1];
			}
			HEALTH = res[2];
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
		html += '<div class="mrf-panel-head"><h2>成员池与信审组</h2>'
			+ '<span class="mrf-scopetag">岗位已改存岗位表</span></div>';
		html += '<div class="mrf-panel-body">';
		html += '<p class="mrf-hint">1.32 起<b>岗位不再看组名</b>：岗位在「人员归属」里逐条增删（可兼岗，只有系统管理员能改）。</p>';
		// 「旧岗位组名」折叠块去掉（1.33.0）：1.32.5 已删 org_config.roleGroups 与 occ 导入命令，后端不再接收该字段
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

		/* ---- 只读诊断：紧贴它体检的那份配置，放在主栏末尾 ----
		   「配置体检 / 当前影响 / 建议建的组」都是**只读诊断报告**，
		   和可编辑配置平级摆放会让用户分不清哪些能改。
		   收进 <details>：默认折叠（标题行直接写清「只读诊断」），
		   有问题时自动展开提示。放在主栏是因为它体检的就是上面这些配置。 */
		var healthN = HEALTH ? (HEALTH.total || 0) : 0;
		var diagBad = warnings.length > 0 || healthN > 0;
		html += '<details class="mrf-panel mrf-diagbox"' + (diagBad ? ' open' : '') + '>';
		html += '<summary class="mrf-diagbox-sum"><h2>配置体检'
			+ (diagBad ? '<span class="mrf-scopetag is-warn">' + (warnings.length + healthN) + ' 项待处理</span>'
				: '<span class="mrf-scopetag">通过</span>')
			+ '</h2><span class="mrf-diagbox-note">只读诊断，不影响编辑</span></summary>';

		html += '<div class="mrf-panel-body">';
		if (warnings.length) {
			html += '<ul class="mrf-warnlist">';
			warnings.forEach(function (w) {
				html += '<li>' + esc(w) + '</li>';
			});
			html += '</ul>';
		} else if (!healthN) {
			html += '<p class="mrf-hint">部门、组名都没问题。</p>';
		}
		html += healthHtml(HEALTH);
		html += '</div>';

		html += '<section class="mrf-panel"><div class="mrf-panel-head"><h2>当前影响</h2>'
			+ '<a href="' + url('/team') + '">组织页</a></div><div class="mrf-panel-body">';
		html += impactHtml(imp);
		html += '</div></section>';

		// 「建议建的部门组」去掉（1.32.4）：缺哪些组已在体检第一类「配置里写了、Nextcloud 里不存在的组」里列出

		html += '</details>';

		html += '</div><aside class="mrf-set-side">';

		/* 侧栏：只放独立动作 + 诊断速览，不再堆诊断正文 */
		html += '<section class="mrf-panel"><div class="mrf-panel-head"><h2>恢复默认</h2></div>'
			+ '<div class="mrf-panel-body"><p class="mrf-hint">回到出厂配置（华中业务部 / 4 省 9 部 / 信审组「信审经理」）。'
			+ '项目数据与岗位不受影响，当前配置会留一份备份。</p>'
			+ '<button type="button" class="mrf-btn ghost sm" id="set-reset">恢复出厂配置</button></div></section>';

		html += '</aside></div>';

		var nav = '<div class="mrf-setnav" role="tablist">'
			+ '<button type="button" class="mrf-setnav-btn' + (MEM.tab === 'structure' ? ' is-active' : '') + '" data-tab="structure">部门与岗位</button>'
			+ '<button type="button" class="mrf-setnav-btn' + (MEM.tab === 'members' ? ' is-active' : '') + '" data-tab="members">人员归属</button>'
			+ '</div>';

		// 二级标签与保存动作同一条工具条：避免页面顶部叠两条横幅
		var actions = '<div class="mrf-setact">'
			+ '<span id="set-msg" class="mrf-setmsg">改完点保存，保存后页面会自动刷新</span>'
			+ '<button type="button" class="mrf-btn ghost sm" id="set-cancel">放弃修改</button>'
			+ '<button type="button" class="mrf-btn sm" id="set-save">保存配置</button></div>';

		// 设置页自己有 .mrf-sethead，通用工具栏让位
		setToolbar('', '', '');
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

	function memberPane() {
		var st = memStats();
		var html = '<section class="mrf-panel">';
		html += '<div class="mrf-panel-head"><h2>人员归属<span class="mrf-count">谁能看到谁的数据，就靠这里定</span></h2></div>';
		html += '<div class="mrf-panel-body">';
		html += '<p class="mrf-hint"><b>部门</b>写 Nextcloud 部门组（成员池、信审组、管理员组、旧岗位组都不会被改）；'
			+ '<b>岗位</b>存在应用的岗位表，一个人可以<b>兼任多个岗位</b>，每条岗位自带范围，权限取并集：'
			+ '「区域总监」范围是省，「业务主管 / 客户经理」范围是三级部门，「总经理 / 助理 / 运营 / 渠道」全辖。'
			+ (CAN_EDIT_ROLES ? '' : '<b>岗位只有系统管理员能改</b>，这里只能调部门。')
			+ '没有岗位记录的成员按客户经理算。系统管理员由 Nextcloud 管理员账号决定。</p>';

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

	function memChipCount(key) {
		var st = memStats();
		return key === 'all' ? st.total : key === 'nodept' ? st.noDept : key === 'norole' ? st.noRole : st.noPool;
	}

	function memChip(key, label) {
		var n = memChipCount(key);
		return '<button type="button" class="mrf-memchip' + (MEM.filter === key ? ' is-active' : '') + '" data-f="'
			+ key + '">' + esc(label) + (n ? '<em>' + num(n) + '</em>' : '') + '</button>';
	}

	function memMatch(m) {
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
				: '<button type="button" class="mrf-btn ghost sm" data-edit>调整</button>')) + '</td>';
		return html + '</tr>';
	}

	/** 岗位表里真实的岗位条目（不含成员池默认的客户经理、系统管理员） */
	function explicitRoles(m) {
		return (m.roles || []).filter(function (r) {
			return !r.implicit && r.rowId;
		});
	}

	/** 岗位条目：每条一个小标签；编辑态且有权限时带删除按钮 */
	function roleChips(m, editable) {
		var list = m.roles || [];
		if (!list.length) {
			return '<span class="mrf-muted is-warn">' + esc(m.roleName || '未分配角色') + '</span>';
		}
		return '<span class="mrf-rolechips">' + list.map(function (r) {
			var del = editable && CAN_EDIT_ROLES && !r.implicit && r.rowId
				? '<button type="button" class="mrf-rolechip-x" data-delrole="' + esc(String(r.rowId)) + '" title="删除这条岗位" aria-label="删除 '
					+ esc(r.label) + '">×</button>'
				: '';
			return '<span class="mrf-rolechip' + (r.implicit ? ' is-implicit' : '') + '">' + esc(r.label) + del + '</span>';
		}).join('') + '</span>';
	}

	/** 加岗位：岗位 + 范围（范围选项随岗位变化） */
	function roleAddForm() {
		return '<div class="mrf-roleadd">'
			+ '<select class="mrf-mselect" data-newrole aria-label="岗位">' + roleOptions('am', false) + '</select>'
			+ '<select class="mrf-mselect" data-newscope aria-label="范围">' + scopeOptions('am') + '</select>'
			+ '<button type="button" class="mrf-btn ghost sm" data-addrole>加岗位</button>'
			+ '</div>';
	}

	function scopeOptions(roleId) {
		var sc = roleScope(roleId);
		if (sc === 'root') {
			return '<option value="">全辖</option>';
		}
		var html = '';
		DEPT2.forEach(function (l2) {
			if (sc === 'dept2') {
				html += '<option value="' + esc(l2.id) + '">' + esc(l2.name) + '</option>';
				return;
			}
			html += '<optgroup label="' + esc(l2.name) + '">';
			(l2.children || []).forEach(function (l3) {
				html += '<option value="' + esc(l3.id) + '">' + esc(l3.name) + '</option>';
			});
			html += '</optgroup>';
		});
		return html;
	}

	/** 岗位增删后用接口带回的名单刷新 */
	function applyRoster(res) {
		if (res && res.roster) {
			ROSTER = {
				members: res.roster,
				stats: res.stats || {},
				creditDept: (ROSTER || {}).creditDept,
				unassigned: (ROSTER || {}).unassigned,
				canEditRoles: (ROSTER || {}).canEditRoles
			};
		}
		if (res && res.impact && SET) {
			SET.impact = res.impact;
		}
	}

	/** 体检块：五类问题，每类一个可折叠清单（1.32.5 起后端不再返回 legacyGroups） */
	function healthHtml(h) {
		if (!h) {
			return '';
		}
		var blocks = [
			['missingGroups', '配置里写了、Nextcloud 里不存在的组', function (x) { return x.group + '（' + x.kind + '）'; }],
			['noDept', '成员池里没有部门组的人', function (x) { return x.name + '（' + x.roleLabel + '）'; }],
			['noSupervisor', '有成员但没有业务主管的三级部门', function (x) { return x.name + '（' + x.members + ' 人）'; }],
			['scopeMismatch', '岗位范围与部门组不一致（兼岗时属正常，请核对）', function (x) { return x.name + '：' + x.role + ' / 部门组 ' + x.deptLabel; }],
			['badRoles', '失效的岗位记录（账号不存在或范围已失效）', function (x) { return x.uid + '：' + x.role + '（' + x.reason + '）'; }]
		];
		var html = '<div class="mrf-health">';
		blocks.forEach(function (b) {
			var list = h[b[0]] || [];
			html += '<details class="mrf-setdetails"' + (list.length ? ' open' : '') + '>'
				+ '<summary>' + esc(b[1]) + ' <span class="mrf-scopetag' + (list.length ? ' is-warn' : '') + '">' + list.length + '</span></summary>';
			if (list.length) {
				html += '<div class="mrf-chips">' + list.slice(0, 60).map(function (x) {
					return '<span class="mrf-chip">' + esc(b[2](x)) + '</span>';
				}).join('') + (list.length > 60 ? '<span class="mrf-chip">… 共 ' + list.length + ' 项</span>' : '') + '</div>';
			}
			html += '</details>';
		});
		return html + '</div>';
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
		// 岗位 / 部门调整后筛选按钮上的计数跟着变
		view.querySelectorAll('.mrf-memchip').forEach(function (b) {
			var n = memChipCount(b.dataset.f);
			var em = b.querySelector('em');
			if (n && !em) {
				em = document.createElement('em');
				b.appendChild(em);
			}
			if (em) {
				em.textContent = n ? num(n) : '';
				em.hidden = !n;
			}
		});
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
		return api('/api/v1/member/assign', 'POST', body).then(function (res) {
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

			// 加岗位时：范围选项跟着岗位变（全辖 / 省 / 三级部门）
			body.addEventListener('change', function (e) {
				if (!e.target.hasAttribute('data-newrole')) {
					return;
				}
				var tr = e.target.closest('tr');
				var scopeSel = tr ? tr.querySelector('[data-newscope]') : null;
				if (!scopeSel) {
					return;
				}
				scopeSel.innerHTML = scopeOptions(e.target.value);
				var row = ((ROSTER && ROSTER.members) || []).filter(function (m) {
					return m.uid === tr.dataset.uid;
				})[0];
				// 默认选此人的部门（或其所在省）
				var want = row ? (roleScope(e.target.value) === 'dept2' ? row.dept2 : row.dept3) : '';
				if (want && scopeSel.querySelector('option[value="' + want + '"]')) {
					scopeSel.value = want;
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
					var sel = view.querySelector('tr[data-uid="' + uid + '"] [data-dept]');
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
					var nr = tr.querySelector('[data-newrole]');
					var ns = tr.querySelector('[data-newscope]');
					e.target.disabled = true;
					api('/api/v1/member/role', 'POST', {uid: uid, roleId: nr ? nr.value : '', dept: ns ? ns.value : ''}).then(function (res) {
						applyRoster(res);
						refreshMem();
						memMsg(uid + ' + ' + ((res.result || {}).label || ''));
						toast('已加岗位');
					}).catch(function (err) {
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
					}).then(function (ok) {
						if (!ok) {
							return;
						}
						delBtn.disabled = true;
						api('/api/v1/member/role/' + encodeURIComponent(rid), 'DELETE').then(function (res) {
							applyRoster(res);
							refreshMem();
							memMsg(uid + ' − ' + ((res.result || {}).label || ''));
							toast('已删除岗位');
						}).catch(function (err) {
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
				var deptSel = tr.querySelector('[data-dept]');
				var dept = deptSel ? deptSel.value : '';
				e.target.disabled = true;
				assignMembers([uid], null, dept).then(function (out) {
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

	function tagsBox(name, list, placeholder) {
		var html = '<div class="mrf-tags" data-name="' + esc(name) + '">';
		(list || []).forEach(function (g) {
			html += '<span class="mrf-tag" data-g="' + esc(g) + '">' + esc(g) + '<i class="mrf-tagx" title="移除">×</i></span>';
		});
		html += '<input type="text" class="mrf-taginput" placeholder="' + esc(placeholder || '回车添加') + '">';
		return html + '</div>';
	}

	function impactHtml(imp) {
		// 1.32.4：人数、未归部门、没有岗位的人只在「人员归属」与体检里出现；这里只留按岗位人数与失效部门编码的项目
		var rows = '';
		ROLES.forEach(function (r) {
			var n = ((imp || {}).byRole || {})[r.id] || 0;
			if (!n) {
				return;
			}
			rows += '<div class="mrf-dist-row"><span>' + esc(r.name) + '</span><b>' + n + ' 人</b></div>';
		});
		var html = rows ? '<div class="mrf-dist">' + rows + '</div>'
			: '<p class="mrf-hint">成员池里还没有人。先把人加进「成员池」里的组，或改这里的组名去对上已有的组。</p>';
		if (rows) {
			html += '<p class="mrf-hint">兼岗的人在每个岗位下各算一次。</p>';
		}
		if (imp && imp.orphanProjects && imp.orphanProjects.length) {
			html += '<p class="mrf-warnline">有 ' + imp.orphanProjects.length + ' 个项目的部门编码已不在配置里，'
				+ '这些项目会从部门看板掉到「未分配」：'
				+ esc(imp.orphanProjects.slice(0, 3).map(function (p) {
					return p.name;
				}).join('、')) + (imp.orphanProjects.length > 3 ? ' 等' : '') + '。</p>';
		}
		return html;
	}

	function collectSettings() {
		var cfg = {
			root: '',
			creditDept: '',
			staffGroups: [],
			tree: [],
			targets: {}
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
				// 乐观锁：带上本页 GET /api/v1/settings 时的 updatedAt。他人先保存过，
				// 后端会拒绝这次整份覆盖，避免静默丢掉对方的改动（1.33.8）。
				cfg.expectedAt = (SET && SET.updatedAt) || 0;
				save.disabled = true;
				setMsg('正在保存…');
				api('/api/v1/settings', 'POST', cfg).then(function () {
					setMsg('已保存，正在刷新…');
					window.setTimeout(function () {
						window.location.reload();
					}, 700);
				}).catch(function (err) {
					save.disabled = false;
					if (String(err.message).indexOf('已被他人修改') !== -1) {
						setMsg('保存失败：配置已被他人修改，本次未保存。', true);
						confirmDialog({
							title: '配置已被他人修改',
							body: '刚才有其他人保存了配置，本次保存没有生效。你的改动还在页面上；'
								+ '请先复制需要保留的内容，再重新载入最新配置。',
							okText: '重新载入',
							cancelText: '留在当前页'
						}).then(function (reload) {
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
					body: '当前的部门结构、成员池与信审组会恢复为出厂值（当前配置会留一份备份），项目数据与岗位不受影响。',
					okText: '恢复默认',
					danger: true
				}).then(function (ok) {
					if (!ok) {
						return;
					}
					api('/api/v1/settings/reset', 'POST', {}).then(function () {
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

		view.querySelectorAll('.mrf-kpi > b, .mrf-setstats b, .mrf-sumbar b').forEach(countUp);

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
