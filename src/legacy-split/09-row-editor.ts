import { shared } from '../state/shared';
import { fmtDate, ymd } from '../utils/datetime';
import { amt, num, numUnit } from '../utils/format';
import { esc } from '../utils/helpers';
import { splitRows } from '../utils/ui';
import { CAN, DEPT2, SEES_ALL, dept2Name, leafNameOf, roleName, scopeWord, state, view } from './01-shell';
import { projectOptions } from './03-project-tools';
import { api, toast } from './04-utils';
import { pill } from './05-constants';
import { HIST, bindHistPager, field, histPager, metric } from './08-weekly-report';
import { REDUCE } from './16-motion';
import { start } from './17-boot';
var ROW_FILL = { visitText: 1, leaseText: 1, nextLeaseText: 1 };
var ROW_COLS = {
	visitText: ['客户', '对接人', '结论 / 下一步', {label: '项目', type: 'project'}],
	leaseText: ['客户', '金额（万）', '起租日', {label: '项目', type: 'project'}],
	doneText: ['项目', '进展'],
	planText: ['事项', '要做的事', '目标时间'],
	nextLeaseText: ['客户', '预计金额（万）', '预计起租日', {label: '项目', type: 'project'}]
};
var ROW_LINKED = {visitText: 1, leaseText: 1, nextLeaseText: 1};
function rowHtml(cols?: any, cells?: any) {
	var html = '<div class="mrf-row">';
	cols.forEach(function (c?: any, i?: any) {
		var spec = (typeof c === 'string') ? {label: c, type: 'text'} : c;
		if (spec.type === 'project') {
			html += '<label class="mrf-cellwrap is-select">'
				+ '<span class="mrf-cell-tag">' + esc(spec.label) + '</span>'
				+ '<select class="mrf-cell mrf-cell-select" data-project-ref aria-label="' + esc(spec.label) + '">'
				+ projectOptions((cells || [])[i] || '')
				+ '</select>'
				+ '</label>';
			return;
		}
		html += '<label class="mrf-cellwrap">'
			+ '<span class="mrf-cell-tag">' + esc(spec.label) + '</span>'
			+ '<input type="text" class="mrf-cell" value="' + esc((cells || [])[i] || '') + '"'
			+ ' placeholder="' + esc(spec.label) + '" aria-label="' + esc(spec.label) + '">'
			+ '</label>';
	});
	html += '<button type="button" class="mrf-row-del" title="删除这一行" aria-label="删除这一行">×</button>';
	return html + '</div>';
}
export function rowsField(name?: any, label?: any, value?: any) {
	var cols = (ROW_COLS as any)[name] || ['内容'];
	var rows = splitRows(value);
	if (!rows.length) {
		rows = [[]];
	}
	var html = '<div class="mrf-field mrf-field-rows">'
		+ '<label>' + esc(label) + '<span class="mrf-tip">一行一条</span></label>'
		+ '<div class="mrf-rows" data-rows="' + name + '" style="--n:' + cols.length + '">'
		+ '<div class="mrf-row is-head">'
		+ cols.map(function (c?: any) {
			// 列定义可以是对象（{label, type}），直接 esc 会显示 [object Object]
			return '<span>' + esc(typeof c === 'string' ? c : (c.label || '')) + '</span>';
		}).join('')
		+ '<span></span></div>'
		+ '<div class="mrf-rows-body">'
		+ rows.map(function (cells?: any) { return rowHtml(cols, cells); }).join('')
		+ '</div>'
		+ '<div class="mrf-rowfoot"><span class="mrf-rowstat" data-stat></span>'
		+ ((ROW_FILL as any)[name] ? '<button type="button" class="mrf-btn ghost sm mrf-rowfill" data-fill hidden></button>' : '')
		+ '</div>'
		+ '<button type="button" class="mrf-rowadd">+ 添加一行</button>'
		+ '</div></div>';
	return html;
}
function addRow(box?: any, cells?: any) {
	var cols = (ROW_COLS as any)[box.dataset.rows] || ['内容'];
	var body = box.querySelector('.mrf-rows-body') as HTMLElement;
	var tmp = document.createElement('div');
	tmp.innerHTML = rowHtml(cols, cells);
	var row = tmp.firstChild as HTMLElement;
	body.appendChild(row);
	if (!REDUCE) {
		row!.classList.add('is-new');
		window.setTimeout(function () {
			row!.classList.remove('is-new');
		}, 260);
	}
}
function rowStats(box?: any) {
	var name = box.dataset.rows;
	var n = 0;
	var sum = 0;
	box.querySelectorAll('.mrf-rows-body .mrf-row').forEach(function (row?: any) {
		var cells = row.querySelectorAll('.mrf-cell');
		var filled = Array.prototype.some.call(cells, function (c?: any) {
			return String(c.value).trim() !== '';
		});
		if (!filled) {
			return;
		}
		n++;
		if (name === 'leaseText' || name === 'nextLeaseText') {
			var amt = parseFloat(String(cells[1] ? cells[1].value : '').replace(/[^\d.]/g, ''));
			if (!isNaN(amt)) {
				sum += amt;
			}
		}
	});
	return { n: n, sum: sum };
}
function updateRowFoot(box?: any) {
	var name = box.dataset.rows;
	var st = rowStats(box);
	var stat = box.querySelector('[data-stat]') as HTMLElement;
	var fill = box.querySelector('.mrf-rowfill') as HTMLElement;
	if (stat) {
		if (name === 'leaseText') {
			stat.textContent = '明细 ' + st.n + ' 笔 · 合计 ' + numUnit(st.sum, ' 万');
		} else if (name === 'nextLeaseText') {
			stat.textContent = '预计 ' + st.n + ' 笔 · 合计 ' + numUnit(st.sum, ' 万');
		} else {
			stat.textContent = st.n ? '已填 ' + st.n + ' 行' : '';
		}
	}
	if (fill) {
		fill.hidden = st.n === 0;
		fill.textContent = name === 'visitText' ? '按行数填入家数' : '按明细填入上方数字';
	}
}
function setMetric(name?: any, value?: any) {
	var el = document.getElementById('f-' + name) as HTMLInputElement;
	if (el) {
		el.value = value;
	}
}
function fillFromRows(box?: any) {
	var name = box.dataset.rows;
	var st = rowStats(box);
	if (name === 'visitText') {
		setMetric('visitCount', st.n);
	} else if (name === 'leaseText') {
		setMetric('leaseCount', st.n);
		setMetric('investAmount', st.sum);
	} else if (name === 'nextLeaseText') {
		setMetric('nextLeaseCount', st.n);
		setMetric('nextLeaseAmount', st.sum);
	}
	toast('已按明细填入上方数字');
}
function collectRows(form?: any) {
	var out: any = {};
	form.querySelectorAll('.mrf-rows').forEach(function (box?: any) {
		var lines: any = [];
		box.querySelectorAll('.mrf-rows-body .mrf-row').forEach(function (row?: any) {
			var cells = Array.prototype.map.call(row.querySelectorAll('.mrf-cell'), function (c?: any) {
				return String(c.value).replace(/[\t\r\n]+/g, ' ').trim();
			});
			if (!cells.some(function (v?: any) { return v !== ''; })) {
				return;
			}
			while (cells.length && cells[cells.length - 1] === '') {
				cells.pop();
			}
			lines.push(cells.join('\t'));
		});
		(out as any)[box.dataset.rows] = lines.join('\n');
	});
	return out;
}
export function fillRows(name?: any, text?: any) {
	var box = document.querySelector('.mrf-rows[data-rows="' + name + '"]') as HTMLElement;
	if (!box) {
		return;
	}
	var cols = (ROW_COLS as any)[name] || ['内容'];
	var rows = splitRows(text);
	if (!rows.length) {
		rows = [[]];
	}
	box!.querySelector('.mrf-rows-body')!.innerHTML = rows.map(function (cells?: any) {
		return rowHtml(cols, cells);
	}).join('');
	updateRowFoot(box);
}
function bindRowPaste(box?: any) {
	var cols = (ROW_COLS as any)[box.dataset.rows] || ['内容'];
	box.addEventListener('paste', function (e?: any) {
		var target = e.target;
		if (!target || !target.classList || !target.classList.contains('mrf-cell')) {
			return;
		}
		var text = (e.clipboardData || (window as any).clipboardData || {}).getData
			? (e.clipboardData || (window as any).clipboardData).getData('text/plain')
			: '';
		if (!text || text.indexOf('\n') < 0) {
			return;
		}
		var lines: any = text.replace(/\r\n/g, '\n').replace(/\r/g, '\n').split('\n');
		while (lines.length && lines[lines.length - 1].trim() === '') {
			lines.pop();
		}
		if (!lines.length) {
			return;
		}
		e.preventDefault();
		var row = target.closest('.mrf-row');
		if (!row) {
			return;
		}
		var body = box.querySelector('.mrf-rows-body') as HTMLElement;
		// 从当前行开始覆盖：先清掉当前行后面的内容
		var rows = Array.prototype.slice.call(body.querySelectorAll('.mrf-row'));
		var at = rows.indexOf(row);
		var cells = Array.prototype.slice.call(row.querySelectorAll('.mrf-cell'));
		var colIdx = cells.indexOf(target);
		if (colIdx < 0) {
			colIdx = 0;
		}
		lines.forEach(function (line?: any, li?: any) {
			var parts = line.split('\t');
			var r = body.querySelectorAll('.mrf-row')[at + li];
			if (!r) {
				addRow(box, []);
				r = body.querySelectorAll('.mrf-row')[at + li];
			}
			if (!r) {
				return;
			}
			var inputs = r.querySelectorAll('.mrf-cell');
			for (var ci = 0; ci < inputs.length; ci++) {
				// 粘贴起点之前的列保持原值，之后的列按粘贴内容填
				if (ci >= colIdx) {
					(inputs![ci] as HTMLInputElement).value = parts[ci - colIdx] || '';
				}
			}
		});
		// 多余的旧行删掉
		var all = body.querySelectorAll('.mrf-row');
		for (var k = at + lines.length; k < all.length; k++) {
			all[k]!.remove();
		}
		updateRowFoot(box);
		toast('已粘贴 ' + lines.length + ' 行');
	});
}
export function bindRows() {
	var form = document.getElementById('mrf-report-form') as HTMLFormElement;
	if (!form) {
		return;
	}
	form.querySelectorAll('.mrf-rows').forEach(function (box?: any) {
		bindRowPaste(box);
	});
	form.addEventListener('click', function (e?: any) {
		var add = e.target.closest('.mrf-rowadd');
		if (add) {
			var box = add.closest('.mrf-rows');
			addRow(box, []);
			updateRowFoot(box);
			var first = box.querySelector('.mrf-rows-body .mrf-row:last-child .mrf-cell') as HTMLElement;
			if (first) {
				first.focus();
			}
			return;
		}
		var del = e.target.closest('.mrf-row-del');
		if (del) {
			var box2 = del.closest('.mrf-rows');
			var row = del.closest('.mrf-row');
			var done = function () {
				if (!box2.querySelector('.mrf-rows-body .mrf-row')) {
					addRow(box2, []);
				}
				updateRowFoot(box2);
			};
			if (row && !REDUCE) {
				row.classList.add('is-out');
				window.setTimeout(function () {
					if (row.parentNode) {
						row.parentNode.removeChild(row);
					}
					done();
				}, 150);
			} else {
				if (row) {
					row.parentNode.removeChild(row);
				}
				done();
			}
			return;
		}
		var fill = e.target.closest('.mrf-rowfill');
		if (fill) {
			fillFromRows(fill.closest('.mrf-rows'));
		}
	});
	form.addEventListener('input', function (e?: any) {
		var box = e.target.closest ? e.target.closest('.mrf-rows') : null;
		if (box) {
			updateRowFoot(box);
		}
	});
	form.addEventListener('keydown', function (e?: any) {
		if (e.key !== 'Enter' || !e.target.classList || !e.target.classList.contains('mrf-cell')) {
			return;
		}
		e.preventDefault();
		var box = e.target.closest('.mrf-rows');
		var row = e.target.closest('.mrf-row');
		var cells = row.querySelectorAll('.mrf-cell');
		var idx = Array.prototype.indexOf.call(cells, e.target);
		if (idx === cells.length - 1) {
			addRow(box, []);
			updateRowFoot(box);
			var next = box.querySelector('.mrf-rows-body .mrf-row:last-child .mrf-cell') as HTMLElement;
			if (next) {
				next.focus();
			}
		} else if (cells[idx + 1]) {
			cells[idx + 1].focus();
		}
	});
	form.querySelectorAll('.mrf-rows').forEach(updateRowFoot);
}
export function block(no?: any, title?: any, note?: any, subtle?: any, body?: any) {
	return '<section class="mrf-blk' + (subtle ? ' is-subtle' : '') + '">'
		+ '<div class="mrf-blk-head">'
		+ (no ? '<span class="mrf-blk-no">' + no + '</span>' : '')
		+ '<h3>' + esc(title) + '</h3>'
		+ (note ? '<span class="mrf-blk-note">' + esc(note) + '</span>' : '')
		+ '</div>'
		+ '<div class="mrf-blk-body">' + body + '</div></section>';
}
export function reportStepsHtml() {
	var steps = [
		{ no: '01', label: '本周拜访' },
		{ no: '02', label: '项目进度' },
		{ no: '03', label: '下周计划' }
	];
	var html = '<nav class="mrf-steps" id="mrf-report-steps" aria-label="周报填报步骤">';
	steps.forEach(function (s?: any, i?: any) {
		html += '<button type="button" class="mrf-step' + (i === 0 ? ' is-active' : '') + '"'
			+ ' data-step-go="' + (i + 1) + '"' + (i === 0 ? ' aria-current="step"' : '') + '>'
			+ '<span class="mrf-step-no">' + s.no + '</span>'
			+ '<span class="mrf-step-name">' + s.label + '</span></button>';
	});
	html += '<button type="button" class="mrf-step is-preview" data-step-go="4">'
		+ '<span class="mrf-step-name">预览</span></button>';
	html += '</nav>';
	return html;
}
function projectNameById(id?: any) {
	if (!id) {
		return '';
	}
	for (var i = 0; i < shared.LINK_PROJECTS.length; i++) {
		if (String(shared.LINK_PROJECTS[i].id) === String(id)) {
			return shared.LINK_PROJECTS[i].name || '';
		}
	}
	return '';
}
function previewRowsHtml(name?: any, text?: any) {
	var rows = splitRows(text || '');
	if (!rows.length) {
		return '<p class="mrf-preview-empty">未填写</p>';
	}
	var cols = (ROW_COLS as any)[name] || ['内容'];
	var html = '<table class="mrf-preview-table"><thead><tr>';
	cols.forEach(function (c?: any) {
		var spec = typeof c === 'string' ? { label: c, type: 'text' } : c;
		html += '<th>' + esc(spec.label) + '</th>';
	});
	html += '</tr></thead><tbody>';
	rows.forEach(function (cells?: any) {
		html += '<tr>';
		cols.forEach(function (c?: any, i?: any) {
			var spec = typeof c === 'string' ? { label: c, type: 'text' } : c;
			var value = (cells && cells[i]) || '';
			var textValue = '—';
			if (value) {
				textValue = spec.type === 'project'
					? esc(projectNameById(value) || '—')
					: esc(value);
			}
			html += '<td data-label="' + esc(spec.label) + '">' + textValue + '</td>';
		});
		html += '</tr>';
	});
	return html + '</tbody></table>';
}
function previewMetricHtml(label?: any, value?: any) {
	return '<div class="mrf-preview-metric"><span>' + esc(label) + '</span><b>' + esc(value) + '</b></div>';
}
function previewTextHtml(label?: any, value?: any) {
	return '<div class="mrf-preview-text"><span>' + esc(label) + '</span><p>'
		+ esc(value).replace(/\n/g, '<br>') + '</p></div>';
}
function previewBlockHtml(step?: any, no?: any, title?: any, body?: any, lock?: any) {
	var action = lock && lock.locked
		? '<span class="mrf-preview-readonly">只读</span>'
		: '<button type="button" class="mrf-btn ghost sm" data-step-edit="' + step + '">修改</button>';
	return '<section class="mrf-preview-block">'
		+ '<div class="mrf-preview-head"><span class="mrf-blk-no">' + no + '</span>'
		+ '<h3>' + esc(title) + '</h3>' + action + '</div>'
		+ body + '</section>';
}
function reportPreviewHtml(form?: any, week?: any, lock?: any) {
	var rows = collectRows(form);
	var status = (lock && lock.status) || '';
	var pill = 'mute';
	if (status === 'submitted' || status === 'closed') {
		pill = 'ok';
	} else if (status === 'returned') {
		pill = 'wait';
	} else if (status === 'draft') {
		pill = 'info';
	}
	var label = (lock && lock.label) || (status === 'submitted' ? '已提交' : '预览');
	var hint = (lock && lock.hint) || '请确认以下内容，确认无误后提交。';
	var visitCount = parseInt(form.visitCount.value, 10) || 0;
	var investAmount = parseInt(form.investAmount.value, 10) || 0;
	var leaseCount = parseInt(form.leaseCount.value, 10) || 0;
	var approveCount = parseInt(form.approveCount.value, 10) || 0;
	var nextLeaseCount = parseInt(form.nextLeaseCount.value, 10) || 0;
	var nextLeaseAmount = parseInt(form.nextLeaseAmount.value, 10) || 0;

	var html = '<div class="mrf-preview-status">'
		+ '<span class="mrf-pill ' + pill + '">' + esc(label) + '</span>'
		+ '<p>' + esc(hint) + '</p>'
		+ '<span class="mrf-preview-week">' + esc(week && week.label ? week.label : '') + '</span></div>';

	html += previewBlockHtml(1, '01', '本周拜访',
		'<div class="mrf-preview-metrics is-2">'
		+ previewMetricHtml('拜访家数', numUnit(visitCount, ' 家'))
		+ '</div>'
		+ '<h4 class="mrf-preview-sub">拜访明细</h4>'
		+ previewRowsHtml('visitText', rows.visitText),
		lock);

	html += previewBlockHtml(2, '02', '项目进度',
		'<div class="mrf-preview-metrics">'
		+ previewMetricHtml('投放金额', numUnit(investAmount, ' 万元'))
		+ previewMetricHtml('起租笔数', numUnit(leaseCount, ' 笔'))
		+ previewMetricHtml('批复 / 上会', numUnit(approveCount, ' 笔'))
		+ '</div>'
		+ '<h4 class="mrf-preview-sub">起租明细</h4>'
		+ previewRowsHtml('leaseText', rows.leaseText)
		+ '<h4 class="mrf-preview-sub">其他推进</h4>'
		+ previewRowsHtml('doneText', rows.doneText),
		lock);

	var plan = '<h4 class="mrf-preview-sub">计划事项</h4>'
		+ previewRowsHtml('planText', rows.planText)
		+ '<h4 class="mrf-preview-sub">下周起租</h4>'
		+ '<div class="mrf-preview-metrics is-2">'
		+ previewMetricHtml('预计笔数', numUnit(nextLeaseCount, ' 笔'))
		+ previewMetricHtml('预计金额', numUnit(nextLeaseAmount, ' 万元'))
		+ '</div>'
		+ previewRowsHtml('nextLeaseText', rows.nextLeaseText);
	var risk = form.riskText ? form.riskText.value : '';
	var need = form.needText ? form.needText.value : '';
	if (risk || need) {
		plan += '<h4 class="mrf-preview-sub">补充：风险与协作</h4>';
		if (risk) {
			plan += previewTextHtml('风险与逾期', risk);
		}
		if (need) {
			plan += previewTextHtml('需协调支持', need);
		}
	}
	html += previewBlockHtml(3, '03', '下周计划', plan, lock);

	return html;
}
function pullLine(task?: any) {
	var box = document.querySelector('.mrf-rows[data-rows="doneText"]') as HTMLElement;
	if (!box) {
		return;
	}
	addRow(box, [task.projectName || '', task.title || '']);
	updateRowFoot(box);
}
function planLine(a?: any) {
	var box = document.querySelector('.mrf-rows[data-rows="planText"]') as HTMLElement;
	if (!box) {
		return;
	}
	addRow(box, [a.nextAction || '', a.name || '', a.nextDate ? fmtDate(a.nextDate) : '']);
	updateRowFoot(box);
}
export function nextWeekActions(projects?: any, week?: any) {
	var range = nextWeekRange();
	var out: any = [];
	projects.forEach(function (p?: any) {
		if (!p.nextAction) {
			return;
		}
		if ((p.status || '') === 'done') {
			return;
		}
		if (!p.nextDate) {
			return;
		}
		var d = String(p.nextDate).slice(0, 10);
		if (d < range.from || d > range.to) {
			return;
		}
		out.push(p);
	});
	return out;
}
function nextWeekRange() {
	var now = new Date();
	// getDay() 里 0 是周日，ISO 周以周一开头
	var dow = (now.getDay() + 6) % 7;
	var monday = new Date(now.getFullYear(), now.getMonth(), now.getDate() + (7 - dow));
	var sunday = new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + 6);
	return {from: ymd(monday), to: ymd(sunday)};
}
export function bindPlanActions(actions?: any) {
	if (!view) { return; }
	var all = document.getElementById('mrf-plan-pull-all') as HTMLElement;
	if (all) {
		all.addEventListener('click', function () {
			actions.forEach(function (a?: any) {
				planLine(a);
			});
			toast('已带入 ' + actions.length + ' 条，记得保存');
		});
	}
	view.querySelectorAll('[data-plan-pull]').forEach(function (btn?: any) {
		btn.addEventListener('click', function () {
			var a = actions[parseInt(btn.dataset.planPull, 10)];
			if (a) {
				planLine(a);
				toast('已带入一条');
			}
		});
	});
}
/**
 * 上周计划 → 本周「其他推进」：点一下把那一行（事项 + 要做的事）加进 doneText。
 */
