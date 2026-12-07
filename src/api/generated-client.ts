/**
 * 自动生成的 TypeScript API 客户端
 * 来源: reports/openapi.yaml
 * 生成时间: 2026-12-07 10:08:52
 * 请勿手动修改，请重新运行 scripts/generate-api-client.php
 */

/** 自动生成，请勿手动修改 */

export interface Report {
    /** @example 1 */
    id?: number;

    /** @example "user123" */
    userId?: string;

    /** @example "\u5f20\u4e09" */
    userName?: string;

    /** @example "2024-W01" */
    weekKey?: string;

    /** @example "2024\u5e74\u7b2c1\u5468" */
    weekLabel?: string;

    /** @example "\u6b63\u5e38" */
    mood?: '顺利' | '正常' | '有风险' | '受阻';

    /** @example 1000000 */
    investAmount?: number;

    /** @example 5 */
    leaseCount?: number;

    /** @example 3 */
    approveCount?: number;

    /** @example 10 */
    visitCount?: number;

    /** @example 2 */
    nextLeaseCount?: number;

    /** @example 500000 */
    nextLeaseAmount?: number;

    /** @example "\u62dc\u8bbf\u5ba2\u6237A..." */
    visitText?: string;

    /** @example "\u8d77\u79df\u9879\u76eeB..." */
    leaseText?: string;

    /** @example "\u5b8c\u6210\u5408\u540c\u7b7e\u7f72..." */
    doneText?: string;

    /** @example "\u4e0b\u5468\u8ba1\u5212\u8ddf\u8fdb..." */
    planText?: string;

    /** @example "\u9879\u76eeC\u6709\u5ef6\u671f\u98ce\u9669..." */
    riskText?: string;

    /** @example "\u9700\u8981\u534f\u8c03\u8d44\u6e90..." */
    needText?: string;

    /** @example "submitted" */
    status?: 'draft' | 'submitted' | 'returned' | 'locked';

    /** @example "manager1" */
    lockedBy?: string;

    /** @example 1703000001 */
    lockedAt?: number;

    /** @example 1703000000 */
    createdAt?: number;

    /** @example 1703000001 */
    updatedAt?: number;

    /** @example 0 */
    deletedAt?: number;

}

export interface Project {
    /** @example 1 */
    id?: number;

    /** @example "\u9879\u76eeA" */
    name?: string;

    /** @example "\u9879\u76ee\u63cf\u8ff0" */
    description?: string;

    /** @example "active" */
    status?: 'planning' | 'active' | 'paused' | 'done';

    /** @example 1704067200 */
    startDate?: string;

    /** @example 1735603200 */
    dueDate?: string;

    /** @example "\u5ba2\u6237A" */
    clientName?: string;

    /** @example "direct" */
    bizType?: 'direct' | 'saleback' | 'operating' | 'sublease';

    /** @example "\u8d44\u4ea7\u63cf\u8ff0" */
    assetDesc?: string;

    /** @example 1000000 */
    amount?: number;

    /** @example 12 */
    termMonths?: number;

    /** @example 5.5 */
    rate?: number;

    /** @example "initiate" */
    stage?: 'reserve' | 'initiate' | 'dd' | 'risk' | 'approve' | 'sign' | 'fund' | 'post';

    /** @example "\u8ddf\u8fdb\u5408\u540c" */
    nextAction?: string;

    /** @example 1706745600 */
    nextDate?: string;

    /** @example "dept_001" */
    deptId?: string;

    /** @example "user123" */
    ownerId?: string;

    /** @example "\u5f20\u4e09" */
    ownerName?: string;

    /** @example 60 */
    progress?: number;

    /** @example 10 */
    taskTotal?: number;

    /** @example 6 */
    taskDone?: number;

    /** @example 1703000000 */
    createdAt?: number;

    /** @example 1703000001 */
    updatedAt?: number;

    /** @example 0 */
    deletedAt?: number;

}

export interface Task {
    /** @example 1 */
    id?: number;

    /** @example 1 */
    projectId?: number;

    /** @example "\u4efb\u52a1\u6807\u9898" */
    title?: string;

    /** @example "\u4efb\u52a1\u63cf\u8ff0" */
    description?: string;

    /** @example "user123" */
    assigneeId?: string;

    /** @example "\u674e\u56db" */
    assigneeName?: string;

    /** @example "todo" */
    status?: 'todo' | 'doing' | 'done';

    /** @example 1 */
    priority?: number;

    /** @example 1735603200 */
    dueDate?: string;

    /** @example 1703000000 */
    createdAt?: number;

    /** @example 1703000001 */
    updatedAt?: number;

}

export interface AuditEntry {
    /** @example 1 */
    id?: number;

    /** @example "project" */
    entity?: string;

    /** @example 1 */
    entityId?: number;

    /** @example "create" */
    action?: string;

    /** @example "\u521b\u5efa\u4e86\u9879\u76ee\uff1a\u9879\u76eeA" */
    detail?: string;

    /** @example "user123" */
    userId?: string;

    /** @example "\u5f20\u4e09" */
    userName?: string;

    /** @example 1703000000 */
    createdAt?: number;

}

export interface ErrorResponse {
    /** @example "bad-request" */
    error?: string;

    /** @example "\u53c2\u6570\u9519\u8bef" */
    message?: string;

}

export interface SuccessResponse {
    /** @example true */
    ok?: boolean;

}

/** API 方法 - 自动生成，请勿手动修改 */

import { api, apiGet, apiPost, apiDelete } from "./client";

