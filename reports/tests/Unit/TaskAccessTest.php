<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Controller\TaskApiController;
use OCA\MsflReport\Db\AuditMapper;
use OCA\MsflReport\Db\Project;
use OCA\MsflReport\Db\ProjectMapper;
use OCA\MsflReport\Db\StageLogMapper;
use OCA\MsflReport\Db\Task;
use OCA\MsflReport\Db\TaskMapper;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * 任务接口的越权修复（TaskApiController）。
 *
 * 规则：
 *   - 没有项目编辑权的被指派人：saveTask 403，moveTask 200（只能改状态）
 *   - saveTask 的 assigneeId 非空时，必须在成员池、不在信审排除组、不是系统管理员，
 *     且 Policy::canViewProject 对此人成立，否则 400 bad-assignee
 *
 * 控制器的依赖全部用内存替身：不连数据库、不碰任何真实账号与群组。
 */
final class TaskAccessTest extends BaseTestCase {

	/**
	 * uid => 群组与是否管理员。1.32 起岗位在岗位表（$roles），组只表达成员池 / 部门 / 信审排除；
	 * 组里故意留着旧岗位组名（总经理 / 业务主管-湖北一部），验证它们不再授予岗位。
	 *
	 * @var array<string, array{groups: string[], admin: bool}>
	 */
	private array $users = [
		'gm' => ['groups' => ['staff', '总经理'], 'admin' => false],
		'chn' => ['groups' => ['staff', '渠道经理'], 'admin' => false],
		'am1' => ['groups' => ['staff', '客户经理', '湖北一部'], 'admin' => false],
		'am2' => ['groups' => ['staff', '湖北一部'], 'admin' => false],
		'sup1' => ['groups' => ['staff', '业务主管-湖北一部'], 'admin' => false],
		'dual' => ['groups' => ['staff', '湖北二部'], 'admin' => false],
		'dualdc' => ['groups' => ['staff', '江西业务部'], 'admin' => false],
		'oldgm' => ['groups' => ['staff', '总经理'], 'admin' => false],
		'credit' => ['groups' => ['staff', '信审经理'], 'admin' => false],
		'root' => ['groups' => ['staff', 'admin'], 'admin' => true],
		'outsider' => ['groups' => ['其他'], 'admin' => false],
	];

	/** 岗位表：[uid, roleId, dept]。am2 / oldgm 没有记录（成员池默认客户经理） */
	private const ROLES = [
		['gm', 'gm', ''],
		['chn', 'channel', ''],
		['am1', 'am', 'hb1'],
		['sup1', 'supervisor', 'hb1'],
		['dual', 'supervisor', 'hb2'],      // 兼岗：主管·湖北二部 + 客户经理·湖北一部
		['dual', 'am', 'hb1'],
		['dualdc', 'director', 'jx'],       // 兼岗：总监·江西 + 渠道经理
		['dualdc', 'channel', ''],
	];

	/** @var array<int, Project> */
	private array $projects = [];

	/** @var array<int, Task> */
	private array $tasks = [];

	/** 审计记录：每条为 [entity, entityId, action, actorId, actorName, detail] */
	private array $audits = [];

	private string $current = '';

	protected function setUp(): void {
		parent::setUp();
		$this->useConfig();
		// 1：总经理的项目（湖北一部）；2：am1 自己的项目（湖北一部）
		$this->projects[1] = $this->project(1, 'gm', 'hb1');
		$this->projects[2] = $this->project(2, 'am1', 'hb1');
		$this->tasks[10] = $this->task(10, 1, 'am1');   // 别人项目里的任务，指派给了 am1（历史数据）
		$this->tasks[11] = $this->task(11, 1, 'chn');   // 别人项目里的任务，指派给了渠道经理（全辖可见、只能改自己的）
		$this->tasks[12] = $this->task(12, 2, null);
		$this->tasks[13] = $this->task(13, 99, 'am1');  // 项目已删除（findById 查不到）
	}

	// ---------------------------------------------------------------- 被指派人没有编辑权

	public function testAssigneeWithoutEditRightCannotSaveTask(): void {
		$this->as('am1');
		$r = $this->controller()->saveTask(10, 0, '改标题', '', 'am1');
		$this->assertForbidden($r);
		$this->assertSame('标题10', $this->tasks[10]->getTitle(), '403 时不应改动任务');
	}

	public function testAssigneeWithoutEditRightCannotReassign(): void {
		$this->as('chn');
		$this->assertForbidden($this->controller()->saveTask(11, 0, '标题11', '', 'gm'));
		$this->assertSame('chn', $this->tasks[11]->getAssigneeId());
	}

	public function testAssigneeWithoutEditRightCanMoveTask(): void {
		$this->as('am1');
		$r = $this->controller()->moveTask(10, 'done');
		$this->assertSame(200, $r->getStatus());
		$this->assertSame('done', $this->tasks[10]->getStatus());

		$this->as('chn');
		$this->assertSame(200, $this->controller()->moveTask(11, 'doing')->getStatus());
	}

