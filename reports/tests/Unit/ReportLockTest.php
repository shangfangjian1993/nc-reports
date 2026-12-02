<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Db\Report;
use OCA\MsflReport\Service\ReportLock;
use OCA\MsflReport\Service\Week;

/**
 * 周报锁定的单元测试。
 *
 * 锁定逻辑是纯函数式的（给定周报与角色，算出能不能改），
 * 但它直接决定用户「填了提交不了」，改错了很伤，所以要锁住。
 */
final class ReportLockTest extends BaseTestCase {

	/**
	 * 一个普通客户经理：能改自己的，没有 manage 权限。
	 */
	private function am(): array {
		return [
			'id' => 'am',
			'can' => ['team' => false, 'create' => true, 'edit' => 'own', 'delete' => true,
				'review' => false, 'configure' => false, 'manage' => false],
		];
	}

	/**
	 * 总经理：什么都能管。
	 */
	private function gm(): array {
		return [
			'id' => 'gm',
			'can' => ['team' => true, 'create' => true, 'edit' => 'all', 'delete' => true,
				'review' => true, 'configure' => true, 'manage' => true],
		];
	}

	private function report(int $lockState, string $weekKey = '2026-W48', int $submittedAt = 0): Report {
		$r = new Report();
		$r->setUserId('liujun');
		$r->setWeekKey($weekKey);
		$r->setLockState($lockState);
		$r->setSubmittedAt($submittedAt);
		return $r;
	}

	public function testNullReportIsNeverLocked(): void {
		// 还没建过周报 = 还没交，不该锁
		$this->assertFalse(ReportLock::isLocked(null, $this->am()));
	}

	public function testOpenStateBeforeDeadlineIsNotLocked(): void {
		$week = '2026-W48';
		$before = Week::deadline($week) - 60;
		$this->assertFalse(ReportLock::isLocked($this->report(ReportLock::OPEN, $week), $this->am(), $before));
	}

	public function testOpenStateAfterDeadlineIsLocked(): void {
		$week = '2026-W48';
		$after = Week::deadline($week) + 60;
		$this->assertTrue(ReportLock::isLocked($this->report(ReportLock::OPEN, $week), $this->am(), $after));
	}

	public function testLockedStateIsLockedEvenBeforeDeadline(): void {
		$week = '2026-W48';
		$before = Week::deadline($week) - 60;
		$this->assertTrue(ReportLock::isLocked($this->report(ReportLock::LOCKED, $week), $this->am(), $before));
	}

	public function testReturnedStateUnlocksEvenAfterDeadline(): void {
		// 管理员退回后，本人可以补改，不受截止时间限制
		$week = '2026-W48';
		$after = Week::deadline($week) + 60;
		$this->assertFalse(ReportLock::isLocked($this->report(ReportLock::RETURNED, $week), $this->am(), $after));
	}

	public function testManagerCanAlwaysEditLockedReport(): void {
		// 有 manage 权限的人（总经理）不受锁定限制
		$week = '2026-W48';
		$after = Week::deadline($week) + 60;
		$this->assertFalse(ReportLock::isLocked($this->report(ReportLock::LOCKED, $week), $this->gm(), $after));
		$this->assertFalse(ReportLock::isLocked($this->report(ReportLock::OPEN, $week), $this->gm(), $after));
	}

	public function testCanManageOnlyForPrivilegedRoles(): void {
		$this->assertTrue(ReportLock::canManage($this->gm()));
		$this->assertFalse(ReportLock::canManage($this->am()));
		$this->assertFalse(ReportLock::canManage([]));
	}

