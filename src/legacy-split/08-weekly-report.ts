import { timeAgo } from '../utils/datetime';
import { shared } from '../state/shared';
import { num } from '../utils/format';
import { esc } from '../utils/helpers';
import { CAN, ME, MULTI, MUST_REPORT, MY_DEPT_LABEL, myDeptPath, roleNames, scopeTag, view } from './01-shell';
import { api, setToolbar, toast, url, loadError } from './04-utils';
import { pill } from './05-constants';
import { STAGES } from '../utils/stage';
import { bindDoneTasks, bindPlanActions, bindPrevPlan, bindReportForm, bindRows, bindStageChanges, block, fillRows, loadHistory, loadTeam, nextWeekActions, reportStepsHtml, rowsField } from './09-row-editor';
/** 阶段 key → 中文名（认不出就原样显示） */
/**
 * 补交入口：最近 8 周里没有记录的周，给一个按钮切到那一周去填。
 * 已经在看某一历史周时，给一个「回到本周」。
 */
/**
 * 通知偏好：GET 一次填上勾选状态，改动即保存。
 * 接口是 POST /api/v1/notif-prefs，只改传了的字段。
 */
function bindNotifPrefs() {
	var box = document.getElementById('mrf-notifprefs') as HTMLElement;
	if (!box) {
		return;
	}
	var boxes = box.querySelectorAll('[data-notif]');
	function paint(pref?: any) {
		boxes.forEach(function (el?: any) {
			if (pref && el.dataset.notif in pref) {
				el.checked = !!pref[el.dataset.notif];
			}
		});
	}
	api('/api/v1/notif-prefs', 'POST', {}).then(paint).catch(function () {
		box.hidden = true;
	});
	boxes.forEach(function (el?: any) {
		el.addEventListener('change', function () {
			var body = {};
			(body as any)[el.dataset.notif] = el.checked;
			api('/api/v1/notif-prefs', 'POST', body).then(function (pref?: any) {
				paint(pref);
				toast(el.checked ? '已开启' : '已关闭');
			}).catch(function (err?: any) {
				el.checked = !el.checked;
				toast('保存失败：' + err.message, true);
			});
		});
	});
}

export function renderBackfill(weeks?: any, current?: any) {
	var box = document.getElementById('mrf-backfill') as HTMLElement;
	if (!box) {
		return;
	}
	var missing = (weeks || []).filter(function (w?: any) {
		return !w.hasReport && !w.isCurrent;
	});
	var isPast = !!current && (weeks || []).some(function (w?: any) {
		return w.key === current && !w.isCurrent;
	});
	var html = '';
	if (isPast) {
		html += '<div class="mrf-notice is-past"><b>正在补交 ' + esc(current) + '</b>'
			+ '<span>填完点下面的「提交汇报」才会算进统计。</span>'
			+ '<a class="mrf-btn ghost sm" href="' + url('/report') + '">回到本周</a></div>';
	}
	if (missing.length) {
		html += '<div class="mrf-backfill-row"><span>没有记录的周：</span>';
		missing.forEach(function (w?: any) {
			html += '<a class="mrf-chip as-link" href="' + url('/report') + '?week=' + encodeURIComponent(w.key)
				+ '" title="' + esc(w.label) + '">补交 ' + esc(w.key.slice(5)) + '</a>';
		});
		html += '</div>';
	}
	box.innerHTML = html;
}

export function stageLabel(key?: any) {
	for (var i = 0; i < STAGES.length; i++) {
		if (STAGES[i]!.key === key) {
			return STAGES[i]!.label;
		}
	}
	return key || '';
}