	public function testNonAssigneeWithoutEditRightCannotMoveTask(): void {
		$this->as('am2');
		$this->assertForbidden($this->controller()->moveTask(10, 'done'));
		$this->assertSame('todo', $this->tasks[10]->getStatus());
	}

	public function testMoveTaskOfDeletedProjectIs404(): void {
		$this->as('am1');
		$r = $this->controller()->moveTask(13, 'done');
		$this->assertSame(404, $r->getStatus());
		$this->assertSame(['error' => 'project-not-found'], $r->getData());
	}

	public function testMoveTaskWritesAuditLog(): void {
		$this->as('am1');
		$r = $this->controller()->moveTask(10, 'done');
		$this->assertSame(200, $r->getStatus());

		$this->assertNotEmpty($this->audits, 'moveTask 应写一条审计');
		$found = false;
		foreach ($this->audits as $a) {
			[$entity, $entityId, $action, $actorId, $actorName, $detail] = $a;
			if ($entity === 'task' && $entityId === 10 && $action === 'update' && $actorId === 'am1') {
				$found = true;
				$this->assertStringContainsString('todo → done', (string)$detail);
			}
		}
		$this->assertTrue($found, '审计里应包含 task 10 状态 todo → done 的记录，实际：' . json_encode($this->audits));
	}

	public function testEditorCanStillSaveTask(): void {
		$this->as('gm');
		$r = $this->controller()->saveTask(10, 0, '新标题', '', '');
		$this->assertSame(200, $r->getStatus());
		$this->assertSame('新标题', $this->tasks[10]->getTitle());
		$this->assertNull($this->tasks[10]->getAssigneeId());
	}

	// ---------------------------------------------------------------- 指派人校验

	public function testAssignToRootRoleWhoCanSeeProject(): void {
		$this->as('gm');
		$r = $this->controller()->saveTask(0, 1, '新任务', '', 'chn');
		$this->assertSame(200, $r->getStatus());
		$this->assertSame('chn', $r->getData()['task']['assigneeId']);
	}

	public function testAssignToOwnerOfProject(): void {
		$this->as('gm');
		$this->assertSame(200, $this->controller()->saveTask(12, 0, '标题12', '', 'am1')->getStatus());
		$this->assertSame('am1', $this->tasks[12]->getAssigneeId());
	}

	public function testCustomerManagerWhoCannotSeeProjectIsBadAssignee(): void {
		$this->as('gm');
		// am2 只看自己的项目，看不到总经理的项目 1
		$this->assertBadAssignee($this->controller()->saveTask(0, 1, '新任务', '', 'am2'));
		// am1 也看不到项目 1（不是 owner）
		$this->assertBadAssignee($this->controller()->saveTask(0, 1, '新任务', '', 'am1'));
	}

	public function testSupervisorAssignsWithinVisibility(): void {
		$this->as('sup1');
		$this->assertSame(200, $this->controller()->saveTask(0, 2, '新任务', '', 'am1')->getStatus());
		$this->assertBadAssignee($this->controller()->saveTask(0, 2, '新任务', '', 'am2'));
	}

	public function testCreditGroupMemberIsBadAssignee(): void {
		$this->as('gm');
		$this->assertBadAssignee($this->controller()->saveTask(0, 1, '新任务', '', 'credit'));
	}

	public function testSysadminIsBadAssignee(): void {
		$this->as('gm');
		$this->assertBadAssignee($this->controller()->saveTask(0, 1, '新任务', '', 'root'));
	}

	public function testNonStaffAndUnknownUserAreBadAssignee(): void {
		$this->as('gm');
		$this->assertBadAssignee($this->controller()->saveTask(0, 1, '新任务', '', 'outsider'));
		$this->assertBadAssignee($this->controller()->saveTask(0, 1, '新任务', '', 'nobody'));
	}

	public function testBadAssigneeDoesNotChangeTask(): void {
		$this->as('gm');
		$this->assertBadAssignee($this->controller()->saveTask(11, 0, '改了', '', 'credit'));
		$this->assertSame('标题11', $this->tasks[11]->getTitle());
		$this->assertSame('chn', $this->tasks[11]->getAssigneeId());
	}

	public function testEmptyAssigneeIsAllowed(): void {
		$this->as('gm');
		$r = $this->controller()->saveTask(0, 1, '新任务', '', '  ');
		$this->assertSame(200, $r->getStatus());
		$this->assertNull($r->getData()['task']['assigneeId']);
	}

	// ---------------------------------------------------------------- 兼岗 / 岗位表

	public function testOldRoleGroupNoLongerGrantsEdit(): void {
		// oldgm 只在旧「总经理」组里、岗位表没有记录 → 客户经理，改不了别人的项目
		$this->as('oldgm');
		$this->assertForbidden($this->controller()->saveTask(10, 0, '改标题', '', ''));
	}

