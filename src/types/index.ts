/** 核心类型定义 - 从 app.js 迁移并强类型化 */

/** 周次键格式：2026-W48 */
export type WeekKey = string & { readonly __brand: unique symbol };

/** 用户角色上下文 */
export interface RoleContext {
  id: string;
  name: string;
  level: number;
  scope: 'root' | 'dept2' | 'dept3' | 'self' | 'none';
  duty: string;
  dept3: string;
  dept2: string;
  deptLabel: string;
  scopeLabel: string;
  label: string;
  uid: string;
  displayName: string;
  hint: string;
  can: {
    team: boolean;
    create: boolean;
    edit: 'all' | 'dept2' | 'dept3' | 'own' | 'none';
    delete: boolean;
    configure: boolean;
    manage: boolean;
    reauthForSensitive: boolean;
  };
  roles?: RoleEntry[];
  rowId?: number;
  dept?: string;
  implicit?: boolean;
  areaLabel?: string;
}

/** 单条岗位记录（兼岗时每个岗位一项） */
export interface RoleEntry {
  id: string;
  name: string;
  level: number;
  scope: 'root' | 'dept2' | 'dept3' | 'self';
  dept3: string;
  dept2: string;
  deptLabel: string;
  scopeLabel: string;
  label: string;
  can: RoleContext['can'];
  rowId: number;
  dept: string;
}

/** 周报锁定状态 */
export interface ReportLock {
  state: 0 | 1 | 2; // OPEN=0, LOCKED=1, RETURNED=2
  status: 'missing' | 'draft' | 'submitted' | 'closed' | 'returned' | 'locked';
  locked: boolean;
  label: string;
  hint: string;
  deadline: number;
  submitted: boolean;
  handedIn: boolean;
  discarded: boolean;
  closed: boolean;
  closedLabel: string;
}

/** 周报实体 */
export interface Report {
  id: number;
  userId: string;
  weekKey: string;
  doneText: string;
  planText: string;
  riskText: string;
  needText: string;
  mood: string;
  investAmount: number;
  leaseCount: number;
  approveCount: number;
  visitCount: number;
  visitText: string;
  leaseText: string;
  nextLeaseCount: number;
  nextLeaseAmount: number;
  nextLeaseText: string;
  updatedAt: number;
  submittedAt: number;
  lockState: number;
  deletedAt: number;
  label?: string; // 周次标签，如 "第 49 周"
}

/** 表单行数据 */
export interface RowData {
  cols: string[];
}

/** 明细表单数据 */
export interface RowsData {
  visitText: RowData[];
  leaseText: RowData[];
  doneText: RowData[];
  planText: RowData[];
  nextLeaseText: RowData[];
}

/** API 响应基础结构 */
export interface ApiResponse<T = unknown> {
  ok?: boolean;
  error?: string;
  message?: string;
  data?: T;
}

/** 保存周报响应 */
export interface SaveReportResponse {
  ok: boolean;
  report: Report;
  lock: ReportLock;
  updatedAt: number;
}

/** 仪表盘数据 */
export interface DashboardData {
  myReport: Report | null;
  myLock: ReportLock;
  week: { key: string; label: string };
  team: {
    total: number;
    submitted: number;
    pending: string[];
  };
  weekStats: {
    invest: number;
    lease: number;
    approve: number;
    visit: number;
  };
  portfolio: Record<string, unknown>;
  projects: Project[];
  myTasks: Task[];
}

/** 项目实体 */
export interface Project {
  id: number;
  name: string;
  clientName: string;
  stage: string;
  ownerId: string;
  deptId: string;
  investAmount: number;
  leaseCount: number;
  status: string;
  createdAt: number;
  updatedAt: number;
  ownerName?: string;
  taskTotal?: number;
  taskDone?: number;
  progress?: number;
}

/** 任务实体 */
export interface Task {
  id: number;
  projectId: number;
  title: string;
  description: string;
  assigneeId: string;
  priority: number;
  dueDate: number;
  status: 'todo' | 'doing' | 'done';
  createdAt: number;
  updatedAt: number;
  projectName?: string;
}

/** 组织架构 */
export interface OrgTree {
  id: string;
  name: string;
  children: OrgTree[];
}

/** 团队周报行 */
export interface TeamWeekRow {
  uid: string;
  name: string;
  dept3: string;
  dept2: string;
  deptName: string;
  roleId: string;
  roleName: string;
  roleLevel: number;
  due: boolean;
  submitted: boolean;
  hasReport: boolean;
  report: Report | null;
  lock: ReportLock;
}

/** 历史周报项 */
export interface HistoryReport {
  id: number;
  weekKey: string;
  label: string;
  investAmount: number;
  leaseCount: number;
  visitCount: number;
  deletedAt: number;
  visitText: string;
  leaseText: string;
  doneText: string;
  planText: string;
  nextLeaseText: string;
  riskText: string;
  needText: string;
}

/** 审计日志 */
export interface AuditLog {
  id: number;
  entity: string;
  entityId: number;
  action: string;
  actorId: string;
  actorName: string;
  detail: string;
  createdAt: number;
}

/** 步骤定义 */
export type StepNumber = 1 | 2 | 3 | 4;

export interface StepDef {
  number: StepNumber;
  label: string;
  key: string;
}

/** 自动保存状态 */
export type AutoSaveStatus =
  | 'enabled'
  | 'pending'
  | 'saving'
  | 'saved'
  | 'error'
  | 'submitted-auto'
  | 'deadline-passed';

/** Toast 类型 */
export type ToastType = 'info' | 'success' | 'warning' | 'error';