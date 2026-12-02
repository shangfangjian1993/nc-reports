<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

use OCP\IGroupManager;

/**
 * 旧岗位组 → 岗位表的导入逻辑（occ reports:roles:import 与升级时的自动导入共用这一份）。
 *
 * 按旧组解析逻辑（LegacyRoleGroups，与 1.31.7 Role::parseGroup/deptFor 一致）把每个能识别的
 * 岗位组都导成一条岗位记录（兼岗）；范围落不到合规值的列为「跳过」。
 * Nextcloud 管理员（系统管理员，不进表）与信审排除组成员不导。幂等：已有的记录不重复写。
 * 旧岗位组本身不删。每条写入都记审计（操作人 = $operator）。
 */
class RoleImporter {

	public function __construct(
		private IGroupManager $groupManager,
		private RoleStore $roleStore,
		private Membership $membership,
	) {
	}

	/**
	 * @param bool $dry 只算不写
	 * @param callable(string): void $say 逐行输出
	 * @param string $operator 审计里的操作人（occ / upgrade）
	 * @return array{groups: int, users: int, added: int, existed: int, skipped: int, failed: int}
	 */
	public function run(bool $dry, callable $say, string $operator = 'occ'): array {
		// 旧岗位组里的人
		$users = [];
		$legacyGroups = [];
		foreach ($this->groupManager->search('') as $group) {
			$gid = $group->getGID();
			if (!LegacyRoleGroups::isRoleGroup($gid)) {
				continue;
			}
			$legacyGroups[] = $gid;
			foreach ($group->getUsers() as $user) {
				$users[$user->getUID()] = $user;
			}
		}
		ksort($users, SORT_STRING);

		$say(($dry ? '[dry-run] ' : '') . '旧岗位组 ' . count($legacyGroups) . ' 个，涉及 ' . count($users) . ' 人');

		$added = 0;
		$existed = 0;
		$skipped = 0;
		$failed = 0;
		foreach ($users as $uid => $user) {
			$uid = (string)$uid;
			$groups = $this->groupManager->getUserGroupIds($user);
			$who = $uid . '（' . $user->getDisplayName() . '）';
			if ($this->groupManager->isAdmin($uid)) {
				$say('  ' . $who . ' → 跳过：Nextcloud 管理员固定为系统管理员，不进岗位表');
				$skipped++;
				continue;
			}
			if (Role::isExcluded($groups)) {
				$say('  ' . $who . ' → 跳过：在信审排除组');
				$skipped++;
				continue;
			}
			$plan = LegacyRoleGroups::rowsFor($groups);
			$have = [];
			foreach ($this->roleStore->forUser($uid) as $row) {
				$have[$row['roleId'] . '|' . $row['dept']] = true;
			}
			$parts = [];
			foreach ($plan['rows'] as $row) {
				$label = Role::roleName($row['roleId']) . '(' . ($row['dept'] !== '' ? $row['dept'] . ' ' : '') . explode(' · ', Role::entryLabel($row['roleId'], $row['dept']), 2)[1] . ')';
				if (isset($have[$row['roleId'] . '|' . $row['dept']])) {
					$parts[] = $label . ' 已有';
					$existed++;
					continue;
				}
				if ($dry) {
					$parts[] = $label . ' 将新增';
					$added++;
					continue;
				}
				$res = $this->membership->addRole($uid, $row['roleId'], $row['dept'], $operator);
				if ($res['ok']) {
					$parts[] = $label . ' 新增';
					$added++;
				} else {
					$parts[] = $label . ' 失败：' . $res['error'];
					$failed++;
				}
			}
			foreach ($plan['skipped'] as $s) {
				$parts[] = '「' . $s['group'] . '」跳过：' . $s['reason'];
				$skipped++;
			}
			$say('  ' . $who . ' → ' . ($parts === [] ? '（无可导入的岗位）' : implode('；', $parts)));
		}

		return [
			'groups' => count($legacyGroups),
			'users' => count($users),
			'added' => $added,
			'existed' => $existed,
			'skipped' => $skipped,
			'failed' => $failed,
		];
	}
}
