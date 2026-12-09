import { gapsOf } from '../utils/gaps';
import { stageSummary } from '../views/stage-summary';

export { gapsOf, stageSummary };
import { fmtDate, isOverdue } from '../utils/datetime';
import { amt, num } from '../utils/format';
import { esc } from '../utils/helpers';
import { STAGES, stagePill } from '../utils/stage';
import { delta, emptyState } from '../utils/ui';
import { AREA_L2, CAN, IS_SYSADMIN, MULTI, MUST_REPORT, MY_ROLES, ORG_ROOT, SCOPE, SEES_ALL, dept2Name, deptLabelOf, roleName, scopeWord, view } from './01-shell';
import { DASH_PROJECTS, PROJ_SORT } from './03-project-tools';
import { api, kpiNum, setToolbar, url, loadError } from './04-utils';
import { BIZ_TYPES, projectTitle } from './05-constants';
export function renderDashboard() {
	const v = view;
	if (!v) { return; }
	v.innerHTML = '<div class="mrf-loading">正在加载…</div>';
	// 下一步动作（逾期 / 7 天内到期）：与概览数据并行取，失败不影响主面板
	Promise.all([
		api('/api/v1/dashboard'),
		api('/api/v1/projects/upcoming').catch(function () { return null; })
	]).then(function (res?: any) {
		var data = res[0];
		var upcoming = res[1];
		var report = data.myReport;
		var team = data.team || { total: 0, submitted: 0, pending: [] };
		var stats = data.weekStats || { invest: 0, lease: 0, approve: 0, visit: 0 };
		var port = data.portfolio || {};
		var projects = data.projects || [];
		var tasks = data.myTasks || [];

		var html = '';

		if (IS_SYSADMIN) {
			html += '<section class="mrf-hero">';
			html += '<div class="mrf-hero-text">';
			// 周次在工具栏、岗位在侧栏，这里不再重复（1.32.4）
			html += '<h2>全辖概览</h2>';
			html += '<p>系统管理员不参与业务：这里只用于核对面板数据是否与配置一致，项目与周报由业务人员维护。</p>';
			html += '</div><div class="mrf-hero-actions">';
			html += '<a class="mrf-btn" href="' + url('/settings') + '">组织与人员配置</a>';
			html += '</div></section>';
		} else if (!MUST_REPORT) {
			// 不需要写周报的岗位（1.32.4）：不再单独出 hero —— 原来「本周团队汇报 5 / 13」与下面「提交进度」
			// 面板同一组数字出现三次；「查看团队周报」挪到提交进度面板头。范围内没有应交的人时给一句说明。
			if (!CAN.team) {
				html += '<div class="mrf-notice">你的岗位不需要填写周报（只有客户经理、业务主管需要）。</div>';
			} else if (!team.total) {
				html += '<div class="mrf-notice">你的岗位不需要填写周报；' + esc(scopeWord()) + '范围内也没有需要写周报的人（只有客户经理、业务主管需要）。</div>';
			}
		} else {
			// 已交只认正式提交过（后端 myLock.handedIn）；只存了草稿仍是「未提交」，
			// 草稿被封存或过了截止就作废（myLock.status === 'missing'），显示成没写（1.32.2）
			var myLock = data.myLock || {};
			var handedIn = myLock.handedIn !== undefined ? !!myLock.handedIn : !!(report && report.submittedAt);
			var isDraft = myLock.status ? myLock.status === 'draft' : (!!report && !handedIn);
			html += '<section class="mrf-hero' + (handedIn ? '' : ' is-todo') + '">';
			html += '<div class="mrf-hero-text">';
			html += '<h2>' + (handedIn ? '本周汇报已提交' : (isDraft ? '本周汇报只存了草稿，还没提交' : '本周汇报还没提交')) + '</h2>';
			// 已提交：只说状态（后端 myLock.hint），业绩数字只在下面 KPI 出现，不再重复（1.32.4）
			html += '<p>' + (handedIn
				? esc(myLock.hint || '已正式提交，截止前仍可修改。')
				: (isDraft ? '草稿不算已交，请在本周五 17:00 前正式提交' : '请在本周五 17:00 前填写本周业绩与项目推进情况')) + '</p>';
			html += '</div>';
			html += '<div class="mrf-hero-actions">';
			html += '<a class="mrf-btn" href="' + url('/report') + '">' + (handedIn ? '查看 / 修改' : (isDraft ? '继续填写并提交' : '去填写')) + '</a>';
			html += '</div></section>';

			// 第一次用：从来没交过周报的人给 3 步引导（不知道从哪开始）
			if (!data.hasAnyReport && !handedIn && !isDraft) {
				html += '<section class="mrf-hero mrf-onboard">';
				html += '<div class="mrf-hero-text">';
				html += '<h2>第一次填周报？三步就够</h2>';
				html += '<ol class="mrf-onboard-steps">';
				html += '<li><b>填数字</b>：本周拜访几家、投放多少、起租几笔——没有就填 0</li>';
				html += '<li><b>写明细</b>：每个客户一行，可以从项目里一键带入，也可以直接从 Excel 粘贴</li>';
				html += '<li><b>预览提交</b>：确认无误后点「提交汇报」，周五 17:00 截止</li>';
				html += '</ol>';
				html += '<p class="mrf-onboard-note">填一半可以先存草稿，下次打开接着填。</p>';
				html += '</div></section>';
			}
		}
		var businessUser = !IS_SYSADMIN;

		var mine = SCOPE === 'self';
		if (MY_ROLES.every(function (r?: any) { return r.id === 'am' && !r.dept3; })) {
			html += '<div class="mrf-notice">你还没有被分配到部门，当前只显示你本人主办的项目和周报。'
				+ '请联系管理员在「设置 → 人员归属」里把你归到部门（如「湖北一部」）；岗位由系统管理员添加。</div>';
		}

		/* ---- 业务 KPI：只放业务指标（金额/个数），不放进度类 ----
		   进度类（谁没交）已合并进「提交进度」板块，不再占 KPI 位。
		   空值不占位：全空就整格不出现，避免两个「—」占着最贵的视觉位置。 */
		var tg = data.target || {};
		var kpiCells = '';
		/* 顺序：先金额后个数 —— 两格金额并排，个数格单独收尾，
		   避免「万 / 个 / 万」交替出现读着跳 */
		if (stats.invest || tg.hasTarget) {
			kpiCells += '<div class="mrf-kpi">' + kpiNum(stats.invest, ' 万')
				+ '<span>' + (mine ? '我本周投放' : '本周' + scopeWord() + '投放')
				+ (stats.prev && stats.invest ? delta(stats.invest, stats.prev.invest, ' 万元') : '')
				+ '</span>' + (stats.lease ? '<em>起租 ' + num(stats.lease) + ' 笔</em>' : '')
				+ (tg.hasTarget ? '<div class="mrf-target-rate' + (tg.rate >= 100 ? ' is-ok' : '') + '">'
					// 分子写出来（1.32.4）：达成率按整个部门的已提交投放算，与上面「我 / 本省…投放」不一定是同一个数
					+ '<span class="mrf-tr-top"><b>目标达成 ' + tg.rate + '%</b>'
					+ '<em' + (tg.label ? ' title="达成率口径：' + esc(tg.label) + '"' : '') + '>'
					+ (mine && !MULTI ? '本部门' : '') + '已投 ' + amt(tg.actual) + ' / 目标 ' + num(tg.target) + ' 万</em></span>'
					+ '<i style="--mrf-rate:' + Math.min(100, Math.max(0, tg.rate)) + '%"></i>'
					// 兼岗（无全辖岗）：在进度条下单独一行写清口径覆盖哪些部门，避免和标题挤在一行
					+ (MULTI && !SEES_ALL && tg.label ? '<span class="mrf-tr-scope">口径：' + esc(tg.label) + '</span>' : '')
					+ '</div>' : '')
				+ '</div>';
		}
		if (port.activeAmount || port.activeCount) {
			kpiCells += '<div class="mrf-kpi">' + kpiNum(port.activeAmount, ' 万')
				+ '<span>' + (mine ? '我的在管资产' : '在管租赁资产') + '</span>'
				+ (port.activeCount ? '<em>' + num(port.activeCount) + ' 个项目</em>' : '') + '</div>';
		}
		if (port.pipelineCount) {
			kpiCells += '<div class="mrf-kpi">' + kpiNum(port.pipelineCount, ' 个')
				+ '<span>' + (mine ? '我在推进的项目' : '推进中的项目') + '</span>'
				+ (port.pipelineAmount ? '<em>' + num(port.pipelineAmount) + ' 万元</em>' : '') + '</div>';
		}
		if (kpiCells) {
			html += '<div class="mrf-kpis">' + kpiCells + '</div>';
		}

		/* ---- 管理视角：提交进度是一个完整板块（进度+部门分布+未提交名单） ---- */
		if (CAN.team) {
			html += submitProgress(team, data.depts || [], data.submitGaps);
		} else if (businessUser) {
			/* ---- 员工视角：唯一需要「我做动作」的板块提到最前 ---- */
			html += '<section class="mrf-panel mrf-taskpanel">';
			html += '<div class="mrf-panel-head"><h2>我的任务<span class="mrf-count">' + tasks.length + '</span></h2></div>';
			html += '<div class="mrf-panel-body">';
			if (!tasks.length) {
				html += '<p class="mrf-muted">暂时没有指派给你的任务。</p>';
			} else {
				html += '<div class="mrf-simple">';
				tasks.slice(0, 6).forEach(function (t?: any) {
					var over = isOverdue(t.dueDate);
					html += '<div class="mrf-simple-item"><div class="t">'
						+ '<b>' + esc(t.title) + '</b>'
						+ '<span>' + esc(t.projectName || '') + '</span></div>'
						+ (t.dueDate ? '<div class="when' + (over ? ' over' : '') + '">' + fmtDate(t.dueDate) + '</div>' : '')
						+ '</div>';
				});
				html += '</div>';
			}
			html += '</div></section>';
		}

		/* ---- 待办与逾期：填了「下一步动作」却过了日期的项目 ----
		   管理视角最该先看的就是这个；员工视角看自己负责的。 */
		html += upcomingPanel(upcoming);

		html += deptBoard(data.depts || []);

		html += '<div class="mrf-cols">';

		html += '<section class="mrf-panel">';
		// 概览只列最近更新的 8 个（1.32.4）：原来把可见项目全部再列一遍，与项目页完全重复
		var recent = projects.slice().sort(PROJ_SORT.updated!.cmp).slice(0, DASH_PROJECTS);
		html += '<div class="mrf-panel-head"><h2>' + (projects.length > DASH_PROJECTS ? '最近更新的项目' : (mine ? '我的租赁项目' : '租赁项目'))
			+ '</h2><a href="' + url('/projects') + '">全部项目（' + projects.length + '）</a></div>';
		html += '<div class="mrf-panel-body">';
		html += projects.length ? projectList(recent) : emptyState(
			'还没有项目',
			'把正在跟进的客户项目建在这里：填客户名和金额，汇报时能直接带入进展。',
			CAN.create ? '新建第一个项目' : ''
		);
		html += '</div></section>';

		html += '<aside class="mrf-side">';

		/* ---- 阶段分布：管理视角看盘子，员工视角看自己的项目结构 ---- */
		html += stageSummary(port);

		/* ---- 岗位构成：只在管理视角出现（员工看这个没有意义） ---- */
		if (CAN.team) {
			html += rolePanel(data.roleCounts || {});
		}

		html += '</aside></div>';

		setToolbar('概览', data.week ? data.week.label : '');
		v.innerHTML = html;
		bindProjectRows();
		// 概览页的「新建项目」：跳到项目页并自动打开新建表单（emptyState 按钮已 esc，此处绑定点击）
		var dashNew = v.querySelector('[data-empty-action]') as HTMLElement;
		if (dashNew) {
			dashNew.addEventListener('click', function () {
				window.location.href = url('/projects') + '?new=1';
			});
		}
	}).catch(function (err?: any) {
		loadError(err, renderDashboard);
	});
}
/**
 * 待办与逾期面板：overdue（已逾期，按天数标红）+ upcoming（7 天内到期）。
 * 两组都空就不出面板——没有待办的人不该看到一个空壳。
 */