/** report_api#dashboard */
export function reportApiDashboard(): Promise<any> {
    return apiGet<any>('/api/v1/dashboard');
}

/** report_api#saveReport */
export function reportApiSaveReport(body: Record<string, any>): Promise<any> {
    return apiPost<any>('/api/v1/report', body);
}

/** report_api#myReports */
export function reportApiMyReports(): Promise<any> {
    return apiGet<any>('/api/v1/reports');
}

/** report_api#teamWeek */
export function reportApiTeamWeek(param?: string): Promise<any> {
    return apiGet<any>('/api/v1/team', { param });
}

/** report_api#returnReport */
export function reportApiReturnReport(body: Record<string, any>): Promise<any> {
    return apiPost<any>('/api/v1/report/return', body);
}

/** report_api#lockReport */
export function reportApiLockReport(body: Record<string, any>): Promise<any> {
    return apiPost<any>('/api/v1/report/lock', body);
}

/** report_api#deleteReport */
export function reportApiDeleteReport(body: Record<string, any>): Promise<any> {
    return apiPost<any>('/api/v1/report/delete', body);
}

/** report_api#deletedReports */
export function reportApiDeletedReports(): Promise<any> {
    return apiGet<any>('/api/v1/report/deleted');
}

/** report_api#restoreReport */
export function reportApiRestoreReport(body: Record<string, any>): Promise<any> {
    return apiPost<any>('/api/v1/report/restore', body);
}

/** report_api#hardDeleteReport */
export function reportApiHardDeleteReport(body: Record<string, any>): Promise<any> {
    return apiPost<any>('/api/v1/report/hard-delete', body);
}

/** project_api#saveProject */
export function projectApiSaveProject(body: Record<string, any>): Promise<any> {
    return apiPost<any>('/api/v1/project', body);
}

/** project_api#deleteProject */
export function projectApiDeleteProject(id: string): Promise<any> {
    return apiDelete<any>('/api/v1/project/${id}');
}

/** project_api#projectDetail */
export function projectApiProjectDetail(id: string): Promise<any> {
    return apiGet<any>('/api/v1/project/${id}');
}

/** project_api#restoreProject */
export function projectApiRestoreProject(id: string): Promise<any> {
    return apiPost<any>('/api/v1/project/${id}/restore', undefined);
}

/** project_api#deletedProjects */
export function projectApiDeletedProjects(): Promise<any> {
    return apiGet<any>('/api/v1/projects/deleted');
}

/** project_api#projectAudit */
export function projectApiProjectAudit(id: string): Promise<any> {
    return apiGet<any>('/api/v1/project/${id}/audit');
}

/** project_api#projectMentions */
export function projectApiProjectMentions(id: string): Promise<any> {
    return apiGet<any>('/api/v1/project/${id}/mentions');
}

/** project_api#moveStage */
export function projectApiMoveStage(id: string, param?: string): Promise<any> {
    return apiPost<any>('/api/v1/project/${id}/stage', undefined, { param });
}

/** task_api#saveTask */
export function taskApiSaveTask(body: Record<string, any>): Promise<any> {
    return apiPost<any>('/api/v1/task', body);
}

/** task_api#moveTask */
export function taskApiMoveTask(id: string, param?: string): Promise<any> {
    return apiPost<any>('/api/v1/task/${id}/status', undefined, { param });
}

/** task_api#deleteTask */
export function taskApiDeleteTask(id: string): Promise<any> {
    return apiDelete<any>('/api/v1/task/${id}');
}

/** org_api#orgChart */
export function orgApiOrgChart(): Promise<any> {
    return apiGet<any>('/api/v1/org');
}

/** org_api#members */
export function orgApiMembers(): Promise<any> {
    return apiGet<any>('/api/v1/members');
}

/** settings#get */
export function settingsGet(): Promise<any> {
    return apiGet<any>('/api/v1/settings');
}

/** settings#save */
export function settingsSave(body: Record<string, any>): Promise<any> {
    return apiPost<any>('/api/v1/settings', body);
}

/** settings#reset */
export function settingsReset(): Promise<any> {
    return apiPost<any>('/api/v1/settings/reset', undefined);
}

/** settings#health */
export function settingsHealth(): Promise<any> {
    return apiGet<any>('/api/v1/settings/health');
}

/** settings#saveSentryDsn */
export function settingsSaveSentryDsn(): Promise<any> {
    return apiPost<any>('/api/v1/settings/sentry-dsn', undefined);
}

/** settings#publicHealth */
export function settingsPublicHealth(): Promise<any> {
    return apiGet<any>('/api/v1/health');
}

/** settings#readiness */
export function settingsReadiness(): Promise<any> {
    return apiGet<any>('/api/v1/ready');
}

/** settings#reauth */
export function settingsReauth(): Promise<any> {
    return apiPost<any>('/api/v1/reauth', undefined);
}

/** settings#roster */
export function settingsRoster(): Promise<any> {
    return apiGet<any>('/api/v1/roster');
}

/** settings#assign */
export function settingsAssign(): Promise<any> {
    return apiPost<any>('/api/v1/member/assign', undefined);
}

/** settings#addRole */
export function settingsAddRole(): Promise<any> {
    return apiPost<any>('/api/v1/member/role', undefined);
}

/** settings#removeRole */
export function settingsRemoveRole(id: string): Promise<any> {
    return apiDelete<any>('/api/v1/member/role/${id}');
}

/** settings#apiDocs */
export function settingsApiDocs(): Promise<any> {
    return apiGet<any>('/api/v1/docs');
}
