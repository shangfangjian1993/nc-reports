/**
 * 应用的共享状态与上下文。
 *
 * 这些值在启动时从 #mrf 的 data-* 推导出来（组织架构、岗位、权限位），
 * 之后只改属性、不整体重新赋值，所以可以让 legacy 解构成 const 使用。
 *
 * 从 legacy 原样搬来：推导规则（兼岗取并集、SCOPE_RANK 取最宽）不要改。
 */

export interface AppState {
	page: string;
	projectId: string;
	manager: boolean;
	uid: string;
	projectFormOpen: boolean;
	taskFormOpen: boolean;
	deptFilter: string;
	dept3Filter: string;
	projQuery: string;
	projSort: string;
	projPage: number;
	teamWeek?: string;
}

export function initAppState(root: HTMLElement | null) {
	if (!root) {
		const empty: AppState = {
			page: 'dashboard', projectId: '', manager: false, uid: '',
		projectFormOpen: false, taskFormOpen: false, deptFilter: 'all',
		dept3Filter: '', projQuery: '', projSort: 'updated', projPage: 1
		};
		const noop = () => '';
		return {
			state: empty, ORG: {}, ORG_ROOT: '', LEAVES: {}, DEPT2: [], MY_DEPT3: '', MY_DEPT2: '', MY_DEPT_LABEL: '',
			ME: { can: {} }, MY_ROLES: [], MULTI: false, SEES_ALL: false, AREA_L2: {}, AREA_L3: {}, SELF_DEPT: '', HAS_SELF: false,
			SCOPE_RANK: { none: 0, self: 1, dept3: 2, dept2: 3, root: 4 }, SCOPE: 'none', IS_SYSADMIN: false,
			CAN: { team: false, create: false, edit: 'none', del: false, configure: false, manage: false },
			MUST_REPORT: false, ROLES: [],
			leafNameOf: noop, dept2OfLeaf: noop, deptLabelOf: noop, dept2Name: noop, myDeptPath: noop
		};
	}

	const state: AppState = {
		page: root.dataset.page || 'dashboard',
		projectId: root.dataset.projectId || '',
		manager: root.dataset.manager === '1',
		uid: root.dataset.uid || '',
		projectFormOpen: false,
		taskFormOpen: false,
		deptFilter: 'all',
		dept3Filter: '',
		projQuery: '',
		projSort: 'updated',
		projPage: 1
	};

		/* ---------- 组织架构 ---------- */

		let ORG: Record<string, any> = {};
		try {
			ORG = JSON.parse(root.dataset.org || '{}') || {};
		} catch {
			ORG = {};
		}

		const ORG_ROOT = ORG.root || '华中业务部';
		const LEAVES = ORG.leaves || {};
		const DEPT2 = ORG.tree || [];
		const MY_DEPT3 = root.dataset.myDept || '';
		const MY_DEPT2 = root.dataset.myDept2 || '';
		const MY_DEPT_LABEL = root.dataset.myDeptLabel || '';

		function leafNameOf(id: string): string {
			return LEAVES[id] ? LEAVES[id].name : '';
		}

		function dept2OfLeaf(id: string): string {
			return LEAVES[id] ? LEAVES[id].dept2 : '';
		}

		function deptLabelOf(id: string): string {
			return LEAVES[id] ? LEAVES[id].name : '未分配';
		}

		function dept2Name(id: string): string {
			for (var i = 0; i < DEPT2.length; i++) {
				if (DEPT2[i].id === id) {
					return DEPT2[i].name;
				}
			}
			return '';
		}

		function myDeptPath(): string {
			if (!MY_DEPT2) {
				return '';
			}
			return ORG_ROOT + ' / ' + dept2Name(MY_DEPT2) + (MY_DEPT3 ? ' / ' + leafNameOf(MY_DEPT3) : '');
		}

		/* ---------- 我的岗位与权限 ---------- */

		let ME: Record<string, any> = {};
		try {
			ME = JSON.parse(root.dataset.role || '{}') || {};
		} catch {
			ME = {};
		}
		ME.can = ME.can || {};

		// 1.32.3 显示层并集：兼岗的人按各岗位范围的并集显示入口与范围（与后端 Policy「任一岗位允许即允许」一致），
		// 不再只看主岗。MY_ROLES 是各岗位；AREA_L2 / AREA_L3 是各岗位覆盖的省 / 三级部门；SEES_ALL = 有全辖岗位。
		const MY_ROLES = (ME.roles && ME.roles.length) ? ME.roles : [ME];
		const MULTI = MY_ROLES.length > 1;
		let SEES_ALL = false;
		const AREA_L2: Record<string, boolean> = {};
		const AREA_L3: Record<string, boolean> = {};
		let SELF_DEPT = '';
		let HAS_SELF = false;
		const SCOPE_RANK: Record<string, number> = { none: 0, self: 1, dept3: 2, dept2: 3, root: 4 };
		let widest = 'none';
		MY_ROLES.forEach(function (r: Record<string, any>) {
			var sc = r.scope || 'none';
			if ((SCOPE_RANK[sc] || 0) > (SCOPE_RANK[widest] || 0)) {
				widest = sc;
			}
			if (sc === 'root') {
				SEES_ALL = true;
			} else if (sc === 'dept2' && r.dept2) {
				AREA_L2[r.dept2] = true;
			} else if (sc === 'dept3' && r.dept3) {
				AREA_L3[r.dept3] = true;
			} else if (sc === 'self') {
				HAS_SELF = true;
				if (!SELF_DEPT && r.dept3) {
					SELF_DEPT = r.dept3;
				}
			}
		});
		// SCOPE = 各岗位里最宽的范围（决定「全辖 / 本省 / 本部门 / 本人」这类版式）；具体覆盖哪些省、部看 AREA_*
		const SCOPE = ME.scopeAll || (widest !== 'none' ? widest : (ME.scope || 'self'));
		const IS_SYSADMIN = ME.id === 'sysadmin';
		const CAN = {
			team: !!ME.can.team,
			create: !!ME.can.create,
			edit: ME.can.edit || 'none',
			del: !!ME.can.delete,
			configure: !!ME.can.configure,
			manage: !!ME.can.manage
		};
		// 1.32.1：只有客户经理、业务主管需要写周报（后端口径 Role::mustReport，随 data-role 下发）
		const MUST_REPORT = ME.mustReport === undefined ? !IS_SYSADMIN : !!ME.mustReport;
		let ROLES: Array<Record<string, any>> = [];
		try {
			ROLES = JSON.parse(root.dataset.roles || '[]') || [];
		} catch {
			ROLES = [];
		}

	return {
		state, ORG, ORG_ROOT, LEAVES, DEPT2, MY_DEPT3, MY_DEPT2, MY_DEPT_LABEL,
		ME, MY_ROLES, MULTI, SEES_ALL, AREA_L2, AREA_L3, SELF_DEPT, HAS_SELF,
		SCOPE_RANK, SCOPE, IS_SYSADMIN, CAN, MUST_REPORT, ROLES,
		// 组织辅助函数依赖上面的 LEAVES / DEPT2，所以一起返回
		leafNameOf, dept2OfLeaf, deptLabelOf, dept2Name, myDeptPath
	};
}