function upcomingPanel(upcoming?: any) {
	if (!upcoming) {
		return '';
	}
	var overdue = upcoming.overdue || [];
	var soon = upcoming.upcoming || [];
	if (!overdue.length && !soon.length) {
		return '';
	}
	function row(p?: any, isLate?: any) {
		var when = p.nextDate ? fmtDate(p.nextDate) : '';
		var late = isLate
			? '<span class="mrf-late">' + (p.daysLate >= 30 ? '逾期 ' + p.daysLate + ' 天' : '逾期 ' + p.daysLate + ' 天') + '</span>'
			: '<span class="mrf-due">' + (p.nextDate === upcoming.today ? '今天' : when) + '</span>';
		return '<div class="mrf-simple-item mrf-upcoming-item' + (isLate ? ' is-late' : '') + '" data-project="' + p.id + '" role="link" tabindex="0">'
			+ '<div class="t"><b>' + esc(projectTitle(p)) + '</b>'
			+ '<span>' + esc(p.nextAction || '') + (p.ownerName ? ' · ' + esc(p.ownerName) : '') + '</span></div>'
			+ '<div class="when' + (isLate ? ' over' : '') + '">' + late + '</div>'
			+ '</div>';
	}
	var html = '<section class="mrf-panel mrf-upcoming">';
	html += '<div class="mrf-panel-head"><h2>待办与逾期<span class="mrf-count">'
		+ (overdue.length ? '<em class="is-late">' + overdue.length + ' 逾期</em>' : '')
		+ (soon.length ? (overdue.length ? ' · ' : '') + soon.length + ' 将至' : '')
		+ '</span></h2></div>';
	html += '<div class="mrf-panel-body"><div class="mrf-simple">';
	overdue.slice(0, 6).forEach(function (p?: any) { html += row(p, true); });
	soon.slice(0, 4).forEach(function (p?: any) { html += row(p, false); });
	if (overdue.length > 6 || soon.length > 4) {
		html += '<p class="mrf-hint">还有 ' + Math.max(0, overdue.length - 6 + Math.max(0, soon.length - 4)) + ' 项，'
			+ '<a href="' + url('/projects') + '">在项目列表里查看</a></p>';
	}
	html += '</div></div></section>';
	return html;
}
function submitProgress(team?: any, depts?: any, gapData?: any) {
	var total = (team && team.total) || 0;
	var done = (team && team.submitted) || 0;
	if (!total) {
		return '';
	}
	var pct = Math.round(done * 100 / total);
	var pending = (team && team.pending) || [];
	var html = '<section class="mrf-panel mrf-submitpanel">';
	// 面板头就是唯一的「已交 / 应交 · 还差」（1.32.4：不再在 hero 和正文句子里重复这组数字）
	html += '<div class="mrf-panel-head"><h2>提交进度<span class="mrf-count">'
		+ done + ' / ' + total + '</span></h2>'
		+ '<span class="mrf-ph-right">'
		+ (pending.length ? '<span class="mrf-panel-sub">还差 ' + pending.length + ' 人</span>' : '')
		+ (!MUST_REPORT && CAN.team ? '<a href="' + url('/report') + '">团队周报</a>' : '')
		+ '</span></div>';
	html += '<div class="mrf-panel-body">';
	html += '<div class="mrf-bar"><i style="width:' + pct + '%"></i></div>';

	// 部门维度：谁没交，按省分组、省下列三级部门（1.32.2）。
	// 省行就是本省合计（已含下属各部），三级部门只是明细，两层不相加；
	// 总差额 = 应交 - 已交（team，mustReport 口径），不再把省、部两层的差加在一起（以前会重复计数）。
	var gaps = gapsOf(depts, gapData);
	// 省下只有一个部、且数字和省一样：只留省一行；整个明细只有一行、且就是总数：不列（与面板头重复）
	gaps.groups.forEach(function (g?: any) {
		if (g.children.length === 1 && g.children[0].due === g.due && g.children[0].submitted === g.submitted) {
			g.children = [];
		}
	});
	var single = gaps.groups.length === 1 && !gaps.groups[0].children.length
		&& gaps.groups[0].due === total && gaps.groups[0].submitted === done;
	if (gaps.groups.length && !single) {
		var leafCount = 0;
		gaps.groups.forEach(function (g?: any) { leafCount += g.children.length; });
		var gapRows = '<div class="mrf-dist mrf-dist-gap">';
		gaps.groups.forEach(function (g?: any) {
			gapRows += '<div class="mrf-dist-row is-l2"><span>' + esc(g.name || '未分配部门')
				+ (g.children.length ? '<small>本省合计</small>' : '') + '</span>'
				+ '<b>' + g.submitted + ' / ' + g.due + '</b>'
				+ '<em class="is-warn">差 ' + g.gap + ' 人</em></div>';
			g.children.forEach(function (c?: any) {
				gapRows += '<div class="mrf-dist-row is-l3"><span>' + esc(c.name) + '</span>'
					+ '<b>' + c.submitted + ' / ' + c.due + '</b>'
					+ '<em class="is-warn">差 ' + c.gap + ' 人</em></div>';
			});
		});
		gapRows += '</div>';
		if (gaps.groups.length + leafCount > 4) {
			html += '<details class="mrf-pendingfold"><summary>按部门看（' + gaps.groups.length + ' 个省/部门）</summary>'
				+ gapRows + '</details>';
		} else {
			html += gapRows;
		}
	}

	// 人名清单收进折叠：默认看到「谁还没交」在哪个部门，
	// 需要具体人名时再展开，避免 50 个名字把板块撑成一面墙
	if (pending.length) {
		html += '<details class="mrf-pendingfold"><summary>查看未提交的人名（' + pending.length + '）</summary>';
		html += '<div class="mrf-chips">';
		pending.slice(0, 24).forEach(function (m?: any) {
			html += '<span class="mrf-chip">' + esc(m.name) + '</span>';
		});
		if (pending.length > 24) {
			html += '<span class="mrf-chip">+' + (pending.length - 24) + '</span>';
		}
		html += '</div></details>';
	}
	html += '</div></section>';
	return html;
}
/**
 * 近 8 周迷你柱状图：每周一根柱子，高度按该部门 8 周里的最大值归一化。
 * 不足 3 周有数据时不画（一根柱子没有信息量，反而占地方）。
 */
