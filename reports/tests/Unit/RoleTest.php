<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\LegacyRoleGroups;
use OCA\MsflReport\Service\Role;

/**
 * 角色上下文（1.32：岗位来自岗位表，可兼岗）的单元测试。
 *
 * Role::context($groups, $isAdmin, $rows)：$rows 是 RoleStore::forUser() 的岗位记录。
 * 部门组只决定「无岗位记录的成员池成员（客户经理）」落在哪个部门。
 */
final class RoleTest extends BaseTestCase {

	private static function row(string $roleId, string $dept = '', int $id = 0): array {
		return ['id' => $id, 'roleId' => $roleId, 'dept' => $dept];
	}

	public function testSingleRoleFromTable(): void {
		$this->useConfig();
		$ctx = Role::context(['staff'], false, [self::row('supervisor', 'hb1', 7)]);
		$this->assertSame('supervisor', $ctx['id']);
		$this->assertSame('hb1', $ctx['dept3']);
		$this->assertSame('hb', $ctx['dept2']);
		$this->assertCount(1, $ctx['roles']);
		$this->assertSame(7, $ctx['roles'][0]['rowId']);
	}

	public function testRoleGroupsNoLongerGrantRoles(): void {
		// 1.32 运行时不再从组名解析岗位：只在「业务主管-湖北一部」组里、没有岗位记录 → 成员池默认客户经理
		$this->useConfig();
		$ctx = Role::context(['staff', '业务主管-湖北一部', '总经理']);
		$this->assertSame('am', $ctx['id']);
		$this->assertTrue($ctx['can']['create']);
		$this->assertFalse($ctx['can']['configure'], '总经理组不再提权');
		$this->assertSame('', $ctx['dept3']);
	}

	public function testStaffWithoutRowsIsCustomerManagerInDeptGroup(): void {
		$this->useConfig();
		$ctx = Role::context(['staff', '湖北二部']);
		$this->assertSame('am', $ctx['id']);
		$this->assertSame('hb2', $ctx['dept3']);
		$this->assertSame('hb', $ctx['dept2']);
		$this->assertTrue($ctx['roles'][0]['implicit'] ?? false);
	}

	public function testNonStaffWithoutRowsIsGuest(): void {
		$this->useConfig();
		$ctx = Role::context(['其他组']);
		$this->assertSame(Role::NONE, $ctx['id']);
		$this->assertSame([], $ctx['roles']);
		$this->assertSame('none', $ctx['can']['edit']);
	}

	public function testRowDeptWinsOverDeptGroup(): void {
		// 岗位记录自带范围：客户经理·河南二部，即使部门组是湖北二部
		$this->useConfig();
		$ctx = Role::context(['staff', '湖北二部'], false, [self::row('am', 'jx1')]);
		$this->assertSame('jx1', $ctx['dept3']);
		$this->assertSame('jx', $ctx['dept2']);
	}

	public function testCrossDepartmentRoleHasNoDept(): void {
		$this->useConfig();
		$ctx = Role::context(['staff', '湖北一部'], false, [self::row('gm')]);
		$this->assertSame('gm', $ctx['id']);
		$this->assertSame('', $ctx['dept3']);
		$this->assertSame('', $ctx['dept2']);
		$this->assertSame('root', $ctx['scope']);
	}

	public function testDirectorScopeIsProvince(): void {
		$this->useConfig();
		$ctx = Role::context(['staff'], false, [self::row('director', 'hb')]);
		$this->assertSame('director', $ctx['id']);
		$this->assertSame('', $ctx['dept3']);
		$this->assertSame('hb', $ctx['dept2']);
	}

	public function testDualRoleSupervisorAndCustomerManager(): void {
		// 兼岗：业务主管·湖北一部 + 客户经理·湖北二部 → 主岗是业务主管，can 取并集，roles 两条
		$this->useConfig();
		$ctx = Role::context(['staff'], false, [self::row('am', 'hb2', 2), self::row('supervisor', 'hb1', 1)]);
		$this->assertSame('supervisor', $ctx['id'], '主岗取 rank 最高');
		$this->assertSame('hb1', $ctx['dept3']);
		$this->assertCount(2, $ctx['roles']);
		$this->assertSame(['supervisor', 'am'], array_column($ctx['roles'], 'id'));
		$this->assertSame('hb2', $ctx['roles'][1]['dept3']);
		$this->assertTrue($ctx['can']['team'], '团队权来自主管岗');
		$this->assertSame('dept3', $ctx['can']['edit']);
		$this->assertStringContainsString('；', $ctx['label'], '多岗 label 列出各岗');
	}

	public function testDualRoleDirectorAndChannel(): void {
		// 兼岗：区域总监·湖北 + 渠道经理（全辖）→ 主岗渠道经理（rank 65 > 60），edit 取最大一档 dept2
		$this->useConfig();
		$ctx = Role::context(['staff'], false, [self::row('director', 'hb'), self::row('channel')]);
		$this->assertSame('channel', $ctx['id']);
		$this->assertSame('root', $ctx['scope']);
		$this->assertSame('dept2', $ctx['can']['edit'], 'own < dept2：并集取 dept2');
		$this->assertTrue($ctx['can']['delete'], '删除位来自总监岗');
		$this->assertFalse($ctx['can']['configure']);
	}

	public function testDuplicateAndUnknownRowsAreIgnored(): void {
		$this->useConfig();
		$ctx = Role::context(['staff'], false, [
			self::row('am', 'hb1'), self::row('am', 'hb1'), self::row('nope', ''), self::row('sysadmin', ''),
		]);
		$this->assertCount(1, $ctx['roles']);
		$this->assertSame('am', $ctx['id']);
	}

