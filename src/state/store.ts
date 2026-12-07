/** 简单状态管理 - 替代 app.js 中散落的 state 对象 */

import type {
  Report,
  ReportLock,
  RowsData,
  RoleContext,
  TeamWeekRow,
  HistoryReport,
  StepNumber,
  AutoSaveStatus,
} from '../types';

/** 应用全局状态 */
interface AppState {
  // 页面级
  page: 'dashboard' | 'reports' | 'projects' | 'team' | 'settings' | 'project';
  projectId: number | null;

  // 用户上下文
  me: RoleContext | null;
  uid: string;
  org: Record<string, unknown>;
  can: RoleContext['can'];
  mustReport: boolean;
  canTeam: boolean;
  canConfigure: boolean;
  canEditRoles: boolean;

  // 周报相关
  weekKey: string;
  weekLabel: string;
  report: Report | null;
  lock: ReportLock;
  historyReports: HistoryReport[];
  deletedReports: HistoryReport[];
  showDeletedHistory: boolean;

  // 向导状态
  step: StepNumber;
  isSubmitting: boolean;
  isAutoSaving: boolean;
  autoDirty: boolean;
  autoErrorShown: boolean;
  manualQueue: { isSubmit: boolean; btn: HTMLButtonElement } | null;
  autoTimer: ReturnType<typeof setTimeout> | null;
  updatedAt: number; // 乐观锁版本号

  // 表单数据
  formData: RowsData;
  formValues: Record<string, string | number>;

  // 团队周报
  teamWeekKey: string;
  teamRows: TeamWeekRow[];
  teamNav: Record<string, unknown>;

  // 项目相关
  projects: Array<Record<string, unknown>>;
  selectedProject: Record<string, unknown> | null;

  // UI 状态
  autoSaveStatus: AutoSaveStatus;
  autoSaveMessage: string;
  hintMessage: string;
}

/** 初始状态 */
const initialState: AppState = {
  page: 'dashboard',
  projectId: null,
  me: null,
  uid: '',
  org: {},
  can: { team: false, create: false, edit: 'none', delete: false, configure: false, manage: false, reauthForSensitive: false },
  mustReport: false,
  canTeam: false,
  canConfigure: false,
  canEditRoles: false,
  weekKey: '',
  weekLabel: '',
  report: null,
  lock: {
    state: 0,
    status: 'missing',
    locked: false,
    label: '未提交',
    hint: '',
    deadline: 0,
    submitted: false,
    handedIn: false,
    discarded: false,
    closed: false,
    closedLabel: '',
  },
  historyReports: [],
  deletedReports: [],
  showDeletedHistory: false,
  step: 1,
  isSubmitting: false,
  isAutoSaving: false,
  autoDirty: false,
  autoErrorShown: false,
  manualQueue: null,
  autoTimer: null,
  updatedAt: 0,
  formData: {
    visitText: [],
    leaseText: [],
    doneText: [],
    planText: [],
    nextLeaseText: [],
  },
  formValues: {},
  teamWeekKey: '',
  teamRows: [],
  teamNav: {},
  projects: [],
  selectedProject: null,
  autoSaveStatus: 'enabled',
  autoSaveMessage: '',
  hintMessage: '',
};

/** 简单发布订阅 */
type Listener = (state: AppState) => void;
const listeners = new Set<Listener>();

let state = { ...initialState };

/** 获取当前状态（只读） */
export function getState(): Readonly<AppState> {
  return state;
}

