<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Db\Report;
use OCA\MsflReport\Service\Membership;
use OCA\MsflReport\Service\Portfolio;
use OCA\MsflReport\Service\ReportDuty;
use OCA\MsflReport\Service\ReportLock;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\Settings;
use OCA\MsflReport\Service\Target;

/**
 * 1.32.4 内容区域去重：口径类改动。
 *
 *   - Portfolio：储备 / 推进中 / 在管（起租 + 租后）全站一处；已结束的不计、也不进阶段分布；
 *   - ReportDuty::deptInvest：部门看板与目标达成率共用的部门业绩；按整个部门算时，
 *     客户经理「我的部门」达成率的分子是全部门（以前只有本人）；
 *   - ReportDuty::reportsOf：概览与团队周报页的业绩只算名单内的人（及本人）；
 *   - Role::countByRole：兼岗每个岗位各计一次；
 *   - Membership::needsDept：「未归部门」唯一口径；
 *   - Settings::updatedAt 不再对数组取 ->root（warning）。
 */
final class ContentDedupeTest extends BaseTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->useConfig();
	}

	private function report(string $uid, int $invest, int $submittedAt = 1796020000, int $lease = 0): Report {
		$r = new Report();
		$r->setUserId($uid);
		$r->setWeekKey('2026-W49');
		$r->setSubmittedAt($submittedAt);
		$r->setLockState(ReportLock::OPEN);
		$r->setInvestAmount($invest);
		$r->setLeaseCount($lease);
		$r->setApproveCount(0);
		$r->setVisitCount(0);
		$r->setNextLeaseCount(0);
		$r->setNextLeaseAmount(0);
		return $r;
	}

	// ---------------------------------------------------------------- Portfolio

	public function testBucketFundIsActive(): void {
		$this->assertSame(Portfolio::RESERVE, Portfolio::bucket('reserve'));
		$this->assertSame(Portfolio::RESERVE, Portfolio::bucket(''));
		foreach (['initiate', 'dd', 'risk', 'approve', 'sign'] as $s) {
			$this->assertSame(Portfolio::PIPELINE, Portfolio::bucket($s), $s);
		}
		// 起租 = 已起租 → 在管（1.32.3 及以前被算成推进中）
		$this->assertSame(Portfolio::ACTIVE, Portfolio::bucket('fund'));
		$this->assertSame(Portfolio::ACTIVE, Portfolio::bucket('post'));
	}

	public function testSummarizeMatchesStageDistribution(): void {
		$out = Portfolio::summarize([
			['stage' => 'reserve', 'amount' => 100, 'status' => 'doing'],
			['stage' => 'dd', 'amount' => 200, 'status' => 'doing'],
			['stage' => 'sign', 'amount' => 300, 'status' => 'doing'],
			['stage' => 'fund', 'amount' => 400, 'status' => 'doing'],
			['stage' => 'post', 'amount' => 500, 'status' => 'doing'],
			['stage' => 'post', 'amount' => 999, 'status' => 'done'],   // 已结束：哪儿都不算
		]);
		$this->assertSame([1, 100], [$out['reserveCount'], $out['reserveAmount']]);
		$this->assertSame([2, 500], [$out['pipelineCount'], $out['pipelineAmount']]);
		$this->assertSame([2, 900], [$out['activeCount'], $out['activeAmount']]);
		// 阶段分布与三项合计同口径：加起来相等
		$n = 0;
		$a = 0;
		foreach ($out['byStage'] as $row) {
			$n += $row['count'];
			$a += $row['amount'];
		}
		$this->assertSame(5, $n);
		$this->assertSame(1500, $a);
		$this->assertSame(['count' => 1, 'amount' => 500], $out['byStage']['post']);
	}

	// ---------------------------------------------------------------- 部门业绩 / 达成率

	private function members(): array {
		return [
			['uid' => 'sup', 'dept2' => 'hb', 'dept3' => 'hb1', 'mustReport' => true],
			['uid' => 'am1', 'dept2' => 'hb', 'dept3' => 'hb1', 'mustReport' => true],
			['uid' => 'am2', 'dept2' => 'hb', 'dept3' => 'hb1', 'mustReport' => true],
			['uid' => 'am3', 'dept2' => 'hb', 'dept3' => 'hb2', 'mustReport' => true],
			['uid' => 'dir', 'dept2' => 'hb', 'dept3' => '', 'mustReport' => false],
		];
	}

	public function testDeptInvestCountsEachMemberOnceAndOnlyHandedIn(): void {
		$agg = ReportDuty::deptInvest($this->members(), [
			$this->report('sup', 100, 1796020000, 1),
			$this->report('am1', 200),
			$this->report('am2', 999, 0),        // 草稿：不算
			$this->report('am3', 50),
			$this->report('dir', 30),            // 不用写周报的人的历史周报：业绩照算，不算已交人数
			$this->report('ghost', 777),         // 名单外：不算
		]);
		$this->assertSame(300, $agg['hb1']['weekInvest']);
		$this->assertSame(2, $agg['hb1']['submitted']);
		$this->assertSame(1, $agg['hb1']['weekLease']);
		$this->assertSame(50, $agg['hb2']['weekInvest']);
		// 省行 = 本省合计（含下属各部与省直属）
		$this->assertSame(380, $agg['hb']['weekInvest']);
		$this->assertSame(3, $agg['hb']['submitted']);
		$this->assertArrayNotHasKey('', $agg);
	}

	public function testAmTargetNumeratorIsWholeDepartment(): void {
		$this->useConfig(['targets' => ['hb1' => 1000]]);
		$reports = [$this->report('sup', 100), $this->report('am1', 200), $this->report('am3', 50)];
		$agg = ReportDuty::deptInvest($this->members(), $reports);
		$rows = [
			['id' => 'hb', 'level' => 2, 'parent' => '', 'weekInvest' => $agg['hb']['weekInvest']],
			['id' => 'hb1', 'level' => 3, 'parent' => 'hb', 'weekInvest' => $agg['hb1']['weekInvest']],
			['id' => 'hb2', 'level' => 3, 'parent' => 'hb', 'weekInvest' => $agg['hb2']['weekInvest']],
		];
		$am = ['id' => 'am', 'scope' => 'self', 'dept2' => 'hb', 'dept3' => 'hb1'];
		$out = Target::rateFor($am, $rows);
		// 「我的部门」达成率：分子是湖北一部全部门已提交的投放（100 + 200），不是本人的 200
		$this->assertSame(1000, $out['target']);
		$this->assertSame(300, $out['actual']);
		$this->assertSame(30, $out['rate']);

		// 旧做法（只按「我能看到的成员」= 本人）分子只有 200：这里证明两者不同
		$mine = ReportDuty::deptInvest([$this->members()[1]], $reports);
		$this->assertSame(200, $mine['hb1']['weekInvest']);
	}

	public function testReportsOfKeepsMembersAndSelfOnly(): void {
		$reports = [$this->report('am1', 1), $this->report('ghost', 2), $this->report('me', 3)];
		$kept = ReportDuty::reportsOf([['uid' => 'am1']], $reports, 'me');
		$this->assertSame(['am1', 'me'], array_map(static fn (Report $r): string => $r->getUserId(), $kept));
		$this->assertSame(4, ReportDuty::weekStats($kept)['invest']);
		$this->assertSame(1, ReportDuty::weekStats(ReportDuty::reportsOf([['uid' => 'am1']], $reports))['invest']);
	}

	// ---------------------------------------------------------------- 岗位人数

	public function testCountByRoleCountsEveryRoleHeld(): void {
		$counts = Role::countByRole([
			['roleId' => 'channel', 'roles' => [['id' => 'channel'], ['id' => 'director']]],   // 渠道 + 总监
			['roleId' => 'supervisor', 'roles' => [['id' => 'supervisor'], ['id' => 'supervisor']]],   // 两部主管：主管只算一次
			['roleId' => 'director', 'roles' => [['id' => 'director']]],
			['roleId' => 'am'],                                                                   // 旧式行（无 roles）
			['roleId' => 'sysadmin', 'roles' => [['id' => 'sysadmin']]],                          // 系统管理员不计
			['roleId' => 'none', 'roles' => []],
		]);
		$this->assertSame(['channel' => 1, 'director' => 2, 'supervisor' => 1, 'am' => 1], $counts);
	}

	// ---------------------------------------------------------------- 未归部门

	public function testNeedsDeptSingleDefinition(): void {
		$base = ['isAdmin' => false, 'inPool' => true, 'dept3' => '', 'dept2' => ''];
		$this->assertTrue(Membership::needsDept($base + ['roles' => [['scope' => 'self']]]));
		$this->assertTrue(Membership::needsDept($base + ['roles' => []]));
		// 只担任全辖岗位：不需要部门
		$this->assertFalse(Membership::needsDept($base + ['roles' => [['scope' => 'root']]]));
		// 全辖 + 区域总监（兼岗）：总监岗要部门 → 算未归部门（以前人员归属按主岗全辖算已归，体检算未归，4 / 5 对不上）
		$this->assertTrue(Membership::needsDept($base + ['roles' => [['scope' => 'root'], ['scope' => 'dept2']]]));
		$this->assertFalse(Membership::needsDept(['dept2' => 'hb'] + $base + ['roles' => [['scope' => 'dept2']]]));
		$this->assertFalse(Membership::needsDept(['dept3' => 'hb1'] + $base + ['roles' => [['scope' => 'self']]]));
		$this->assertFalse(Membership::needsDept(['isAdmin' => true] + $base + ['roles' => []]));
		$this->assertFalse(Membership::needsDept(['inPool' => false] + $base + ['roles' => []]));
	}

	// ---------------------------------------------------------------- Settings::updatedAt

	public function testUpdatedAtHasNoWarning(): void {
		$warnings = [];
		// 只收 warning（「Attempt to read property on array」就是 E_WARNING）；OCP 的 deprecated 不算
		set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
			$warnings[] = $msg;
			return true;
		}, E_WARNING | E_USER_WARNING);
		try {
			$at = Settings::updatedAt();
		} finally {
			restore_error_handler();
		}
		$this->assertIsInt($at);
		$this->assertSame([], $warnings);
	}
}
