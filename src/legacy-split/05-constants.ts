// @ts-nocheck


import { esc } from '../utils/helpers';
var TASK_STATUS = { todo: '待办', doing: '进行中', done: '已完成' };
export var PROJ_STATUS = { planning: '规划中', active: '进行中', paused: '暂停', done: '已结清' };
var PROJ_PILL = { planning: 'mute', active: 'info', paused: 'wait', done: 'ok' };
export var BIZ_TYPES = {
	direct: '直租',
	saleback: '回租',
	operating: '经营性租赁',
	sublease: '转租赁'
};
export function pill(status?: any) {
	return '<span class="mrf-pill ' + ((PROJ_PILL as any)[status] || 'mute') + '">'
		+ esc((PROJ_STATUS as any)[status] || status) + '</span>';
}
export function projectTitle(p?: any) {
	return p.clientName || p.name;
}
