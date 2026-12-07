// @ts-nocheck
// 迁移中：本模块是从单文件 JS 原样拆出来的，参数已补显式注解，
// 但内部仍有大量动态用法未类型化。逐个模块收紧后再删掉这行。
/**
 * 由 src/legacy/app.js 拆分生成（13-wizard）。
 * 行为与拆分前一致；类型标注待后续逐步补。
 */





import { shared } from '../state/shared';
import { esc } from '../utils/helpers';
import { leafTotal } from './14-settings';
import { memStats } from './15-members';
export function mentionsHtml(list?: any) {
	if (!list || !list.length) {
		return '<p class="mrf-hint">最近 12 周还没有周报明细提到这个项目。</p>';
	}
	var html = '<ul class="mrf-mentions">';
	list.forEach(function (m?: any) {
		html += '<li><span class="mrf-mentions-who">' + esc(m.userName) + '</span>'
			+ '<span class="mrf-mentions-when">' + esc(m.weekLabel) + '</span>'
			+ '<span class="mrf-minitag">' + esc(m.fieldLabel) + '</span>'
			+ '<span class="mrf-mentions-text">' + esc(m.text) + '</span>'
			+ '</li>';
	});
	return html + '</ul>';
}
export function wizardHtml() {
	var cfg = shared!.SET.config || {};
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
	steps.forEach(function (s?: any) {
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
