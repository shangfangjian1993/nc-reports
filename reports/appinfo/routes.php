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
		['name' => 'report_api#dashboard', 'url' => '/api/v1/dashboard', 'postfix' => 'v1', 'verb' => 'GET'],
		['name' => 'report_api#saveReport', 'url' => '/api/v1/report', 'postfix' => 'v1', 'verb' => 'POST'],
		['name' => 'report_api#myReports', 'url' => '/api/v1/reports', 'postfix' => 'v1', 'verb' => 'GET'],
		['name' => 'report_api#teamWeek', 'url' => '/api/v1/team', 'postfix' => 'v1', 'verb' => 'GET'],
		['name' => 'report_api#returnReport', 'url' => '/api/v1/report/return', 'postfix' => 'v1', 'verb' => 'POST'],
		['name' => 'report_api#lockReport', 'url' => '/api/v1/report/lock', 'postfix' => 'v1', 'verb' => 'POST'],
		['name' => 'report_api#deleteReport', 'url' => '/api/v1/report/delete', 'postfix' => 'v1', 'verb' => 'POST'],
		['name' => 'report_api#deletedReports', 'url' => '/api/v1/report/deleted', 'postfix' => 'v1', 'verb' => 'GET'],
		['name' => 'report_api#restoreReport', 'url' => '/api/v1/report/restore', 'postfix' => 'v1', 'verb' => 'POST'],
		['name' => 'report_api#hardDeleteReport', 'url' => '/api/v1/report/hard-delete', 'postfix' => 'v1', 'verb' => 'POST'],

		// 项目
		['name' => 'project_api#saveProject', 'url' => '/api/v1/project', 'postfix' => 'v1', 'verb' => 'POST'],
		['name' => 'project_api#deleteProject', 'url' => '/api/v1/project/{id}', 'postfix' => 'v1', 'verb' => 'DELETE'],
		['name' => 'project_api#restoreProject', 'url' => '/api/v1/project/{id}/restore', 'postfix' => 'v1', 'verb' => 'POST'],
		['name' => 'project_api#deletedProjects', 'url' => '/api/v1/projects/deleted', 'postfix' => 'v1', 'verb' => 'GET'],
		['name' => 'project_api#projectAudit', 'url' => '/api/v1/project/{id}/audit', 'postfix' => 'v1', 'verb' => 'GET'],
		['name' => 'project_api#projectMentions', 'url' => '/api/v1/project/{id}/mentions', 'postfix' => 'v1', 'verb' => 'GET'],
		['name' => 'project_api#moveStage', 'url' => '/api/v1/project/{id}/stage', 'postfix' => 'v1', 'verb' => 'POST'],
		['name' => 'project_api#projectDetail', 'url' => '/api/v1/project/{id}', 'postfix' => 'v1', 'verb' => 'GET'],

		// 任务
		['name' => 'task_api#saveTask', 'url' => '/api/v1/task', 'postfix' => 'v1', 'verb' => 'POST'],
		['name' => 'task_api#moveTask', 'url' => '/api/v1/task/{id}/status', 'postfix' => 'v1', 'verb' => 'POST'],
		['name' => 'task_api#deleteTask', 'url' => '/api/v1/task/{id}', 'postfix' => 'v1', 'verb' => 'DELETE'],

		// 组织
		['name' => 'org_api#orgChart', 'url' => '/api/v1/org', 'postfix' => 'v1', 'verb' => 'GET'],
		['name' => 'org_api#members', 'url' => '/api/v1/members', 'postfix' => 'v1', 'verb' => 'GET'],

		// 组织与岗位配置
		['name' => 'settings#get', 'url' => '/api/v1/settings', 'postfix' => 'v1', 'verb' => 'GET'],
		['name' => 'settings#save', 'url' => '/api/v1/settings', 'postfix' => 'v1', 'verb' => 'POST'],
		['name' => 'settings#reset', 'url' => '/api/v1/settings/reset', 'postfix' => 'v1', 'verb' => 'POST'],
		['name' => 'settings#health', 'url' => '/api/v1/settings/health', 'postfix' => 'v1', 'verb' => 'GET'],
		['name' => 'settings#saveSentryDsn', 'url' => '/api/v1/settings/sentry-dsn', 'postfix' => 'v1', 'verb' => 'POST'],
		// 公开健康检查（供 K8s/负载均衡探活，无需登录）
		['name' => 'settings#publicHealth', 'url' => '/api/v1/health', 'postfix' => 'v1', 'verb' => 'GET'],
		['name' => 'settings#readiness', 'url' => '/api/v1/ready', 'postfix' => 'v1', 'verb' => 'GET'],

		// 二次认证（敏感操作前验证密码）
		['name' => 'settings#reauth', 'url' => '/api/v1/reauth', 'postfix' => 'v1', 'verb' => 'POST'],

		// 人员归属
		['name' => 'settings#roster', 'url' => '/api/v1/roster', 'postfix' => 'v1', 'verb' => 'GET'],
		['name' => 'settings#assign', 'url' => '/api/v1/member/assign', 'postfix' => 'v1', 'verb' => 'POST'],

		// 岗位（岗位表，可兼岗；仅系统管理员）
		['name' => 'settings#addRole', 'url' => '/api/v1/member/role', 'postfix' => 'v1', 'verb' => 'POST'],
		['name' => 'settings#removeRole', 'url' => '/api/v1/member/role/{id}', 'postfix' => 'v1', 'verb' => 'DELETE'],

		// API 交互式文档（Swagger UI，需登录）
		['name' => 'settings#apiDocs', 'url' => '/api/v1/docs', 'postfix' => 'v1', 'verb' => 'GET'],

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
