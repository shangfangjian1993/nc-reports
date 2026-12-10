import { fmtDate, isOverdue, isoWeekRange } from '../utils/datetime';
import { num } from '../utils/format';
import { esc } from '../utils/helpers';
import { STAGES, STAGE_INDEX, stageIndex, stageLabel } from '../utils/stage';
import { emptyState } from '../utils/ui';
import { deptLabelOf, state, view } from './01-shell';
import { confirmDialog, toastAction } from './02-dialogs';
import { api, setToolbar, toast, url, loadError } from './04-utils';
import { BIZ_TYPES, pill, projectTitle } from './05-constants';
import { auditListHtml, timelineHtml } from './07-audit-recycle';
import { renderProjectForm, renderProjects } from './10-project-list';
import { mentionsHtml } from './13-wizard';
export function renderProject(id?: any) {
	const v = view;
	if (!v) { return; }
	v.innerHTML = '<div class="mrf-loading">正在加载…</div>';
	api('/api/v1/project/' + id).then(function (data?: any) {
		var p = data.project;
		var tasks = data.tasks || [];
		// 周报里对这个项目的提及（单独拉，失败不影响页面）
		api('/api/v1/project/' + id + '/mentions').then(function (m?: any) {
			data.mentions = m.mentions || [];
			var box = document.getElementById('mrf-mentions') as HTMLElement;
			if (box) {
				box.innerHTML = mentionsHtml(data.mentions);
				var cnt = document.getElementById('mrf-mentions-count') as HTMLElement;
				if (cnt) {
					cnt.textContent = String(data.mentions.length);
				}
			}
		}).catch(function (err?: any) {
			/* 拉不到就当没有；上报以便排查 */
			if (window.Sentry) { window.Sentry.captureException(err); }
		});
		var html = '';

		html += '<section class="mrf-panel mrf-panel-form">';
		html += '<div class="mrf-projhead">';
		html += '<div><a class="mrf-back" href="' + url('/projects') + '">← 全部项目</a>';
		html += '<h2>' + esc(projectTitle(p)) + pill(p.status) + '</h2>';
		html += '<p class="mrf-desc">' + esc(p.name) + (p.assetDesc ? ' · ' + esc(p.assetDesc) : '') + '</p>';
		html += '<p class="mrf-meta"><span>' + esc((BIZ_TYPES as any)[p.bizType] || '直租') + '</span>'
			+ '<span>' + esc(p.deptId ? deptLabelOf(p.deptId) : '未分配部门') + '</span>'
			+ '<span>主办 ' + esc(p.ownerName) + '</span>'
			+ (p.dueDate ? '<span>计划起租 ' + fmtDate(p.dueDate) + '</span>' : '')
			+ '</p></div>';
		if (data.canEdit || data.canDelete) {
			html += '<div class="mrf-head-actions">';
			if (data.canEdit) {
				html += '<button type="button" class="mrf-btn ghost" id="mrf-edit-project">编辑</button>';
			}
			if (data.canDelete) {
				html += '<button type="button" class="mrf-btn danger" id="mrf-del-project">删除</button>';
			}
			html += '</div>';
		}
		html += '</div>';

		html += '<div class="mrf-facts">';
		html += fact('项目金额', p.amount ? num(p.amount) + ' 万元' : '—');
		html += fact('期限', p.termMonths ? p.termMonths + ' 个月' : '—');
		html += fact('综合收益率', p.rate ? Number(p.rate).toFixed(2) + '%' : '—');
		// 当前阶段看下面的阶段条（1.32.4：不再另占一格重复）
		html += '</div>';

		html += '<div class="mrf-stagewrap">' + stageBar(p.stage, data.canEdit) + '</div>';

		if (p.nextAction) {
			var over = isOverdue(p.nextDate);
			html += '<div class="mrf-next' + (over ? ' is-over' : '') + '">'
				+ '<span>下一步</span><b>' + esc(p.nextAction) + '</b>'
				+ (p.nextDate ? '<em>' + fmtDate(p.nextDate) + (over ? ' · 已超期' : '') + '</em>' : '')
				+ '</div>';
		}

		html += '<div id="mrf-project-edit-slot"></div>';
		html += '</section>';

		// 本周进展：阶段推进 + 完成任务 + 被周报提到，三样合成一屏（原来分散在三个面板里翻）
		html += weekProgressHtml(data, p);

		html += '<section class="mrf-panel">';
		html += '<div class="mrf-panel-head"><h2>被写进周报<span class="mrf-count" id="mrf-mentions-count">'
			+ (data.mentions || []).length + '</span></h2></div>';
		html += '<div class="mrf-panel-body" id="mrf-mentions">'
			+ mentionsHtml(data.mentions || []) + '</div>';
		html += '</section>';

		html += '<section class="mrf-panel">';
		html += '<div class="mrf-panel-head"><h2>阶段时间线<span class="mrf-count">'
			+ (data.timeline || []).length + '</span></h2></div>';
		html += '<div class="mrf-panel-body">' + timelineHtml(data.timeline || []) + '</div>';
		html += '</section>';

		html += '<section class="mrf-panel">';
		html += '<div class="mrf-panel-head"><h2>操作记录</h2></div>';
		// 阶段推进已在「阶段时间线」里（带中文阶段名与原因），操作记录不再重复列（1.32.4）；
		// 没有时间线的老项目（1.19 以前）仍在这里看阶段推进
		var auditRows = (data.timeline || []).length
			? (data.audit || []).filter(function (a?: any) { return a.action !== 'stage'; })
			: (data.audit || []);
		html += '<div class="mrf-panel-body">' + auditListHtml(auditRows, '还没有操作记录。') + '</div>';
		html += '</section>';

		html += '<section class="mrf-panel">';
		html += '<div class="mrf-panel-head"><h2>阶段任务<span class="mrf-count">' + tasks.length + '</span></h2>'
			+ '<button type="button" class="mrf-btn sm ghost" id="mrf-new-task">添加任务</button></div>';
		html += '<div id="mrf-task-form"></div>';
		html += '<div class="mrf-panel-body" id="mrf-tasks"></div>';
		html += '</section>';

		// 项目名在页头（手机上工具栏标题隐藏，页头是唯一位置），工具栏只写页面名（1.32.4）
		setToolbar('项目详情', '');
		v.innerHTML = html;
		renderTaskList(tasks);
		bindProjectActions(p, data);
		bindStageBar(p, data.canEdit);
	}).catch(function (err?: any) {
		loadError(err, function () { renderProject(state.projectId); });
	});
}
function fact(label?: any, value?: any) {
	return '<div class="mrf-fact"><span>' + esc(label) + '</span><b>' + esc(value) + '</b></div>';
}
function stageBar(current?: any, editable?: any) {
	var idx = STAGE_INDEX[current] || 0;
	var html = '<div class="mrf-stagebar">';
	STAGES.forEach(function (s?: any, i?: any) {
		var cls = i < idx ? ' is-done' : (i === idx ? ' is-on' : '');
		html += '<button type="button" class="mrf-stage' + cls + '"' + (editable ? ' data-stage="' + s.key + '"' : ' disabled') + '>'
			+ '<i></i><b>' + s.label + '</b></button>';
	});
	return html + '</div>';
}
function bindStageBar(project?: any, editable?: any) {
	if (!editable) {
		return;
	}
	const v = view;
	if (!v) {
		return;
	}
	v.querySelectorAll('[data-stage]').forEach(function (btn?: any) {
		btn.addEventListener('click', function () {
			var stage = btn.dataset.stage;
			if (stage === project.stage) {
				return;
			}
			var back = stageIndex(stage) < stageIndex(project.stage);
			confirmDialog({
				title: (back ? '回退到「' : '推进到「') + stageLabel(stage) + '」',
				body: back
					? '回退要写明原因，原因会记进阶段时间线。'
					: '推进理由会记进阶段时间线，方便以后回溯。',
				input: {
					name: 'note',
					label: '推进理由',
					placeholder: back ? '例如：尽调未通过，退回储备' : '例如：已收到近三年审计报告',
					required: back,
					requiredText: '回退阶段要写明原因。'
				},
				okText: back ? '确认回退' : '确认推进',
				danger: back
			}).then(function (v?: any) {
				if (!v) {
					return;
				}
				api('/api/v1/project/' + project.id + '/stage', 'POST', {
					stage: stage,
					note: v.note || ''
				}).then(function () {
					toast('已' + (back ? '回退到' : '推进到') + '「' + stageLabel(stage) + '」');
					renderProject(state.projectId);
				}).catch(function (err?: any) {
					toast('操作失败：' + err.message, true);
				});
			});
		});
	});
}
/**
 * 本周进展卡片：这一周这个项目发生了什么。
 * 数据都在详情接口里（timeline / tasks / mentions），纯前端汇总。
 */
