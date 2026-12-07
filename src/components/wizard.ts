/** 向导组件 - 三步填报 + 预览 */

import { getState, setState, subscribe, actions, selectors } from '../state/store';
import { apiPost } from '../api/client';
import { collectAllRows, bindRows, addRow, fillRowsData } from '../utils/rows';
import { toast, toastError, toastSuccess } from '../utils/toast';
import { stamp, esc, timeAgo } from '../utils/helpers';
import { withReauth } from './reauth';
import type { StepNumber, RowsData, Report, ReportLock, RowData, SaveReportResponse } from '../types';

/** 步骤定义 */
const STEPS: readonly { num: StepNumber; label: string; key: string }[] = [
  { num: 1, label: '本周拜访', key: 'visit' },
  { num: 2, label: '项目进度', key: 'project' },
  { num: 3, label: '下周计划', key: 'plan' },
  { num: 4, label: '预览', key: 'preview' },
];

/** 表单字段配置 */
const ROW_FIELDS: Record<string, { label: string; headers: string[] }> = {
  visitText: { label: '拜访明细', headers: ['客户', '对接人', '结论 / 下一步', '关联项目'] },
  leaseText: { label: '起租明细', headers: ['项目', '金额(万)', '笔数', '阶段'] },
  doneText: { label: '其他推进', headers: ['项目', '进展'] },
  planText: { label: '计划事项', headers: ['事项', '责任人', '截止'] },
  nextLeaseText: { label: '下周起租明细', headers: ['项目', '预计金额(万)', '预计笔数', '备注'] },
};

/** DOM 引用缓存 */
let domRefs: {
  form: HTMLFormElement | null;
  stepPanels: Map<StepNumber, HTMLElement>;
  stepButtons: Map<StepNumber, HTMLButtonElement>;
  prevBtn: HTMLButtonElement | null;
  nextBtn: HTMLButtonElement | null;
  saveBtn: HTMLButtonElement | null;
  submitBtn: HTMLButtonElement | null;
  autoBox: HTMLElement | null;
  hintBox: HTMLElement | null;
} = {
  form: null,
  stepPanels: new Map(),
  stepButtons: new Map(),
  prevBtn: null,
  nextBtn: null,
  saveBtn: null,
  submitBtn: null,
  autoBox: null,
  hintBox: null,
};

/** 初始化向导 */
export function initWizard(): void {
  cacheDomRefs();
  bindEvents();
  bindAllRows();
  syncStepUI(getState().step);
  setAutoBase();
  subscribe(onStateChange);
}

/** 缓存 DOM 引用 */
function cacheDomRefs(): void {
  const form = document.getElementById('mrf-report-form') as HTMLFormElement;
  domRefs.form = form;

  STEPS.forEach((s) => {
    const panel = document.querySelector(`[data-step-panel="${s.num}"]`) as HTMLElement;
    if (panel) domRefs.stepPanels.set(s.num, panel);
    const btn = document.querySelector(`[data-step-go="${s.num}"]`) as HTMLButtonElement;
    if (btn) domRefs.stepButtons.set(s.num, btn);
  });

  domRefs.prevBtn = document.querySelector('[data-step-prev]') as HTMLButtonElement;
  domRefs.nextBtn = document.querySelector('[data-step-next]') as HTMLButtonElement;
  domRefs.saveBtn = document.querySelector('[data-submit="0"]') as HTMLButtonElement;
  domRefs.submitBtn = document.querySelector('[data-submit="1"]') as HTMLButtonElement;
  domRefs.autoBox = document.getElementById('mrf-autosave');
  domRefs.hintBox = document.getElementById('mrf-save-hint');
}

