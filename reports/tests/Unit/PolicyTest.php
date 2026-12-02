<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\Policy;
use OCA\MsflReport\Service\Role;

/**
 * 权限判定的单元测试。
 *
 * Policy 是全应用唯一的权限出口，这里把它钉死。
 * 1.32 起可兼岗：每个判定是「任一岗位允许即允许」（下面的兼岗用例）；
 * 没有 roles 字段的旧式上下文按单岗处理（上面的单岗用例原样保留）。
 */
final class PolicyTest extends BaseTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->useConfig();
	}

	private function me(array $over = []): array {
		return $over + [
			'id' => 'am',
			'name' => '客户经理',
			'scope' => 'self',
			'dept3' => 'hb1',
			'dept2' => 'hb',
			'uid' => 'u1',
			'can' => ['team' => false, 'create' => true, 'edit' => 'own', 'delete' => true, 'configure' => false, 'manage' => false],
		];
	}

	private function project(array $over = []): array {
		return $over + [
			'id' => 1,
			'name' => '测试项目',
			'ownerId' => 'u1',
			'deptId' => 'hb1',
			'amount' => 100,
		];
	}

	public function testSelfSeesOwnProject(): void {
		$me = $this->me();
		$this->assertTrue(Policy::canViewProject($me, $this->project()));
	}

	public function testSelfCannotSeeOthersProject(): void {
		$me = $this->me();
		$this->assertFalse(Policy::canViewProject($me, $this->project(['ownerId' => 'u2'])));
	}

	public function testRootSeesEverything(): void {
		$me = $this->me([
			'id' => 'gm', 'scope' => 'root', 'dept3' => '', 'dept2' => '',
			'can' => ['team' => true, 'create' => true, 'edit' => 'all', 'delete' => true, 'configure' => true, 'manage' => true],
		]);
		$this->assertTrue(Policy::canViewProject($me, $this->project(['ownerId' => 'u2', 'deptId' => 'jx2'])));
	}

	public function testDept3SeesOwnDeptOnly(): void {
		$me = $this->me([
			'id' => 'supervisor', 'scope' => 'dept3',
			'can' => ['team' => true, 'create' => true, 'edit' => 'dept3', 'delete' => true, 'configure' => false, 'manage' => false],
		]);
		$this->assertTrue(Policy::canViewProject($me, $this->project(['deptId' => 'hb1'])));
		$this->assertFalse(Policy::canViewProject($me, $this->project(['deptId' => 'hb2'])));
	}

	public function testDept2SeesWholeProvince(): void {
		$me = $this->me([
			'id' => 'director', 'scope' => 'dept2', 'dept3' => '',
			'can' => ['team' => true, 'create' => true, 'edit' => 'dept2', 'delete' => true, 'configure' => false, 'manage' => false],
		]);
		$this->assertTrue(Policy::canViewProject($me, $this->project(['deptId' => 'hb1'])));
		$this->assertTrue(Policy::canViewProject($me, $this->project(['deptId' => 'hb3'])));
		$this->assertFalse(Policy::canViewProject($me, $this->project(['deptId' => 'jx1'])));
	}

	public function testEditOwnForCustomerManager(): void {
		$me = $this->me();
		$this->assertTrue(Policy::canEditProject($me, $this->project()));
		$this->assertFalse(Policy::canEditProject($me, $this->project(['ownerId' => 'u2'])));
	}

	public function testDeleteRequiresBothFlags(): void {
		$me = $this->me();
		$this->assertTrue(Policy::canDeleteProject($me, $this->project()));

		$noDelete = $this->me([
			'can' => ['team' => false, 'create' => true, 'edit' => 'own', 'delete' => false, 'configure' => false, 'manage' => false],
		]);
		$this->assertFalse(Policy::canDeleteProject($noDelete, $this->project()));
	}

	public function testInScopeIsGeographyOnly(): void {
		// 客户经理 scope=self，inScope 不该放行任何部门
		$me = $this->me();
		$this->assertFalse(Policy::inScope($me, 'hb1'));

		$root = $this->me([
			'id' => 'gm', 'scope' => 'root', 'dept3' => '', 'dept2' => '',
			'can' => ['team' => true, 'create' => true, 'edit' => 'all', 'delete' => true, 'configure' => true, 'manage' => true],
		]);
		$this->assertTrue(Policy::inScope($root, 'jx2'));
	}

	public function testInScopeRejectsEmptyDept(): void {
		$root = $this->me([
			'id' => 'gm', 'scope' => 'root',
			'can' => ['team' => true, 'create' => true, 'edit' => 'all', 'delete' => true, 'configure' => true, 'manage' => true],
		]);
		$this->assertFalse(Policy::inScope($root, ''));
	}

	public function testCanSaveProjectForCustomerManager(): void {
		$me = $this->me();
		$this->assertTrue(Policy::canSaveProject($me, 'hb1'));
		$this->assertFalse(Policy::canSaveProject($me, 'jx1'));
	}

	public function testCanSaveProjectForDirector(): void {
		$me = $this->me([
			'id' => 'director', 'scope' => 'dept2', 'dept3' => '',
			'can' => ['team' => true, 'create' => true, 'edit' => 'dept2', 'delete' => true, 'configure' => false, 'manage' => false],
		]);
		$this->assertTrue(Policy::canSaveProject($me, 'hb1'));
		$this->assertFalse(Policy::canSaveProject($me, 'jx1'));
		$this->assertFalse(Policy::canSaveProject($me, ''), '总监必须选部门');
	}

	public function testCanSeeMember(): void {
		$me = $this->me();
		$this->assertTrue(Policy::canSeeMember($me, ['uid' => 'u1', 'dept3' => 'hb1', 'dept2' => 'hb']));
		$this->assertFalse(Policy::canSeeMember($me, ['uid' => 'u2', 'dept3' => 'hb1', 'dept2' => 'hb']));
	}

	public function testManageOnlyForPrivilegedRoles(): void {
		$this->assertFalse(Policy::canManageReports($this->me()));
		$this->assertTrue(Policy::canManageReports($this->me([
			'id' => 'gm', 'scope' => 'root',
			'can' => ['team' => true, 'create' => true, 'edit' => 'all', 'delete' => true, 'configure' => true, 'manage' => true],
		])));
	}

	public function testCanBeAssignedNeedsContext(): void {
		$this->assertFalse(Policy::canBeAssigned(null, $this->project()));
		$this->assertFalse(Policy::canBeAssigned($this->me(['uid' => '']), $this->project()));
	}

	public function testSysadminCannotBeAssigned(): void {
		$admin = $this->me([
			'id' => 'sysadmin', 'scope' => 'root', 'uid' => 'admin',
			'can' => ['team' => true, 'create' => false, 'edit' => 'none', 'delete' => false, 'configure' => true, 'manage' => true],
		]);
		$this->assertFalse(Policy::canBeAssigned($admin, $this->project()));
	}

	public function testCanBeAssignedFollowsProjectVisibility(): void {
		// 客户经理：只能被指派到自己的项目
		$this->assertTrue(Policy::canBeAssigned($this->me(), $this->project()));
		$this->assertFalse(Policy::canBeAssigned($this->me(), $this->project(['ownerId' => 'u2'])));
		// 渠道经理：全辖可见，可被指派到别人的项目（但改不了，只能 moveTask）
		$channel = $this->me(['id' => 'channel', 'scope' => 'root', 'dept3' => '', 'dept2' => '']);
		$this->assertTrue(Policy::canBeAssigned($channel, $this->project(['ownerId' => 'u2', 'deptId' => 'jx1'])));
		$this->assertFalse(Policy::canEditProject($channel, $this->project(['ownerId' => 'u2'])));
		// 业务主管：本部门可见
		$sup = $this->me(['id' => 'supervisor', 'scope' => 'dept3', 'uid' => 'u3']);
		$this->assertTrue(Policy::canBeAssigned($sup, $this->project(['ownerId' => 'u2', 'deptId' => 'hb1'])));
		$this->assertFalse(Policy::canBeAssigned($sup, $this->project(['ownerId' => 'u2', 'deptId' => 'hb2'])));
	}

	// ---------------------------------------------------------------- 兼岗（岗位表，1.32）

	/** 用 Role::context 从岗位记录造上下文，和线上同一条路径 */
	private function ctx(string $uid, array $rows): array {
		$me = Role::context(['staff'], false, array_map(
			static fn (array $r): array => ['roleId' => $r[0], 'dept' => $r[1] ?? ''],
			$rows
		));
		$me['uid'] = $uid;
		return $me;
	}

	public function testDualSupervisorAAndCustomerManagerB(): void {
		// 业务主管·湖北一部 + 客户经理·湖北二部
		$me = $this->ctx('u5', [['supervisor', 'hb1'], ['am', 'hb2']]);
		$this->assertTrue(Policy::canViewProject($me, $this->project(['ownerId' => 'x', 'deptId' => 'hb1'])), '主管岗看本部门');
		$this->assertFalse(Policy::canViewProject($me, $this->project(['ownerId' => 'x', 'deptId' => 'hb2'])), '客户经理岗只看本人');
		$this->assertTrue(Policy::canViewProject($me, $this->project(['ownerId' => 'u5', 'deptId' => 'hb2'])));
		$this->assertTrue(Policy::canEditProject($me, $this->project(['ownerId' => 'x', 'deptId' => 'hb1'])));
		$this->assertFalse(Policy::canEditProject($me, $this->project(['ownerId' => 'x', 'deptId' => 'hb2'])));
		$this->assertTrue(Policy::canDeleteProject($me, $this->project(['ownerId' => 'u5', 'deptId' => 'hb2'])));
		$this->assertTrue(Policy::canSaveProject($me, 'hb1'));
		$this->assertTrue(Policy::canSaveProject($me, 'hb2'), '客户经理岗可放到本人的三级部门');
		$this->assertFalse(Policy::canSaveProject($me, 'hb3'));
		$this->assertTrue(Policy::canSeeMember($me, ['uid' => 'x', 'dept3' => 'hb1', 'dept2' => 'hb']));
		$this->assertFalse(Policy::canSeeMember($me, ['uid' => 'x', 'dept3' => 'hb2', 'dept2' => 'hb']));
		$this->assertTrue(Policy::canViewTeam($me));
		$this->assertTrue(Policy::inScope($me, 'hb1'));
		$this->assertFalse(Policy::inScope($me, 'hb2'));
		$this->assertTrue(Policy::hasSelfRole($me));
		$this->assertSame('hb2', Policy::selfDept($me));
	}

	public function testDualDirectorAndChannel(): void {
		// 区域总监·湖北 + 渠道经理（全辖可见、只改自己的、不能删）
		$me = $this->ctx('u6', [['director', 'hb'], ['channel']]);
		$this->assertTrue(Policy::canViewProject($me, $this->project(['ownerId' => 'x', 'deptId' => 'jx1'])), '渠道岗全辖可见');
		$this->assertFalse(Policy::canEditProject($me, $this->project(['ownerId' => 'x', 'deptId' => 'jx1'])), '省外别人的项目改不了');
		$this->assertTrue(Policy::canEditProject($me, $this->project(['ownerId' => 'x', 'deptId' => 'hb3'])), '总监岗改本省');
		$this->assertTrue(Policy::canEditProject($me, $this->project(['ownerId' => 'u6', 'deptId' => 'jx1'])), '渠道岗改自己的');
		$this->assertTrue(Policy::canDeleteProject($me, $this->project(['ownerId' => 'x', 'deptId' => 'hb3'])));
		$this->assertFalse(Policy::canDeleteProject($me, $this->project(['ownerId' => 'u6', 'deptId' => 'jx1'])),
			'删除位来自总监岗、编辑权来自渠道岗：同一岗位不同时满足 → 不能删');
		$this->assertTrue(Policy::canSaveProject($me, 'jx1'));
		$this->assertTrue(Policy::canSeeMember($me, ['uid' => 'x', 'dept3' => 'jx1', 'dept2' => 'jx']));
		$this->assertFalse(Policy::canManageReports($me));
		$this->assertFalse(Policy::canConfigure($me));
		$this->assertTrue(Policy::seesAll($me));
	}

	public function testSeeMemberCountsAllDeptsOfDualRoleMember(): void {
		// 主管·湖北二部 能看到「主管·湖北一部 + 客户经理·湖北二部」的这个人
		$sup2 = $this->ctx('u7', [['supervisor', 'hb2']]);
		$m = ['uid' => 'u5', 'dept3' => 'hb1', 'dept2' => 'hb', 'depts' => [['hb1', 'hb'], ['hb2', 'hb']]];
		$this->assertTrue(Policy::canSeeMember($sup2, $m));
		$this->assertFalse(Policy::canSeeMember($sup2, ['depts' => [['hb1', 'hb']]] + $m));
	}

	public function testCanBeAssignedWithAnyRole(): void {
		// 被指派人兼岗：任一岗位看得到项目即可指派
		$a = $this->ctx('u5', [['supervisor', 'hb1'], ['am', 'hb2']]);
		$this->assertTrue(Policy::canBeAssigned($a, $this->project(['ownerId' => 'x', 'deptId' => 'hb1'])));
		$this->assertFalse(Policy::canBeAssigned($a, $this->project(['ownerId' => 'x', 'deptId' => 'hb2'])));
		$this->assertTrue(Policy::canBeAssigned($a, $this->project(['ownerId' => 'u5', 'deptId' => 'hb2'])));
	}

	public function testOnlySysadminCanEditRoles(): void {
		$admin = Role::context([], true);
		$gm = $this->ctx('g', [['gm']]);
		$this->assertTrue(Policy::canEditRoles($admin));
		$this->assertFalse(Policy::canEditRoles($gm), '总经理能配置组织，但不能改岗位');
		$this->assertTrue(Policy::canConfigure($gm));
		$this->assertFalse(Policy::canEditRoles($this->ctx('s', [['supervisor', 'hb1']])));
	}
}