function weekProgressHtml(data?: any, p?: any) {
	var rootEl = document.getElementById('mrf');
	var weekKey = (rootEl && rootEl.dataset.week) || '';
	var range = isoWeekRange(weekKey);
	if (!range) {
		return '';
	}
	var inWeek = function (ts?: any) {
		var t = Number(ts) || 0;
		return t >= range!.from && t <= range!.to;
	};
	var stages = (data.timeline || []).filter(function (l?: any) { return inWeek(l.createdAt); });
	var doneTasks = (data.tasks || []).filter(function (t?: any) { return t.status === 'done' && inWeek(t.updatedAt); });
	var mentioned = (data.mentions || []).filter(function (m?: any) { return m.weekKey === weekKey; });
	if (!stages.length && !doneTasks.length && !mentioned.length) {
		return '';
	}
	var html = '<section class="mrf-panel mrf-weekprogress">';
	html += '<div class="mrf-panel-head"><h2>本周进展<span class="mrf-count">' + esc(weekKey) + '</span></h2></div>';
	html += '<div class="mrf-panel-body"><div class="mrf-simple">';
	stages.forEach(function (l?: any) {
		html += '<div class="mrf-simple-item"><div class="t"><b>阶段 ' + esc(stageLabel(l.fromStage))
			+ ' → ' + esc(stageLabel(l.toStage)) + '</b>'
			+ (l.note ? '<span>' + esc(l.note) + '</span>' : '')
			+ '</div><div class="when">' + esc(l.actorName || '') + '</div></div>';
	});
	doneTasks.forEach(function (t?: any) {
		html += '<div class="mrf-simple-item"><div class="t"><b>' + esc(t.title) + '</b>'
			+ '<span>任务完成</span></div>'
			+ '<div class="when">' + esc(t.assigneeName || '') + '</div></div>';
	});
	mentioned.forEach(function (m?: any) {
		html += '<div class="mrf-simple-item"><div class="t"><b>周报提到</b>'
			+ '<span>' + esc(m.userName || '') + ' · ' + esc(m.fieldLabel || '') + '</span></div>'
			+ '<div class="when">' + esc(m.weekLabel || '') + '</div></div>';
	});
	html += '</div></div></section>';
	return html;
}

