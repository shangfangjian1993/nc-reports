<?php

declare(strict_types=1);

namespace OCA\MsflReport\Command;

use OCA\MsflReport\Service\LegacyRoleGroups;
use OCA\MsflReport\Service\Membership;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\RoleStore;
use OCP\IGroupManager;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * 一次性导入：1.31 的岗位组 → 1.32 的岗位表。
 *
 *   occ reports:roles:import --dry-run   只打印 uid → 岗位(范围) 对照，不写表
 *   occ reports:roles:import             写表（幂等：已有的记录不重复写）
 *
 * 按旧组解析逻辑（LegacyRoleGroups，与 1.31.7 Role::parseGroup/deptFor 一致）把每个能识别的
 * 岗位组都导成一条岗位记录（兼岗）；范围落不到合规值的列为「跳过」。
 * Nextcloud 管理员（系统管理员，不进表）与信审排除组成员不导。
 * 旧岗位组本身不删：回滚到 1.31.7 还要用，用户确认后再在 Nextcloud 里删。
 * 每条写入的记录都记审计（entity=role，操作人 occ）。
 */
class ImportRoles extends Command {

	public function __construct(
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private RoleStore $roleStore,
		private Membership $membership,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('reports:roles:import')
			->setDescription('把 1.31 的岗位组导入 1.32 岗位表（每个能识别的岗位组一条，可兼岗；幂等）')
			->addOption('dry-run', null, InputOption::VALUE_NONE, '只打印 uid → 岗位(范围) 对照，不写表');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$dry = (bool)$input->getOption('dry-run');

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

		$output->writeln(($dry ? '[dry-run] ' : '') . '旧岗位组 ' . count($legacyGroups) . ' 个，涉及 ' . count($users) . ' 人');

		$added = 0;
		$existed = 0;
		$skipped = 0;
		$failed = 0;
		foreach ($users as $uid => $user) {
			$uid = (string)$uid;
			$groups = $this->groupManager->getUserGroupIds($user);
			$who = $uid . '（' . $user->getDisplayName() . '）';
			if ($this->groupManager->isAdmin($uid)) {
				$output->writeln('  ' . $who . ' → 跳过：Nextcloud 管理员固定为系统管理员，不进岗位表');
				$skipped++;
				continue;
			}
			if (Role::isExcluded($groups)) {
				$output->writeln('  ' . $who . ' → 跳过：在信审排除组');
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
				$res = $this->membership->addRole($uid, $row['roleId'], $row['dept'], 'occ');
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
			$output->writeln('  ' . $who . ' → ' . ($parts === [] ? '（无可导入的岗位）' : implode('；', $parts)));
		}

		$output->writeln(($dry ? '[dry-run] 将新增 ' : '新增 ') . $added . ' 条，已有 ' . $existed . ' 条，跳过 ' . $skipped
			. ' 项' . ($failed ? '，失败 ' . $failed . ' 条' : ''));
		if (!$dry) {
			$output->writeln('旧岗位组未删除（回滚 1.31.7 需要）；确认无误后可在 Nextcloud 里手工删除，设置页体检会列出来。');
		}
		return $failed > 0 ? 1 : 0;
	}
}