export function bindPrevPlan(lines?: any) {
	if (!view) { return; }
	view.querySelectorAll('[data-plan-done]').forEach(function (btn?: any) {
		btn.addEventListener('click', function () {
			var line = lines && lines[parseInt(btn.dataset.planDone, 10)];
			if (!line) {
				return;
			}
			var cells = String(line).split('\t');
			var box = document.querySelector('.mrf-rows[data-rows="doneText"]') as HTMLElement;
			if (!box) {
				return;
			}
			addRow(box, [cells[0] || '', cells[1] || cells[0] || '']);
			updateRowFoot(box);
			btn.classList.add('is-used');
			btn.disabled = true;
			toast('已带入一条');
		});
	});
}
/**
 * 本周阶段推进 → 「其他推进」：一条一行「项目名 / 阶段：从 → 到」。
 */
export function bindStageChanges(changes?: any) {
	function push(c?: any) {
		var box = document.querySelector('.mrf-rows[data-rows="doneText"]') as HTMLElement;
		if (!box) {
			return;
		}
		addRow(box, [c.projectName || '', '阶段：' + stageText(c.from) + ' → ' + stageText(c.to) + (c.note ? '（' + c.note + '）' : '')]);
		updateRowFoot(box);
	}
	function stageText(k?: any) {
		var map: any = {reserve: '储备', initiate: '立项', dd: '尽调', risk: '风审', approve: '审批', sign: '签约', fund: '起租', post: '租后'};
		return map[k] || k || '';
	}
	var all = document.getElementById('mrf-stage-pull-all') as HTMLElement;
	if (all) {
		all.addEventListener('click', function () {
			(changes || []).forEach(push);
			toast('已带入 ' + (changes || []).length + ' 条，记得保存');
		});
	}
	view!.querySelectorAll('[data-stage-pull]').forEach(function (btn?: any) {
		btn.addEventListener('click', function () {
			var c = changes && changes[parseInt(btn.dataset.stagePull, 10)];
			if (c) {
				push(c);
				btn.disabled = true;
				btn.classList.add('is-used');
				toast('已带入一条');
			}
		});
	});
}

