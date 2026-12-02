<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\Policy;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\Target;
use OCA\MsflReport\Service\Week;

/**
 * 1.32.3 兼岗显示层：上下文里的并集字段（scopeAll / area / areaLabel / names）、
 * 目标达成率按各岗位范围的并集计算（不重复计数）、团队周报切周用的周次工具。
 *
 * 口径要求：显示层的范围与 Policy（任一岗位允许即允许）一致——area 覆盖的部门
 * 恰好是 Policy::inScope 认可的部门。
 */
final class DualDisplayTest extends BaseTestCase {

	private static function row(string $roleId, string $dept = '', int $id = 0): array {
		return ['id' => $id, 'roleId' => $roleId, 'dept' => $dept];
	}

	/** 部门看板：省行 weekInvest 是下属之和 */
	private function depts(): array {
		return [
			['id' => 'hb', 'name' => '湖北业务部', 'level' => 2, 'parent' => '', 'weekInvest' => 150],
			['id' => 'hb1', 'name' => '湖北一部', 'level' => 3, 'parent' => 'hb', 'weekInvest' => 40],
			['id' => 'hb2', 'name' => '湖北二部', 'level' => 3, 'parent' => 'hb', 'weekInvest' => 60],
			['id' => 'hb3', 'name' => '湖北三部', 'level' => 3, 'parent' => 'hb', 'weekInvest' => 50],
			['id' => 'jx', 'name' => '江西业务部', 'level' => 2, 'parent' => '', 'weekInvest' => 200],
			['id' => 'jx1', 'name' => '江西一部', 'level' => 3, 'parent' => 'jx', 'weekInvest' => 200],
		];
	}

	private function ctx(array $rows, array $groups = ['staff']): array {
		$this->useConfig(['targets' => ['hb1' => 100, 'hb2' => 100, 'hb3' => 100, 'jx1' => 400]]);
		$ctx = Role::context($groups, false, $rows);
		$ctx['uid'] = 'u1';
		return $ctx;
	}

	// ---------------------------------------------------------------- 上下文并集字段

	public function testSingleRoleKeepsOldWords(): void {
		$ctx = $this->ctx([self::row('supervisor', 'hb1')]);
		$this->assertSame('dept3', $ctx['scopeAll']);
		$this->assertSame('湖北一部', $ctx['areaLabel']);
		$this->assertSame('业务主管', $ctx['names']);
		$this->assertSame(['hb1'], $ctx['area']['dept3']);
	}

	public function testSupervisorPlusCustomerManagerArea(): void {
		// 主管·湖北一部 + 客户经理·湖北二部：范围 = 湖北一部 + 本人（湖北二部只看本人的）
		$ctx = $this->ctx([self::row('supervisor', 'hb1'), self::row('am', 'hb2')]);
		$this->assertSame('supervisor', $ctx['id'], '兼容字段仍是主岗');
		$this->assertSame('dept3', $ctx['scopeAll']);
		$this->assertSame(['hb1'], $ctx['area']['dept3']);
		$this->assertTrue($ctx['area']['self']);
		$this->assertSame('hb2', $ctx['area']['selfDept']);
		$this->assertSame('湖北一部 + 本人', $ctx['areaLabel']);
		$this->assertSame('业务主管 + 客户经理', $ctx['names']);
	}

	public function testTwoSupervisorsArea(): void {
		$ctx = $this->ctx([self::row('supervisor', 'hb2'), self::row('supervisor', 'hb3')]);
		$this->assertSame(['hb2', 'hb3'], $ctx['area']['dept3']);
		$this->assertSame('湖北二部、湖北三部', $ctx['areaLabel']);
		$this->assertSame('业务主管', $ctx['names'], '同名岗位只列一次');
		// 与 Policy 一致：两个部门都在管辖范围内，别的部门不在
		$this->assertTrue(Policy::inScope($ctx, 'hb2'));
		$this->assertTrue(Policy::inScope($ctx, 'hb3'));
		$this->assertFalse(Policy::inScope($ctx, 'hb1'));
	}

	public function testDirectorPlusSupervisorElsewhere(): void {
		// 总监·湖北 + 主管·江西一部：省 + 部；同省内的部门不重复列
		$ctx = $this->ctx([self::row('director', 'hb'), self::row('supervisor', 'jx1'), self::row('supervisor', 'hb2')]);
		$this->assertSame('dept2', $ctx['scopeAll']);
		$this->assertSame(['hb'], $ctx['area']['dept2']);
		$this->assertSame(['jx1'], $ctx['area']['dept3'], '湖北二部已被湖北覆盖');
		$this->assertSame('湖北业务部、江西一部', $ctx['areaLabel']);
	}

	public function testDirectorPlusChannelIsRoot(): void {
		$ctx = $this->ctx([self::row('director', 'hb'), self::row('channel')]);
		$this->assertSame('root', $ctx['scopeAll']);
		$this->assertTrue($ctx['area']['all']);
		$this->assertSame('全辖', $ctx['areaLabel']);
	}

