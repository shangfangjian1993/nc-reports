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

		$locked = ReportLock::describe($this->report(ReportLock::LOCKED, $week, 1796020000), $this->am(), $before);
		$this->assertSame('已封存', $locked['label']);
		$this->assertTrue($locked['locked']);
		$this->assertTrue($locked['handedIn']);

		$returned = ReportLock::describe($this->report(ReportLock::RETURNED, $week, 1796020000), $this->am(), $before);
		$this->assertSame('已退回修改', $returned['label']);
		$this->assertFalse($returned['locked']);
		$this->assertTrue($returned['handedIn']);
	}

	public function testDescribeShowsOverdueLabel(): void {
		$week = '2026-W48';
		$after = Week::deadline($week) + 60;
		// 已提交、过了截止：标签仍是「已提交」，附「已截止」小字（1.32.3，算已交）
		$out = ReportLock::describe($this->report(ReportLock::OPEN, $week, 1796020000), $this->am(), $after);
		$this->assertSame('已提交', $out['label']);
		$this->assertSame('closed', $out['status']);
		$this->assertTrue($out['closed']);
		$this->assertSame('已截止', $out['closedLabel']);
		$this->assertTrue($out['locked']);
		$this->assertTrue($out['handedIn']);
		// 只存了草稿、过了截止：草稿作废，显示「未提交」，不算已交（12-02 用户决定）
		$draft = ReportLock::describe($this->report(ReportLock::OPEN, $week), $this->am(), $after);
		$this->assertSame('未提交', $draft['label']);
		$this->assertSame('missing', $draft['status']);
		$this->assertTrue($draft['discarded']);
		$this->assertTrue($draft['locked']);
		$this->assertFalse($draft['handedIn']);
	}

	public function testLockedDraftShowsNotSubmittedForEveryone(): void {
		// 从没提交过的草稿被封存：团队页显示「未提交」，管理员看也一样
		$week = '2026-W48';
		$before = Week::deadline($week) - 60;
		$after = Week::deadline($week) + 60;
		foreach ([$this->am(), $this->gm()] as $me) {
			foreach ([$before, $after] as $now) {
				$out = ReportLock::describe($this->report(ReportLock::LOCKED, $week), $me, $now);
				$this->assertSame('未提交', $out['label']);
				$this->assertSame('missing', $out['status']);
				$this->assertTrue($out['discarded']);
				$this->assertFalse($out['handedIn']);
				$this->assertSame(ReportLock::LOCKED, $out['state'], '记录与锁状态原样保留，只是口径上忽略');
			}
			// 截止后的开放草稿：管理员视角也是作废
			$this->assertSame('未提交', ReportLock::describe($this->report(ReportLock::OPEN, $week), $me, $after)['label']);
		}
	}

	public function testOpenOrReturnedDraftBeforeSubmitIsDraft(): void {
		$week = '2026-W48';
		$before = Week::deadline($week) - 60;
		$after = Week::deadline($week) + 60;
		$open = ReportLock::describe($this->report(ReportLock::OPEN, $week), $this->am(), $before);
		$this->assertSame('草稿（未提交）', $open['label']);
		$this->assertFalse($open['discarded']);
		// 退回但从没提交过：仍可编辑，算草稿，不算已交
		$ret = ReportLock::describe($this->report(ReportLock::RETURNED, $week), $this->am(), $after);
		$this->assertSame('draft', $ret['status']);
		$this->assertFalse($ret['handedIn']);
		$this->assertFalse($ret['discarded']);
	}

	public function testIsDiscardedDraft(): void {
		$week = '2026-W48';
		$before = Week::deadline($week) - 60;
		$after = Week::deadline($week) + 60;
		$this->assertFalse(ReportLock::isDiscardedDraft(null, $after));
		$this->assertFalse(ReportLock::isDiscardedDraft($this->report(ReportLock::OPEN, $week), $before));
		$this->assertTrue(ReportLock::isDiscardedDraft($this->report(ReportLock::OPEN, $week), $after));
		$this->assertTrue(ReportLock::isDiscardedDraft($this->report(ReportLock::LOCKED, $week), $before));
		$this->assertFalse(ReportLock::isDiscardedDraft($this->report(ReportLock::RETURNED, $week), $after));
		$this->assertFalse(ReportLock::isDiscardedDraft($this->report(ReportLock::LOCKED, $week, 1796020000), $after), '提交过的不是草稿');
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

	public function testHandedInOnlyCountsFormallySubmitted(): void {
		$week = '2026-W48';
		$this->assertFalse(ReportLock::isHandedIn(null), '没有记录 = 未交');
		$this->assertFalse(ReportLock::isHandedIn($this->report(ReportLock::OPEN, $week)), '草稿 = 未交');
		$this->assertTrue(ReportLock::isHandedIn($this->report(ReportLock::OPEN, $week, 1796020000)), '已提交');
		$this->assertTrue(ReportLock::isHandedIn($this->report(ReportLock::LOCKED, $week, 1796020000)), '已封存');
		$this->assertTrue(ReportLock::isHandedIn($this->report(ReportLock::RETURNED, $week, 1796020000)), '已退回（提交过）');
		// 12-02 用户决定：从没正式提交的草稿，被封存 / 退回也不算已交
		$this->assertFalse(ReportLock::isHandedIn($this->report(ReportLock::LOCKED, $week)), '封存的草稿 = 未交');
		$this->assertFalse(ReportLock::isHandedIn($this->report(ReportLock::RETURNED, $week)), '退回的草稿（没提交过）= 未交');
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

	public function testClosedLabelSameForSelfAndManager(): void {
		// 1.32.3：截止后已提交的周报，本人和总经理看到同一个标签（「已提交」+「已截止」小字）
		$week = '2026-W48';
		$after = Week::deadline($week) + 60;
		$r = $this->report(ReportLock::OPEN, $week, 1796020000);
		$self = ReportLock::describe($r, $this->am(), $after);
		$gm = ReportLock::describe($r, $this->gm(), $after);
		foreach (['status', 'label', 'closed', 'closedLabel', 'handedIn', 'submitted', 'discarded'] as $k) {
			$this->assertSame($self[$k], $gm[$k], $k);
		}
		$this->assertSame('已提交', $gm['label']);
		$this->assertSame('已截止', $gm['closedLabel']);
		// 只有「还能不能改」跟看的人有关
		$this->assertTrue($self['locked']);
		$this->assertFalse($gm['locked']);

		// 截止前：两边都是「已提交」，不带「已截止」
		$before = Week::deadline($week) - 60;
		$s2 = ReportLock::describe($r, $this->am(), $before);
		$g2 = ReportLock::describe($r, $this->gm(), $before);
		$this->assertSame('submitted', $s2['status']);
		$this->assertSame($s2['label'], $g2['label']);
		$this->assertFalse($g2['closed']);
		$this->assertSame('', $g2['closedLabel']);
	}

	public function testDescribeNullReportUsesGivenWeekDeadline(): void {
		// 团队页看历史周：没有记录的人按那一周的截止时间算
		$out = ReportLock::describe(null, $this->gm(), 0, '2020-W10');
		$this->assertSame(Week::deadline('2020-W10'), $out['deadline']);
		$this->assertSame('未提交', $out['label']);
		$this->assertFalse($out['closed']);
	}

	/**
	 * canManage 必须与 Policy::canManageReports 同口径。
	 *
	 * 以前 ReportLock 直接读 $me['can']['manage']（各岗位权限的并集），
	 * 而 Policy 是逐岗位判定；兼岗时两者可能给出不同结论。
	 */
	public function testCanManageMatchesPolicy(): void {
		$cases = [
			$this->am(),
			$this->gm(),
			// 顶层 can 是并集（true），但唯一岗位没有 manage：以岗位为准
			[
				'id' => 'dual-top-true',
				'can' => ['manage' => true],
				'roles' => [['id' => 'am', 'scope' => 'self', 'can' => ['manage' => false]]],
			],
			// 顶层 can 没合并到（false），但某个岗位有 manage
			[
				'id' => 'dual-role-true',
				'can' => ['manage' => false],
				'roles' => [
					['id' => 'am', 'scope' => 'self', 'can' => ['manage' => false]],
					['id' => 'gm', 'scope' => 'root', 'can' => ['manage' => true]],
				],
			],
		];
		foreach ($cases as $me) {
			$this->assertSame(
				\OCA\MsflReport\Service\Policy::canManageReports($me),
				ReportLock::canManage($me),
				'ReportLock::canManage 必须与 Policy 同口径（' . ($me['id'] ?? '?') . '）'
			);
		}
	}
}