export function bindDoneTasks(tasks?: any) {
	if (!view) { return; }
	var all = document.getElementById('mrf-pull-all') as HTMLElement;
	if (all) {
		all.addEventListener('click', function () {
			tasks.forEach(function (t?: any) {
				pullLine(t);
			});
			toast('已带入 ' + tasks.length + ' 条，记得保存');
		});
	}
	view.querySelectorAll('[data-pull]').forEach(function (btn?: any) {
		btn.addEventListener('click', function () {
			var t = tasks[parseInt(btn.dataset.pull, 10)];
			if (t) {
				pullLine(t);
				toast('已带入一条');
			}
		});
	});
}
function reportInitialStep(lock?: any, report?: any) {
	lock = lock || {};
	if (lock.status === 'returned') {
		return 1;
	}
	if (lock.status === 'submitted' || lock.status === 'closed' || lock.status === 'locked') {
		return 4;
	}
	if (lock.locked || lock.submitted) {
		return 4;
	}
	if (report && report.submittedAt && lock.status !== 'returned') {
		return 4;
	}
	return 1;
}
export function bindReportForm(weekKey?: any, lock?: any, report?: any, week?: any) {
	var form = document.getElementById('mrf-report-form') as HTMLFormElement;
	if (!form) {
		return;
	}
	lock = lock || {};
	report = report || {};
	var state = { step: 1, lock: lock };
	var hint = document.getElementById('mrf-save-hint') as HTMLElement;
	var saveBtn = form.querySelector('button[data-submit="0"]') as HTMLButtonElement;
	var submitBtn = form.querySelector('button[data-submit="1"]') as HTMLButtonElement;
	var prevBtn = form.querySelector('[data-step-prev]') as HTMLElement;
	var nextBtn = form.querySelector('[data-step-next]') as HTMLElement;
	var autoBox = document.getElementById('mrf-autosave') as HTMLElement;
	var autoTimer = 0;
	var autoSaving = false;
	var autoDirty = false;
	var autoErrorShown = false;
	var manualQueue: any = null;
	var AUTOSAVE_DELAY = 1800;

	function applyLock() {
		if (!state.lock.locked) {
			return;
		}
		var holder = document.getElementById('mrf-report-locked') as HTMLElement;
		if (holder) {
			holder.innerHTML = '<div class="mrf-notice is-lock"><b>' + esc(state.lock.label || '已锁定')
				+ (state.lock.closed ? '<small class="mrf-closed">' + esc(state.lock.closedLabel || '已截止') + '</small>' : '')
				+ '</b><span>' + esc(state.lock.hint || '') + '</span></div>';
		}
		form.querySelectorAll('input, select, textarea').forEach(function (el?: any) {
			el.disabled = true;
		});
		form.querySelectorAll('button').forEach(function (btn?: any) {
			// 步骤条和上一页/下一页仍然可用，锁定只读也能翻看
			if (btn.matches('[data-step-go], [data-step-prev], [data-step-next]')) {
				return;
			}
			btn.disabled = true;
		});
	}

	function refreshPreview() {
		var box = document.getElementById('mrf-report-preview') as HTMLElement;
		if (box) {
			box.innerHTML = reportPreviewHtml(form, week, state.lock);
		}
	}

	function scrollToForm() {
		var scroller = document.querySelector('.mrf-scroller') as HTMLElement;
		if (!scroller) {
			form.scrollIntoView({ block: 'start' });
			return;
		}
		var offset = form.getBoundingClientRect().top - scroller.getBoundingClientRect().top;
		var top = Math.max(0, scroller.scrollTop + offset - 8);
		if (typeof scroller.scrollTo === 'function') {
			scroller.scrollTo({ top: top, behavior: REDUCE ? 'auto' : 'smooth' });
		} else {
			scroller.scrollTop = top;
		}
	}

	function setStep(step?: any, opts?: any) {
		opts = opts || {};
		step = Math.max(1, Math.min(4, parseInt(step, 10) || 1));
		state.step = step;

		form.querySelectorAll('[data-step-panel]').forEach(function (panel?: any) {
			panel.hidden = String(panel.dataset.stepPanel) !== String(step);
		});
		form.querySelectorAll('[data-step-go]').forEach(function (btn?: any) {
			var on = String(btn.dataset.stepGo) === String(step);
			btn.classList.toggle('is-active', on);
			if (on) {
				btn.setAttribute('aria-current', 'step');
			} else {
				btn.removeAttribute('aria-current');
			}
		});

		if (prevBtn) {
			prevBtn.hidden = step === 1;
		}
		if (nextBtn) {
			nextBtn.hidden = step === 4;
			nextBtn.textContent = step === 3 ? '预览' : '下一步';
		}

		var onPreview = step === 4 && !state.lock.locked;
		if (saveBtn) {
			saveBtn.hidden = !onPreview;
			saveBtn.disabled = !onPreview;
		}
		if (submitBtn) {
			submitBtn.hidden = !onPreview;
			submitBtn.disabled = !onPreview;
		}
		if (step === 4) {
			refreshPreview();
		}

		if (hint && !opts.keepHint) {
			if (step === 4 && state.lock.locked) {
				hint.textContent = '只读预览 · 该周已锁定';
			} else if (step === 4) {
				hint.textContent = '请确认内容后提交';
			} else if (state.lock.locked) {
				hint.textContent = '第 ' + step + ' / 3 步 · 只读';
			} else {
				hint.textContent = '第 ' + step + ' / 3 步 · 内容将在预览页一次性提交';
			}
		}

		if (opts.focus !== false) {
			var panel = form.querySelector('[data-step-panel="' + step + '"]') as HTMLElement;
			if (panel && typeof panel.focus === 'function') {
				panel.focus({ preventScroll: true });
			}
		}
		if (opts.scroll !== false) {
			scrollToForm();
		}
	}

	function stamp() {
		return new Date().toLocaleTimeString();
	}

	function setAuto(text?: any, cls?: any) {
		if (!autoBox) {
			return;
		}
		var body = text || '';
		var next = 'mrf-autosave' + (cls ? ' ' + cls : '');
		if (autoBox.textContent === body && autoBox.className === next) {
			return;
		}
		autoBox.textContent = body;
		autoBox.className = next;
	}

	function autosaveAllowed() {
		if (state.lock.locked) {
			return false;
		}
		// 没有记录 + 已过截止时间：不自动造一份会被作废的草稿；仍可手动保存 / 补交
		if (state.lock.status === 'missing' && state.lock.deadline
			&& Date.now() / 1000 > state.lock.deadline) {
			return false;
		}
		return true;
	}

	function autoBase() {
		if (!autoBox) {
			return;
		}
		if (state.lock.locked) {
			setAuto('', '');
		} else if (!autosaveAllowed()) {
			setAuto('已过截止时间，自动保存已停止', 'is-error');
		} else if (state.lock.submitted) {
			setAuto('修改会自动保存', 'is-on');
		} else {
			setAuto('草稿自动保存已开启', 'is-on');
		}
	}

	function clearAutoTimer() {
		if (autoTimer) {
			window.clearTimeout(autoTimer);
			autoTimer = 0;
		}
	}

	function payloadFor(isSubmit?: any) {
		var rows = collectRows(form);
		return {
			weekKey: weekKey,
			doneText: rows.doneText || '',
			planText: rows.planText || '',
			riskText: form.riskText.value,
			needText: form.needText.value,
			investAmount: parseInt(form.investAmount.value, 10) || 0,
			leaseCount: parseInt(form.leaseCount.value, 10) || 0,
			approveCount: parseInt(form.approveCount.value, 10) || 0,
			visitCount: parseInt(form.visitCount.value, 10) || 0,
			visitText: rows.visitText || '',
			leaseText: rows.leaseText || '',
			nextLeaseCount: parseInt(form.nextLeaseCount.value, 10) || 0,
			nextLeaseAmount: parseInt(form.nextLeaseAmount.value, 10) || 0,
			nextLeaseText: rows.nextLeaseText || '',
			submit: isSubmit,
			expectedAt: parseInt(form.dataset.updatedAt || '0', 10) || 0
		};
	}

	/** 手动保存 / 提交；自动保存在飞时先排队，避免两个请求互相覆盖 */
	function runManual(isSubmit?: any, btn?: any) {
		// 保存/提交时间：.then 与 .catch 里都要用，所以放在外层作用域
		var time = stamp();
		clearAutoTimer();
		autoDirty = false;
		autoErrorShown = false;
		manualQueue = null;
		if (btn) {
			btn.disabled = true;
			btn.textContent = isSubmit ? '提交中…' : '保存中…';
		}
		var other = form.querySelector('button[data-submit="' + (isSubmit ? '0' : '1') + '"]') as HTMLButtonElement;
		if (other) {
			other.disabled = true;
		}
		api('/api/v1/report', 'POST', payloadFor(isSubmit)).then(function (res?: any) {
			toast(isSubmit ? '已提交' : '已保存');
			if (btn) {
				btn.disabled = false;
				btn.textContent = isSubmit ? '提交汇报' : '保存草稿';
			}
			if (other) {
				other.disabled = false;
			}
			// 更新乐观锁版本号
			if (res && res.updatedAt) {
				form.dataset.updatedAt = res.updatedAt;
			}
			if (res && res.lock) {
				state.lock = res.lock;
			}
			if (state.lock.locked) {
				applyLock();
				setStep(state.step, { focus: false, scroll: false });
				setAuto('该周已锁定，自动保存已停止', 'is-error');
				return;
			}
			if (isSubmit) {
				applyLock();
				setStep(4, { keepHint: true, focus: false, scroll: false });
				if (hint) {
					hint.textContent = '已提交 · ' + time;
				}
				autoBase();
			} else {
				if (state.step === 4) {
					refreshPreview();
				}
				if (hint) {
					hint.textContent = '已保存 · ' + time;
				}
				autoBase();
				if (autosaveAllowed()) {
					setAuto('已保存 · ' + time, 'is-saved');
				}
			}
		}).catch(function (err?: any) {
			var msg = String(err.message || '');
			// 乐观锁冲突 409
			if (msg.indexOf('conflict') >= 0 || msg.indexOf('已被他人修改') >= 0) {
				if (btn) {
					btn.disabled = false;
					btn.textContent = isSubmit ? '提交汇报' : '保存草稿';
				}
				if (other) {
					other.disabled = false;
				}
				if (confirm('该汇报已被他人修改（' + time + '）。\n点击「确定」重新载入最新内容（丢弃本页改动），\n点击「取消」保留本页改动，稍后再试。')) {
					location.reload();
				}
				if (hint) {
					hint.textContent = '版本冲突，请重新载入';
				}
				if (autosaveAllowed()) {
					setAuto('版本冲突，请重新载入', 'is-error');
				}
				return;
			}
			toast('保存失败：' + msg, true);
			if (btn) {
				btn.disabled = false;
				btn.textContent = isSubmit ? '提交汇报' : '保存草稿';
			}
			if (other) {
				other.disabled = false;
			}
			if (msg.indexOf('锁定') >= 0) {
				state.lock.locked = true;
				state.lock.status = 'locked';
				state.lock.label = state.lock.label || '已锁定';
				state.lock.hint = msg;
				applyLock();
				setStep(state.step, { focus: false, scroll: false });
				setAuto('该周已锁定，自动保存已停止', 'is-error');
				return;
			}
			if (hint) {
				hint.textContent = '保存失败，请重试';
			}
			if (autosaveAllowed()) {
				setAuto('保存失败，请重试', 'is-error');
			} else {
				autoBase();
			}
		});
	}

	function scheduleAuto() {
		if (!autosaveAllowed()) {
			autoBase();
			return;
		}
		autoDirty = true;
		if (autoSaving) {
			setAuto('有修改未保存，等待当前保存完成…', 'is-pending');
			return;
		}
		clearAutoTimer();
		setAuto('有未保存修改，稍后自动保存…', 'is-pending');
		autoTimer = window.setTimeout(runAuto, AUTOSAVE_DELAY);
	}

	function runAuto() {
		autoTimer = 0;
		if (!autosaveAllowed()) {
			autoBase();
			return;
		}
		if (autoSaving || !autoDirty) {
			return;
		}
		autoSaving = true;
		autoDirty = false;
		setAuto('正在自动保存…', 'is-saving');
		api('/api/v1/report', 'POST', payloadFor(false)).then(function (res?: any) {
			autoSaving = false;
			// 更新乐观锁版本号
			if (res && res.updatedAt) {
				form.dataset.updatedAt = res.updatedAt;
			}
			if (res && res.lock) {
				state.lock = res.lock;
			}
			if (state.lock.locked) {
				manualQueue = null;
				applyLock();
				setStep(state.step, { focus: false, scroll: false });
				setAuto('该周已锁定，自动保存已停止', 'is-error');
				return;
			}
			if (state.step === 4) {
				refreshPreview();
			}
			if (manualQueue) {
				var queued = manualQueue;
				manualQueue = null;
				setAuto('自动保存完成，正在继续提交…', 'is-saving');
				runManual(queued.isSubmit, queued.btn);
				return;
			}
			if (autoDirty) {
				scheduleAuto();
				return;
			}
			autoErrorShown = false;
			setAuto('已自动保存 · ' + stamp(), 'is-saved');
		}).catch(function (err?: any) {
			autoSaving = false;
			autoDirty = true;
			var msg = String(err.message || '');
			// 乐观锁冲突：自动保存时静默重试一次（用最新表单内容）
			if (msg.indexOf('conflict') >= 0 || msg.indexOf('已被他人修改') >= 0) {
				if (manualQueue) {
					// 有手动排队，让手动操作处理冲突
					var queued = manualQueue;
					manualQueue = null;
					runManual(queued.isSubmit, queued.btn);
				} else {
					// 纯自动保存冲突：重新载入页面（避免覆盖他人改动）
					toast('检测到并发修改，正在重新载入…', true);
					setTimeout(function () { location.reload(); }, 800);
				}
				return;
			}
			if (msg.indexOf('锁定') >= 0) {
				state.lock.locked = true;
				state.lock.status = 'locked';
				state.lock.label = state.lock.label || '已锁定';
				state.lock.hint = msg;
				manualQueue = null;
				applyLock();
				setStep(state.step, { focus: false, scroll: false });
				setAuto('该周已锁定，自动保存已停止', 'is-error');
				return;
			}
			if (manualQueue) {
				var queued = manualQueue;
				manualQueue = null;
				runManual(queued.isSubmit, queued.btn);
				return;
			}
			setAuto('自动保存失败，请手动保存', 'is-error');
			if (!autoErrorShown) {
				toast('自动保存失败：' + msg, true);
				autoErrorShown = true;
			}
		});
	}

	form.addEventListener('mrf:changed', function () {
		if (state.step === 4) {
			refreshPreview();
		}
		scheduleAuto();
	});
	form.addEventListener('input', scheduleAuto);
	form.addEventListener('change', scheduleAuto);
	form.addEventListener('paste', function (e?: any) {
		// 多行粘贴由 bindRowPaste 直接写 value，不会触发 input
		if (e.target.closest && e.target.closest('.mrf-cell')) {
			scheduleAuto();
		}
	});

	form.addEventListener('click', function (e?: any) {
		var go = e.target.closest('[data-step-go]');
		if (go) {
			setStep(parseInt(go.dataset.stepGo, 10), {});
			return;
		}
		var edit = e.target.closest('[data-step-edit]');
		if (edit) {
			setStep(parseInt(edit.dataset.stepEdit, 10), {});
			return;
		}
		var prev = e.target.closest('[data-step-prev]');
		if (prev) {
			setStep(state.step - 1, {});
			return;
		}
		var next = e.target.closest('[data-step-next]');
		if (next) {
			setStep(state.step + 1, {});
			return;
		}
		// 加行、删行、按行数回填、带入项目动作都不触发 input，单独安排自动保存
		if (e.target.closest('.mrf-rowadd, .mrf-row-del, .mrf-rowfill, [data-pull], [data-plan-pull], #mrf-pull-all, #mrf-plan-pull-all')) {
			scheduleAuto();
		}
	});

	applyLock();
	autoBase();

	if (!state.lock.locked) {
		form.addEventListener('submit', function (e?: any) {
			e.preventDefault();
			// 前 3 步没有提交按钮；回车也不能偷偷提交
			if (state.step !== 4) {
				return;
			}
			var submitter = e.submitter;
			if (!submitter || !submitter.dataset
				|| (submitter.dataset.submit !== '0' && submitter.dataset.submit !== '1')) {
				return;
			}
			var isSubmit = submitter.dataset.submit === '1';
			var btn = submitter;
			if (manualQueue) {
				return;
			}
			if (autoSaving) {
				manualQueue = { isSubmit: isSubmit, btn: btn };
				form.querySelectorAll('button[data-submit]').forEach(function (b?: any) {
					b.disabled = true;
				});
				btn.textContent = '等待自动保存…';
				setAuto('正在自动保存，随后继续…', 'is-saving');
				return;
			}
			runManual(isSubmit, btn);
		});
	}

	setStep(reportInitialStep(state.lock, report), { focus: false, scroll: false });
}
export function loadHistory() {
	var box = document.getElementById('mrf-history') as HTMLElement;
	if (!box) {
		return;
	}
	var st = HIST.main;
	api('/api/v1/reports?limit=' + st.size + '&offset=' + (st.page - 1) * st.size).then(function (data?: any) {
		st.total = data.total || 0;
		if (!data.reports.length) {
			box.innerHTML = '<span class="mrf-muted">还没有历史记录</span>';
			return;
		}
		box.innerHTML = data.reports.map(function (r?: any) {
			var flag = r.weekKey === data.current ? ' <span class="mrf-pill info">本周</span>' : '';
			var amount = r.investAmount ? num(r.investAmount) + ' 万' : '—';
			return '<button type="button" class="mrf-hist-item" data-week="' + esc(r.weekKey) + '">'
				+ '<span class="wk">' + esc(r.label) + flag + '</span>'
				+ '<span class="dt">' + amount + '</span></button>';
		}).join('') + histPager('main');
		bindHistPager(box, 'main', loadHistory);
		box.querySelectorAll('[data-week]').forEach(function (el?: any) {
			el.addEventListener('click', function () {
				var target = data.reports.filter(function (r?: any) {
					return r.weekKey === el.dataset.week;
				})[0];
				if (!target) {
					return;
				}
				var form = document.getElementById('mrf-report-form') as HTMLFormElement;
				if (!form) {
					return;
				}
				fillRows('doneText', target.doneText || '');
				fillRows('planText', target.planText || '');
				fillRows('visitText', target.visitText || '');
				fillRows('leaseText', target.leaseText || '');
				fillRows('nextLeaseText', target.nextLeaseText || '');
				form.riskText.value = target.riskText || '';
				form.needText.value = target.needText || '';
				form.investAmount.value = target.investAmount || 0;
				form.leaseCount.value = target.leaseCount || 0;
				form.approveCount.value = target.approveCount || 0;
				form.visitCount.value = target.visitCount || 0;
				form.nextLeaseCount.value = target.nextLeaseCount || 0;
				form.nextLeaseAmount.value = target.nextLeaseAmount || 0;
				form.dispatchEvent(new Event('mrf:changed', { bubbles: true }));
				form.scrollIntoView({ behavior: 'smooth', block: 'center' });
				toast('已回填 ' + target.label + ' 的内容，修改后请重新保存');
			});
		});
	}).catch(function (err?: any) {
		box.innerHTML = '<span class="mrf-muted">加载失败</span>';
		if (window.Sentry) { window.Sentry.captureException(err); }
	});
}
function syncWeekUrl(key?: any, isCurrent?: any) {
	if (!window.history || !window.history.replaceState) {
		return;
	}
	var u = new URL(window.location.href);
	if (isCurrent || !key) {
		u.searchParams.delete('week');
	} else {
		u.searchParams.set('week', key);
	}
	window.history.replaceState(null, '', u.pathname + u.search + u.hash);
}
function weekNav(data?: any) {
	var nav = data.nav || {};
	var cur = data.week ? data.week.key : '';
	var html = '<div class="mrf-weeknav" role="group" aria-label="切换周次">';
	html += '<button type="button" class="mrf-btn ghost sm" data-teamweek="' + esc(nav.prev || '') + '"'
		+ (nav.prev ? '' : ' disabled') + ' title="上一周">‹ 上一周</button>';
	html += '<select class="mrf-tb-select mrf-weeknav-sel" id="mrf-team-week" aria-label="选择周次">';
	(nav.weeks || []).forEach(function (w?: any) {
		html += '<option value="' + esc(w.key) + '"' + (w.key === cur ? ' selected' : '') + '>'
			+ esc(w.label) + (w.key === nav.current ? '（本周）' : '') + '</option>';
	});
	html += '</select>';
	html += '<button type="button" class="mrf-btn ghost sm" data-teamweek="' + esc(nav.next || '') + '"'
		+ (nav.next ? '' : ' disabled') + ' title="' + (nav.next ? '下一周' : '已经是本周，不能看未来的周') + '">下一周 ›</button>';
	if (nav.current && !nav.isCurrent) {
		html += '<button type="button" class="mrf-btn ghost sm" data-teamweek="' + esc(nav.current) + '">回到本周</button>';
	}
	html += '</div>';
	return html;
}
/**
 * 风险与需协调汇总：把该周所有（正式提交过的）周报里的 riskText / needText 列出来。
 * 只列内容，不重复人名卡片；按人分组，一人一块。没有内容就整个面板隐藏。
 */
