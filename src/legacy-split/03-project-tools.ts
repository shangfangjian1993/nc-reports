import { shared } from '../state/shared';
import { esc } from '../utils/helpers';
import { STAGE_INDEX } from '../utils/stage';
import { deptLabelOf } from './01-shell';
import { BIZ_TYPES } from './05-constants';

interface Project {
	id?: number | string;
	name?: string;
	clientName?: string;
	assetDesc?: string;
	ownerName?: string;
	description?: string;
	deptId?: string;
	bizType?: string;
	stage?: string;
	amount?: number;
	updatedAt?: number;
}

interface SortDef {
	label: string;
	cmp: (a: Project, b: Project) => number;
}

export const PROJ_SORT: Record<string, SortDef> = {
	updated: { label: '最近更新', cmp: function (a, b) { return (b.updatedAt || 0) - (a.updatedAt || 0); } },
	amount: { label: '金额从大到小', cmp: function (a, b) { return (b.amount || 0) - (a.amount || 0); } },
	name: { label: '按名称', cmp: function (a, b) { return String(a.name || '').localeCompare(String(b.name || ''), 'zh-CN'); } },
	stage: { label: '按阶段', cmp: function (a, b) { return (STAGE_INDEX[b.stage || ''] || 0) - (STAGE_INDEX[a.stage || ''] || 0); } },
	client: { label: '按客户', cmp: function (a, b) {
		var ca = String(a.clientName || '').trim() || '\uffff';
		var cb = String(b.clientName || '').trim() || '\uffff';
		var r = ca.localeCompare(cb, 'zh-CN');
		return r !== 0 ? r : (b.updatedAt || 0) - (a.updatedAt || 0);
	} }
};

export const PAGE_SIZE = 20;
export const DASH_PROJECTS = 8;

export function matchSearch(p: Project, q: string): boolean {
	if (!q) {
		return true;
	}
	var hay = [
		p.name, p.clientName, p.assetDesc, p.ownerName,
		p.description, deptLabelOf(p.deptId || ''), BIZ_TYPES[p.bizType || '']
	].join(' ').toLowerCase();
	return hay.indexOf(q.toLowerCase()) >= 0;
}

shared.LINK_PROJECTS = [];

export function projectOptions(current?: string | number): string {
	var html = '<option value="">不关联</option>';
	(shared.LINK_PROJECTS as Project[]).forEach(function (p) {
		var label = p.name || ('项目 ' + p.id);
		if (p.clientName) {
			label += ' · ' + p.clientName;
		}
		html += '<option value="' + esc(p.id) + '"' + (String(current) === String(p.id) ? ' selected' : '') + '>'
			+ esc(label) + '</option>';
	});
	return html;
}
