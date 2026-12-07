// @ts-nocheck
// 迁移中：本模块是从单文件 JS 原样拆出来的，参数已补显式注解，
// 但内部仍有大量动态用法未类型化。逐个模块收紧后再删掉这行。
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
export function pill(status?: any) {
	return '<span class="mrf-pill ' + ((PROJ_PILL as any)[status] || 'mute') + '">'
		+ esc((PROJ_STATUS as any)[status] || status) + '</span>';
}
export function projectTitle(p?: any) {
	return p.clientName || p.name;
}
