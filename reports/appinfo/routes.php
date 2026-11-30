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
		['name' => 'page#review', 'url' => '/review', 'verb' => 'GET'],
		['name' => 'page#settings', 'url' => '/settings', 'verb' => 'GET'],

		// 接口
		['name' => 'api#dashboard', 'url' => '/api/dashboard', 'verb' => 'GET'],
		['name' => 'api#saveReport', 'url' => '/api/report', 'verb' => 'POST'],
		['name' => 'api#myReports', 'url' => '/api/reports', 'verb' => 'GET'],
		['name' => 'api#teamWeek', 'url' => '/api/team', 'verb' => 'GET'],
		['name' => 'api#saveProject', 'url' => '/api/project', 'verb' => 'POST'],
		['name' => 'api#deleteProject', 'url' => '/api/project/{id}', 'verb' => 'DELETE'],
		['name' => 'api#moveStage', 'url' => '/api/project/{id}/stage', 'verb' => 'POST'],
		['name' => 'api#projectDetail', 'url' => '/api/project/{id}', 'verb' => 'GET'],
		['name' => 'api#saveReview', 'url' => '/api/project/{id}/review', 'verb' => 'POST'],
		['name' => 'api#orgChart', 'url' => '/api/org', 'verb' => 'GET'],
		['name' => 'api#saveTask', 'url' => '/api/task', 'verb' => 'POST'],
		['name' => 'api#moveTask', 'url' => '/api/task/{id}/status', 'verb' => 'POST'],
		['name' => 'api#deleteTask', 'url' => '/api/task/{id}', 'verb' => 'DELETE'],
		['name' => 'api#members', 'url' => '/api/members', 'verb' => 'GET'],

		// 组织与岗位配置
		['name' => 'settings#get', 'url' => '/api/settings', 'verb' => 'GET'],
		['name' => 'settings#save', 'url' => '/api/settings', 'verb' => 'POST'],
		['name' => 'settings#reset', 'url' => '/api/settings/reset', 'verb' => 'POST'],

		// 人员归属
		['name' => 'settings#roster', 'url' => '/api/roster', 'verb' => 'GET'],
		['name' => 'settings#assign', 'url' => '/api/member/assign', 'verb' => 'POST'],
	],
];