	public function testGuestAndAdminHaveUnionFields(): void {
		$this->useConfig();
		$guest = Role::context(['其他组']);
		$this->assertSame('none', $guest['scopeAll']);
		$this->assertSame('无', $guest['areaLabel']);
		$admin = Role::context([], true);
		$this->assertSame('root', $admin['scopeAll']);
		$this->assertSame('全辖', $admin['areaLabel']);
	}

	public function testImplicitCustomerManagerWithoutDept(): void {
		$ctx = $this->ctx([]);
		$this->assertSame('self', $ctx['scopeAll']);
		$this->assertSame('本人', $ctx['areaLabel']);
		$this->assertSame('', $ctx['area']['selfDept']);
	}

	// ---------------------------------------------------------------- 目标达成率（并集，不重复计数）

	public function testTargetDualSupervisorAndCustomerManager(): void {
		// 主管·湖北一部 + 客户经理·湖北二部：分母 = 一部 + 二部（本人所在部门照旧算），各算一次
		$out = Target::rateFor($this->ctx([self::row('supervisor', 'hb1'), self::row('am', 'hb2')]), $this->depts());
		$this->assertSame(200, $out['target']);
		$this->assertSame(100, $out['actual'], '40 + 60');
		$this->assertSame(50, $out['rate']);
		$this->assertSame(['hb1', 'hb2'], $out['depts']);
		$this->assertSame('湖北一部 + 湖北二部', $out['label']);
	}

	public function testTargetSameDeptTwoRolesCountedOnce(): void {
		// 主管·湖北一部 + 客户经理·湖北一部：只算一次
		$out = Target::rateFor($this->ctx([self::row('supervisor', 'hb1'), self::row('am', 'hb1')]), $this->depts());
		$this->assertSame(100, $out['target']);
		$this->assertSame(40, $out['actual']);
		$this->assertSame(1, $out['deptCount']);
	}

	public function testTargetDirectorPlusSupervisorInsideProvince(): void {
		// 总监·湖北 + 主管·湖北二部：湖北三个部各一次，不因主管岗把二部再算一遍
		$out = Target::rateFor($this->ctx([self::row('director', 'hb'), self::row('supervisor', 'hb2')]), $this->depts());
		$this->assertSame(300, $out['target']);
		$this->assertSame(150, $out['actual']);
		$this->assertSame(3, $out['deptCount']);
		$this->assertSame('湖北业务部', $out['label']);
		$this->assertSame('dept2', $out['scope']);
	}

	public function testTargetDirectorPlusSupervisorOtherProvince(): void {
		$out = Target::rateFor($this->ctx([self::row('director', 'hb'), self::row('supervisor', 'jx1')]), $this->depts());
		$this->assertSame(700, $out['target']);
		$this->assertSame(350, $out['actual']);
		$this->assertSame('湖北业务部 + 江西一部', $out['label']);
	}

	public function testTargetTwoSupervisors(): void {
		$out = Target::rateFor($this->ctx([self::row('supervisor', 'hb2'), self::row('supervisor', 'hb3')]), $this->depts());
		$this->assertSame(200, $out['target']);
		$this->assertSame(110, $out['actual']);
		$this->assertSame(55, $out['rate']);
	}

	public function testTargetAnyRootRoleSeesAll(): void {
		$out = Target::rateFor($this->ctx([self::row('director', 'hb'), self::row('channel')]), $this->depts());
		$this->assertSame(700, $out['target']);
		$this->assertSame(350, $out['actual']);
		$this->assertSame('全辖', $out['label']);
		$this->assertSame('root', $out['scope']);
	}

	public function testTargetPrimaryOnlyWouldUndercount(): void {
		// 回归：以前只看主岗（业务主管·湖北一部），漏掉客户经理岗所在的湖北二部
		$ctx = $this->ctx([self::row('supervisor', 'hb1'), self::row('am', 'hb2')]);
		$primaryOnly = Target::rateFor(['scope' => $ctx['scope'], 'dept2' => $ctx['dept2'], 'dept3' => $ctx['dept3']], $this->depts());
		$this->assertSame(100, $primaryOnly['target']);
		$this->assertSame(200, Target::rateFor($ctx, $this->depts())['target']);
	}

	// ---------------------------------------------------------------- 切周

	public function testWeekNextPreviousRoundTrip(): void {
		$this->assertSame('2026-W49', Week::next('2026-W48'));
		$this->assertSame('2026-W48', Week::previous('2026-W49'));
		$this->assertSame('2027-W01', Week::next('2026-W53'));
		$this->assertSame('2026-W53', Week::previous('2027-W01'));
	}

	public function testWeekFuture(): void {
		$cur = Week::current();
		$this->assertFalse(Week::isFuture($cur));
		$this->assertFalse(Week::isFuture(Week::previous($cur)));
		$this->assertTrue(Week::isFuture(Week::next($cur)));
	}

	public function testRecentWeeksNewestFirst(): void {
		$list = Week::recent(4, '2026-W02');
		$this->assertSame(['2026-W02', '2026-W01', '2025-W52', '2025-W51'], array_column($list, 'key'));
		$this->assertStringStartsWith('第 2 周', $list[0]['label']);
	}
}