/** 绑定全局事件 */
function bindEvents(): void {
  const form = domRefs.form;
  if (!form) return;

  // 步骤跳转按钮
  form.addEventListener('click', (e) => {
    const goBtn = (e.target as HTMLElement).closest('[data-step-go]');
    if (goBtn) {
      const step = parseInt((goBtn as HTMLElement).dataset.stepGo || '1', 10) as StepNumber;
      setStep(step);
      return;
    }
    const editBtn = (e.target as HTMLElement).closest('[data-step-edit]');
    if (editBtn) {
      const step = parseInt((editBtn as HTMLElement).dataset.stepEdit || '1', 10) as StepNumber;
      setStep(step);
      return;
    }
    const prevBtn = (e.target as HTMLElement).closest('[data-step-prev]');
    if (prevBtn) {
      setStep((getState().step - 1) as StepNumber);
      return;
    }
    const nextBtn = (e.target as HTMLElement).closest('[data-step-next]');
    if (nextBtn) {
      const next = getState().step === 3 ? 4 : (getState().step + 1) as StepNumber;
      setStep(next);
      return;
    }
  });

  // 表单提交（保存/提交）
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const submitter = (e.submitter as HTMLButtonElement) || form.querySelector('[data-submit]') as HTMLButtonElement;
    if (!submitter) return;
    const isSubmit = submitter.dataset.submit === '1';
    await runManual(isSubmit, submitter);
  });

  // 输入变化触发自动保存
  form.addEventListener('input', () => actions.setAutoDirty(true));
  form.addEventListener('change', () => actions.setAutoDirty(true));

  // 多行粘贴
  form.addEventListener('paste', (e) => {
    const target = (e.target as HTMLElement).closest('.mrf-cell');
    if (target) actions.setAutoDirty(true);
  });
}

/** 状态变化监听 */
function onStateChange(state: ReturnType<typeof getState>): void {
  // 步骤变化同步 UI
  if (state.step !== getState().step) {
    syncStepUI(state.step);
  }
}

/** 绑定所有明细表单 */
function bindAllRows(): void {
  Object.entries(ROW_FIELDS).forEach(([fieldName, { headers }]) => {
    const container = document.querySelector(`[data-rows="${fieldName}"]`) as HTMLElement;
    if (container) {
      bindRows(container, fieldName, headers, () => actions.setAutoDirty(true));
      // 添加行按钮
      const addBtn = container.querySelector('.mrf-rowadd') as HTMLButtonElement;
      if (addBtn) {
        addBtn.addEventListener('click', () => {
          addRow(container, fieldName, headers);
          actions.setAutoDirty(true);
        });
      }
    }
  });
}

/** 设置步骤 */
export function setStep(step: StepNumber, opts: { focus?: boolean; scroll?: boolean; keepHint?: boolean } = {}): void {
  const clamped = Math.max(1, Math.min(4, step)) as StepNumber;
  if (clamped === getState().step && !opts.focus && !opts.scroll) return;

  actions.setStep(clamped);
}

