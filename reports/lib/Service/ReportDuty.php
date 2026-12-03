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
 *   - deptGaps()  概览「按部门看」的差额（1.32.2：省、部两级不再相加，见方法说明）。
 * 「已交」只认 ReportLock::isHandedIn()（正式提交过）：草稿不算已交，业绩也不计入合计（handedInReports / weekStats，1.32.2）。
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

	/**
	 * 本周已交的 uid（ReportLock::isHandedIn：正式提交、已封存、已退回；草稿不算）。
	 *
	 * @param iterable<\OCA\MsflReport\Db\Report> $reports
	 * @return string[]
	 */
	public static function handedInUids(iterable $reports): array {
		$out = [];
		foreach ($reports as $r) {
			if (ReportLock::isHandedIn($r)) {
				$out[] = (string)$r->getUserId();
			}
		}
		return $out;
	}

	/**
	 * 只留正式提交过的周报（ReportLock::isHandedIn）。业绩合计（本周投放 / 起租 / 审批 / 拜访、
	 * 部门看板、目标达成率、环比）都先过这一道：从没提交过的草稿不计入任何合计（1.32.2，草稿作废）。
	 *
	 * @param iterable<\OCA\MsflReport\Db\Report> $reports
	 * @return array<int, \OCA\MsflReport\Db\Report>
	 */
	public static function handedInReports(iterable $reports): array {
		$out = [];
		foreach ($reports as $r) {
			if (ReportLock::isHandedIn($r)) {
				$out[] = $r;
			}
		}
		return $out;
	}

	/**
	 * 本周业绩汇总（概览「本周业绩」与环比）：只加正式提交过的周报，草稿不算。
	 *
	 * @param iterable<\OCA\MsflReport\Db\Report> $reports
	 * @return array{invest: int, lease: int, approve: int, visit: int, nextLease: int, nextLeaseAmount: int, reporters: int}
	 */
	public static function weekStats(iterable $reports): array {
		$out = [
			'invest' => 0, 'lease' => 0, 'approve' => 0, 'visit' => 0,
			'nextLease' => 0, 'nextLeaseAmount' => 0, 'reporters' => 0,
		];
		foreach (self::handedInReports($reports) as $r) {
			$out['invest'] += (int)$r->getInvestAmount();
			$out['lease'] += (int)$r->getLeaseCount();
			$out['approve'] += (int)$r->getApproveCount();
			$out['visit'] += (int)$r->getVisitCount();
			$out['nextLease'] += (int)$r->getNextLeaseCount();
			$out['nextLeaseAmount'] += (int)$r->getNextLeaseAmount();
			$out['reporters']++;
		}
		return $out;
	}

	/**
	 * 按部门汇总本周业绩与已交人数（部门看板与目标达成率共用，1.32.4）。
	 *
	 * 每个成员按其部门（三级部门 dept3、省 dept2；没有部门落在 ''）计一次：
	 * 省行 = 本省合计（含下属各部），三级部门行只是明细，两层不相加。
	 * 只认正式提交过的周报（ReportLock::isHandedIn）；submitted 只数需要写周报的人（与 due 同口径）。
	 * 名单外的人的周报不计。调用方先用 dueReportsOf 筛过（1.32.5 / 1.33.0 口径：不写周报岗位的历史周报
	 * 不计入任何业绩合计），所以这里的业绩数字也只含需要写周报的人。
	 *
	 * @param array<int, array> $members staffMembers() 的行（uid / dept2 / dept3 / mustReport）
	 * @param iterable<\OCA\MsflReport\Db\Report> $reports
	 * @return array<string, array{submitted: int, weekInvest: int, weekLease: int}>
	 */
	public static function deptInvest(array $members, iterable $reports): array {
		$byUid = [];
		foreach ($members as $m) {
			$byUid[(string)$m['uid']] = $m;
		}
		$out = [];
		foreach ($reports as $r) {
			$m = $byUid[(string)$r->getUserId()] ?? null;
			if ($m === null || !ReportLock::isHandedIn($r)) {
				continue;
			}
			$counts = self::isDue($m) ? 1 : 0;
			$keys = [(string)($m['dept2'] ?? '')];
			$leaf = (string)($m['dept3'] ?? '');
			if ($leaf !== '') {
				$keys[] = $leaf;
			}
			foreach ($keys as $k) {
				$out[$k] ??= ['submitted' => 0, 'weekInvest' => 0, 'weekLease' => 0];
				$out[$k]['submitted'] += $counts;
				$out[$k]['weekInvest'] += (int)$r->getInvestAmount();
				$out[$k]['weekLease'] += (int)$r->getLeaseCount();
			}
		}
		return $out;
	}

	/**
	 * 只留「需要写周报的人」（isDue）的周报。1.32.5 定的口径：gm / director / channel / ops / sysadmin
	 * 的历史周报不计入任何业绩合计。概览（本周 / 环比 / 部门看板 / 全辖达成率分子）与团队周报都走这里，
	 * 保证两页的本周投放一致（1.33.0 补：1.32.5 只改了概览，团队周报仍算进总监的周报）。
	 *
	 * @param array<int, array> $members staffMembers() 的行（uid / mustReport）
	 * @param iterable<\OCA\MsflReport\Db\Report> $reports
	 * @return \OCA\MsflReport\Db\Report[]
	 */
	public static function dueReportsOf(array $members, iterable $reports): array {
		$keep = [];
		foreach ($members as $m) {
			if (self::isDue($m)) {
				$keep[(string)$m['uid']] = true;
			}
		}
		$out = [];
		foreach ($reports as $r) {
			if (isset($keep[(string)$r->getUserId()])) {
				$out[] = $r;
			}
		}
		return $out;
	}

	/**
	 * 只留名单里的人（及本人）的周报：概览业绩、团队周报页业绩都先过这一道（1.32.4 起两处同一口径）。
	 *
	 * @param array<int, array> $members
	 * @param iterable<\OCA\MsflReport\Db\Report> $reports
	 * @return array<int, \OCA\MsflReport\Db\Report>
	 */
	public static function reportsOf(array $members, iterable $reports, string $selfUid = ''): array {
		$keep = array_fill_keys(array_map(static fn (array $m): string => (string)$m['uid'], $members), true);
		if ($selfUid !== '') {
			$keep[$selfUid] = true;
		}
		$out = [];
		foreach ($reports as $r) {
			if (isset($keep[(string)$r->getUserId()])) {
				$out[] = $r;
			}
		}
		return $out;
	}

	/**
	 * 概览「按部门看」：谁还没交，按省分组、省下列三级部门。
	 *
	 * 部门看板的省级行本身就是本省合计（已包含下属各部的人），所以：
	 *   - 每个省（含「未分配部门」）各自独立：差 = 本省应交 - 本省已交；
	 *   - 三级部门只作为省下的明细列出，不与省行相加；
	 *   - 总差额只按省一层累加（每个成员只落在一个省行里，等于 应交 - 已交）。
	 * 1.32.1 及以前前端把省、部两层的差都加进总数，staging 上显示「差 15 人」，实际只差 8 人。
	 *
	 * @param array<int, array> $depts deptBoard() 的行（id / name / level / parent / members / due / submitted）
	 * @return array{gap: int, groups: array<int, array{id: string, name: string, due: int, submitted: int, gap: int, children: array<int, array{id: string, name: string, due: int, submitted: int, gap: int}>}>}
	 */
	public static function deptGaps(array $depts): array {
		$row = static function (array $d): array {
			$due = (int)($d['due'] ?? ($d['members'] ?? 0));
			$done = min($due, (int)($d['submitted'] ?? 0));
			return [
				'id' => (string)($d['id'] ?? ''),
				'name' => (string)($d['name'] ?? ''),
				'due' => $due,
				'submitted' => $done,
				'gap' => $due - $done,
			];
		};
		$groups = [];
		$children = [];
		foreach ($depts as $d) {
			$level = (int)($d['level'] ?? 0);
			if ($level === 2) {
				$groups[(string)($d['id'] ?? '')] = $row($d);
			} elseif ($level === 3) {
				$children[(string)($d['parent'] ?? '')][] = $row($d);
			}
		}
		$out = [];
		$gap = 0;
		foreach ($groups as $id => $g) {
			if ($g['gap'] <= 0) {
				continue;
			}
			$gap += $g['gap'];
			$g['children'] = array_values(array_filter($children[$id] ?? [], static fn (array $c): bool => $c['gap'] > 0));
			$out[] = $g;
		}
		return ['gap' => $gap, 'groups' => $out];
	}
}