function trendBars(trend?: any, current?: any) {
	if (!trend || !trend.length) {
		return '';
	}
	var values = trend.map(function (t?: any) { return Number(t.invest) || 0; });
	var nonzero = values.filter(function (v?: any) { return v > 0; }).length;
	if (nonzero < 3) {
		return '';
	}
	var max = Math.max.apply(null, values) || 1;
	var html = '<span class="mrf-trend" role="img" aria-label="近 ' + values.length + ' 周投放趋势：'
		+ values.map(function (v?: any) { return num(v); }).join('、') + ' 万">';
	values.forEach(function (v?: any, i?: any) {
		var h = Math.max(2, Math.round(v * 100 / max));
		var isCur = i === values.length - 1;
		html += '<i style="height:' + h + '%"' + (isCur ? ' class="is-cur"' : '') + (v ? ' title="' + esc(trend[i].week) + '：' + num(v) + ' 万"' : '') + '></i>';
	});
	return html + '</span>';
}
function deptBoard(depts?: any) {
	if (!depts.length) {
		return '';
	}
	var rows = [];
	var title = '部门看板';
	var badge = ORG_ROOT;
	var myL2 = Object.keys(AREA_L2);
	if (SEES_ALL) {
		rows = depts.filter(function (d?: any) {
			return d.level === 2 && d.id !== '';
		});
	} else if (myL2.length) {
		// 区域总监（含兼岗）：所辖各省的三级部门
		rows = depts.filter(function (d?: any) {
			return d.level === 3 && !!AREA_L2[d.parent];
		});
		title = '部门看板';
		badge = myL2.map(dept2Name).filter(Boolean).join('、') || ORG_ROOT;
	} else {
		// 三级部门、客户经理没有向下看的必要
		return '';
	}
	if (!rows.length) {
		return '';
	}

	var html = '<section class="mrf-panel mrf-deptpanel">';
	html += '<div class="mrf-panel-head"><h2>' + esc(title) + '<span class="mrf-count">' + esc(badge) + '</span></h2>'
		+ '<a href="' + url('/projects') + '">项目明细</a></div>';
	// 1.33.7：固定列「部门｜在管｜推进｜储备」，列头一次，数字右对齐等宽；无值写「—」
	var showWeek = rows.some(function (d?: any) {
		return !!d.weekInvest || !!d.prevInvest;
	});
	var cols = [
		['在管', 'activeAmount', 'activeCount'],
		['推进', 'pipelineAmount', 'pipelineCount'],
		['储备', 'reserveAmount', 'reserveCount']
	];
	html += '<div class="mrf-panel-body"><div class="mrf-dtab' + (showWeek ? ' has-week' : '') + '" role="table" aria-label="' + esc(title) + '">';
	html += '<div class="mrf-dtab-head" role="row"><span role="columnheader">部门</span>';
	cols.forEach(function (c?: any) {
		html += '<span role="columnheader">' + c[0] + '</span>';
	});
	if (showWeek) {
		html += '<span role="columnheader">本周投放</span>';
	}
	html += '</div>';
	rows.forEach(function (d?: any) {
		var href = url('/projects') + '?dept=' + encodeURIComponent(d.id);
		// 人数只在组织页展示（1.32.4）：这里按主岗每人一次，组织页按岗位位置，两处数字对不上
		html += '<a class="mrf-dtab-row" role="row" href="' + href + '">'
			+ '<span class="mrf-dtab-name" role="cell">' + esc(d.name) + '</span>';
		cols.forEach(function (c?: any) {
			var a = d[c[1]] || 0;
			var n = d[c[2]] || 0;
			html += '<span class="mrf-dtab-num" role="cell">';
			if (a || n) {
				html += '<b>' + amt(a) + ' 万</b><i> · </i><em>' + n + ' 个</em>';
			} else {
				html += '<b class="is-empty">—</b>';
			}
			// 手机上数字下面的小标签（桌面隐藏，列头已说明）
			html += '<small>' + c[0] + (a || n ? ' · ' + n + ' 个' : '') + '</small></span>';
		});
		if (showWeek) {
			// 只有真有过投放数据才显示环比，避免「上周 0、本周 0」也冒出一个「持平」
			var cmp = (d.weekInvest || d.prevInvest)
				? delta(d.weekInvest || 0, d.prevInvest || 0, ' 万元')
				: '';
			html += '<span class="mrf-dtab-num" role="cell">'
				+ (d.weekInvest ? '<b>' + amt(d.weekInvest) + ' 万</b>' : '<b class="is-empty">—</b>')
				+ (cmp ? '<span class="mrf-dtab-cmp">' + cmp + '</span>' : '')
				+ trendBars(d.trend, d.weekInvest || 0)
				+ '<small>本周投放</small></span>';
		}
		html += '</a>';
	});
	html += '</div>';

	var un = depts.filter(function (d?: any) {
		return !d.id;
	})[0];
	if (SEES_ALL && un && un.projectCount) {
		html += '<div class="mrf-deptboard-foot"><span>还有 ' + un.projectCount + ' 个项目没归部门 · '
			+ amt(un.reserveAmount + un.pipelineAmount + un.activeAmount) + ' 万元</span>'
			+ '<a href="' + url('/projects') + '?dept=none">去分配</a></div>';
	}

	html += '</div></section>';
	return html;
}
function rolePanel(counts?: any) {
	if (!counts) {
		return '';
	}
	var order = ['gm', 'gm_assist', 'channel', 'ops', 'director', 'supervisor', 'am'];
	var rows = '';
	order.forEach(function (id?: any) {
		if (!counts[id]) {
			return;
		}
		rows += '<div class="mrf-dist-row is-unit"><span>' + esc(roleName(id) || id) + '</span>'
			+ '<b>' + counts[id] + '</b><em>人</em></div>';
	});
	if (!rows) {
		return '';
	}
	return '<section class="mrf-panel"><div class="mrf-panel-head"><h2>岗位构成</h2>'
		+ '<a href="' + url('/team') + '">组织架构</a></div>'
		+ '<div class="mrf-panel-body"><div class="mrf-dist">' + rows + '</div></div></section>';
}
export function projectList(projects?: any) {
	// 表头：照原生 .files-list__thead —— sticky 固定在滚动区顶部，
	// 列宽跟 .mrf-prow 的 grid 完全一致
	var html = '<div class="mrf-pthead" aria-hidden="true">'
		+ '<span>名称</span><span>类型</span><span>部门</span>'
		+ '<span>金额</span><span>阶段</span><span>负责人</span>'
		+ '</div>';
	html += '<ul class="mrf-projlist">';
	projects.forEach(function (p?: any) {
		html += '<li class="mrf-prow" data-project="' + p.id + '">';
		html += '<div class="mrf-prow-main">'
			+ '<span class="mrf-prow-name">' + esc(projectTitle(p)) + '</span>'
			+ '<span class="mrf-prow-desc">' + esc(p.name) + (p.assetDesc ? ' · ' + esc(p.assetDesc) : '') + '</span>'
			+ '<span class="mrf-prow-meta">'
			+ ((BIZ_TYPES as any)[p.bizType] ? '<em>' + esc((BIZ_TYPES as any)[p.bizType]) + '</em>' : '')
			+ (p.deptId ? '<em>' + esc(deptLabelOf(p.deptId)) + '</em>' : '')
			+ (p.amount ? '<em>' + num(p.amount) + ' 万</em>' : '')
			+ (p.ownerName ? '<em>' + esc(p.ownerName) + '</em>' : '')
			+ '</span></div>';
		html += '<span class="mrf-prow-type">' + esc((BIZ_TYPES as any)[p.bizType] || '') + '</span>';
		html += '<span class="mrf-prow-dept">' + esc(deptLabelOf(p.deptId)) + '</span>';
		html += '<span class="mrf-prow-amt">' + (p.amount ? num(p.amount) + '<em>万</em>' : '—') + '</span>';
		html += stagePill(p.stage);
		html += '<span class="mrf-prow-owner">' + esc(p.ownerName || '') + '</span>';
		html += '</li>';
	});
	return html + '</ul>';
}
export function bindProjectRows() {
	const v = view;
	if (!v) { return; }
	v.querySelectorAll('[data-project]').forEach(function (el?: any) {
		var go = function () {
			window.location.href = url('/projects/' + el.dataset.project);
		};
		el.addEventListener('click', go);
		// 键盘可达：role=link 的 div 要能按 Enter / 空格进去
		if (el.getAttribute('role') === 'link') {
			el.addEventListener('keydown', function (e?: any) {
				if (e.key === 'Enter' || e.key === ' ') {
					e.preventDefault();
					go();
				}
			});
		}
	});
}