function renderTaskList(tasks?: any) {
	var box = document.getElementById('mrf-tasks') as HTMLElement;
	if (!box) {
		return;
	}
	if (!tasks.length) {
		// 这里只渲染，事件在 bindProjectActions 里绑 ——
		// renderTaskList 跑在它之前，那时拿不到 project 和成员列表。
		box.innerHTML = emptyState(
			'还没有任务',
			'把要跟的事拆成任务，汇报时能直接带进去。',
			'添加任务'
		);
		return;
	}

	var groups = [
		{ key: 'doing', label: '进行中' },
		{ key: 'todo', label: '待办' },
		{ key: 'done', label: '已完成' }
	];
	var html = '';
	groups.forEach(function (g?: any) {
		var list = tasks.filter(function (t?: any) {
			return t.status === g.key;
		});
		if (!list.length) {
			return;
		}
		html += '<div class="mrf-taskgroup">';
		html += '<div class="mrf-taskgroup-title">' + g.label + '<em>' + list.length + '</em></div>';
		html += '<ul class="mrf-tasks">';
		list.forEach(function (t?: any) {
			var done = t.status === 'done';
			var over = !done && isOverdue(t.dueDate);
			html += '<li class="mrf-trow">';
			html += '<button type="button" class="mrf-tick' + (done ? ' on' : '') + '"'
				+ ' data-task="' + t.id + '" data-status="' + t.status + '"'
				+ ' aria-label="' + (done ? '标记为未完成' : '标记为已完成') + '">✓</button>';
			html += '<div class="mrf-trow-main"><span class="mrf-trow-title' + (done ? ' done' : '') + '">'
				+ esc(t.title) + '</span></div>';
			var meta = [];
			if (t.assigneeName) {
				meta.push(esc(t.assigneeName));
			}
			if (t.dueDate) {
				meta.push(fmtDate(t.dueDate));
			}
			if (meta.length) {
				html += '<span class="mrf-trow-meta' + (over ? ' is-over' : '') + '">' + meta.join(' · ') + '</span>';
			}
			html += '<span class="mrf-dot' + (t.priority === 2 ? ' p2' : (t.priority === 1 ? ' p1' : ''))
				+ '" title="' + (t.priority === 2 ? '紧急' : (t.priority === 1 ? '重要' : '普通')) + '"></span>';
			html += '<button type="button" class="mrf-x" data-del-task="' + t.id + '" title="删除任务">×</button>';
			html += '</li>';
		});
		html += '</ul></div>';
	});
	box.innerHTML = html;

	box.querySelectorAll('[data-task]').forEach(function (btn?: any) {
		btn.addEventListener('click', function () {
			var next = btn.dataset.status === 'done' ? 'todo' : 'done';
			api('/api/v1/task/' + btn.dataset.task + '/status', 'POST', { status: next }).then(function () {
				reloadProject();
			}).catch(function (err?: any) {
				toast('操作失败：' + err.message, true);
			});
		});
	});
	box.querySelectorAll('[data-del-task]').forEach(function (btn?: any) {
		btn.addEventListener('click', function () {
			confirmDialog({
				title: '删除任务',
				body: '删除后不能恢复，确定删除这一项任务？',
				okText: '删除',
				danger: true
			}).then(function (ok?: any) {
				if (!ok) {
					return;
				}
				api('/api/v1/task/' + btn.dataset.delTask, 'DELETE').then(function () {
					toast('已删除');
					reloadProject();
				}).catch(function (err?: any) {
					toast('删除失败：' + err.message, true);
				});
			});
		});
	});
}
function reloadProject() {
	renderProject(state.projectId);
}
function bindProjectActions(project?: any, data?: any) {
	var editBtn = document.getElementById('mrf-edit-project') as HTMLElement;
	if (editBtn) {
		editBtn.addEventListener('click', function () {
			renderProjectForm(document.getElementById('mrf-project-edit-slot') as HTMLElement, project);
		});
	}
	var delBtn = document.getElementById('mrf-del-project') as HTMLElement;
	if (delBtn) {
		delBtn.addEventListener('click', function () {
			confirmDialog({
				title: '移到回收站',
				body: '项目「' + projectTitle(project) + '」会移到回收站，任务一并保留，随时可以恢复。',
				okText: '移到回收站',
				danger: true
			}).then(function (ok?: any) {
				if (!ok) {
					return;
				}
				api('/api/v1/project/' + project.id, 'DELETE').then(function () {
					window.location.href = url('/projects');
					// 上一页加载完再挂撤销，避免跳转期间 toast 被刷掉
					window.setTimeout(function () {
						toastAction('已移到回收站', {
							actionText: '撤销',
							ms: 8000,
							onAction: function () {
								api('/api/v1/project/' + project.id + '/restore', 'POST').then(function () {
									toast('已恢复');
									renderProjects();
								}).catch(function (err?: any) {
									toast('恢复失败：' + err.message, true);
								});
							}
						});
					}, 260);
				}).catch(function (err?: any) {
					toast('删除失败：' + err.message, true);
				});
			});
		});
	}

	var newTaskBtn = document.getElementById('mrf-new-task') as HTMLElement;
	if (newTaskBtn) {
		newTaskBtn.addEventListener('click', function () {
			var slot = document.getElementById('mrf-task-form') as HTMLElement;
			if (state.taskFormOpen) {
				slot.innerHTML = '';
				state.taskFormOpen = false;
				return;
			}
			state.taskFormOpen = true;
			renderTaskForm(slot, project.id, data.members || []);
		});
	}

	// 空状态里的「添加任务」：复用同一个表单，行为跟右上角那个按钮一致
	var emptyTaskBtn = document.querySelector('[data-empty-action]') as HTMLElement;
	if (emptyTaskBtn) {
		emptyTaskBtn.addEventListener('click', function () {
			if (newTaskBtn) {
				newTaskBtn.click();
				return;
			}
			state.taskFormOpen = true;
			renderTaskForm(document.getElementById('mrf-task-form') as HTMLElement, project.id, data.members || []);
		});
	}
}
function renderTaskForm(container?: any, projectId?: any, members?: any) {
	var html = '<form class="mrf-inline-form" id="mrf-task-edit">';
	html += '<input type="text" name="title" required placeholder="例如：补充近三年审计报告">';
	html += '<select name="assigneeId"><option value="">未指派</option>';
	members.forEach(function (m?: any) {
		html += '<option value="' + esc(m.uid) + '">' + esc(m.name) + '</option>';
	});
	html += '</select>';
	html += '<select name="priority"><option value="0">普通</option><option value="1">重要</option><option value="2">紧急</option></select>';
	html += '<input type="date" name="dueDate">';
	html += '<button type="submit" class="mrf-btn sm">添加</button>';
	html += '<button type="button" class="mrf-btn ghost sm" id="mrf-task-cancel">取消</button>';
	html += '</form>';
	container.innerHTML = html;

	document.getElementById('mrf-task-cancel')!.addEventListener('click', function () {
		container.innerHTML = '';
		state.taskFormOpen = false;
	});
	var form = document.getElementById('mrf-task-edit') as HTMLFormElement;
	var titleInput = form!.querySelector('input[name="title"]') as HTMLInputElement;
	titleInput.addEventListener('input', function () {
		titleInput.classList.remove('is-bad');
	});
	titleInput.focus();
	form.addEventListener('submit', function (e?: any) {
		e.preventDefault();
		// 前端校验：标题必填，标红 + 聚焦，不等后端 400
		var titleEl = form.querySelector('input[name="title"]') as HTMLInputElement;
		if (titleEl && String(titleEl.value || '').trim() === '') {
			titleEl.classList.add('is-bad');
			titleEl.focus();
			toast('任务标题必填', true);
			return;
		}
		if (titleEl) {
			titleEl.classList.remove('is-bad');
		}
		var submitBtn = form.querySelector('button[type="submit"]') as HTMLButtonElement;
		var wasText = submitBtn ? submitBtn.textContent : '';
		if (submitBtn) {
			submitBtn.disabled = true;
			submitBtn.textContent = '添加中…';
		}
		api('/api/v1/task', 'POST', {
			projectId: projectId,
			// form.title 会被 HTMLElement.title(string) 遮蔽，命名控件走 elements.namedItem
			title: (form.elements.namedItem('title') as HTMLInputElement).value,
			assigneeId: form.assigneeId.value,
			priority: parseInt(form.priority.value, 10),
			dueDate: form.dueDate.value,
			status: 'todo'
		}).then(function () {
			state.taskFormOpen = false;
			reloadProject();
		}).catch(function (err?: any) {
			if (submitBtn) {
				submitBtn.disabled = false;
				submitBtn.textContent = wasText;
			}
			toast('添加失败：' + err.message, true);
		});
	});
}