export function renderReports() {
	const v = view;
	if (!v) { return; }
	v.innerHTML = '<div class="mrf-loading">正在加载…</div>';
	// ?week=2026-W48 表示在看 / 补交历史周
	var wantWeek = new URLSearchParams(window.location.search).get('week') || '';
	api('/api/v1/dashboard' + (wantWeek ? '?weekKey=' + encodeURIComponent(wantWeek) : '')).then(function (data?: any) {
		if (!MUST_REPORT) {
			renderTeamReports(data);
			return;
		}
		var report = data.myReport || {};
		var week = data.week;
		var done = data.doneThisWeek || [];
		// 明细行要能选项目
		shared.LINK_PROJECTS = (data.projects || []).slice(0, 200);

		var html = '<div class="mrf-cols">';

		html += '<section class="mrf-panel mrf-panel-form">';
		html += '<div id="mrf-report-locked"></div>';
		html += '<form class="mrf-form" id="mrf-report-form">';

		html += '<div class="mrf-form-head">';
		html += '<div><h2><span class="mrf-form-week">' + esc(week.label) + '</span>'
			+ (MULTI && ME.areaLabel
				? '<span class="mrf-deptchip" title="' + esc(ME.label || '') + '">' + esc(ME.areaLabel) + '</span>'
				: (MY_DEPT_LABEL && MY_DEPT_LABEL !== '未分配'
					? '<span class="mrf-deptchip" title="' + esc(myDeptPath()) + '">' + esc(MY_DEPT_LABEL) + '</span>'
					: ''))
			+ (ME.name ? '<span class="mrf-deptchip is-role" title="' + esc(ME.hint || '') + '">' + esc(roleNames()) + '</span>' : '')
			+ '</h2>'
+ '<p>按 3 步填写，最后预览确认；步骤条可点、可前后跳。周五 17:00 截止，提交后仍可改。</p></div></div>';

		html += reportStepsHtml();
		html += '<div class="mrf-autosave" id="mrf-autosave" role="status" aria-live="polite"></div>';

		// ① 本周拜访
		html += '<div class="mrf-step-panel" data-step-panel="1" tabindex="-1" aria-label="第 1 步：本周拜访">';
		html += block('01', '本周拜访', '走访了谁、谈到什么程度', false,
			'<div class="mrf-metrics is-2">'
			+ metric('visitCount', '拜访家数', report.visitCount, '家', 1)
			+ '</div>'
			+ rowsField('visitText', '拜访明细', report.visitText));
		html += '</div>';

		// ② 项目进度
		var leaseBody = '<div class="mrf-metrics is-3">'
			+ metric('investAmount', '投放金额', report.investAmount, '万元', 10,
				'本周实际投放（业绩口径），与项目的合同金额是两回事')
			+ metric('leaseCount', '起租笔数', report.leaseCount, '笔', 1)
			+ metric('approveCount', '批复 / 上会', report.approveCount, '笔', 1)
			+ '</div>'
			+ rowsField('leaseText', '起租明细', report.leaseText);
		if (done.length) {
			leaseBody += '<div class="mrf-pullbar"><span>本周在项目里完成 <b>' + done.length + '</b> 项，可带入「其他推进」</span>';
			leaseBody += '<button type="button" class="mrf-btn ghost sm" id="mrf-pull-all">全部带入</button>';
			leaseBody += '<div class="mrf-chips">';
			done.forEach(function (t?: any, i?: any) {
				leaseBody += '<button type="button" class="mrf-chip as-btn" data-pull="' + i + '">' + esc(t.title) + '</button>';
			});
			leaseBody += '</div></div>';
		}
		// 上周的计划事项：本周「其他推进」的候选（上周说要做的，这周做了就带进来）
		var prevPlan = data.prevPlan || [];
		if (prevPlan.length) {
			leaseBody += '<div class="mrf-pullbar is-prev"><span>上周计划 <b>' + prevPlan.length + '</b> 项，做了的可以带入「其他推进」</span>';
			leaseBody += '<div class="mrf-chips">';
			prevPlan.forEach(function (line?: any, i?: any) {
				var cells = String(line).split('	');
				var label = (cells[0] || '') + (cells[1] ? '：' + cells[1] : '');
				leaseBody += '<button type="button" class="mrf-chip as-btn" data-plan-done="' + i + '">' + esc(label) + '</button>';
			});
			leaseBody += '</div></div>';
		}
		// 本周阶段推进：从项目里带出来，省得再去项目页翻「这周到底推进了什么」
		var stageChanges = data.stageChanges || [];
		if (stageChanges.length) {
			leaseBody += '<div class="mrf-pullbar is-stage"><span>本周项目有 <b>' + stageChanges.length + '</b> 个进展，可带入「其他推进」</span>';
			leaseBody += '<button type="button" class="mrf-btn ghost sm" id="mrf-stage-pull-all">全部带入</button>';
			leaseBody += '<div class="mrf-chips">';
			stageChanges.forEach(function (c?: any, i?: any) {
				var from = stageLabel(c.from);
				var to = stageLabel(c.to);
				leaseBody += '<button type="button" class="mrf-chip as-btn" data-stage-pull="' + i + '" title="' + esc(c.projectName) + '">'
					+ esc(c.projectName.slice(0, 12)) + ' ' + esc(from) + '→' + esc(to) + '</button>';
			});
			leaseBody += '</div></div>';
		}
		leaseBody += rowsField('doneText', '其他推进', report.doneText);
		html += '<div class="mrf-step-panel" data-step-panel="2" tabindex="-1" aria-label="第 2 步：项目进度" hidden>';
		html += block('02', '项目进度', '已落地的合同、投放与其他推进', false, leaseBody);
		html += '</div>';

		// ③ 下周计划（含下周起租）
		var planBody = rowsField('planText', '计划事项', report.planText);
		var nextActs = nextWeekActions(data.projects || [], data.week);
		if (nextActs.length) {
			var chips = '';
			nextActs.forEach(function (a?: any, i?: any) {
				chips += '<button type="button" class="mrf-chip as-btn" data-plan-pull="' + i + '">'
					+ esc(a.nextAction) + '</button>';
			});
			planBody = '<div class="mrf-pullbar">'
				+ '<span>台账里有 <b>' + nextActs.length + '</b> 个项目的下一步动作落在下周</span>'
				+ '<button type="button" class="mrf-btn ghost sm" id="mrf-plan-pull-all">带入</button>'
				+ '<div class="mrf-chips">' + chips + '</div></div>'
				+ planBody;
		}
		var nextLeaseBody = '<div class="mrf-subblk">'
			+ '<h4>下周起租</h4>'
			+ '<p class="mrf-subblk-note">预计下周落地的合同</p>'
			+ '<div class="mrf-metrics is-2">'
			+ metric('nextLeaseCount', '预计笔数', report.nextLeaseCount, '笔', 1)
			+ metric('nextLeaseAmount', '预计金额', report.nextLeaseAmount, '万元', 10)
			+ '</div>'
			+ rowsField('nextLeaseText', '预计起租明细', report.nextLeaseText)
			+ '</div>';
		html += '<div class="mrf-step-panel" data-step-panel="3" tabindex="-1" aria-label="第 3 步：下周计划" hidden>';
		html += block('03', '下周计划', '拟上会、拟签约、拟投放', false, planBody + nextLeaseBody);

		// 补充：风险与协作（弱化，不占板块编号）
		html += block('', '补充：风险与协作', '选填', true,
			'<div class="mrf-two">'
			+ field('riskText', '风险与逾期', report.riskText, '客户、金额、逾期天数、处置进展', 'short')
			+ field('needText', '需协调支持', report.needText, '风控、法务、资金、审批', 'short')
			+ '</div>');
		html += '</div>';

		// 预览
		html += '<div class="mrf-step-panel is-preview" data-step-panel="4" tabindex="-1" aria-label="预览并提交" hidden>';
		html += '<div id="mrf-report-preview"></div>';
		html += '</div>';

		html += '<div class="mrf-form-foot mrf-wizard-foot" id="mrf-wizard-foot">';
		html += '<span class="mrf-save-hint" id="mrf-save-hint"></span>';
		html += '<div class="mrf-foot-actions">';
		html += '<button type="button" class="mrf-btn ghost" data-step-prev hidden>上一步</button>';
		html += '<button type="button" class="mrf-btn" data-step-next>下一步</button>';
		html += '<button type="submit" class="mrf-btn ghost" data-submit="0" hidden>保存草稿</button>';
		html += '<button type="submit" class="mrf-btn" data-submit="1" hidden>提交汇报</button>';
		html += '</div></div>';

		html += '</form></section>';

		html += '<aside class="mrf-side">';
		html += '<section class="mrf-panel">';
		html += '<div class="mrf-panel-head"><h2>历史汇报</h2></div>';
		html += '<div class="mrf-panel-body"><div id="mrf-backfill" class="mrf-backfill"></div>'
			+ '<div id="mrf-history" class="mrf-hist">'
			+ '<span class="mrf-muted">加载中…</span></div></div></section>';

		if (CAN.team) {
			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>团队提交</h2><span class="mrf-count">' + esc(scopeTag()) + '</span></div>';
			html += '<div class="mrf-panel-body"><div id="mrf-team"><span class="mrf-muted">加载中…</span></div></div></section>';
		} else {
			// 岗位与部门已在表单标题的标签上（手机上侧栏岗位块隐藏，那里是唯一位置），这里只留可见范围与填写要点（1.32.4）
			html += '<section class="mrf-panel">';
			html += '<div class="mrf-panel-head"><h2>填写说明</h2></div>';
			html += '<div class="mrf-panel-body">'
				+ '<p class="mrf-hint">'
				+ '· 业绩数字填本周实际发生额，没有就填 0<br>'
				+ '· 项目推进按客户写，写清阶段变化<br>'
				+ '· 逾期与风险事项务必写金额和天数</p></div></section>';
		}

		html += '</aside></div>';

		// 周次只写在表单标题上（1.32.4），工具栏不重复
		setToolbar('每周汇报', '');
		v.innerHTML = html;
		bindRows();
		bindReportForm(week.key, data.myLock, report, week);
		renderBackfill(data.recentWeeks || [], data.week ? data.week.key : '');
		bindDoneTasks(done);
		bindStageChanges(data.stageChanges || []);
		bindPrevPlan(data.prevPlan || []);
		bindPlanActions(nextActs);
		loadHistory();
		if (CAN.team) {
			loadTeam();
		}
	}).catch(function (err?: any) {
		loadError(err, renderReports);
	});
}
function renderTeamReports(data?: any) {
	const v = view;
	if (!v) { return; }
	var week = data.week;
	var html = '<div class="mrf-cols">';
	html += '<div class="mrf-teamrep">';
	// 范围由「团队提交」面板角标给出，岗位在侧栏，这里一句话说明为什么没有填写表单（1.32.4）
	html += '<div class="mrf-notice">只有客户经理、业务主管需要每周汇报，你的岗位'
		+ (CAN.team ? '只看团队提交' : '不需要填写') + '。</div>';
	if (CAN.team) {
		// 风险与需协调：周报里最有管理价值的部分，原来要逐个点开才看得到，这里汇总到一屏
		html += '<section class="mrf-panel mrf-riskpanel" id="mrf-riskpanel" hidden>';
		html += '<div class="mrf-panel-head"><h2>风险与需协调<span class="mrf-count" id="mrf-riskcount"></span></h2></div>';
		html += '<div class="mrf-panel-body" id="mrf-riskbody"></div></section>';
		html += '<section class="mrf-panel">';
		html += '<div class="mrf-panel-head"><h2>团队提交</h2><span class="mrf-count">' + esc(scopeTag()) + '</span></div>';
		html += '<div class="mrf-panel-body"><div id="mrf-team"><span class="mrf-muted">加载中…</span></div></div></section>';
	}
	html += '</div>';
	html += '<aside class="mrf-side">';
	html += '<section class="mrf-panel" id="mrf-history-panel" hidden>';
	html += '<div class="mrf-panel-head"><h2>我以前的周报</h2>'
		+ '<span class="mrf-recycle-toggle"><label><input type="checkbox" id="mrf-show-deleted"> 回收站</label></span>'
		+ '</div>';
	html += '<div class="mrf-panel-body"><div id="mrf-history-ro" class="mrf-hist"></div>'
		+ '<div id="mrf-history-view"></div>'
		+ '<div id="mrf-history-deleted" class="mrf-hist" hidden></div></div></section>';
	html += '<section class="mrf-panel mrf-notifprefs" id="mrf-notifprefs">'
		+ '<div class="mrf-panel-head"><h2>通知</h2></div>'
		+ '<div class="mrf-panel-body"><div class="mrf-notifopts">'
		+ '<label><input type="checkbox" data-notif="weekly"> 周五提醒交周报</label>'
		+ '<label><input type="checkbox" data-notif="overdue"> 周一提醒逾期的下一步动作</label>'
		+ '</div></div></section>';
	html += '</aside></div>';

	// 周次以「团队提交」面板里的周次下拉为准，工具栏不重复（1.32.4）
	setToolbar(CAN.team ? '团队周报' : '每周汇报', CAN.team ? '' : (week ? week.label : ''));
	v.innerHTML = html;
	if (CAN.team) {
		loadTeam();
	}
	loadHistoryReadonly();
	bindHistoryRecycle();
	bindNotifPrefs();
}
export var HIST = {
	main: { page: 1, size: 20, total: 0 },
	ro: { page: 1, size: 20, total: 0 }
};
export function histPager(kind?: any) {
	var st = (HIST as any)[kind];
	var pages = Math.max(1, Math.ceil((st.total || 0) / st.size));
	if (pages <= 1) {
		return '';
	}
	return '<div class="mrf-histpager">'
		+ '<button type="button" class="mrf-btn ghost sm" data-hist-page="' + (st.page - 1) + '"'
		+ (st.page <= 1 ? ' disabled' : '') + '>上一页</button>'
		+ '<span>第 ' + st.page + ' / ' + pages + ' 页 · 共 ' + st.total + ' 份</span>'
		+ '<button type="button" class="mrf-btn ghost sm" data-hist-page="' + (st.page + 1) + '"'
		+ (st.page >= pages ? ' disabled' : '') + '>下一页</button>'
		+ '</div>';
}
export function bindHistPager(box?: any, kind?: any, reload?: any) {
	if (!box) {
		return;
	}
	box.querySelectorAll('[data-hist-page]').forEach(function (btn?: any) {
		btn.addEventListener('click', function () {
			var next = parseInt(btn.dataset.histPage, 10) || 1;
			if (next < 1 || next === (HIST as any)[kind].page) {
				return;
			}
			(HIST as any)[kind].page = next;
			reload();
		});
	});
}
function loadHistoryReadonly() {
	var showDeleted = (document.getElementById('mrf-show-deleted') as HTMLInputElement | null)?.checked;
	var st = HIST.ro;
	var url = (showDeleted ? '/api/v1/report/deleted' : '/api/v1/reports')
		+ '?limit=' + st.size + '&offset=' + (st.page - 1) * st.size;
	api(url).then(function (data?: any) {
		var list = (data && data.reports) || [];
		st.total = (data && data.total) || 0;
		var panel = document.getElementById('mrf-history-panel') as HTMLElement;
		var box = document.getElementById(showDeleted ? 'mrf-history-deleted' : 'mrf-history-ro') as HTMLElement;
		var otherBox = document.getElementById(showDeleted ? 'mrf-history-ro' : 'mrf-history-deleted') as HTMLElement;
		var viewBox = document.getElementById('mrf-history-view') as HTMLElement;
		if (!panel) {
			return;
		}
		if (otherBox) {
			otherBox.hidden = true;
		}
		if (!list.length || !box) {
			if (box) {
				box.innerHTML = '<span class="mrf-muted">' + (showDeleted ? '回收站是空的' : '还没有历史记录') + '</span>';
			}
			if (viewBox) {
				viewBox.innerHTML = '';
			}
			return;
		}
		panel.hidden = false;
		box.hidden = false;
		box.innerHTML = list.map(function (r?: any) {
			var amount = r.investAmount ? num(r.investAmount) + ' 万' : '—';
			var deletedInfo = showDeleted ? (' <span class="mrf-pill wait">已删除 ' + timeAgo(r.deletedAt || 0) + '</span>') : '';
			return '<button type="button" class="mrf-hist-item" data-week="' + esc(r.weekKey) + '" data-id="' + esc(r.id) + '">'
				+ '<span class="wk">' + esc(r.label) + deletedInfo + '</span>'
				+ '<span class="dt">' + amount + '</span></button>';
		}).join('') + histPager('ro');
		bindHistPager(box, 'ro', loadHistoryReadonly);
		if (viewBox) {
			viewBox.innerHTML = '';
		}
		box.querySelectorAll('[data-week]').forEach(function (el?: any) {
			el.addEventListener('click', function () {
				var r = list.filter(function (x?: any) {
					return x.weekKey === el.dataset.week;
				})[0];
				if (!r) {
					return;
				}
				if (showDeleted) {
					// 回收站模式：显示详情并提供恢复按钮
					var out = viewBox;
					if (!out) {
						return;
					}
					var parts = [
						['本周拜访', r.visitText], ['起租明细', r.leaseText], ['其他推进', r.doneText],
						['下周计划', r.planText], ['预计起租', r.nextLeaseText],
						['风险与逾期', r.riskText], ['需协调支持', r.needText]
					];
					var body = '<h3>' + esc(r.label) + '</h3>'
						+ '<p class="mrf-hint">投放 ' + num(r.investAmount || 0)
						+ ' 万元 · 起租 ' + num(r.leaseCount || 0) + ' 笔</p>'
						+ '<p class="mrf-hint wait">删除于 ' + new Date((r.deletedAt || 0) * 1000).toLocaleString() + '</p>';
					parts.forEach(function (p?: any) {
						if (p[1]) {
							body += '<p><b>' + p[0] + '</b><br>' + esc(p[1]).replace(/\n/g, '<br>') + '</p>';
						}
					});
					body += '<div class="mrf-recycle-actions">'
						+ '<button type="button" class="mrf-btn" data-restore="' + esc(r.id) + '">恢复</button>'
						+ '</div>';
					out.innerHTML = body;
					out!.querySelector('[data-restore]')!.addEventListener('click', function () {
						api('/api/v1/report/restore', 'POST', { id: r.id }).then(function () {
							toast('已恢复');
							loadHistoryReadonly();
						}).catch(function (err?: any) {
							toast('恢复失败：' + err.message, true);
						});
					});
				} else {
					// 正常模式：回填表单
					var form = document.getElementById('mrf-report-form') as HTMLFormElement;
					if (!form) {
						return;
					}
					fillRows('doneText', r.doneText || '');
					fillRows('planText', r.planText || '');
					fillRows('visitText', r.visitText || '');
					fillRows('leaseText', r.leaseText || '');
					fillRows('nextLeaseText', r.nextLeaseText || '');
					form.riskText.value = r.riskText || '';
					form.needText.value = r.needText || '';
					form.investAmount.value = r.investAmount || 0;
					form.leaseCount.value = r.leaseCount || 0;
					form.approveCount.value = r.approveCount || 0;
					form.visitCount.value = r.visitCount || 0;
					form.nextLeaseCount.value = r.nextLeaseCount || 0;
					form.nextLeaseAmount.value = r.nextLeaseAmount || 0;
					form.dispatchEvent(new Event('mrf:changed', { bubbles: true }));
					form.scrollIntoView({ behavior: 'smooth', block: 'center' });
					toast('已回填 ' + r.label + ' 的内容，修改后请重新保存');
				}
			});
		});
	}).catch(function (err?: any) {
		// 历史只是附带信息，读不到就不显示；但上报以便排查
		if (window.Sentry) { window.Sentry.captureException(err); }
	});
}
function bindHistoryRecycle() {
	var toggle = document.getElementById('mrf-show-deleted') as HTMLElement;
	if (!toggle) {
		return;
	}
	toggle.addEventListener('change', function () {
		HIST.ro.page = 1;
		loadHistoryReadonly();
	});
}
export function metric(name?: any, label?: any, value?: any, unit?: any, step?: any, tip?: any) {
	return '<label class="mrf-metric" for="f-' + esc(name) + '">'
		+ '<span class="mrf-metric-label">' + esc(label)
		+ (tip ? '<span class="mrf-tip">' + esc(tip) + '</span>' : '') + '</span>'
		+ '<span class="mrf-metric-input"><input type="number" min="0" step="' + esc(step) + '" id="f-' + esc(name)
		+ '" name="' + esc(name) + '" value="' + (parseInt(value, 10) || 0) + '"><em>' + esc(unit) + '</em></span>'
		+ '</label>';
}
export function field(name?: any, label?: any, value?: any, tip?: any, size?: any) {
	return '<div class="mrf-field"><label for="f-' + esc(name) + '">' + esc(label)
		+ (tip ? '<span class="mrf-tip">' + esc(tip) + '</span>' : '') + '</label>'
		+ '<textarea class="' + esc(size || '') + '" id="f-' + esc(name) + '" name="' + esc(name) + '">' + esc(value) + '</textarea></div>';
}
