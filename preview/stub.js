/* 预览壳的桩数据：字段形状严格对齐生产 API 的返回。
   改前端时先在这里跑，比部署快得多，也不怕把生产搞坏。 */
(function () {
	'use strict';

	var ORG_TREE = [
		{id: 'hb', name: '湖北业务部', children: [
			{id: 'hb1', name: '湖北一部'},
			{id: 'hb2', name: '湖北二部'},
			{id: 'hb3', name: '湖北三部'}
		]},
		{id: 'he', name: '河南业务部', children: [
			{id: 'he1', name: '河南一部'},
			{id: 'he2', name: '河南二部'}
		]},
		{id: 'hu', name: '湖南业务部', children: [
			{id: 'hu1', name: '湖南一部'},
			{id: 'hu2', name: '湖南二部'}
		]},
		{id: 'jx', name: '江西业务部', children: [
			{id: 'jx1', name: '江西一部'},
			{id: 'jx2', name: '江西二部'}
		]}
	];

	var ROLES = [
		{id: 'sysadmin', name: '系统管理员', level: 1, scope: 'root', duty: '维护组织、岗位与人员配置，不参与业务',
			can: {team: true, create: false, edit: 'none', delete: false, configure: true, manage: true}, groups: [], group: '', fixed: true},
		{id: 'gm', name: '总经理', level: 1, scope: 'root', duty: '全辖经营、审批与人事',
			can: {team: true, create: true, edit: 'all', delete: true, configure: true, manage: true}, groups: ['总经理'], group: '总经理', fixed: false},
		{id: 'gm_assist', name: '总经理助理', level: 1, scope: 'root', duty: '协助总经理督办全辖事项',
			can: {team: true, create: true, edit: 'all', delete: true, configure: true, manage: true}, groups: ['总经理助理'], group: '总经理助理', fixed: false},
		{id: 'ops', name: '运营经理', level: 1, scope: 'root', duty: '中后台运营，维护在管项目与投放台账',
			can: {team: true, create: true, edit: 'all', delete: false, configure: false, manage: false}, groups: ['运营经理'], group: '运营经理', fixed: false},
		{id: 'channel', name: '渠道经理', level: 1, scope: 'root', duty: '渠道与同业合作，全辖项目可见',
			can: {team: true, create: true, edit: 'own', delete: false, configure: false, manage: false}, groups: ['渠道经理'], group: '渠道经理', fixed: false},
		{id: 'director', name: '区域总监', level: 2, scope: 'dept2', duty: '本省经营指标与团队管理',
			can: {team: true, create: true, edit: 'dept2', delete: true, configure: false, manage: false}, groups: ['区域总监'], group: '区域总监', fixed: false},
		{id: 'supervisor', name: '业务主管', level: 3, scope: 'dept3', duty: '本部门项目推进与周报把关',
			can: {team: true, create: true, edit: 'dept3', delete: true, configure: false, manage: false}, groups: ['业务主管'], group: '业务主管', fixed: false},
		{id: 'am', name: '客户经理', level: 3, scope: 'self', duty: '自营客户拓展、项目推进与周报',
			can: {team: false, create: true, edit: 'own', delete: true, configure: false, manage: false}, groups: ['客户经理'], group: '客户经理', fixed: false}
	];

	var GROUP_PLAN = [
		{group: '总经理', role: '总经理', scope: '全辖'},
		{group: '总经理助理', role: '总经理助理', scope: '全辖'},
		{group: '渠道经理', role: '渠道经理', scope: '全辖'},
		{group: '运营经理', role: '运营经理', scope: '全辖'},
		{group: '区域总监-湖北业务部', role: '区域总监', scope: '湖北业务部'},
		{group: '业务主管-湖北一部', role: '业务主管', scope: '湖北一部'},
		{group: '客户经理', role: '客户经理', scope: '本人'}
	];

	var ORG = {
		root: '华中业务部',
		unassigned: '未分配',
		tree: ORG_TREE,
		leaves: {
			hb1: {id: 'hb1', name: '湖北一部', dept2: 'hb'},
			hb2: {id: 'hb2', name: '湖北二部', dept2: 'hb'},
			hb3: {id: 'hb3', name: '湖北三部', dept2: 'hb'},
			he1: {id: 'he1', name: '河南一部', dept2: 'he'},
			he2: {id: 'he2', name: '河南二部', dept2: 'he'},
			hu1: {id: 'hu1', name: '湖南一部', dept2: 'hu'},
			hu2: {id: 'hu2', name: '湖南二部', dept2: 'hu'},
			jx1: {id: 'jx1', name: '江西一部', dept2: 'jx'},
			jx2: {id: 'jx2', name: '江西二部', dept2: 'jx'}
		}
	};

	// 相对日期：n 天后（n 可以是负数）。预览数据用它生成「下周」的动作日期，
	// 这样不管哪天打开预览，下周动作都还落在下周。
	function dayOffset(n) {
		var d = new Date();
		d.setDate(d.getDate() + n);
		var m = String(d.getMonth() + 1);
		var day = String(d.getDate());
		if (m.length < 2) {
			m = '0' + m;
		}
		if (day.length < 2) {
			day = '0' + day;
		}
		return d.getFullYear() + '-' + m + '-' + day;
	}

	// 下周的下标（周一=0），用来造「落在下周」的日期
	function nextWeekOffset(i) {
		var now = new Date();
		var dow = (now.getDay() + 6) % 7;
		return 7 - dow + i;
	}

	// 空数据模式：?empty=1，用来验证空状态 CTA
	var EMPTY_MODE = new URLSearchParams(location.search).get('empty') === '1';

	var PROJECTS = [
		{id: 1, name: '数控加工中心直租（示例）', description: '', ownerId: 'liujun', ownerName: '刘军', status: 'active',
			clientName: '华中精密制造', bizType: 'direct', assetDesc: '五轴数控加工中心 3 台', amount: 5000, termMonths: 36,
			rate: 4.85, stage: 'dd', nextAction: '等待补充近三年审计报告', nextDate: dayOffset(nextWeekOffset(1)), deptId: 'hb3',
			reviewStatus: '', reviewNote: '', reviewerId: '', reviewedAt: 0, taskTotal: 4, taskDone: 1, progress: 25,
			updatedAt: 1796020000},
		{id: 2, name: '医疗器械供应链回租', description: '', ownerId: 'liukang', ownerName: '刘康', status: 'active',
			clientName: '康泰医疗', bizType: 'saleback', assetDesc: '医用影像设备', amount: 3200, termMonths: 24,
			rate: 5.2, stage: 'approve', nextAction: '等待风审结论', nextDate: dayOffset(nextWeekOffset(3)), deptId: 'hb3',
			reviewStatus: '', reviewNote: '', reviewerId: '', reviewedAt: 0, taskTotal: 3, taskDone: 2, progress: 67,
			updatedAt: 1796021000},
		{id: 3, name: '食品冷链仓储经营租赁', description: '', ownerId: 'liuzhuo', ownerName: '刘卓', status: 'active',
			clientName: '鲜达物流', bizType: 'operating', assetDesc: '冷库 8000 平米', amount: 1800, termMonths: 60,
			rate: 6.1, stage: 'reserve', nextAction: '补充抵押物评估', nextDate: '', deptId: 'hb3',
			reviewStatus: '', reviewNote: '', reviewerId: '', reviewedAt: 0, taskTotal: 2, taskDone: 0, progress: 0,
			updatedAt: 1796022000},
		{id: 4, name: '产业园标准厂房转租赁', description: '', ownerId: 'zhaoxin', ownerName: '赵鑫', status: 'active',
			clientName: '光谷产业园', bizType: 'sublease', assetDesc: '标准厂房 12000 平米', amount: 7600, termMonths: 48,
			rate: 5.6, stage: 'fund', nextAction: '等待放款', nextDate: dayOffset(1), deptId: 'hb3',
			reviewStatus: '', reviewNote: '', reviewerId: '', reviewedAt: 0, taskTotal: 5, taskDone: 4, progress: 80,
			updatedAt: 1796023000}
	];

	// 演示数据：凑够 25 个项目，用来验证分页
	for (var i = 5; i <= 25; i++) {
		PROJECTS.push({
			id: i, name: '演示项目 ' + i + ' · 某某设备融资租赁', description: '',
			ownerId: 'liujun', ownerName: '刘军', status: 'active',
			clientName: '演示客户 ' + i, bizType: ['direct', 'saleback', 'operating', 'sublease'][i % 4],
			assetDesc: '设备一批', amount: 1000 + i * 137, termMonths: 24 + (i % 4) * 12,
			rate: 4.5 + (i % 5) * 0.2, stage: ['reserve', 'initiate', 'dd', 'risk', 'approve', 'sign', 'fund', 'post'][i % 8],
			nextAction: '', nextDate: '', deptId: 'hb3',
			reviewStatus: '', reviewNote: '', reviewerId: '', reviewedAt: 0,
			taskTotal: i % 5, taskDone: i % 3, progress: (i % 5) ? Math.round((i % 3) * 100 / (i % 5)) : 0,
			updatedAt: 1796020000 + i * 1000
		});
	}

	var MEMBERS = [
		{uid: 'liujun', name: '刘军', dept3: 'hb3', dept2: 'hb', deptName: '湖北三部', roleId: 'am', roleName: '客户经理', roleLevel: 3, roleLabel: '湖北三部 · 客户经理', scope: 'self'},
		{uid: 'liukang', name: '刘康', dept3: 'hb3', dept2: 'hb', deptName: '湖北三部', roleId: 'am', roleName: '客户经理', roleLevel: 3, roleLabel: '湖北三部 · 客户经理', scope: 'self'},
		{uid: 'liuzhuo', name: '刘卓', dept3: 'hb3', dept2: 'hb', deptName: '湖北三部', roleId: 'am', roleName: '客户经理', roleLevel: 3, roleLabel: '湖北三部 · 客户经理', scope: 'self'},
		{uid: 'zhaoxin', name: '赵鑫', dept3: 'hb3', dept2: 'hb', deptName: '湖北三部', roleId: 'am', roleName: '客户经理', roleLevel: 3, roleLabel: '湖北三部 · 客户经理', scope: 'self'},
		{uid: 'zhouchenglin', name: '周承霖', dept3: 'hb3', dept2: 'hb', deptName: '湖北三部', roleId: 'supervisor', roleName: '业务主管', roleLevel: 3, roleLabel: '湖北三部 · 业务主管', scope: 'dept3'},
		{uid: 'yanqiliang', name: '严其良', dept3: '', dept2: 'he', deptName: '河南业务部', roleId: 'director', roleName: '区域总监', roleLevel: 2, roleLabel: '河南业务部 · 区域总监', scope: 'dept2'},
		{uid: 'chenfei', name: '陈飞', dept3: '', dept2: '', deptName: '华中业务部', roleId: 'gm', roleName: '总经理', roleLevel: 1, roleLabel: '华中业务部 · 总经理', scope: 'root'},
		{uid: 'wangyingjie', name: '王英杰', dept3: '', dept2: '', deptName: '华中业务部', roleId: 'gm_assist', roleName: '总经理助理', roleLevel: 1, roleLabel: '华中业务部 · 总经理助理', scope: 'root'}
	];

	var ROSTER = MEMBERS.map(function (m) {
		return {
			uid: m.uid, name: m.name, dept3: m.dept3, dept2: m.dept2, deptLabel: m.deptName,
			roleId: m.roleId, roleName: m.roleName, roleLabel: m.roleLabel, scope: m.scope,
			scopeLabel: {root: '全辖', dept2: '本省', dept3: '本部门', self: '本人'}[m.scope],
			inPool: true, groups: [m.roleName], isAdmin: false
		};
	}).concat([{
		uid: 'admin', name: 'admin', dept3: '', dept2: '', deptLabel: '华中业务部',
		roleId: 'sysadmin', roleName: '系统管理员', roleLabel: '华中业务部 · 系统管理员', scope: 'root',
		scopeLabel: '全辖', inPool: true, groups: ['admin'], isAdmin: true
	}]);

	// 演示数据：凑够 30 人，用来验证人员归属表的分页（每页 20 条）
	var DEMO_DEPTS = [
		{dept3: 'hb1', dept2: 'hb', deptLabel: '湖北业务部 · 湖北一部'},
		{dept3: 'hb2', dept2: 'hb', deptLabel: '湖北业务部 · 湖北二部'},
		{dept3: 'jx1', dept2: 'jx', deptLabel: '江西业务部 · 江西一部'},
		{dept3: '', dept2: '', deptLabel: '未分配'}
	];
	var DEMO_ROLES = [
		{roleId: 'am', roleName: '客户经理', scope: 'self', scopeLabel: '本人'},
		{roleId: 'supervisor', roleName: '业务主管', scope: 'dept3', scopeLabel: '本部门'},
		{roleId: 'director', roleName: '区域总监', scope: 'dept2', scopeLabel: '本省'},
		{roleId: 'none', roleName: '未分岗位', scope: 'none', scopeLabel: '无'}
	];
	for (var di = 1; di <= 25; di++) {
		var d = DEMO_DEPTS[di % DEMO_DEPTS.length];
		var r = DEMO_ROLES[di % DEMO_ROLES.length];
		ROSTER.push({
			uid: 'demo' + di, name: '演示人员 ' + (100 + di),
			dept3: d.dept3, dept2: d.dept2, deptLabel: d.deptLabel,
			roleId: r.roleId, roleName: r.roleName, roleLabel: d.deptLabel + ' · ' + r.roleName,
			scope: r.scope, scopeLabel: r.scopeLabel,
			inPool: di % 7 !== 0, groups: [r.roleName], isAdmin: false
		});
	}

	// 周投放目标（万元）：按三级部门 id
	var TARGETS = {hb3: 800, hb1: 400};

	/**
	 * 达成率：口径与后端 Target::rateFor 一致 ——
	 * 目标只配在三级部门，实际投放也只取这批部门（省行是下属之和，混进来会重复算）。
	 */
	function targetRate(role) {
		var me = meFor(role);
		var rows = deptBoard();
		var scope = me.scope;
		var target = 0;
		var actual = 0;
		var count = 0;
		rows.forEach(function (r) {
			if (!r.id || r.level !== 3 || TARGETS[r.id] === undefined) {
				return;
			}
			if (scope === 'dept2' && r.parent !== me.dept2) {
				return;
			}
			if ((scope === 'dept3' || scope === 'self') && r.id !== me.dept3) {
				return;
			}
			if (scope !== 'root' && scope !== 'dept2' && scope !== 'dept3' && scope !== 'self') {
				return;
			}
			target += TARGETS[r.id];
			actual += r.weekInvest;
			count++;
		});
		if ((scope === 'self' || scope === 'dept3') && !me.dept3) {
			target = 0;
			actual = 0;
			count = 0;
		}
		return {
			target: target,
			actual: actual,
			rate: target > 0 ? Math.round(actual * 100 / target) : 0,
			hasTarget: target > 0,
			scope: scope,
			label: {root: '全辖', dept2: '本省', dept3: '本部门', self: '我的部门'}[scope] || '',
			deptCount: count
		};
	}

	function deptBoard() {
		function blank(id, name, level, parent) {
			return {id: id, name: name, level: level, parent: parent, members: 0, submitted: 0,
				projectCount: 0, reserveCount: 0, reserveAmount: 0, pipelineCount: 0, pipelineAmount: 0,
				activeCount: 0, activeAmount: 0, weekInvest: 0, weekLease: 0,
				prevInvest: 0, prevLease: 0, prevSubmitted: 0};
		}
		var rows = {};
		ORG_TREE.forEach(function (l2) {
			rows[l2.id] = blank(l2.id, l2.name, 2, '');
			l2.children.forEach(function (l3) {
				rows[l3.id] = blank(l3.id, l3.name, 3, l2.id);
			});
		});
		rows[''] = blank('', '未分配', 2, '');
		MEMBERS.forEach(function (m) {
			if (m.dept3 && rows[m.dept3]) {
				rows[m.dept3].members++;
			}
			if (m.dept2 && rows[m.dept2]) {
				rows[m.dept2].members++;
			}
		});
		PROJECTS.forEach(function (p) {
			var r = rows[p.deptId];
			if (!r) {
				return;
			}
			r.projectCount++;
			if (p.stage === 'reserve') {
				r.reserveCount++;
				r.reserveAmount += p.amount;
			} else if (p.stage === 'post') {
				r.activeCount++;
				r.activeAmount += p.amount;
			} else {
				r.pipelineCount++;
				r.pipelineAmount += p.amount;
			}
		});
		rows.hb3.submitted = 2;
		rows.hb3.weekInvest = 860;
		rows.hb3.weekLease = 3;
		rows.hb3.prevInvest = 700;
		rows.hb3.prevLease = 2;
		// 二级部门（总经理看板显示这一级）：涨 / 跌 / 新增各一个
		rows.hb.weekInvest = 860;
		rows.hb.prevInvest = 700;
		rows.jx.weekInvest = 90;
		rows.he.submitted = 0;
		rows.he.prevInvest = 150;
		rows.hu.submitted = 1;
		rows.hu.weekInvest = 320;
		rows.hu.prevInvest = 380;
		return Object.keys(rows).map(function (k) {
			return rows[k];
		});
	}

	function portfolio() {
		var out = {reserveAmount: 0, reserveCount: 0, pipelineAmount: 0, pipelineCount: 0,
			activeAmount: 0, activeCount: 0, byStage: {}};
		PROJECTS.forEach(function (p) {
			if (!out.byStage[p.stage]) {
				out.byStage[p.stage] = {count: 0, amount: 0};
			}
			out.byStage[p.stage].count++;
			out.byStage[p.stage].amount += p.amount;
			if (p.stage === 'reserve') {
				out.reserveAmount += p.amount;
				out.reserveCount++;
			} else if (p.stage === 'post') {
				out.activeAmount += p.amount;
				out.activeCount++;
			} else {
				out.pipelineAmount += p.amount;
				out.pipelineCount++;
			}
		});
		return out;
	}

	var REPORTS = {
		liujun: {id: 1, userId: 'liujun', weekKey: '2026-W49', doneText: '数控加工中心直租\t补充审计报告\t2026-12-05',
			planText: '医疗器械项目\t推进尽调\t2026-12-08', riskText: '食品冷链项目回款压力大', needText: '需要风控支持',
			mood: '有风险', investAmount: 860, leaseCount: 3, approveCount: 1, visitCount: 5,
			visitText: '华中精密制造\t李经理\t下周三出方案\n康泰医疗\t王总\t等待补件',
			leaseText: '鲜达物流\t1800\t2026-11-28', nextLeaseCount: 2, nextLeaseAmount: 4200,
			nextLeaseText: '光谷产业园\t7600\t2026-12-20', updatedAt: 1796020000, submittedAt: 1796020000, lockState: 0},
		liukang: {id: 2, userId: 'liukang', weekKey: '2026-W49', doneText: '', planText: '', riskText: '', needText: '',
			mood: '正常', investAmount: 320, leaseCount: 1, approveCount: 0, visitCount: 3,
			visitText: '康泰医疗\t王总\t补材料', leaseText: '', nextLeaseCount: 0, nextLeaseAmount: 0, nextLeaseText: '',
			updatedAt: 1796021000, submittedAt: 0, lockState: 0}
	};

	function roleFor(id) {
		for (var i = 0; i < ROLES.length; i++) {
			if (ROLES[i].id === id) {
				return ROLES[i];
			}
		}
		return ROLES[7];
	}

	function meFor(id) {
		var r = roleFor(id);
		return {
			id: r.id, name: r.name, level: r.level, scope: r.scope, duty: r.duty,
			dept3: id === 'zhouchenglin' ? 'hb3' : '', dept2: id === 'yanqiliang' ? 'he' : '',
			deptLabel: r.scope === 'root' ? '华中业务部' : (id === 'yanqiliang' ? '河南业务部' : '湖北三部'),
			scopeLabel: {root: '全辖', dept2: '本省', dept3: '本部门', self: '本人'}[r.scope],
			label: r.name, uid: id, displayName: id, hint: '预览桩数据',
			can: r.can
		};
	}

	function dashboard(role) {
		var me = meFor(role);
		var mine = REPORTS.liujun || {};
		return {
			week: {key: '2026-W49', label: '第 49 周 · 11/23 - 11/29'},
			myReport: role === 'liujun' ? mine : (role === 'am' ? mine : null),
			myLock: {state: 0, locked: false, label: '草稿', hint: '还没正式提交。', deadline: 1796086800, submitted: false},
			team: {total: 6, submitted: 3, pending: [{uid: 'zhaoxin', name: '赵鑫'}]},
			weekStats: {
				invest: 1180, lease: 4, approve: 1, visit: 8,
				prev: {invest: 920, lease: 3, approve: 2, visit: 6, reporters: 3},
				prevWeek: '2026-W48'
			},
			portfolio: portfolio(),
			depts: deptBoard(),
			target: targetRate(role),
			myTasks: [
				{id: 1, projectId: 1, title: '补充近三年审计报告', status: 'doing', priority: 1, dueDate: '2026-12-05', projectName: '数控加工中心直租'},
				{id: 2, projectId: 2, title: '整理抵押物清单', status: 'todo', priority: 0, dueDate: '2026-12-03', projectName: '医疗器械供应链回租'}
			],
			doneThisWeek: [{id: 3, projectId: 1, title: '客户回访', status: 'done', dueDate: '', projectName: '数控加工中心直租'}],
			projects: EMPTY_MODE ? [] : PROJECTS,
			isManager: !!me.can.team,
			myDept: {dept3: me.dept3, dept2: me.dept2, label: me.deptLabel},
			me: me,
			roleCounts: {gm: 1, gm_assist: 1, director: 1, supervisor: 1, am: 4}
		};
	}

	function teamApi(role) {
		var rows = MEMBERS.map(function (m) {
			var r = REPORTS[m.uid] || null;
			return {
				uid: m.uid, name: m.name, dept3: m.dept3, dept2: m.dept2, deptName: m.deptName,
				roleId: m.roleId, roleName: m.roleName, roleLevel: m.roleLevel,
				submitted: !!r, report: r,
				lock: {state: 0, locked: false, label: r ? '已提交' : '未提交', hint: '', deadline: 0, submitted: !!r}
			};
		});
		return {week: {key: '2026-W49', label: '第 49 周 · 11/23 - 11/29'}, rows: rows,
			total: rows.length, submitted: 2, scope: 'root', scopeLabel: '全辖'};
	}

	function orgApi() {
		return {
			root: '华中业务部',
			hq: EMPTY_MODE ? [] : [{uid: 'chenfei', name: '陈飞', roleName: '总经理', roleLabel: '华中业务部 · 总经理', deptName: '华中业务部'}],
			depts: ORG_TREE.map(function (l2) {
				return {
					id: l2.id, name: l2.name,
					directors: l2.id === 'he' ? [{uid: 'yanqiliang', name: '严其良', roleName: '区域总监', roleLabel: '河南业务部 · 区域总监', deptName: '河南业务部'}] : [],
					members: [],
					children: l2.children.map(function (l3) {
						return {
							id: l3.id, name: l3.name,
							supervisors: l3.id === 'hb3' ? [{uid: 'zhouchenglin', name: '周承霖', roleName: '业务主管', roleLabel: '湖北三部 · 业务主管', deptName: '湖北三部'}] : [],
							members: l3.id === 'hb3' ? MEMBERS.filter(function (m) {
								return m.dept3 === 'hb3' && m.roleId === 'am';
							}).map(function (m) {
								return {uid: m.uid, name: m.name, roleName: m.roleName, roleLabel: m.roleLabel, deptName: m.deptName};
							}) : []
						};
					})
				};
			}),
			unassigned: [{uid: 'yangyiqun', name: '杨毅群', roleName: '运营经理', roleLabel: '华中业务部 · 运营经理', deptName: '华中业务部'}],
			total: MEMBERS.length,
			roles: {gm: 1, gm_assist: 1, director: 1, supervisor: 1, am: 4}
		};
	}

	function projectApi(id) {
		var p = null;
		PROJECTS.forEach(function (x) {
			if (String(x.id) === String(id)) {
				p = x;
			}
		});
		p = p || PROJECTS[0];
		return {
			project: p,
			tasks: EMPTY_MODE ? [] : [
				{id: 1, projectId: p.id, title: '补充近三年审计报告', description: '', assigneeId: 'liujun', assigneeName: '刘军', status: 'doing', priority: 1, dueDate: '2026-12-05'},
				{id: 2, projectId: p.id, title: '客户回访', description: '', assigneeId: 'liukang', assigneeName: '刘康', status: 'done', priority: 0, dueDate: ''}
			],
			members: MEMBERS,
			canEdit: true, canDelete: true, canManage: true,
			mentions: [
				{weekKey: '2026-W49', weekLabel: '第 49 周 · 11/23 - 11/29', userId: 'liujun', userName: '刘军',
					field: 'visitText', fieldLabel: '本周拜访', text: '华中精密制造 · 李经理 · 下周三出方案'},
				{weekKey: '2026-W48', weekLabel: '第 48 周 · 11/16 - 11/22', userId: 'liukang', userName: '刘康',
					field: 'leaseText', fieldLabel: '本周起租', text: '康泰医疗 · 3200 · 2026-11-22'}
			],
			audit: [
				{id: 1, entity: 'project', entityId: p.id, action: 'stage', actorId: 'chenfei', actorName: '陈飞', detail: 'reserve → dd', createdAt: 1796020000},
				{id: 2, entity: 'project', entityId: p.id, action: 'create', actorId: 'liujun', actorName: '刘军', detail: p.name, createdAt: 1796019000}
			],
			timeline: [
				{id: 3, projectId: p.id, fromStage: 'dd', toStage: 'risk', note: '近三年审计报告已收到，资产负债率符合要求。', actorId: 'chenfei', actorName: '陈飞', createdAt: 1796021000},
				{id: 2, projectId: p.id, fromStage: 'initiate', toStage: 'dd', note: '客户同意进入尽调。', actorId: 'liujun', actorName: '刘军', createdAt: 1796020500},
				{id: 1, projectId: p.id, fromStage: 'reserve', toStage: 'initiate', note: '', actorId: 'liujun', actorName: '刘军', createdAt: 1796020000}
			],
			me: meFor('chenfei')
		};
	}

	function settingsApi() {
		return {
			config: {
				root: '华中业务部', creditDept: '信审经理', staffGroups: ['staff'],
				tree: ORG_TREE,
				targets: {hb3: 800, hb1: 400},
				roleGroups: {
					gm: ['总经理'], gm_assist: ['总经理助理'], channel: ['渠道经理'], ops: ['运营经理'],
					director: ['区域总监'], supervisor: ['业务主管'], am: ['客户经理']
				}
			},
			defaults: {}, custom: true, updatedAt: 1796020000,
			roles: ROLES, groupPlan: GROUP_PLAN, missingGroups: [],
			warnings: [],
			impact: {
				total: ROSTER.length, assigned: ROSTER.length - 3, noDept: 3, noRole: 1,
				byRole: {gm: 1, gm_assist: 1, director: 1, supervisor: 1, am: 4, sysadmin: 1},
				byDept: {hb3: 5},
				orphanProjects: [],
				noDeptMembers: [{uid: 'x', name: '某某', roleName: '客户经理', deptLabel: '未分配'}]
			},
			lockedIds: {hb3: 4}
		};
	}

	function rosterApi() {
		return {
			members: ROSTER,
			stats: {total: ROSTER.length, assigned: ROSTER.length - 3, noDept: 3, noRole: 1, noPool: 0, sysadmin: 1},
			unassigned: '未分配', creditDept: '信审经理'
		};
	}

	window.PREVIEW = {
		ORG: ORG,
		ROLES: ROLES,
		GROUP_PLAN: GROUP_PLAN,
		handle: function (path, role) {
			// 前端统一走 /api/v1，这里剥掉前缀，下面的匹配逻辑保持简洁
			path = String(path || '').replace(/^\/api\/v1(?=\/)/, '/api');
			if (path.indexOf('/api/dashboard') === 0) {
				return dashboard(role);
			}
			if (path.indexOf('/api/team') === 0) {
				return teamApi(role);
			}
			if (path.indexOf('/api/org') === 0) {
				return orgApi();
			}
			if (path.indexOf('/api/project/') === 0 && path.indexOf('/audit') < 0) {
				return projectApi(path.split('/').pop());
			}
			if (path.indexOf('/api/projects/deleted') === 0) {
				// 几条不同删除时间的，验证排序
				return {projects: [
					{id: 9, name: '已删除的测试项目', clientName: '某某公司', amount: 1200, deletedAt: 1796020000, deletedByName: '陈飞'},
					{id: 11, name: '甲字项目', clientName: '甲公司', amount: 800, deletedAt: 1796010000, deletedByName: '刘军'},
					{id: 12, name: '乙字项目', clientName: '乙公司', amount: 600, deletedAt: 1796030000, deletedByName: '刘康'},
					{id: 13, name: '丙字项目', clientName: '丙公司', amount: 400, deletedAt: 1796000000, deletedByName: '赵鑫'}
				]};
			}
			if (path.indexOf('/api/settings') === 0) {
				return settingsApi();
			}
			if (path.indexOf('/api/roster') === 0) {
				return rosterApi();
			}
			if (path.indexOf('/api/members') === 0) {
				return {members: MEMBERS};
			}
			if (path.indexOf('/api/reports') === 0) {
				// 造 45 条历史，用来验证分页
				var q = new URLSearchParams(path.split('?')[1] || '');
				var limit = parseInt(q.get('limit') || '20', 10);
				var offset = parseInt(q.get('offset') || '0', 10);
				var total = 45;
				var list = [];
				for (var i = offset; i < Math.min(offset + limit, total); i++) {
					var wk = 49 - i;
					var year = wk > 0 ? 2026 : 2025;
					var w = wk > 0 ? wk : wk + 52;
					var key = year + '-W' + String(w).padStart(2, '0');
					list.push({
						id: 100 + i, userId: 'liujun', weekKey: key,
						label: '第 ' + w + ' 周 · 示例',
						investAmount: (i % 5) * 320, leaseCount: i % 3,
						doneText: '示例内容 ' + i, planText: '', riskText: '', needText: '',
						visitText: '', leaseText: '', nextLeaseText: '',
						mood: '正常', visitCount: 0, approveCount: 0,
						nextLeaseCount: 0, nextLeaseAmount: 0, updatedAt: 1796020000 - i * 1000,
						submittedAt: 1796020000 - i * 1000, lockState: 0
					});
				}
				return {reports: list, current: '2026-W49', total: total, limit: limit, offset: offset};
			}
			if (path.indexOf('/api/report/deleted') === 0) {
				return {reports: [], total: 0};
			}
			return {ok: true};
		}
	};
})();
