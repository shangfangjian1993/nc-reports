// @ts-nocheck
// 迁移中：本模块是从单文件 JS 原样拆出来的，参数已补显式注解，
// 但内部仍有大量动态用法未类型化。逐个模块收紧后再删掉这行。
/**
 * 由 src/legacy/app.js 拆分生成（01-shell）。
 * 行为与拆分前一致；类型标注待后续逐步补。
 */


import { initAppState } from '../state/app-state';
export var root = document.getElementById('mrf') as HTMLElement;
const { state, ORG, ORG_ROOT, LEAVES, DEPT2, MY_DEPT3, MY_DEPT2, MY_DEPT_LABEL,
	ME, MY_ROLES, MULTI, SEES_ALL, AREA_L2, AREA_L3, SELF_DEPT, HAS_SELF,
	SCOPE_RANK, SCOPE, IS_SYSADMIN, CAN, MUST_REPORT, ROLES,
	leafNameOf, dept2OfLeaf, deptLabelOf, dept2Name, myDeptPath } = initAppState(root);
export { state, ORG, ORG_ROOT, LEAVES, DEPT2, MY_DEPT3, MY_DEPT2, MY_DEPT_LABEL, ME, MY_ROLES, MULTI, SEES_ALL, AREA_L2, AREA_L3, SELF_DEPT, HAS_SELF, SCOPE_RANK, SCOPE, IS_SYSADMIN, CAN, MUST_REPORT, ROLES, leafNameOf, dept2OfLeaf, deptLabelOf, dept2Name, myDeptPath };
(function initNavDrawer() {
	var nav = document.getElementById('mrf-nav') as HTMLElement;
	var btn = document.getElementById('mrf-nav-toggle') as HTMLElement;
	var content = document.getElementById('mrf-nav-content') as HTMLElement;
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
	function setOpen(v?: any) {
		open = !!v;
		apply();
	}

	btn.addEventListener('click', function (e?: any) {
		e.stopPropagation();
		setOpen(!open);
	});
	Array.prototype.forEach.call(nav.querySelectorAll('.mrf-nav-link'), function (a?: any) {
		a.addEventListener('click', function () {
			if (mq.matches) {
				setOpen(false);
			}
		});
	});
	document.addEventListener('click', function (e?: any) {
		if (mq.matches && open && !nav.contains(e.target)) {
			setOpen(false);
		}
	});
	document.addEventListener('keydown', function (e?: any) {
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

	function inXScroll(el?: any) {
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
	var sx: any = null;
	var sy = 0;
	var sScroll = false;
	document.addEventListener('touchstart', function (e?: any) {
		if (!mq.matches || e.touches.length !== 1) {
			sx = null;
			return;
		}
		sx = e.touches[0].clientX;
		sy = e.touches[0].clientY;
		sScroll = inXScroll(e.target);
	}, {passive: true});
	document.addEventListener('touchend', function (e?: any) {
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
export var view = document.getElementById('mrf-view') as HTMLElement;
var SCOPE_WORD = { root: '全辖', dept2: '本省', dept3: '本部门', self: '我', none: '无' };
export function scopeWord() {
	// 兼岗且没有全辖岗位：说清楚覆盖了哪些省 / 部（如「湖北一部 + 本人」），而不是只说主岗的「本部门」
	if (MULTI && !SEES_ALL && ME.areaLabel) {
		return ME.areaLabel;
	}
	return (SCOPE_WORD as any)[SCOPE] || '';
}
export function scopeTag() {
	if (MULTI && ME.areaLabel) {
		return ME.areaLabel;
	}
	return ME.scopeLabel || '';
}
export function roleNames() {
	return ME.names || ME.name || '未分配角色';
}
export function roleName(id?: any) {
	for (var i = 0; i < ROLES.length; i++) {
		if (ROLES![i].id === id) {
			return ROLES![i].name;
		}
	}
	return '';
}
export function roleLevelName(level?: any) {
	return { 1: '一级本部', 2: '二级省部', 3: '三级部门' }[level] || '其他';
}
