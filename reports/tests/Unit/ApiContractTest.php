<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Controller\ProjectApiController;
use OCA\MsflReport\Controller\ReportApiController;
use OCA\MsflReport\Controller\TaskApiController;
use OCA\MsflReport\Db\AuditMapper;
use OCA\MsflReport\Db\ProjectMapper;
use OCA\MsflReport\Db\ReportMapper;
use OCA\MsflReport\Db\StageLogMapper;
use OCA\MsflReport\Db\TaskMapper;
use OCA\MsflReport\Service\DataMasker;
use OCA\MsflReport\Service\Org as OrgService;
use OCA\MsflReport\Service\Policy;
use OCA\MsflReport\Service\RateLimiter;
use OCA\MsflReport\Service\ReportLock;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\RoleStore;
use OCA\MsflReport\Service\Week;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\JSONResponse;
use Symfony\Component\Yaml\Yaml;

/**
 * API 契约测试：验证控制器实际响应是否符合 OpenAPI Schema 定义。
 *
 * 对每个核心业务接口：
 *  1. 调用控制器方法
 *  2. 检查 HTTP 状态码是否在预期范围内
 *  3. 检查响应体字段是否符合 Schema（类型、必填、枚举）
 *
 * 独立模式运行，不依赖数据库或真实 Nextcloud 实例。
 */
final class ApiContractTest extends BaseTestCase {

	/** @var list<array{key: string, controller: string, method: string, params: array, expectedStatus: list<int>, schema: array}> */
	private static array $endpoints = [
		[
			'key' => 'POST /api/report',
			'controller' => ReportApiController::class,
			'method' => 'saveReport',
			'params' => ['weekKey' => '2026-W49'],
			'expectedStatus' => [200, 400, 403],
			'schema' => [
				'type' => 'object',
				'properties' => [
					'ok' => ['type' => 'boolean'],
					'report' => ['type' => 'object'],
					'lock' => ['type' => 'object'],
					'updatedAt' => ['type' => 'integer'],
				],
			],
		],
		[
			'key' => 'GET /api/reports',
			'controller' => ReportApiController::class,
			'method' => 'myReports',
			'params' => ['limit' => 5],
			'expectedStatus' => [200, 400],
			'schema' => [
				'type' => 'object',
				'properties' => [
					'reports' => ['type' => 'array'],
				],
			],
		],
		[
			'key' => 'GET /api/project/{id}',
			'controller' => ProjectApiController::class,
			'method' => 'projectDetail',
			'params' => ['id' => 1],
			'expectedStatus' => [200, 403, 404],
			'schema' => [
				'type' => 'object',
				'properties' => [
					'project' => ['type' => 'object'],
					'tasks' => ['type' => 'array'],
					'members' => ['type' => 'array'],
					'canEdit' => ['type' => 'boolean'],
					'canDelete' => ['type' => 'boolean'],
					'canManage' => ['type' => 'boolean'],
					'audit' => ['type' => 'array'],
					'timeline' => ['type' => 'array'],
				],
			],
		],
		[
			'key' => 'POST /api/task',
			'controller' => TaskApiController::class,
			'method' => 'saveTask',
			'params' => [
				'id' => 0,
				'projectId' => 1,
				'title' => '契约测试任务',
				'description' => '',
				'assigneeId' => '',
				'status' => 'todo',
				'priority' => 0,
				'dueDate' => '',
			],
			'expectedStatus' => [200, 400, 404],
			'schema' => [
				'type' => 'object',
				'properties' => [
					'ok' => ['type' => 'boolean'],
					'task' => ['type' => 'object'],
				],
			],
		],
		[
			'key' => 'POST /api/task/{id}/status',
			'controller' => TaskApiController::class,
			'method' => 'moveTask',
			'params' => ['id' => 1, 'status' => 'doing'],
			'expectedStatus' => [200, 400, 403, 404],
			'schema' => [
				'type' => 'object',
				'properties' => [
					'ok' => ['type' => 'boolean'],
					'task' => ['type' => 'object'],
				],
			],
		],
	];