/** 同步步骤 UI */
function syncStepUI(step: StepNumber, opts: { focus?: boolean; scroll?: boolean; keepHint?: boolean } = {}): void {
  // 面板显隐
  domRefs.stepPanels.forEach((panel, num) => {
    panel.hidden = num !== step;
  });

  // 步骤按钮激活态
  domRefs.stepButtons.forEach((btn, num) => {
    const active = num === step;
    btn.classList.toggle('is-active', active);
    if (active) btn.setAttribute('aria-current', 'step');
    else btn.removeAttribute('aria-current');
  });

  // 上一步/下一步按钮
  if (domRefs.prevBtn) domRefs.prevBtn.hidden = step === 1;
  if (domRefs.nextBtn) {
    domRefs.nextBtn.hidden = step === 4;
    domRefs.nextBtn.textContent = step === 3 ? '预览' : '下一步';
  }

  // 预览步骤底部按钮
  const onPreview = step === 4 && !getState().lock.locked;
  if (domRefs.saveBtn) {
    domRefs.saveBtn.hidden = !onPreview;
    domRefs.saveBtn.disabled = !onPreview;
  }
  if (domRefs.submitBtn) {
    domRefs.submitBtn.hidden = !onPreview;
    domRefs.submitBtn.disabled = !onPreview;
  }

  // 预览步骤禁用心情按钮（已移除心情，保留兼容）
  if (step === 4) {
    domRefs.form?.querySelectorAll('.mrf-mood').forEach((btn) => {
      (btn as HTMLButtonElement).disabled = true;
    });
  }

  // 刷新预览
  if (step === 4) {
    refreshPreview();
  }

  // 提示文案
  const hint = domRefs.hintBox;
  if (hint && !opts.keepHint) {
    const s = getState();
    if (step === 4 && s.lock.locked) {
      hint.textContent = '只读预览 · 该周已锁定';
    } else if (step === 4) {
      hint.textContent = '请确认内容后提交';
    } else if (s.lock.locked) {
      hint.textContent = `第 ${step} / 3 步 · 只读`;
    } else {
      hint.textContent = `第 ${step} / 3 步 · 内容将在预览页一次性提交`;
    }
  }

  // 滚动/聚焦
  if (opts.scroll !== false) {
    const panel = domRefs.stepPanels.get(step);
    panel?.focus({ preventScroll: true });
    panel?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
}

/** 手动保存/提交 */
async function runManual(isSubmit: boolean, btn: HTMLButtonElement): Promise<void> {
  const state = getState();
  actions.setSubmitting(true);

  // 取消自动保存定时器
  if (state.autoTimer) {
    clearTimeout(state.autoTimer);
    actions.setAutoTimer(null);
  }
  actions.setAutoDirty(false);
  actions.setAutoErrorShown(false);
  actions.setManualQueue(null);

  // 禁用按钮
  btn.disabled = true;
  btn.textContent = isSubmit ? '提交中…' : '保存中…';
  const otherBtn = domRefs.form?.querySelector(`[data-submit="${isSubmit ? '0' : '1'}"]`) as HTMLButtonElement;
  if (otherBtn) otherBtn.disabled = true;

  const executeSubmit = async () => {
    const payload = buildPayload(isSubmit);
    const res = await apiPost<SaveReportResponse>('/api/v1/report', payload);

    const time = stamp();
    toastSuccess(isSubmit ? '已提交' : '已保存');

    // 更新乐观锁版本号
    if (res.updatedAt) {
      actions.setUpdatedAt(res.updatedAt);
      if (domRefs.form) domRefs.form.dataset.updatedAt = String(res.updatedAt);
    }

    // 更新锁状态
    if (res.lock) {
      actions.setReportData({ ...state, lock: res.lock });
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
      if (domRefs.hintBox) domRefs.hintBox.textContent = `已提交 · ${time}`;
      setAutoBase();
    } else {
      if (state.step === 4) refreshPreview();
      if (domRefs.hintBox) domRefs.hintBox.textContent = `已保存 · ${time}`;
      setAutoBase();
      if (selectors.autosaveAllowed()) {
        setAuto(`已保存 · ${time}`, 'is-saved');
      }
    }
  };

  try {
    if (isSubmit) {
      // 提交操作需要二次认证
      await withReauth(executeSubmit, '提交汇报是正式操作，需要再次验证身份');
    } else {
      // 保存草稿不需要二次认证
      await executeSubmit();
    }
  } catch (err: unknown) {
    const msg = err instanceof Error ? err.message : '未知错误';
    toastError(`保存失败：${msg}`);

    btn.disabled = false;
    btn.textContent = isSubmit ? '提交汇报' : '保存草稿';
    if (otherBtn) otherBtn.disabled = false;

    // 乐观锁冲突
    if (msg.includes('conflict') || msg.includes('已被他人修改')) {
      if (confirm('该汇报已被他人修改。\n点击「确定」重新载入最新内容（丢弃本页改动），\n点击「取消」保留本页改动，稍后再试。')) {
        location.reload();
      }
      if (domRefs.hintBox) domRefs.hintBox.textContent = '版本冲突，请重新载入';
      if (selectors.autosaveAllowed()) setAuto('版本冲突，请重新载入', 'is-error');
      return;
    }

    // 锁定
    if (msg.includes('锁定')) {
      const s = getState();
      actions.setReportData({ ...s, lock: { ...s.lock, locked: true, status: 'locked', label: '已锁定', hint: msg } });
      applyLock();
      setStep(s.step, { focus: false, scroll: false });
      setAuto('该周已锁定，自动保存已停止', 'is-error');
      return;
    }

    if (domRefs.hintBox) domRefs.hintBox.textContent = '保存失败，请重试';
    if (selectors.autosaveAllowed()) setAuto('保存失败，请重试', 'is-error');
    else setAutoBase();
  } finally {
    actions.setSubmitting(false);
    btn.disabled = false;
    btn.textContent = isSubmit ? '提交汇报' : '保存草稿';
    if (otherBtn) otherBtn.disabled = false;
  }
}

/** 构建提交载荷 */
function buildPayload(isSubmit: boolean) {
  const form = domRefs.form!;
  const rows = collectAllRows(form, Object.keys(ROW_FIELDS));
  return {
    weekKey: getState().weekKey,
    doneText: rows.doneText?.map((r) => r.cols.join('\t')).join('\n') || '',
    planText: rows.planText?.map((r) => r.cols.join('\t')).join('\n') || '',
    riskText: form.riskText?.value || '',
    needText: form.needText?.value || '',
    investAmount: parseInt(form.investAmount?.value || '0', 10) || 0,
    leaseCount: parseInt(form.leaseCount?.value || '0', 10) || 0,
    approveCount: parseInt(form.approveCount?.value || '0', 10) || 0,
    visitCount: parseInt(form.visitCount?.value || '0', 10) || 0,
    visitText: rows.visitText?.map((r) => r.cols.join('\t')).join('\n') || '',
    leaseText: rows.leaseText?.map((r) => r.cols.join('\t')).join('\n') || '',
    nextLeaseCount: parseInt(form.nextLeaseCount?.value || '0', 10) || 0,
    nextLeaseAmount: parseInt(form.nextLeaseAmount?.value || '0', 10) || 0,
    nextLeaseText: rows.nextLeaseText?.map((r) => r.cols.join('\t')).join('\n') || '',
    submit: isSubmit,
    expectedAt: parseInt(form.dataset.updatedAt || '0', 10) || 0,
  };
}

/** 应用锁定状态 */
function applyLock(): void {
  const form = domRefs.form!;
  const locked = getState().lock.locked;
  form.querySelectorAll('input, textarea, select, button').forEach((el) => {
    if (el.tagName === 'BUTTON' && (el as HTMLButtonElement).dataset.submit) return; // 保留提交按钮由 syncStepUI 控制
    (el as HTMLInputElement).disabled = locked;
  });
  form.querySelectorAll('.mrf-rowadd, .mrf-row-del, .mrf-chip.as-btn').forEach((el) => {
    (el as HTMLButtonElement).disabled = locked;
  });
}

/** 自动保存调度 */
function scheduleAuto(): void {
  if (!selectors.autosaveAllowed()) {
    setAutoBase();
    return;
  }
  const state = getState();
  if (state.isAutoSaving) {
    setAuto('有修改未保存，等待当前保存完成…', 'is-pending');
    return;
  }
  actions.setAutoDirty(true);
  if (state.autoTimer) clearTimeout(state.autoTimer);
  setAuto('有未保存修改，稍后自动保存…', 'is-pending');
  const timer = setTimeout(runAuto, 1800); // 1.8s 防抖
  actions.setAutoTimer(timer);
}

/** 执行自动保存 */
async function runAuto(): Promise<void> {
  actions.setAutoTimer(null);
  const state = getState();
  if (!selectors.autosaveAllowed()) {
    setAutoBase();
    return;
  }
  if (state.isAutoSaving || !state.autoDirty) return;

  actions.setAutoSaving(true);
  actions.setAutoDirty(false);
  setAuto('正在自动保存…', 'is-saving');

  try {
    const payload = buildPayload(false);
    const res = await apiPost<SaveReportResponse>('/api/v1/report', payload);

    actions.setAutoSaving(false);

    if (res.updatedAt) {
      actions.setUpdatedAt(res.updatedAt);
      if (domRefs.form) domRefs.form.dataset.updatedAt = String(res.updatedAt);
    }
    if (res.lock) {
      actions.setReportData({ ...getState(), lock: res.lock });
    }

    if (state.lock.locked) {
      actions.setManualQueue(null);
      applyLock();
      setStep(state.step, { focus: false, scroll: false });
      setAuto('该周已锁定，自动保存已停止', 'is-error');
      return;
    }

    if (state.step === 4) refreshPreview();

    if (state.manualQueue) {
      const queued = state.manualQueue;
      actions.setManualQueue(null);
      setAuto('自动保存完成，正在继续提交…', 'is-saving');
      await runManual(queued.isSubmit, queued.btn);
      return;
    }

    if (state.autoDirty) {
      scheduleAuto();
      return;
    }

    actions.setAutoErrorShown(false);
    setAuto(`已自动保存 · ${stamp()}`, 'is-saved');
  } catch (err: unknown) {
    actions.setAutoSaving(false);
    actions.setAutoDirty(true);
    const msg = err instanceof Error ? err.message : '未知错误';

    // 乐观锁冲突：静默重载
    if (msg.includes('conflict') || msg.includes('已被他人修改')) {
      if (state.manualQueue) {
        const queued = state.manualQueue;
        actions.setManualQueue(null);
        await runManual(queued.isSubmit, queued.btn);
      } else {
        toast('检测到并发修改，正在重新载入…', 'warning');
        setTimeout(() => location.reload(), 800);
      }
      return;
    }

    if (msg.includes('锁定')) {
      const s = getState();
      actions.setReportData({ ...s, lock: { ...s.lock, locked: true, status: 'locked', label: '已锁定', hint: msg } });
      actions.setManualQueue(null);
      applyLock();
      setStep(s.step, { focus: false, scroll: false });
      setAuto('该周已锁定，自动保存已停止', 'is-error');
      return;
    }

    if (state.manualQueue) {
      const queued = state.manualQueue;
      actions.setManualQueue(null);
      await runManual(queued.isSubmit, queued.btn);
      return;
    }

    setAuto('自动保存失败，请手动保存', 'is-error');
    if (!state.autoErrorShown) {
      toastError(`自动保存失败：${msg}`);
      actions.setAutoErrorShown(true);
    }
  }
}

/** 自动保存状态基础文案 */
function setAutoBase(): void {
  const state = getState();
  if (state.lock.locked) {
    setAuto('该周已锁定，自动保存已停止', 'is-error');
  } else if (!selectors.autosaveAllowed()) {
    setAuto('已过截止时间，自动保存已停止', 'is-error');
  } else if (state.lock.submitted) {
    setAuto('修改会自动保存', 'is-on');
  } else {
    setAuto('草稿自动保存已开启', 'is-on');
  }
}

/** 设置自动保存状态显示 */
function setAuto(text: string, cls: string): void {
  if (!domRefs.autoBox) return;
  const next = `mrf-autosave${cls ? ' ' + cls : ''}`;
  if (domRefs.autoBox.textContent === text && domRefs.autoBox.className === next) return;
  domRefs.autoBox.textContent = text;
  domRefs.autoBox.className = next;
}

/** 刷新预览 */
function refreshPreview(): void {
  const preview = document.getElementById('mrf-report-preview');
  if (!preview) return;
  const form = domRefs.form!;
  const rows = collectAllRows(form, Object.keys(ROW_FIELDS));
  const lock = getState().lock;
  const weekLabel = getState().weekLabel;

  preview.innerHTML = buildPreviewHtml(form, rows, weekLabel, lock);
  // 绑定「修改」按钮
  preview.querySelectorAll('[data-step-edit]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const step = parseInt((btn as HTMLButtonElement).dataset.stepEdit || '1', 10) as StepNumber;
      setStep(step);
    });
  });
}

