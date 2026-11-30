<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\Org;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\Settings;

/**
 * 角色识别的单元测试。
 *
 * 这块最容易改坏：历史上出过「认出岗位但部门为空」的 bug，
 * 所以组合组、部门优先级、跨部门岗位都要测到。
 */
final class RoleTest extends BaseTestCase {

	public function testPlainRoleGroupIsRecognized(): void {
		$this->useConfig();
		$ctx = Role::context(['客户经理']);
		$this->assertSame('am', $ctx['id']);
		$this->assertSame('客户经理', $ctx['name']);
	}

	public function testCombinedGroupCarriesDepartment(): void {
		$this->useConfig();
		$ctx = Role::context(['业务主管-湖北一部']);
		$this->assertSame('supervisor', $ctx['id']);
		$this->assertSame('hb1', $ctx['dept3'], '组合组的部门要能带出来');
		$this->assertSame('hb', $ctx['dept2']);
	}

	public function testCombinedGroupDepartmentWinsOverPlainGroup(): void {
		// 同时在「客户经理」和「业务主管-江西一部」里，岗位取 rank 高的
		$this->useConfig();
		$ctx = Role::context(['客户经理', '业务主管-江西一部']);
		$this->assertSame('supervisor', $ctx['id']);
		$this->assertSame('jx1', $ctx['dept3'], '组合组自带的部门应优先于部门组');
	}

	public function testDepartmentGroupUsedWhenRoleHasNoHint(): void {
		$this->useConfig();
		$ctx = Role::context(['客户经理', '湖北二部']);
		$this->assertSame('am', $ctx['id']);
		$this->assertSame('hb2', $ctx['dept3']);
	}

	public function testCrossDepartmentRoleClearsDepartment(): void {
		$this->useConfig();
		$ctx = Role::context(['总经理', '湖北一部']);
		$this->assertSame('gm', $ctx['id']);
		$this->assertSame('', $ctx['dept3'], '跨部门岗位不应带部门');
		$this->assertSame('', $ctx['dept2']);
	}

	public function testDirectorResolvesToProvince(): void {
		$this->useConfig();
		$ctx = Role::context(['区域总监-湖北业务部']);
		$this->assertSame('director', $ctx['id']);
		$this->assertSame('', $ctx['dept3'], '总监只到省，不落到三级部门');
		$this->assertSame('hb', $ctx['dept2']);
	}

	public function testStaffOnlyFallsBackToCustomerManager(): void {
		$this->useConfig();
		$ctx = Role::context(['staff']);
		$this->assertSame('am', $ctx['id']);
	}

	public function testManagerGroupDoesNotGrantGeneralManager(): void {
		// managers 是通用组名，不能再当成总经理的兜底
		$this->useConfig();
		$ctx = Role::context(['managers', 'staff']);
		$this->assertNotSame('gm', $ctx['id'], 'managers 组不应再提权成总经理');
	}

	public function testAdminIsSystemAdministrator(): void {
		$this->useConfig();
		$ctx = Role::context([], true);
		$this->assertSame(Role::SYSADMIN, $ctx['id']);
		$this->assertTrue($ctx['can']['configure']);
		$this->assertFalse($ctx['can']['create'], '系统管理员不参与业务');
		$this->assertFalse($ctx['can']['delete']);
	}

	public function testContextAlwaysHasDeptLabel(): void {
		$this->useConfig();
		foreach ([['客户经理'], ['总经理'], [], ['业务主管-湖北一部']] as $groups) {
			$ctx = Role::context($groups);
			$this->assertArrayHasKey('deptLabel', $ctx, '每个角色都要有 deptLabel');
		}
	}

	public function testExcludedGroupIsDetected(): void {
		$this->useConfig();
		$this->assertTrue(Role::isExcluded(['信审经理']));
		$this->assertFalse(Role::isExcluded(['客户经理']));
	}

	public function testRoleAliasWithSpacesAndFullWidthDash(): void {
		$this->useConfig();
		$ctx = Role::context(['业务主管 － 湖北一部']);
		$this->assertSame('supervisor', $ctx['id']);
		$this->assertSame('hb1', $ctx['dept3']);
	}
}