function renderRiskPanel(rows?: any, isCurrent?: any) {
	var panel = document.getElementById('mrf-riskpanel') as HTMLElement;
	var body = document.getElementById('mrf-riskbody') as HTMLElement;
	var count = document.getElementById('mrf-riskcount') as HTMLElement;
	if (!panel || !body) {
		return;
	}
	var items: any[] = [];
	(rows || []).forEach(function (r?: any) {
		var rep = r.report;
		if (!rep || !r.submitted) {
			return;
		}
		var risk = String(rep.riskText || '').trim();
		var need = String(rep.needText || '').trim();
		if (!risk && !need) {
			return;
		}
		items.push({ name: r.name, dept: r.deptName, risk: risk, need: need });
	});
	if (!items.length) {
		panel.hidden = true;
		return;
	}
	panel.hidden = false;
	count.textContent = items.length + ' 人';
	var html = '';
	items.forEach(function (it?: any) {
		html += '<div class="mrf-riskitem">';
		html += '<div class="mrf-riskitem-head"><b>' + esc(it.name) + '</b>' + (it.dept ? '<span>' + esc(it.dept) + '</span>' : '') + '</div>';
		if (it.risk) {
			html += '<p class="mrf-risk-risk"><em>风险</em>' + esc(it.risk).replace(/\n/g, '<br>') + '</p>';
		}
		if (it.need) {
			html += '<p class="mrf-risk-need"><em>需协调</em>' + esc(it.need).replace(/\n/g, '<br>') + '</p>';
		}
		html += '</div>';
	});
	body.innerHTML = html;
}