/** 构建预览 HTML */
function buildPreviewHtml(
  form: HTMLFormElement,
  rows: RowsData,
  weekLabel: string,
  lock: ReportLock
): string {
  const visitCount = parseInt(form.visitCount?.value || '0', 10) || 0;
  const investAmount = parseInt(form.investAmount?.value || '0', 10) || 0;
  const leaseCount = parseInt(form.leaseCount?.value || '0', 10) || 0;
  const approveCount = parseInt(form.approveCount?.value || '0', 10) || 0;
  const nextLeaseCount = parseInt(form.nextLeaseCount?.value || '0', 10) || 0;
  const nextLeaseAmount = parseInt(form.nextLeaseAmount?.value || '0', 10) || 0;
  const riskText = form.riskText?.value || '';
  const needText = form.needText?.value || '';

  const statusPill = (() => {
    if (lock.status === 'submitted' || lock.status === 'closed') return 'ok';
    if (lock.status === 'returned') return 'wait';
    if (lock.status === 'draft') return 'info';
    return 'mute';
  })();

  const label = lock.status === 'submitted' ? '已提交' : '预览';
  const hint = lock.hint || '请确认以下内容，确认无误后提交。';

  let html = `<div class="mrf-preview-status">
    <span class="mrf-pill ${statusPill}">${esc(label)}</span>
    <p>${esc(hint)}</p>
    <span class="mrf-preview-week">${esc(weekLabel)}</span>
  </div>`;

  // 步骤 1：本周拜访
  html += buildPreviewBlock(1, '01', '本周拜访', `
    <div class="mrf-preview-metrics is-2">
      ${previewMetric('拜访家数', visitCount + ' 家')}
    </div>
    <h4 class="mrf-preview-sub">拜访明细</h4>
    ${previewRowsTable('visitText', rows.visitText || [])}
  `, lock);

  // 步骤 2：项目进度
  html += buildPreviewBlock(2, '02', '项目进度', `
    <div class="mrf-preview-metrics">
      ${previewMetric('投放金额', investAmount + ' 万元')}
      ${previewMetric('起租笔数', leaseCount + ' 笔')}
      ${previewMetric('批复 / 上会', approveCount + ' 笔')}
    </div>
    <h4 class="mrf-preview-sub">起租明细</h4>
    ${previewRowsTable('leaseText', rows.leaseText || [])}
    <h4 class="mrf-preview-sub">其他推进</h4>
    ${previewRowsTable('doneText', rows.doneText || [])}
  `, lock);

  // 步骤 3：下周计划
  let planHtml = `
    <h4 class="mrf-preview-sub">计划事项</h4>
    ${previewRowsTable('planText', rows.planText || [])}
    <h4 class="mrf-preview-sub">下周起租</h4>
    <div class="mrf-preview-metrics is-2">
      ${previewMetric('预计笔数', nextLeaseCount + ' 笔')}
      ${previewMetric('预计金额', nextLeaseAmount + ' 万元')}
    </div>
    ${previewRowsTable('nextLeaseText', rows.nextLeaseText || [])}
  `;
  if (riskText) planHtml += `<h4 class="mrf-preview-sub">补充：风险与协作</h4>${previewText('风险与逾期', riskText)}`;
  if (needText) planHtml += `${previewText('需协调支持', needText)}`;

  html += buildPreviewBlock(3, '03', '下周计划', planHtml, lock);

  return html;
}

