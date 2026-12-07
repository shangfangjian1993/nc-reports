/**
 * 项目阶段：顺序、名称、标签样式。常量与函数都从 legacy 搬来，语义不变。
 */

export interface Stage {
	key: string;
	label: string;
}

export const STAGES: Stage[] = [
	{ key: 'reserve', label: '储备' },
	{ key: 'initiate', label: '立项' },
	{ key: 'dd', label: '尽调' },
	{ key: 'risk', label: '风审' },
	{ key: 'approve', label: '审批' },
	{ key: 'sign', label: '签约' },
	{ key: 'fund', label: '起租' },
	{ key: 'post', label: '租后' }
];

export const STAGE_INDEX: Record<string, number> = {};
STAGES.forEach(function (s, i) {
	STAGE_INDEX[s.key] = i;
});

export function stageIndex(key: string): number {
	return STAGE_INDEX[key] === undefined ? 0 : STAGE_INDEX[key];
}

export function stageLabel(key: string): string {
	return STAGES[STAGE_INDEX[key] || 0]!.label;
}

export function stagePill(key: string): string {
	// 储备=灰 · 立项/尽调=蓝 · 风审/审批=橙 · 签约/起租=绿 · 租后=青
	var cls = 'stage-' + (STAGE_INDEX[key] !== undefined ? key : 'reserve');
	return '<span class="mrf-pill ' + cls + '">' + stageLabel(key) + '</span>';
}