/** 订阅状态变化 */
export function subscribe(listener: Listener): () => void {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

/** 更新状态（浅合并） */
export function setState(partial: Partial<AppState>): void {
  state = { ...state, ...partial };
  listeners.forEach((l) => l(state));
}

/** 重置状态 */
export function resetState(): void {
  state = { ...initialState };
  listeners.forEach((l) => l(state));
}

/** 派生状态选择器 */
export const selectors = {
  /** 当前是否在预览步骤 */
  isPreview: () => getState().step === 4,

  /** 当前周是否锁定 */
  isLocked: () => getState().lock.locked,

  /** 是否允许自动保存 */
  autosaveAllowed: () => {
    const s = getState();
    if (s.lock.locked) return false;
    if (s.lock.status === 'missing' && Date.now() / 1000 > s.lock.deadline) return false;
    return true;
  },

  /** 当前步骤是否为只读 */
  isStepReadonly: (step: StepNumber) => {
    const s = getState();
    if (s.lock.locked) return true;
    if (step === 4 && !s.lock.locked) return true; // 预览步骤只读
    return false;
  },

  /** 获取当前步骤的面板选择器 */
  getStepPanelSelector: (step: StepNumber) => `[data-step-panel="${step}"]`,
};

/** Action 创建器 - 封装常用状态更新 */
export const actions = {
  /** 设置用户上下文 */
  setUserContext: (ctx: Partial<AppState['me']> & { uid: string; can: AppState['can']; mustReport: boolean; canEditRoles?: boolean }) => {
    setState({
      uid: ctx.uid,
      me: ctx as AppState['me'],
      can: ctx.can,
      mustReport: ctx.mustReport,
      canTeam: ctx.can.team,
      canConfigure: ctx.can.configure,
      canEditRoles: ctx.canEditRoles ?? false,
    });
  },

  /** 设置周报基础数据 */
  setReportData: (data: {
    weekKey: string;
    weekLabel: string;
    report: Report | null;
    lock: ReportLock;
    historyReports: HistoryReport[];
  }) => {
    setState({
      weekKey: data.weekKey,
      weekLabel: data.weekLabel,
      report: data.report,
      lock: data.lock,
      historyReports: data.historyReports,
      updatedAt: data.report?.updatedAt ?? 0,
    });
  },

  /** 设置当前步骤 */
  setStep: (step: StepNumber) => {
    setState({ step });
  },

  /** 更新表单值 */
  updateFormValue: (key: string, value: string | number) => {
    setState({
      formValues: { ...getState().formValues, [key]: value },
    });
  },

  /** 更新明细行数据 */
  updateRowsData: (field: keyof RowsData, rows: RowsData[keyof RowsData]) => {
    setState({
      formData: { ...getState().formData, [field]: rows },
    });
  },

  /** 设置自动保存状态 */
  setAutoSaveStatus: (status: AutoSaveStatus, message: string = '') => {
    setState({ autoSaveStatus: status, autoSaveMessage: message });
  },

  /** 设置自动保存脏标记 */
  setAutoDirty: (dirty: boolean) => {
    setState({ autoDirty: dirty });
  },

  /** 设置自动保存定时器 */
  setAutoTimer: (timer: ReturnType<typeof setTimeout> | null) => {
    setState({ autoTimer: timer });
  },

  /** 设置手动操作队列 */
  setManualQueue: (queue: { isSubmit: boolean; btn: HTMLButtonElement } | null) => {
    setState({ manualQueue: queue });
  },

  /** 更新乐观锁版本号 */
  setUpdatedAt: (updatedAt: number) => {
    setState({ updatedAt });
  },

  /** 设置团队周报数据 */
  setTeamData: (data: { weekKey: string; rows: TeamWeekRow[]; nav: Record<string, unknown> }) => {
    setState({
      teamWeekKey: data.weekKey,
      teamRows: data.rows,
      teamNav: data.nav,
    });
  },

  /** 切换历史回收站显示 */
  toggleDeletedHistory: (show: boolean) => {
    setState({ showDeletedHistory: show });
  },

  /** 设置已删除报告列表 */
  setDeletedReports: (reports: HistoryReport[]) => {
    setState({ deletedReports: reports });
  },

  /** 设置提示消息 */
  setHint: (message: string) => {
    setState({ hintMessage: message });
  },

  /** 设置提交中状态 */
  setSubmitting: (submitting: boolean) => {
    setState({ isSubmitting: submitting });
  },

  /** 设置自动保存中状态 */
  setAutoSaving: (saving: boolean) => {
    setState({ isAutoSaving: saving });
  },

  /** 设置自动保存错误显示标记 */
  setAutoErrorShown: (shown: boolean) => {
    setState({ autoErrorShown: shown });
  },
};