export function loadTeam(weekKey?: any) {
	if (weekKey !== undefined) {
		state.teamWeek = weekKey;
	}
	var q = state.teamWeek ? '?weekKey=' + encodeURIComponent(state.teamWeek) : '';
	api('/api/v1/team' + q).then(function (data?: any) {
		var box = document.getElementById('mrf-team') as HTMLElement;
		if (!box) {
			return;
		}
		var nav = data.nav || {};
		var isCur = nav.isCurrent !== false;
		syncWeekUrl(data.week ? data.week.key : '', isCur);
		var allRows = data.rows || [];
		// 应交名单只含需要写周报的人（r.due）；不需要写但这周交过的人单独列一行，不计入统计
		var rows = allRows.filter(function (r?: any) {
			return r.due !== false;
		});
		var extra = allRows.filter(function (r?: any) {
			return r.due === false && !!r.submitted;
		});
		var pct = data.total ? Math.round(data.submitted * 100 / data.total) : 0;
		// 该周业绩由后端 ReportDuty::weekStats 算（与概览同一函数、同一成员口径，1.32.4）
		var ws = data.weekStats || {};
		var invest = ws.invest || 0;
		var lease = ws.lease || 0;

		var html = weekNav(data);
		if (!isCur && data.week) {
			html += '<p class="mrf-hint mrf-weeknav-hint">历史周</p>';
		}
		html += '<div class="mrf-team-num"><b>' + data.submitted + '</b>'
			+ '<span>/ ' + data.total + ' 人已提交</span></div>';
		html += '<div class="mrf-bar"><i style="width:' + pct + '%"></i></div>';
		html += '<p class="mrf-hint" style="margin:var(--mrf-sp-2) 0 10px">' + (isCur ? '本周' : '该周') + esc(scopeWord() === '我' ? '' : scopeWord())
			+ '投放 ' + numUnit(invest, ' 万元') + ' · 起租 ' + numUnit(lease, ' 笔') + '</p>';

		// 全辖按二级部门分组；区域总监、业务主管按三级部门分组（兼岗：各岗位覆盖的部门都列，名单由后端按并集给出）
		var byLeaf = !SEES_ALL;
		var keys = [];
		if (byLeaf) {
			DEPT2.forEach(function (l2?: any) {
				(l2.children || []).forEach(function (l3?: any) {
					if (rows.some(function (r?: any) {
						return (r.dept3 || '') === l3.id;
					})) {
						keys.push(l3.id);
					}
				});
			});
			if (rows.some(function (r?: any) {
				return !r.dept3;
			})) {
				keys.push('');
			}
		} else {
			DEPT2.forEach(function (l2?: any) {
				if (rows.some(function (r?: any) {
					return (r.dept2 || '') === l2.id;
				})) {
					keys.push(l2.id);
				}
			});
			if (rows.some(function (r?: any) {
				return !r.dept2;
			})) {
				keys.push('');
			}
		}

		keys.forEach(function (key?: any) {
			var group = rows.filter(function (r?: any) {
				return (byLeaf ? (r.dept3 || '') : (r.dept2 || '')) === key;
			});
			var done = group.filter(function (r?: any) {
				return r.submitted;
			}).length;
			var lack = group.filter(function (r?: any) {
				return !r.submitted;
			});
			var label = key ? (byLeaf ? leafNameOf(key) : dept2Name(key)) : '未分配部门';
			html += '<div class="mrf-teamdept">';
			html += '<div class="mrf-teamdept-head"><b>' + esc(label) + '</b>'
				+ '<span class="' + (done < group.length ? 'is-warn' : 'is-ok') + '">' + done + '/' + group.length + '</span></div>';
			if (!lack.length) {
				html += '<p class="mrf-teamdept-ok">全部已提交</p>';
			} else if (!CAN.manage) {
				// 有逐人状态行（manage）时名单已在下面，不再先列一排未提交人名（1.32.4）
				html += '<div class="mrf-chips">';
				lack.forEach(function (r?: any) {
					var title = (r.deptName || '') + (r.roleName ? ' · ' + r.roleName : '');
					// 只存了草稿的人也在未交名单里，名字后标「草稿」以区分没写的人
					var draft = r.lock && r.lock.status ? r.lock.status === 'draft' : (r.hasReport && !r.submitted);
					html += '<span class="mrf-chip' + (draft ? ' is-draft' : '') + '" title="' + esc(title) + '">' + esc(r.name)
						+ (draft ? '<small>草稿</small>' : '') + '</span>';
				});
				html += '</div>';
			}
			if (CAN.manage) {
				html += '<div class="mrf-teamrows">';
				group.forEach(function (r?: any) {
					var lk = r.lock || {};
					html += '<div class="mrf-teamrow">';
					html += '<span class="mrf-teamrow-name">' + esc(r.name) + '</span>';
					html += '<span class="mrf-teamrow-state is-' + esc(lk.state || 'open')
						+ (lk.status ? ' is-' + esc(lk.status) : '') + '">'
						+ esc(lk.label || (r.submitted ? '已提交' : (r.hasReport ? '草稿（未提交）' : '未提交')))
						+ (lk.closed ? '<small class="mrf-closed">' + esc(lk.closedLabel || '已截止') + '</small>' : '') + '</span>';
					// 已封存的、以及作废的草稿（lk.discarded）都可以退回让本人补交
					if (lk.state === 1 || lk.discarded) {
						html += '<button type="button" class="mrf-btn ghost sm" data-return="' + esc(r.uid) + '">退回修改</button>';
					} else if (lk.state === 2) {
						html += '<span class="mrf-teamrow-note">已退回，等他补交</span>';
					}
					html += '</div>';
				});
				html += '</div>';
			}
			html += '</div>';
		});

		if (extra.length) {
			html += '<div class="mrf-teamdept"><div class="mrf-teamdept-head"><b>无需汇报但本周有周报</b>'
				+ '<span>' + extra.length + '</span></div><div class="mrf-chips">';
			extra.forEach(function (r?: any) {
				html += '<span class="mrf-chip" title="' + esc((r.deptName || '') + (r.roleName ? ' · ' + r.roleName : '')) + '">' + esc(r.name) + '</span>';
			});
			html += '</div></div>';
		}
		if (!rows.length) {
			html += '<p class="mrf-muted">' + esc(scopeWord()) + '范围内没有需要写周报的人（只有客户经理、业务主管需要）。</p>';
		}

		box.innerHTML = html;
		renderRiskPanel(allRows, isCur);
		box.querySelectorAll('[data-teamweek]').forEach(function (btn?: any) {
			btn.addEventListener('click', function () {
				var k = btn.getAttribute('data-teamweek');
				if (k) {
					box.querySelectorAll('[data-teamweek], #mrf-team-week').forEach(function (el?: any) { el.disabled = true; });
					loadTeam(k === nav.current ? '' : k);
				}
			});
		});
		var wkSel = document.getElementById('mrf-team-week') as HTMLSelectElement;
		if (wkSel) {
			wkSel.addEventListener('change', function () {
				wkSel.disabled = true;
				loadTeam(wkSel.value === nav.current ? '' : wkSel.value);
			});
		}
		box.querySelectorAll('[data-return]').forEach(function (btn?: any) {
			btn.addEventListener('click', function () {
				btn.disabled = true;
				api('/api/v1/report/return', 'POST', {uid: btn.dataset.return, weekKey: data.week.key}).then(function () {
					toast('已退回，等他重新提交');
					loadTeam();
				}).catch(function (err?: any) {
					btn.disabled = false;
					toast('退回失败：' + err.message, true);
				});
			});
		});
	}).catch(function (err?: any) {
		// URL 里带了未来周 / 非法周：提示后回到本周
		if (state.teamWeek) {
			toast('不能查看这一周（' + err.message + '），已回到本周', true);
			syncWeekUrl('', true);
			loadTeam('');
			return;
		}
		var box = document.getElementById('mrf-team') as HTMLElement;
		if (box) {
			box.innerHTML = '<span class="mrf-muted">加载失败</span>';
		}
	});
}
