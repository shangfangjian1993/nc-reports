/**
 * 应用 Shell：DOM 锚点、全局状态解构、导航初始化、角色显示函数。
 *
 * 实现已拆到 nav-drawer.ts 和 role-helpers.ts，
 * 本文件保留为 re-export 枢纽，所有现有 import 路径不变。
 */

import { initAppState } from '../state/app-state';
import { initNavDrawer } from './nav-drawer';
import {
	scopeWord as _scopeWord,
	scopeTag as _scopeTag,
	roleNames as _roleNames,
	roleName as _roleName,
	roleLevelName as _roleLevelName,
} from './role-helpers';

export var root = document.getElementById('mrf') as HTMLElement | null;

const { state, ORG, ORG_ROOT, LEAVES, DEPT2, MY_DEPT3, MY_DEPT2, MY_DEPT_LABEL,
	ME, MY_ROLES, MULTI, SEES_ALL, AREA_L2, AREA_L3, SELF_DEPT, HAS_SELF,
	SCOPE_RANK, SCOPE, IS_SYSADMIN, CAN, MUST_REPORT, ROLES,
	leafNameOf, dept2OfLeaf, deptLabelOf, dept2Name, myDeptPath } = initAppState(root);

export { state, ORG, ORG_ROOT, LEAVES, DEPT2, MY_DEPT3, MY_DEPT2, MY_DEPT_LABEL,
	ME, MY_ROLES, MULTI, SEES_ALL, AREA_L2, AREA_L3, SELF_DEPT, HAS_SELF,
	SCOPE_RANK, SCOPE, IS_SYSADMIN, CAN, MUST_REPORT, ROLES,
	leafNameOf, dept2OfLeaf, deptLabelOf, dept2Name, myDeptPath };

initNavDrawer();

export var view = document.getElementById('mrf-view') as HTMLElement | null;

export function scopeWord(): string {
	return _scopeWord(MULTI, SEES_ALL, ME as Record<string, any>, SCOPE);
}

export function scopeTag(): string {
	return _scopeTag(MULTI, ME as Record<string, any>);
}

export function roleNames(): string {
	return _roleNames(ME as Record<string, any>);
}

export function roleName(id: string): string {
	return _roleName(id, ROLES);
}

export function roleLevelName(level: number): string {
	return _roleLevelName(level);
}
