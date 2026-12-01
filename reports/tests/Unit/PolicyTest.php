<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\Policy;

/**
 * 权限判定的单元测试。
 *
 * Policy 是全应用唯一的权限出口，这里把它钉死。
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
}
