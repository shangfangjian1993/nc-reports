<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

use OCP\IGroupManager;
use OCP\IUser;

/**
 * 周报「应交」口径（1.32.1）：只有客户经理、业务主管要写周报。
 *
 * 判断一个人要不要写只看 Role::mustReport()；这里把用到它的几处收在一起：
 *   - dueUsers()  催报名单（WeeklyReminder）：成员池里、不在信审排除组、不是 NC 管理员、mustReport 的人；
 *   - tally()     应交 / 已交 / 未交统计（概览「提交进度」、团队周报页）。
 * 历史周报不受影响：不需要汇报的人以前交过的周报照常显示，只是不再算进应交。
 */
class ReportDuty {

	public function __construct(
		private IGroupManager $groupManager,
		private RoleStore $roleStore,
	) {
	}

	/**
	 * 本周该写周报的人（uid => IUser），按 uid 排序。
	 *
	 * @return array<string, IUser>
	 */
	public function dueUsers(): array {
		$out = [];
		foreach (Settings::staffGroups() as $groupName) {
			$group = $this->groupManager->get($groupName);
			if ($group === null) {
				continue;
			}
			foreach ($group->getUsers() as $user) {
				$uid = $user->getUID();
				if (isset($out[$uid])) {
					continue;
				}
				// 信审组不参与汇报；系统管理员不需要填周报
				$groups = $this->groupManager->getUserGroupIds($user);
				if (Role::isExcluded($groups) || $this->groupManager->isAdmin($uid)) {
					continue;
				}
				if (!Role::mustReport(Role::context($groups, false, $this->roleStore->forUser($uid)))) {
					continue;
				}
				$out[$uid] = $user;
			}
		}
		ksort($out, SORT_STRING);
		return $out;
	}

	/**
	 * 应交 / 已交 / 未交。只统计 mustReport 的成员；不需要汇报的人即使交了也不算进分子分母。
	 *
	 * @param array<int, array> $members staffMembers() 的行（含 uid 与 mustReport）
	 * @param string[] $submittedUids 本周有周报的 uid
	 * @return array{total: int, submitted: int, pending: array<int, array>, due: array<int, array>}
	 */
	public static function tally(array $members, array $submittedUids): array {
		$has = array_fill_keys(array_map('strval', $submittedUids), true);
		$due = array_values(array_filter($members, [self::class, 'isDue']));
		$done = 0;
		$pending = [];
		foreach ($due as $m) {
			if (isset($has[(string)$m['uid']])) {
				$done++;
			} else {
				$pending[] = $m;
			}
		}
		return ['total' => count($due), 'submitted' => $done, 'pending' => $pending, 'due' => $due];
	}

	/**
	 * 名单里的一行要不要写周报（行里没有 mustReport 字段时按岗位重新算）。
	 */
	public static function isDue(array $member): bool {
		if (array_key_exists('mustReport', $member)) {
			return (bool)$member['mustReport'];
		}
		return Role::mustReport(['id' => (string)($member['roleId'] ?? $member['id'] ?? '')] + $member);
	}
}