	public function testDescribeLabelsEachState(): void {
		$week = '2026-W48';
		$before = Week::deadline($week) - 60;

		$open = ReportLock::describe($this->report(ReportLock::OPEN, $week), $this->am(), $before);
		$this->assertSame('草稿（未提交）', $open['label']);
		$this->assertSame('draft', $open['status']);
		$this->assertFalse($open['handedIn']);
		$this->assertFalse($open['locked']);
		$this->assertFalse($open['submitted']);

		$submitted = ReportLock::describe($this->report(ReportLock::OPEN, $week, 1796020000), $this->am(), $before);
		$this->assertSame('已提交', $submitted['label']);
		$this->assertTrue($submitted['submitted']);

		$locked = ReportLock::describe($this->report(ReportLock::LOCKED, $week), $this->am(), $before);
		$this->assertSame('已封存', $locked['label']);
		$this->assertTrue($locked['locked']);

		$returned = ReportLock::describe($this->report(ReportLock::RETURNED, $week), $this->am(), $before);
		$this->assertSame('已退回修改', $returned['label']);
		$this->assertFalse($returned['locked']);
	}

	public function testDescribeShowsOverdueLabel(): void {
		$week = '2026-W48';
		$after = Week::deadline($week) + 60;
		// 已提交、过了截止：已截止（算已交）
		$out = ReportLock::describe($this->report(ReportLock::OPEN, $week, 1796020000), $this->am(), $after);
		$this->assertSame('已截止', $out['label']);
		$this->assertSame('closed', $out['status']);
		$this->assertTrue($out['locked']);
		$this->assertTrue($out['handedIn']);
		// 只存了草稿、过了截止：仍是草稿（未提交），不算已交
		$draft = ReportLock::describe($this->report(ReportLock::OPEN, $week), $this->am(), $after);
		$this->assertSame('草稿（未提交，已截止）', $draft['label']);
		$this->assertSame('draft', $draft['status']);
		$this->assertTrue($draft['locked']);
		$this->assertFalse($draft['handedIn']);
	}

	public function testDescribeWithoutReportIsNotSubmittedNotDraft(): void {
		// 1.32.2：应交但本周没有任何记录的人显示「未提交」，不再显示成「草稿」
		$week = '2026-W48';
		foreach ([Week::deadline($week) - 60, Week::deadline($week) + 60] as $now) {
			$out = ReportLock::describe(null, $this->am(), $now);
			$this->assertSame('未提交', $out['label']);
			$this->assertSame('missing', $out['status']);
			$this->assertSame(ReportLock::OPEN, $out['state']);
			$this->assertFalse($out['submitted']);
			$this->assertFalse($out['handedIn']);
			$this->assertFalse($out['locked']);
		}
		// 管理员视角也一样（团队周报页用的是看的人的上下文）
		$this->assertSame('未提交', ReportLock::describe(null, $this->gm())['label']);
	}

	public function testHandedInCountsSubmittedLockedReturnedButNotDraft(): void {
		$week = '2026-W48';
		$this->assertFalse(ReportLock::isHandedIn(null), '没有记录 = 未交');
		$this->assertFalse(ReportLock::isHandedIn($this->report(ReportLock::OPEN, $week)), '草稿 = 未交');
		$this->assertTrue(ReportLock::isHandedIn($this->report(ReportLock::OPEN, $week, 1796020000)), '已提交');
		$this->assertTrue(ReportLock::isHandedIn($this->report(ReportLock::LOCKED, $week, 1796020000)), '已封存');
		$this->assertTrue(ReportLock::isHandedIn($this->report(ReportLock::RETURNED, $week, 1796020000)), '已退回（提交过）');
		$this->assertTrue(ReportLock::isHandedIn($this->report(ReportLock::LOCKED, $week)), '管理员封存的按原样算已交');
		$this->assertTrue(ReportLock::isHandedIn($this->report(ReportLock::RETURNED, $week)), '已退回按原样算已交');
	}

	public function testDeadlineIsFridayAt17(): void {
		// 截止时间必须是周五 17:00（Asia/Shanghai），不是周一也不是 UTC 的周五
		$deadline = Week::deadline('2026-W48');
		$tz = new \DateTimeZone(Week::TZ);
		$d = (new \DateTimeImmutable('@' . $deadline))->setTimezone($tz);
		$this->assertSame('Friday', $d->format('l'));
		$this->assertSame(17, (int)$d->format('G'));
		$this->assertSame(0, (int)$d->format('i'));
	}
}
