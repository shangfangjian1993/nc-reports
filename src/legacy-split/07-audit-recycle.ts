import { fmtStamp } from '../utils/datetime';
import { num } from '../utils/format';
import { esc } from '../utils/helpers';
import { stageLabel } from '../utils/stage';
import { emptyState, pagerHtml, sortBarHtml } from '../utils/ui';
import { state } from './01-shell';
import { PAGE_SIZE } from './03-project-tools';
import { api, toast } from './04-utils';
import { renderProjects } from './10-project-list';
import { RECYCLE } from './14-settings';

interface AuditRow {
	action: string;
	actorName?: string;
	actorId?: string;
	createdAt?: number;
	detail?: string;
}

interface StageLogRow {
	fromStage: string;
	toStage: string;
	actorName?: string;
	actorId?: string;
	createdAt?: number;
	note?: string;
}

interface DeletedProject {
	id: number | string;
	name?: string;
	clientName?: string;
	amount?: number;
	deletedByName?: string;
	deletedAt?: number;
}

const AUDIT_LABEL: Record<string, string> = {
	create: '新建',
	update: '修改',
	delete: '删除',
	restore: '恢复',
	stage: '推进阶段',
	submit: '提交周报',
	unlock: '退回修改',
	lock: '封存周报'
};

function auditText(a: AuditRow) {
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

export function auditListHtml(rows: AuditRow[] | null | undefined, emptyText?: string): string {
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

export function timelineHtml(rows: StageLogRow[] | null | undefined): string {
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

interface SortDef {
	label: string;
	cmp: (a: DeletedProject, b: DeletedProject) => number;
}

const RECYCLE_SORT: Record<string, SortDef> = {
	newest: { label: '删除时间（新→旧）', cmp: function (a, b) { return (b.deletedAt || 0) - (a.deletedAt || 0); } },
	oldest: { label: '删除时间（旧→新）', cmp: function (a, b) { return (a.deletedAt || 0) - (b.deletedAt || 0); } },
	name: { label: '名称', cmp: function (a, b) { return String(a.name || '').localeCompare(String(b.name || ''), 'zh-CN'); } }
};

export function renderRecycle(): void {
	var box = document.getElementById('mrf-recycle') as HTMLElement | null;
	if (!box) {
		return;
	}
	api('/api/v1/projects/deleted').then(function (data: any) {
		var list: DeletedProject[] = data.projects || [];
		if (!list.length) {
			box!.innerHTML = emptyState('回收站是空的', '删掉的项目会放到这里，随时可以恢复。');
			return;
		}
		var sort = RECYCLE_SORT[RECYCLE.sort] || RECYCLE_SORT.newest!;
		list = list.slice().sort(sort.cmp);
		var total = list.length;
		var pages = Math.max(1, Math.ceil(total / PAGE_SIZE));
		if (RECYCLE.page > pages) {
			RECYCLE.page = pages;
		}
		var from = (RECYCLE.page - 1) * PAGE_SIZE;
		var pageItems = list.slice(from, from + PAGE_SIZE);

		var html = sortBarHtml([
			{ key: 'newest', label: '删除时间（新→旧）' },
			{ key: 'oldest', label: '删除时间（旧→新）' },
			{ key: 'name', label: '名称' }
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
		box!.innerHTML = html;

		box!.querySelectorAll('[data-recsort]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				RECYCLE.sort = (btn as HTMLElement).dataset.recsort || 'newest';
				RECYCLE.page = 1;
				renderRecycle();
			});
		});
		box!.querySelectorAll('[data-recpage]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				RECYCLE.page = parseInt((btn as HTMLElement).dataset.recpage || '1', 10) || 1;
				renderRecycle();
			});
		});

		box!.querySelectorAll('[data-restore]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				(btn as HTMLButtonElement).disabled = true;
				api('/api/v1/project/' + (btn as HTMLElement).dataset.restore + '/restore', 'POST').then(function () {
					toast('已恢复');
					renderRecycle();
					if (state.page === 'projects') {
						renderProjects();
					}
				}).catch(function (err: Error) {
					(btn as HTMLButtonElement).disabled = false;
					toast('恢复失败：' + err.message, true);
				});
			});
		});
	}).catch(function (err: Error) {
		box!.innerHTML = '<p class="mrf-hint">回收站加载失败：' + esc(err.message) + '</p>';
	});
}
