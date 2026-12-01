<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\Target;

/**
 * 周目标达成率的单元测试。
 *
 * 口径（见 Service/Target.php）：目标只配在三级部门，
 * 实际投放也只取这些三级部门（省行的投放是下属之和，混进来会重复计算）。
 *
 * 分母按「谁在看」来定（root 看全部、dept2 看本省、dept3 看本部门），
 * 这里最容易算错的是「省级的分母是本省所有配了目标的三级部门之和」。
 */
final class TargetTest extends BaseTestCase {

	/**
	 * 一个部门看板的样子。
	 *
	 * @param array<string, mixed> $over 按部门 id 覆盖某些行
	 * @return array<int, array<string, mixed>>
	 */
	private function depts(array $over = []): array {
		$rows = [
			// 省行的 weekInvest 是下属之和（真实数据就是这样）
			['id' => 'hb', 'name' => '湖北业务部', 'level' => 2, 'parent' => '', 'weekInvest' => 100],
			['id' => 'hb1', 'name' => '湖北一部', 'level' => 3, 'parent' => 'hb', 'weekInvest' => 40],
			['id' => 'hb2', 'name' => '湖北二部', 'level' => 3, 'parent' => 'hb', 'weekInvest' => 60],
			['id' => 'jx', 'name' => '江西业务部', 'level' => 2, 'parent' => '', 'weekInvest' => 200],
			['id' => 'jx1', 'name' => '江西一部', 'level' => 3, 'parent' => 'jx', 'weekInvest' => 200],
		];
		foreach ($rows as $i => $r) {
			$rows[$i] = $over[$r['id']] ?? $r;
		}
		return $rows;
	}

	/**
	 * @param array<string, int> $targets
	 */
	private function withTargets(array $targets): void {
		$this->useConfig(['targets' => $targets]);
	}

	private function me(string $scope, string $dept2 = '', string $dept3 = ''): array {
		return [
			'id' => $scope === 'root' ? 'gm' : 'am',
			'scope' => $scope,
			'dept2' => $dept2,
			'dept3' => $dept3,
		];
	}

	public function testNoTargetConfigured(): void {
		$this->withTargets([]);
		$out = Target::rateFor($this->me('root'), $this->depts());
		$this->assertFalse($out['hasTarget']);
		$this->assertSame(0, $out['target']);
		$this->assertSame(0, $out['rate']);
	}

	public function testRootSumsAllThirdLevelTargets(): void {
		// 全辖：所有配了目标的三级部门加起来
		$this->withTargets(['hb1' => 500, 'jx1' => 300]);
		$out = Target::rateFor($this->me('root'), $this->depts());
		$this->assertTrue($out['hasTarget']);
		$this->assertSame(800, $out['target']);
		// 实际 = hb1 的 40 + jx1 的 200（省行的 100/200 不重复计入）
		$this->assertSame(240, $out['actual']);
		$this->assertSame(30, $out['rate']);
		$this->assertSame('全辖', $out['label']);
		$this->assertSame(2, $out['deptCount']);
	}

	public function testProvinceTargetIsIgnored(): void {
		// 目标配在省上不参与计算（口径只认三级），避免与下属重复
		$this->withTargets(['hb' => 1000]);
		$out = Target::rateFor($this->me('root'), $this->depts());
		$this->assertFalse($out['hasTarget']);
		$this->assertSame(0, $out['target']);
	}

	public function testDept2SumsOnlyOwnProvince(): void {
		// 省级：分母是本省所有配了目标的三级部门之和
		$this->withTargets(['hb1' => 100, 'hb2' => 200, 'jx1' => 300]);
		$out = Target::rateFor($this->me('dept2', 'hb'), $this->depts());
		$this->assertSame(300, $out['target'], '本省目标 = 一部 + 二部');
		$this->assertSame(100, $out['actual'], '实际 = 一部 40 + 二部 60');
		$this->assertSame(33, $out['rate']);
		$this->assertSame('本省', $out['label']);
	}

	public function testDept3UsesOnlyOwnDepartment(): void {
		$this->withTargets(['hb1' => 100, 'hb2' => 200]);
		$out = Target::rateFor($this->me('dept3', 'hb', 'hb1'), $this->depts());
		$this->assertSame(100, $out['target']);
		$this->assertSame(40, $out['actual']);
		$this->assertSame(40, $out['rate']);
		$this->assertSame('本部门', $out['label']);
		$this->assertSame(1, $out['deptCount']);
	}

	public function testSelfScopeUsesOwnDepartment(): void {
		$this->withTargets(['hb1' => 100, 'hb2' => 200]);
		$out = Target::rateFor($this->me('self', 'hb', 'hb1'), $this->depts());
		$this->assertSame(100, $out['target']);
		$this->assertSame(40, $out['actual']);
		$this->assertSame(40, $out['rate']);
	}

	public function testSelfWithoutDepartmentHasNoTarget(): void {
		// 还没归部门的人看不到任何目标
		$this->withTargets(['hb1' => 100]);
		$out = Target::rateFor($this->me('self', '', ''), $this->depts());
		$this->assertFalse($out['hasTarget']);
		$this->assertSame(0, $out['target']);
		$this->assertSame(0, $out['actual']);
	}

	public function testRateCanExceedHundred(): void {
		// 达成率可以超过 100（前端截断进度条，数字保留真实值）
		$this->withTargets(['hb1' => 10]);
		$out = Target::rateFor($this->me('dept3', 'hb', 'hb1'), $this->depts());
		$this->assertSame(400, $out['rate']);
	}

	public function testRateRoundsToNearest(): void {
		// 40 / 300 → 13%
		$this->withTargets(['hb1' => 300]);
		$out = Target::rateFor($this->me('dept3', 'hb', 'hb1'), $this->depts());
		$this->assertSame(13, $out['rate']);
	}

	public function testZeroTargetMeansNoRate(): void {
		// 目标是 0 不该算成达成率无穷大
		$this->withTargets(['hb1' => 0]);
		$out = Target::rateFor($this->me('dept3', 'hb', 'hb1'), $this->depts());
		$this->assertFalse($out['hasTarget']);
		$this->assertSame(0, $out['rate']);
	}

	public function testDepartmentWithoutTargetIsNotCounted(): void {
		// 配了目标的部门才进分母，实际投放也只取这批部门
		$this->withTargets(['hb1' => 100]);
		$out = Target::rateFor($this->me('root'), $this->depts());
		$this->assertSame(100, $out['target']);
		$this->assertSame(40, $out['actual'], 'hb2 没配目标，它的投放不该计入');
	}
}
