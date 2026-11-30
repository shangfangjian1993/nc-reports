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
	 * 能不能管理别人的周报（退回、封存）。
	 */
	public static function canManage(array $me): bool {
		return !empty($me['can']['manage']);
	}

	/**
	 * 状态说明，给前端显示。
	 *
	 * @return array{state: int, locked: bool, label: string, hint: string, deadline: int}
	 */
	public static function describe(?Report $report, array $me, int $now = 0): array {
		$now = $now > 0 ? $now : time();
		$state = $report === null ? self::OPEN : (int)$report->getLockState();
		$weekKey = $report === null ? Week::current() : (string)$report->getWeekKey();
		$deadline = Week::deadline($weekKey);
		$locked = self::isLocked($report, $me, $now);
		$submitted = $report !== null && (int)$report->getSubmittedAt() > 0;

		if ($state === self::LOCKED) {
			$label = '已封存';
			$hint = '这份周报被管理员封存，只有管理员能改。';
		} elseif ($state === self::RETURNED) {
			$label = '已退回修改';
			$hint = '管理员退回了这份周报，请在截止时间后补上。';
		} elseif ($locked) {
			$label = '已截止';
			$hint = '本周提交已于周五 17:00 截止，如需修改请联系总经理退回。';
		} elseif ($submitted) {
			$label = '已提交';
			$hint = '已正式提交，截止前仍可修改。';
		} else {
			$label = '草稿';
			$hint = '还没正式提交。';
		}

		return [
			'state' => $state,
			'locked' => $locked,
			'label' => $label,
			'hint' => $hint,
			'deadline' => $deadline,
			'submitted' => $submitted,
		];
	}
}