function previewMetric(label: string, value: string): string {
  return `<div class="mrf-preview-metric"><span>${esc(label)}</span><strong>${esc(value)}</strong></div>`;
}

function previewText(label: string, value: string): string {
  return `<div class="mrf-preview-text"><span>${esc(label)}</span><p>${esc(value).replace(/\n/g, '<br>')}</p></div>`;
}

function previewRowsTable(field: string, rows: RowData[]): string {
  const headers = ROW_FIELDS[field]?.headers || [];
  if (!rows.length) return '<p class="mrf-muted">暂无数据</p>';
  let html = '<table class="mrf-preview-table"><thead><tr>';
  headers.forEach((h) => { html += `<th>${esc(h)}</th>`; });
  html += '</tr></thead><tbody>';
  rows.forEach((row) => {
    html += '<tr>';
    row.cols.forEach((c) => { html += `<td>${esc(c)}</td>`; });
    html += '</tr>';
  });
  html += '</tbody></table>';
  return html;
}

function buildPreviewBlock(step: number, no: string, title: string, body: string, lock: ReportLock): string {
  const action = lock.locked
    ? '<span class="mrf-preview-readonly">只读</span>'
    : `<button type="button" class="mrf-btn ghost sm" data-step-edit="${step}">修改</button>`;
  return `<section class="mrf-preview-block">
    <div class="mrf-preview-head"><span class="mrf-blk-no">${no}</span><h3>${esc(title)}</h3>${action}</div>
    ${body}
  </section>`;
}