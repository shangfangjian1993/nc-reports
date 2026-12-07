<?php

declare(strict_types=1);

return [
	'routes' => [
		// 页面
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'page#overview', 'url' => '/overview', 'verb' => 'GET'],
		['name' => 'page#report', 'url' => '/report', 'verb' => 'GET'],
		['name' => 'page#projects', 'url' => '/projects', 'verb' => 'GET'],
		['name' => 'page#project', 'url' => '/projects/{id}', 'verb' => 'GET'],
		['name' => 'page#team', 'url' => '/team', 'verb' => 'GET'],
		['name' => 'page#settings', 'url' => '/settings', 'verb' => 'GET'],

		// === API v1（规范路径）===
		// 周报
		['name' => 'report_api#dashboard', 'url' => '/api/v1/dashboard', 'verb' => 'GET'],
		['name' => 'report_api#saveReport', 'url' => '/api/v1/report', 'verb' => 'POST'],
		['name' => 'report_api#myReports', 'url' => '/api/v1/reports', 'verb' => 'GET'],
		['name' => 'report_api#teamWeek', 'url' => '/api/v1/team', 'verb' => 'GET'],
		['name' => 'report_api#returnReport', 'url' => '/api/v1/report/return', 'verb' => 'POST'],
		['name' => 'report_api#lockReport', 'url' => '/api/v1/report/lock', 'verb' => 'POST'],
		['name' => 'report_api#deleteReport', 'url' => '/api/v1/report/delete', 'verb' => 'POST'],
		['name' => 'report_api#deletedReports', 'url' => '/api/v1/report/deleted', 'verb' => 'GET'],
		['name' => 'report_api#restoreReport', 'url' => '/api/v1/report/restore', 'verb' => 'POST'],
		['name' => 'report_api#hardDeleteReport', 'url' => '/api/v1/report/hard-delete', 'verb' => 'POST'],

		// 项目
		['name' => 'project_api#saveProject', 'url' => '/api/v1/project', 'verb' => 'POST'],
		['name' => 'project_api#deleteProject', 'url' => '/api/v1/project/{id}', 'verb' => 'DELETE'],
		['name' => 'project_api#restoreProject', 'url' => '/api/v1/project/{id}/restore', 'verb' => 'POST'],
		['name' => 'project_api#deletedProjects', 'url' => '/api/v1/projects/deleted', 'verb' => 'GET'],
		['name' => 'project_api#projectAudit', 'url' => '/api/v1/project/{id}/audit', 'verb' => 'GET'],
		['name' => 'project_api#projectMentions', 'url' => '/api/v1/project/{id}/mentions', 'verb' => 'GET'],
		['name' => 'project_api#moveStage', 'url' => '/api/v1/project/{id}/stage', 'verb' => 'POST'],
		['name' => 'project_api#projectDetail', 'url' => '/api/v1/project/{id}', 'verb' => 'GET'],

		// 任务
		['name' => 'task_api#saveTask', 'url' => '/api/v1/task', 'verb' => 'POST'],
		['name' => 'task_api#moveTask', 'url' => '/api/v1/task/{id}/status', 'verb' => 'POST'],
		['name' => 'task_api#deleteTask', 'url' => '/api/v1/task/{id}', 'verb' => 'DELETE'],

		// 组织
		['name' => 'org_api#orgChart', 'url' => '/api/v1/org', 'verb' => 'GET'],
		['name' => 'org_api#members', 'url' => '/api/v1/members', 'verb' => 'GET'],

		// 组织与岗位配置
		['name' => 'settings#get', 'url' => '/api/v1/settings', 'verb' => 'GET'],
		['name' => 'settings#save', 'url' => '/api/v1/settings', 'verb' => 'POST'],
		['name' => 'settings#reset', 'url' => '/api/v1/settings/reset', 'verb' => 'POST'],
		['name' => 'settings#health', 'url' => '/api/v1/settings/health', 'verb' => 'GET'],
		['name' => 'settings#saveSentryDsn', 'url' => '/api/v1/settings/sentry-dsn', 'verb' => 'POST'],
		// 公开健康检查（供 K8s/负载均衡探活，无需登录）
		['name' => 'settings#publicHealth', 'url' => '/api/v1/health', 'verb' => 'GET'],
		['name' => 'settings#readiness', 'url' => '/api/v1/ready', 'verb' => 'GET'],

		// 二次认证（敏感操作前验证密码）
		['name' => 'settings#reauth', 'url' => '/api/v1/reauth', 'verb' => 'POST'],

		// 人员归属
		['name' => 'settings#roster', 'url' => '/api/v1/roster', 'verb' => 'GET'],
		['name' => 'settings#assign', 'url' => '/api/v1/member/assign', 'verb' => 'POST'],

		// 岗位（岗位表，可兼岗；仅系统管理员）
		['name' => 'settings#addRole', 'url' => '/api/v1/member/role', 'verb' => 'POST'],
		['name' => 'settings#removeRole', 'url' => '/api/v1/member/role/{id}', 'verb' => 'DELETE'],

		// API 交互式文档（Swagger UI，需登录）
		['name' => 'settings#apiDocs', 'url' => '/api/v1/docs', 'verb' => 'GET'],

		// === API v0 / 向后兼容别名（指向同一控制器方法）===
		// 周报
		['name' => 'report_api#dashboard', 'url' => '/api/dashboard', 'verb' => 'GET'],
		['name' => 'report_api#saveReport', 'url' => '/api/report', 'verb' => 'POST'],
		['name' => 'report_api#myReports', 'url' => '/api/reports', 'verb' => 'GET'],
		['name' => 'report_api#teamWeek', 'url' => '/api/team', 'verb' => 'GET'],
		['name' => 'report_api#returnReport', 'url' => '/api/report/return', 'verb' => 'POST'],
		['name' => 'report_api#lockReport', 'url' => '/api/report/lock', 'verb' => 'POST'],
		['name' => 'report_api#deleteReport', 'url' => '/api/report/delete', 'verb' => 'POST'],
		['name' => 'report_api#deletedReports', 'url' => '/api/report/deleted', 'verb' => 'GET'],
		['name' => 'report_api#restoreReport', 'url' => '/api/report/restore', 'verb' => 'POST'],
		['name' => 'report_api#hardDeleteReport', 'url' => '/api/report/hard-delete', 'verb' => 'POST'],

		// 项目
		['name' => 'project_api#saveProject', 'url' => '/api/project', 'verb' => 'POST'],
		['name' => 'project_api#deleteProject', 'url' => '/api/project/{id}', 'verb' => 'DELETE'],
		['name' => 'project_api#restoreProject', 'url' => '/api/project/{id}/restore', 'verb' => 'POST'],
		['name' => 'project_api#deletedProjects', 'url' => '/api/projects/deleted', 'verb' => 'GET'],
		['name' => 'project_api#projectAudit', 'url' => '/api/project/{id}/audit', 'verb' => 'GET'],
		['name' => 'project_api#projectMentions', 'url' => '/api/project/{id}/mentions', 'verb' => 'GET'],
		['name' => 'project_api#moveStage', 'url' => '/api/project/{id}/stage', 'verb' => 'POST'],
		['name' => 'project_api#projectDetail', 'url' => '/api/project/{id}', 'verb' => 'GET'],

		// 任务
		['name' => 'task_api#saveTask', 'url' => '/api/task', 'verb' => 'POST'],
		['name' => 'task_api#moveTask', 'url' => '/api/task/{id}/status', 'verb' => 'POST'],
		['name' => 'task_api#deleteTask', 'url' => '/api/task/{id}', 'verb' => 'DELETE'],

		// 组织
		['name' => 'org_api#orgChart', 'url' => '/api/org', 'verb' => 'GET'],
		['name' => 'org_api#members', 'url' => '/api/members', 'verb' => 'GET'],

		// 组织与岗位配置
		['name' => 'settings#get', 'url' => '/api/settings', 'verb' => 'GET'],
		['name' => 'settings#save', 'url' => '/api/settings', 'verb' => 'POST'],
		['name' => 'settings#reset', 'url' => '/api/settings/reset', 'verb' => 'POST'],
		['name' => 'settings#health', 'url' => '/api/settings/health', 'verb' => 'GET'],
		['name' => 'settings#saveSentryDsn', 'url' => '/api/settings/sentry-dsn', 'verb' => 'POST'],
		// 公开健康检查（供 K8s/负载均衡探活，无需登录）
		['name' => 'settings#publicHealth', 'url' => '/api/health', 'verb' => 'GET'],
		['name' => 'settings#readiness', 'url' => '/api/ready', 'verb' => 'GET'],

		// 二次认证（敏感操作前验证密码）
		['name' => 'settings#reauth', 'url' => '/api/reauth', 'verb' => 'POST'],

		// 人员归属
		['name' => 'settings#roster', 'url' => '/api/roster', 'verb' => 'GET'],
		['name' => 'settings#assign', 'url' => '/api/member/assign', 'verb' => 'POST'],

		// 岗位（岗位表，可兼岗；仅系统管理员）
		['name' => 'settings#addRole', 'url' => '/api/member/role', 'verb' => 'POST'],
		['name' => 'settings#removeRole', 'url' => '/api/member/role/{id}', 'verb' => 'DELETE'],

		// API 交互式文档（Swagger UI，需登录）
		['name' => 'settings#apiDocs', 'url' => '/api/docs', 'verb' => 'GET'],
	],
];
