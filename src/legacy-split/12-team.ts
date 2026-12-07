// @ts-nocheck
// 迁移中：本模块是从单文件 JS 原样拆出来的，参数已补显式注解，
// 但内部仍有大量动态用法未类型化。逐个模块收紧后再删掉这行。
/**
 * 由 src/legacy/app.js 拆分生成（12-team）。
 * 行为与拆分前一致；类型标注待后续逐步补。
 */







import { num } from '../utils/format';
import { esc } from '../utils/helpers';
import { emptyState } from '../utils/ui';
import { ROLES, roleLevelName, roleName, root, view } from './01-shell';
import { api, setToolbar, url } from './04-utils';
import { CAN_CONFIGURE } from './14-settings';
function canText(can?: any) {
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
function scopeText(scope?: any) {
	return { root: '全辖', dept2: '本省', dept3: '本部门', self: '本人', none: '无' }[scope] || '无';
}
function distinctCount(lists?: any) {
	var seen = {};
	var n = 0;
	lists.forEach(function (list?: any) {
		(list || []).forEach(function (p?: any) {
			var k = p.uid || p.name;
			if (!(seen as any)[k]) {
				(seen as any)[k] = true;
				n++;
			}
		});
	});
	return n;
}
function personCard(p?: any) {
	return '<span class="mrf-person"><b>' + esc(p.name) + '</b><em>' + esc(p.roleName) + '</em></span>';
}
export function renderTeam() {
	view.innerHTML = '<div class="mrf-loading">正在加载…</div>';
	api('/api/v1/org').then(function (data?: any) {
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

		(data.depts || []).forEach(function (d?: any) {
			var lists = [d.directors, d.members];
			(d.children || []).forEach(function (c?: any) {
				lists.push(c.supervisors, c.members);
			});
			var count = distinctCount(lists);
			html += '<div class="mrf-orgdept">';
			html += '<div class="mrf-orgdept-head"><b>' + esc(d.name) + '</b><span>' + count + ' 人</span></div>';
			html += '<div class="mrf-orgrow">' + ((d.directors || []).length
				? d.directors.map(personCard).join('')
				: '<span class="mrf-muted is-warn">未配区域总监</span>') + '</div>';

			(d.children || []).forEach(function (c?: any) {
				html += '<div class="mrf-orgleaf">';
				html += '<div class="mrf-orgleaf-head"><b>' + esc(c.name) + '</b>';
				html += (c.supervisors || []).length
					? '<em>' + c.supervisors.map(function (s?: any) {
						return esc(s.name);
					}).join('、') + ' · 业务主管</em>'
					: '<em class="is-warn">未配业务主管</em>';
				html += '<span>' + (c.members || []).length + ' 名客户经理</span></div>';
				if ((c.members || []).length) {
					html += '<div class="mrf-chips">';
					c.members.forEach(function (m?: any) {
						html += '<span class="mrf-chip">' + esc(m.name) + '</span>';
					});
					html += '</div>';
				}
				html += '</div>';
			});

			if ((d.members || []).length) {
				html += '<p class="mrf-hint">省部直属：' + d.members.map(function (m?: any) {
					return esc(m.name);
				}).join('、') + '</p>';
			}
			html += '</div>';
		});

		if ((data.unassigned || []).length) {
			html += '<div class="mrf-orgdept is-void">';
			html += '<div class="mrf-orgdept-head"><b>未配置部门 / 角色</b><span>' + data.unassigned.length + ' 人</span></div>';
			html += '<div class="mrf-orgrow">' + data.unassigned.map(function (p?: any) {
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
		ROLES.forEach(function (r?: any) {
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
		var emptyOrgAct = view.querySelector('[data-empty-action]') as HTMLElement;
		if (emptyOrgAct) {
			emptyOrgAct.addEventListener('click', function () {
				window.location.href = url('/settings') + '?tab=members';
			});
		}
	}).catch(function (err?: any) {
		view.innerHTML = '<div class="mrf-empty">加载失败：' + esc(err.message) + '</div>';
	});
}
