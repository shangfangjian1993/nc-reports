/**
 * 角色与范围的显示辅助函数。
 *
 * 从 01-shell.ts 拆出，由 01-shell re-export，现有 import 路径不变。
 */

const SCOPE_WORD: Record<string, string> = { root: '全辖', dept2: '本省', dept3: '本部门', self: '我', none: '无' };

export function scopeWord(MULTI: boolean, SEES_ALL: boolean, ME: Record<string, any>, SCOPE: string): string {
	if (MULTI && !SEES_ALL && ME.areaLabel) {
		return ME.areaLabel;
	}
	return SCOPE_WORD[SCOPE] || '';
}

export function scopeTag(MULTI: boolean, ME: Record<string, any>): string {
	if (MULTI && ME.areaLabel) {
		return ME.areaLabel;
	}
	return ME.scopeLabel || '';
}

export function roleNames(ME: Record<string, any>): string {
	return ME.names || ME.name || '未分配角色';
}

export function roleName(id: string, ROLES: Array<Record<string, any>>): string {
	for (var i = 0; i < ROLES.length; i++) {
		if (ROLES[i].id === id) {
			return ROLES[i].name;
		}
	}
	return '';
}

export function roleLevelName(level: number): string {
	const labels: Record<number, string> = { 1: '一级本部', 2: '二级省部', 3: '三级部门' };
	return labels[level] || '其他';
}
