<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

use OCA\MsflReport\Db\Report;

/**
 * 周报锁定规则。
 *
 * 三种状态（reports.lock_state）：
 *   0 开放    —— 过了本周五 17:00 自动封存
 *   1 已封存  —— 管理员手动封存，只有管理员能改
 *   2 已退回  —— 管理员退回修改，本次不受截止时间限制
 *
 * 「能不能改」与「有没有 manage 权限」是两件事：
 * 管理员（总经理 / 助理 / 系统管理员）永远能改，还能把别人的周报退回。
 *
 * 「算不算已交」（1.32.2，isHandedIn）：只认正式提交过（submitted_at > 0）。
 * 从没正式提交过的草稿一律不算已交，不管有没有被封存、过没过截止（用户 12-02 决定「现有草稿直接舍弃」）；
 * 已退回的周报是提交过的（退回不清 submitted_at），照样算已交。草稿只是口径上忽略，数据库记录不删。
 * 没有记录 =「未提交」；截止前只存了草稿 =「草稿（未提交）」；草稿被封存或过了截止 =「未提交」（作废）。
 * 应交统计（概览提交进度、部门差额、团队周报页、周五催报）与业绩合计（本周投放 / 起租、部门看板、
 * 目标达成率、环比）都只认这一处。
 */
class ReportLock {

	public const OPEN = 0;
	public const LOCKED = 1;
	public const RETURNED = 2;

	/**
	 * 这份周报当前是否锁住（本人不能改）。
	 *
	 * @param array $me 角色上下文
	 */
	public static function isLocked(?Report $report, array $me, int $now = 0): bool {
		if ($report === null) {
			return false;
		}
		if (self::canManage($me)) {
			return false;
		}
		$state = (int)$report->getLockState();
		if ($state === self::LOCKED) {
			return true;
		}
		if ($state === self::RETURNED) {
			return false;
		}
		$now = $now > 0 ? $now : time();
		return $now > Week::deadline((string)$report->getWeekKey());
	}

	/**
	 * 这份周报算不算「已交」：只认正式提交过（submitted_at > 0）。
	 * 没有记录、只存了草稿（含被封存 / 过了截止的草稿）都不算；退回过的周报提交过，照样算。
	 */
	public static function isHandedIn(?Report $report): bool {
		return $report !== null && (int)$report->getSubmittedAt() > 0;
	}

	/**
	 * 从没正式提交、且已经被封存或过了截止的草稿：作废，按「未提交」显示，内容不再给团队页。
	 * 与看的人是谁无关（管理员看也是作废）。
	 */
	public static function isDiscardedDraft(?Report $report, int $now = 0): bool {
		if ($report === null || self::isHandedIn($report)) {
			return false;
		}
		$state = (int)$report->getLockState();
		if ($state === self::LOCKED) {
			return true;
		}
		if ($state === self::RETURNED) {
			return false;
		}
		$now = $now > 0 ? $now : time();
		return $now > Week::deadline((string)$report->getWeekKey());
	}

	/**
	 * 能不能管理别人的周报（退回、封存）。
	 *
	 * 必须和 Policy::canManageReports() 同口径：$me['can'] 只是各岗位权限的并集，
	 * 兼岗时直接读它可能与逐岗位判定的结果不一致。这里统一交给 Policy。
	 */
	public static function canManage(array $me): bool {
		return Policy::canManageReports($me);
	}

	/**
	 * 状态说明，给前端显示。
	 *
	 * status：missing 没有记录，或草稿已作废（被封存 / 过了截止，discarded=true）/ draft 截止前只存了草稿 /
	 *         submitted 已提交 / closed 已提交且已截止 / returned 已退回 / locked 已封存。
	 *         handedIn 与 isHandedIn() 一致。
	 *
	 * 1.32.3：status / label / closed 与看的人是谁无关（本人与总经理看到同一个标签）：
	 * 已提交且过了截止 → status=closed、label「已提交」、closed=true、closedLabel「已截止」（前端作小字附在后面）。
	 * 只有 locked（本人还能不能改）跟看的人有关：有 manage 权限的人永远能改。
	 *
	 * $weekKey：没有记录时按哪一周算截止（团队页看历史周时传入），默认本周。
	 *
	 * @return array{state: int, status: string, locked: bool, label: string, hint: string, deadline: int, submitted: bool, handedIn: bool, discarded: bool, closed: bool, closedLabel: string}
	 */
	public static function describe(?Report $report, array $me, int $now = 0, string $weekKey = ''): array {
		$now = $now > 0 ? $now : time();
		$state = $report === null ? self::OPEN : (int)$report->getLockState();
		$weekKey = $report !== null ? (string)$report->getWeekKey() : ($weekKey !== '' ? $weekKey : Week::current());
		$deadline = Week::deadline($weekKey);
		$locked = self::isLocked($report, $me, $now);
		$submitted = $report !== null && (int)$report->getSubmittedAt() > 0;

		$discarded = self::isDiscardedDraft($report, $now);
		if ($report === null) {
			$status = 'missing';
			$label = '未提交';
			$hint = '本周还没有周报。';
		} elseif ($discarded) {
			// 从没正式提交的草稿，被封存或过了截止：作废，按未提交处理（记录保留，不计入任何统计）
			$status = 'missing';
			$label = '未提交';
			$hint = '只存过草稿、没有正式提交，按未提交处理；如需补交请联系总经理退回。';
		} elseif (!$submitted) {
			// 截止前只存了草稿（或退回后还没重新提交过的草稿）：不算已交
			$status = 'draft';
			$label = '草稿（未提交）';
			$hint = '只保存了草稿，还没正式提交，不算已交。';
		} elseif ($state === self::LOCKED) {
			$status = 'locked';
			$label = '已封存';
			$hint = '这份周报被管理员封存，只有管理员能改。';
		} elseif ($state === self::RETURNED) {
			$status = 'returned';
			$label = '已退回修改';
			$hint = '管理员退回了这份周报，请在截止时间后补上。';
		} elseif ($now > $deadline) {
			// 已提交、过了截止：本人与管理员看到同一个标签「已提交」，附「已截止」小字（1.32.3）
			$status = 'closed';
			$label = '已提交';
			$hint = '已正式提交；本周提交已于周五 17:00 截止，如需修改请联系总经理退回。';
		} else {
			$status = 'submitted';
			$label = '已提交';
			$hint = '已正式提交，截止前仍可修改。';
		}

		return [
			'state' => $state,
			'status' => $status,
			'locked' => $locked,
			'label' => $label,
			'hint' => $hint,
			'deadline' => $deadline,
			'submitted' => $submitted,
			'handedIn' => self::isHandedIn($report),
			'discarded' => $discarded,
			'closed' => $status === 'closed',
			'closedLabel' => $status === 'closed' ? '已截止' : '',
		];
	}
}