	public function testInvalidStoredDeptGivesEmptyScope(): void {
		// 部门被删后，老记录不应把人放到别的部门
		$this->useConfig();
		$ctx = Role::context(['staff', '湖北一部'], false, [self::row('supervisor', 'zz9')]);
		$this->assertSame('supervisor', $ctx['id']);
		$this->assertSame('', $ctx['dept3']);
	}

	public function testAdminIsSystemAdministrator(): void {
		$this->useConfig();
		$ctx = Role::context([], true, [self::row('gm')]);
		$this->assertSame(Role::SYSADMIN, $ctx['id'], '管理员不看岗位表');
		$this->assertTrue($ctx['can']['configure']);
		$this->assertFalse($ctx['can']['create'], '系统管理员不参与业务');
		$this->assertFalse($ctx['can']['delete']);
		$this->assertCount(1, $ctx['roles']);
	}

	public function testManagerGroupDoesNotGrantGeneralManager(): void {
		$this->useConfig();
		$ctx = Role::context(['managers', 'staff']);
		$this->assertNotSame('gm', $ctx['id'], 'managers 组不应提权成总经理');
	}

	public function testContextAlwaysHasCompatFields(): void {
		$this->useConfig();
		foreach ([[[], []], [['staff'], []], [['staff'], [self::row('gm')]], [['staff'], [self::row('supervisor', 'hb1'), self::row('am', 'hb2')]]] as [$groups, $rows]) {
			$ctx = Role::context($groups, false, $rows);
			foreach (['id', 'name', 'level', 'scope', 'duty', 'dept3', 'dept2', 'deptLabel', 'scopeLabel', 'label', 'can', 'roles'] as $k) {
				$this->assertArrayHasKey($k, $ctx, '兼容字段 ' . $k);
			}
		}
	}

	public function testScopeValidation(): void {
		$this->useConfig();
		$this->assertSame('', Role::scopeError('director', 'hb'));
		$this->assertNotSame('', Role::scopeError('director', 'hb1'), '总监范围必须是省');
		$this->assertNotSame('', Role::scopeError('director', ''));
		$this->assertSame('', Role::scopeError('supervisor', 'hb1'));
		$this->assertNotSame('', Role::scopeError('supervisor', 'hb'), '主管范围必须是三级部门');
		$this->assertNotSame('', Role::scopeError('am', ''));
		$this->assertSame('', Role::scopeError('gm', ''));
		$this->assertNotSame('', Role::scopeError('gm', 'hb1'), '全辖岗位范围留空');
		$this->assertNotSame('', Role::scopeError('sysadmin', ''), '系统管理员不能当岗位分配');
		$this->assertNotSame('', Role::scopeError('boss', ''));
	}

	public function testExcludedGroupIsDetected(): void {
		$this->useConfig();
		$this->assertTrue(Role::isExcluded(['信审经理']));
		$this->assertFalse(Role::isExcluded(['客户经理']));
	}

	public function testGroupPlanOnlyListsDeptGroups(): void {
		$this->useConfig();
		$names = array_column(Role::groupPlan(), 'group');
		$this->assertContains('湖北一部', $names);
		$this->assertContains('湖北业务部', $names);
		$this->assertNotContains('业务主管-湖北一部', $names, '1.32 不再建议建岗位组');
	}

	// ---------------------------------------------------------------- 旧岗位组解析（只给导入器 / 体检用）

	public function testLegacyImportEachRecognizedGroupBecomesARow(): void {
		$this->useConfig();
		$plan = LegacyRoleGroups::rowsFor(['staff', '业务主管-湖北二部', '业务主管-湖北三部', '湖北一部']);
		$this->assertSame([
			['roleId' => 'supervisor', 'dept' => 'hb2', 'group' => '业务主管-湖北二部'],
			['roleId' => 'supervisor', 'dept' => 'hb3', 'group' => '业务主管-湖北三部'],
		], $plan['rows'], '两个组合组 → 两条（兼岗），不再只取其一');
	}

	public function testLegacyImportUsesDeptGroupWhenNoHint(): void {
		$this->useConfig();
		$map = static fn (array $plan): array => array_map(static fn (array $r): array => [$r['roleId'], $r['dept']], $plan['rows']);
		$this->assertSame([['am', 'hb2']], $map(LegacyRoleGroups::rowsFor(['客户经理', '湖北二部'])));
		$this->assertSame([['director', 'jx']], $map(LegacyRoleGroups::rowsFor(['区域总监', '江西业务部'])));
	}

	public function testLegacyImportSkipsRowWithoutValidScope(): void {
		$this->useConfig();
		$plan = LegacyRoleGroups::rowsFor(['staff', '业务主管', '总经理', 'managers']);
		$this->assertSame([['gm', '']], array_map(static fn (array $r): array => [$r['roleId'], $r['dept']], $plan['rows']));
		$this->assertCount(1, $plan['skipped'], '「业务主管」没有部门组 → 跳过并给原因');
		$this->assertStringContainsString('三级部门', $plan['skipped'][0]['reason']);
	}

	public function testLegacyAliasWithSpacesAndFullWidthDash(): void {
		$this->useConfig();
		$this->assertTrue(LegacyRoleGroups::isRoleGroup('业务主管 － 湖北一部'));
		$this->assertFalse(LegacyRoleGroups::isRoleGroup('湖北一部'));
		$this->assertFalse(LegacyRoleGroups::isRoleGroup('staff'));
		$plan = LegacyRoleGroups::rowsFor(['业务主管 － 湖北一部', '区域总监-湖北业务部']);
		$this->assertSame([['supervisor', 'hb1'], ['director', 'hb']], array_map(
			static fn (array $r): array => [$r['roleId'], $r['dept']],
			$plan['rows']
		));
	}
}
