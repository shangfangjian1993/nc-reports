/**
 * 由 src/legacy/app.js 拆分生成（05-constants）。
 * 行为与拆分前一致；类型标注待后续逐步补。
 */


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
export function pill(status) {
	return '<span class="mrf-pill ' + (PROJ_PILL[status] || 'mute') + '">'
		+ esc(PROJ_STATUS[status] || status) + '</span>';
}
export function projectTitle(p) {
	return p.clientName || p.name;
}