	public function testDualRoleSupervisorCanEditWithinSupervisedDept(): void {
		// dual：主管·湖北二部 + 客户经理·湖北一部 → 湖北一部 am1 的项目既不是本人也不归他主管，改不了
		$this->as('dual');
		$this->assertForbidden($this->controller()->saveTask(12, 0, '标题12', '', ''));
		// 但能被指派到自己主办的项目；看不到 am1 的项目 → bad-assignee
		$this->as('gm');
		$this->assertBadAssignee($this->controller()->saveTask(0, 2, '新任务', '', 'dual'));
		$this->projects[3] = $this->project(3, 'dual', 'hb1');
		$this->assertSame(200, $this->controller()->saveTask(0, 3, '新任务', '', 'dual')->getStatus());
		$this->projects[4] = $this->project(4, 'gm', 'hb2');
		$this->assertSame(200, $this->controller()->saveTask(0, 4, '新任务', '', 'dual')->getStatus(), '主管岗看得到湖北二部');
	}

	public function testDualRoleDirectorAndChannel(): void {
		// dualdc：总监·江西 + 渠道经理 → 渠道岗全辖可见：可被指派到总经理湖北一部的项目，但改不了它
		$this->as('gm');
		$this->assertSame(200, $this->controller()->saveTask(0, 1, '新任务', '', 'dualdc')->getStatus());
		$this->as('dualdc');
		$this->assertForbidden($this->controller()->saveTask(10, 0, '改标题', '', ''));
		$this->projects[5] = $this->project(5, 'gm', 'jx1');
		$this->tasks[50] = $this->task(50, 5, null);
		$this->assertSame(200, $this->controller()->saveTask(50, 0, '总监岗改本省', '', '')->getStatus());
	}

	// ---------------------------------------------------------------- 工具

	private function assertForbidden(JSONResponse $r): void {
		$this->assertSame(403, $r->getStatus());
		$this->assertSame(['error' => 'forbidden'], $r->getData());
	}

	private function assertBadAssignee(JSONResponse $r): void {
		$this->assertSame(400, $r->getStatus());
		$data = $r->getData();
		$this->assertSame('bad-assignee', $data['error'] ?? null);
		$this->assertIsString($data['message'] ?? null);
	}

	private function as(string $uid): void {
		$this->current = $uid;
	}

	private function project(int $id, string $owner, string $dept): Project {
		$p = new Project();
		$p->setId($id);
		$p->setName('项目' . $id);
		$p->setOwnerId($owner);
		$p->setDeptId($dept);
		$p->setDeletedAt(0);
		return $p;
	}

	private function task(int $id, int $projectId, ?string $assignee): Task {
		$t = new Task();
		$t->setId($id);
		$t->setProjectId($projectId);
		$t->setTitle('标题' . $id);
		$t->setDescription('');
		$t->setAssigneeId($assignee);
		$t->setStatus('todo');
		$t->setPriority(0);
		$t->setUpdatedAt(0);
		return $t;
	}

	private function user(string $uid): IUser {
		$u = $this->createStub(IUser::class);
		$u->method('getUID')->willReturn($uid);
		$u->method('getDisplayName')->willReturn($uid);
		return $u;
	}

	private function controller(): TaskApiController {
		$users = &$this->users;
		$projects = &$this->projects;
		$tasks = &$this->tasks;
		$current = $this->current;

		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($current !== '' ? $this->user($current) : null);

		$um = $this->createStub(IUserManager::class);
		$um->method('get')->willReturnCallback(
			function ($uid) use (&$users): ?IUser {
				return isset($users[(string)$uid]) ? $this->user((string)$uid) : null;
			}
		);

		$gm = $this->createStub(IGroupManager::class);
		$gm->method('getUserGroupIds')->willReturnCallback(
			static function (IUser $u) use (&$users): array {
				return $users[$u->getUID()]['groups'] ?? [];
			}
		);
		$gm->method('isAdmin')->willReturnCallback(
			static function ($uid) use (&$users): bool {
				return (bool)($users[(string)$uid]['admin'] ?? false);
			}
		);

		$pm = $this->createStub(ProjectMapper::class);
		$pm->method('findById')->willReturnCallback(
			static function ($id) use (&$projects): ?Project {
				return $projects[(int)$id] ?? null;
			}
		);

		$tm = $this->createStub(TaskMapper::class);
		$tm->method('findById')->willReturnCallback(
			static function ($id) use (&$tasks): ?Task {
				return $tasks[(int)$id] ?? null;
			}
		);
		$tm->method('update')->willReturnCallback(static fn (Task $t): Task => $t);
		$tm->method('insert')->willReturnCallback(
			static function (Task $t) use (&$tasks): Task {
				$id = max(array_keys($tasks)) + 1;
				$t->setId($id);
				$tasks[$id] = $t;
				return $t;
			}
		);

		$audits = &$this->audits;
		$am = $this->createStub(AuditMapper::class);
		$am->method('log')->willReturnCallback(
			static function (...$args) use (&$audits): void {
				$audits[] = $args;
			}
		);

		return new TaskApiController(
			'reports',
			$this->createStub(IRequest::class),
			$session,
			$gm,
			$um,
			$pm,
			$tm,
			$am,
			$this->createStub(StageLogMapper::class),
			$this->memoryRoleStore(self::ROLES),
		);
	}
}
