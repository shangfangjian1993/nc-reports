import { esc } from '../utils/helpers';

export const TASK_STATUS: Record<string, string> = { todo: '待办', doing: '进行中', done: '已完成' };
export const PROJ_STATUS: Record<string, string> = { planning: '规划中', active: '进行中', paused: '暂停', done: '已结清' };
const PROJ_PILL: Record<string, string> = { planning: 'mute', active: 'info', paused: 'wait', done: 'ok' };
export const BIZ_TYPES: Record<string, string> = {
	direct: '直租',
	saleback: '回租',
	operating: '经营性租赁',
	sublease: '转租赁'
};

export function pill(status: string): string {
	return '<span class="mrf-pill ' + (PROJ_PILL[status] || 'mute') + '">'
		+ esc(PROJ_STATUS[status] || status) + '</span>';
}

export function projectTitle(p: { clientName?: string; name?: string }): string {
	return p.clientName || p.name || '';
}