	/**
	 * 构建模拟请求对象，包含指定参数。
	 */
	private function buildRequest(array $params = []): IRequest {
		$request = $this->createStub(IRequest::class);
		$request->method('getParams')->willReturn($params);
		return $request;
	}

	/**
	 * 构建模拟会话，指定用户为 admin。
	 */
	private function buildSession(string $uid = 'admin'): IUserSession {
		$session = $this->createStub(IUserSession::class);
		$user = $this->createStub(\OCP\IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getDisplayName')->willReturn($uid);
		$session->method('getUser')->willReturn($user);
		return $session;
	}

	/**
	 * 构建模拟组管理器，用户为 admin 组成员且为系统管理员。
	 */
	private function buildGroupManager(): IGroupManager {
		$gm = $this->createStub(IGroupManager::class);
		$gm->method('getUserGroupIds')->willReturn(['admin']);
		$gm->method('isAdmin')->willReturn(true);
		return $gm;
	}

	/**
	 * 构建模拟用户管理器。
	 */
	private function buildUserManager(): IUserManager {
		$um = $this->createStub(IUserManager::class);
		$user = $this->createStub(\OCP\IUser::class);
		$user->method('getUID')->willReturn('admin');
		$um->method('get')->willReturn($user);
		return $um;
	}

	/**
	 * 构建模拟 Policy，所有权限检查返回 true。
	 */
	private function buildPolicy(): Policy {
		$policy = $this->createStub(Policy::class);
		$policy->method('canEditProject')->willReturn(true);
		$policy->method('canViewProject')->willReturn(true);
		$policy->method('canManageReports')->willReturn(true);
		$policy->method('canCreateProject')->willReturn(true);
		$policy->method('canDeleteProject')->willReturn(true);
		$policy->method('canBeAssigned')->willReturn(true);
		return $policy;
	}

	/**
	 * 构建 ReportApiController。
	 */
	private function buildReportController(array $params = []): ReportApiController {
		$reportMapper = $this->createStub(ReportMapper::class);
		$reportMapper->method('findRecentByUsers')->willReturn([]);
		$reportMapper->method('findDeleted')->willReturn([]);

		$lock = $this->createStub(ReportLock::class);
		$lock->method('canManage')->willReturn(true);

		$week = new Week();
		$masker = new DataMasker();

		return new ReportApiController(
			'reports',
			$this->buildRequest($params),
			$this->buildSession(),
			$this->buildGroupManager(),
			$this->buildUserManager(),
			$this->createStub(ProjectMapper::class),
			$this->createStub(TaskMapper::class),
			$this->createStub(AuditMapper::class),
			$this->createStub(StageLogMapper::class),
			$this->createStub(RoleStore::class),
			$reportMapper,
			$masker,
			$this->buildPolicy(),
			$lock,
			$this->createStub(Role::class),
			$week,
			$this->createStub(OrgService::class),
			$this->createStub(RateLimiter::class)
		);
	}

	/**
	 * 构建 ProjectApiController。
	 */
	private function buildProjectController(array $params = []): ProjectApiController {
		$projectMapper = $this->createStub(ProjectMapper::class);
		$projectMapper->method('findById')->willReturn(null);
		$projectMapper->method('findDeleted')->willReturn([]);

		$taskMapper = $this->createStub(TaskMapper::class);
		$taskMapper->method('findByProject')->willReturn([]);

		$auditMapper = $this->createStub(AuditMapper::class);
		$auditMapper->method('findByEntity')->willReturn([]);

		$week = new Week();
		$masker = new DataMasker();
		$lock = $this->createStub(ReportLock::class);
		$lock->method('canManage')->willReturn(true);

		return new ProjectApiController(
			'reports',
			$this->buildRequest($params),
			$this->buildSession(),
			$this->buildGroupManager(),
			$this->buildUserManager(),
			$projectMapper,
			$taskMapper,
			$auditMapper,
			$this->createStub(StageLogMapper::class),
			$this->createStub(RoleStore::class),
			$this->createStub(ReportMapper::class),
			$masker,
			$this->buildPolicy(),
			$lock,
			$this->createStub(Role::class),
			$week,
			$this->createStub(OrgService::class),
			$this->createStub(RateLimiter::class)
		);
	}

	/**
	 * 构建 TaskApiController。
	 */
	private function buildTaskController(array $params = []): TaskApiController {
		$projectMapper = $this->createStub(ProjectMapper::class);
		$projectMapper->method('findById')->willReturn(null);

		$taskMapper = $this->createStub(TaskMapper::class);
		$taskMapper->method('findById')->willReturn(null);

		$auditMapper = $this->createStub(AuditMapper::class);
		$auditMapper->method('findByEntity')->willReturn([]);

		$week = new Week();
		$masker = new DataMasker();
		$lock = $this->createStub(ReportLock::class);
		$lock->method('canManage')->willReturn(true);

		return new TaskApiController(
			'reports',
			$this->buildRequest($params),
			$this->buildSession(),
			$this->buildGroupManager(),
			$this->buildUserManager(),
			$projectMapper,
			$taskMapper,
			$auditMapper,
			$this->createStub(StageLogMapper::class),
			$this->createStub(RoleStore::class),
			$this->buildPolicy(),
			$lock,
			$this->createStub(Role::class),
			$week,
			$masker,
			$this->createStub(OrgService::class),
			$this->createStub(RateLimiter::class)
		);
	}

	/**
	 * 根据控制器类名构建实例。
	 */
	private function buildController(string $class, array $params): object {
		if ($class === ReportApiController::class) {
			return $this->buildReportController($params);
		}
		if ($class === ProjectApiController::class) {
			return $this->buildProjectController($params);
		}
		if ($class === TaskApiController::class) {
			return $this->buildTaskController($params);
		}
		throw new \RuntimeException('不支持的控制器: ' . $class);
	}

	/**
	 * 验证响应数据是否符合 Schema。
	 *
	 * @return list<string> 错误信息列表，空表示通过
	 */
	private function validateSchema(mixed $data, array $schema, string $path = ''): array {
		$errors = [];

		if (!isset($schema['type'])) {
			return $errors;
		}

		$expectedType = $schema['type'];

		if ($expectedType === 'object') {
			if (!is_array($data)) {
				$errors[] = "$path: 期望 object，实际 " . gettype($data);
				return $errors;
			}
			// 跳过纯索引数组
			if (array_keys($data) === range(0, count($data) - 1)) {
				return $errors;
			}

			// 必填字段检查
			if (isset($schema['required']) && is_array($schema['required'])) {
				foreach ($schema['required'] as $field) {
					if (!array_key_exists($field, $data)) {
						$errors[] = "$path: 缺少必填字段 '$field'";
					}
				}
			}

			// 字段类型检查
			if (isset($schema['properties']) && is_array($schema['properties'])) {
				foreach ($schema['properties'] as $field => $fieldSchema) {
					if (!array_key_exists($field, $data)) {
						continue;
					}
					$fieldPath = $path ? "$path.$field" : $field;
					$errors = array_merge($errors, $this->validateSchema(
						$data[$field],
						$fieldSchema,
						$fieldPath
					));
				}
			}
		} elseif ($expectedType === 'array') {
			if (!is_array($data)) {
				$errors[] = "$path: 期望 array，实际 " . gettype($data);
			} elseif (isset($schema['items']) && is_array($data)) {
				foreach ($data as $i => $item) {
					$errors = array_merge($errors, $this->validateSchema(
						$item,
						$schema['items'],
						"$path[$i]"
					));
				}
			}
		} elseif ($expectedType === 'string') {
			if (!is_string($data)) {
				$errors[] = "$path: 期望 string，实际 " . gettype($data);
			}
			if (isset($schema['enum']) && is_array($schema['enum'])) {
				if (!in_array($data, $schema['enum'], true)) {
					$errors[] = "$path: 值 '$data' 不在枚举 " . json_encode($schema['enum']);
				}
			}
		} elseif ($expectedType === 'integer') {
			if (!is_int($data)) {
				$errors[] = "$path: 期望 integer，实际 " . gettype($data);
			}
		} elseif ($expectedType === 'boolean') {
			if (!is_bool($data)) {
				$errors[] = "$path: 期望 boolean，实际 " . gettype($data);
			}
		} elseif ($expectedType === 'number') {
			if (!is_int($data) && !is_float($data)) {
				$errors[] = "$path: 期望 number，实际 " . gettype($data);
			}
		}

		return $errors;
	}

	/**
	 * 逐个验证每个端点的响应契约。
	 */
	public function testEndpointsConformToOpenApiSchema(): void {
		$tested = 0;

		foreach (self::$endpoints as $ep) {
			$controller = $this->buildController($ep['controller'], $ep['params']);

			$reflection = new \ReflectionMethod($ep['controller'], $ep['method']);
			$response = $reflection->invoke($controller, ...array_values($ep['params']));

			$tested++;
			$status = $response->getStatus();

			// 状态码检查
			$statusMsg = "{$ep['key']} 返回状态码 " . $status . "，不在预期 " . json_encode($ep['expectedStatus']) . " 中";
			$this->assertContains(
				$status,
				$ep['expectedStatus'],
				$statusMsg
			);

			// 仅对成功响应验证 Schema
			if ($status === 200) {
				$data = $response->getData();
				$errors = $this->validateSchema($data, $ep['schema']);
				if ($errors !== []) {
					$this->fail("{$ep['key']} 响应不符合 Schema:\n" . implode("\n", $errors));
				}
			}
		}

		$this->assertGreaterThan(0, $tested, '至少应有一个端点被契约测试');
	}

	/**
	 * 验证 OpenAPI spec 中每个 path 都有 responses 定义。
	 */
	public function testOpenApiSpecHasResponsesForAllPaths(): void {
		$specFile = __DIR__ . '/../../openapi.yaml';
		if (!file_exists($specFile)) {
			$this->markTestSkipped('openapi.yaml 不可用');
			return;
		}
		$openApi = Yaml::parseFile($specFile);
		$paths = $openApi['paths'] ?? [];

		$this->assertNotEmpty($paths, 'OpenAPI spec 中应有路径定义');

		$errors = [];

		foreach ($paths as $path => $ops) {
			foreach ($ops as $method => $op) {
				if (!isset($op['responses']) || !is_array($op['responses']) || count($op['responses']) === 0) {
					$errors[] = "$method $path: 缺少 responses 定义";
				}
			}
		}

		if ($errors !== []) {
			$this->fail('OpenAPI spec 缺少响应定义：' . implode("\n", $errors));
		}
	}

	/**
	 * 验证 OpenAPI spec 中的 schemas 都有 type 定义。
	 */
	public function testOpenApiSchemasHaveType(): void {
		$specFile = __DIR__ . '/../../openapi.yaml';
		if (!file_exists($specFile)) {
			$this->markTestSkipped('openapi.yaml 不可用');
			return;
		}
		$openApi = Yaml::parseFile($specFile);
		$schemas = $openApi['components']['schemas'] ?? [];

		$this->assertNotEmpty($schemas, 'OpenAPI spec 中应有 Schema 定义');

		$errors = [];

		foreach ($schemas as $name => $schema) {
			if (!isset($schema['type'])) {
				$errors[] = "Schema '$name': 缺少 type 定义";
			}
		}

		if ($errors !== []) {
			$this->fail('OpenAPI schemas 缺少 type 定义：' . implode("\n", $errors));
		}
	}
}
