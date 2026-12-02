<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

/**
 * 权限判定（全应用唯一出口）。
 *
 * 「我是谁」由 Role::context($groups, $isAdmin, $rows) 回答；
 * 「我能做什么」全部在这里回答，控制器不再散落 in_array($me['scope'], ...)。
 *
 * 1.32 起一个人可以兼任多个岗位（$me['roles']），这里的每个判定都是
 * 「任一岗位允许即允许」：逐条岗位按它自己的 scope / dept / can 判断。
 * 没有 roles 字段的旧式上下文（单测、手工拼的指派人上下文）当作只有一个岗位，就是它自己。
 *
 * 这样改权限只需要动这一个文件，测试也只需要测这一个文件。
 */
class Policy {

	/**
	 * 上下文里的各岗位（每项都带上 uid，便于 own / self 判断）。
	 *
	 * @return array<int, array>
	 */
	public static function roles(array $me): array {
		$uid = (string)($me['uid'] ?? '');
		$list = $me['roles'] ?? null;
		if (!is_array($list) || $list === []) {
			return [$me];
		}
		$out = [];
		foreach ($list as $r) {
			if (is_array($r)) {
				$out[] = ['uid' => $uid] + $r;
			}
		}
		return $out === [] ? [$me] : $out;
	}

	/**
	 * 任一岗位满足 $fn 即为真。
	 */
	private static function any(array $me, callable $fn): bool {
		foreach (self::roles($me) as $r) {
			if ($fn($r)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 有没有全辖范围的岗位。
	 */
	public static function seesAll(array $me): bool {
		return self::any($me, static fn (array $r): bool => (string)($r['scope'] ?? 'none') === 'root');
	}

	/**
	 * 本人（客户经理口径）岗位所在的三级部门：没有 self 岗位返回空串。
	 */
	public static function selfDept(array $me): string {
		foreach (self::roles($me) as $r) {
			if ((string)($r['scope'] ?? '') === 'self') {
				return (string)($r['dept3'] ?? '');
			}
		}
		return '';
	}

	public static function hasSelfRole(array $me): bool {
		return self::any($me, static fn (array $r): bool => (string)($r['scope'] ?? '') === 'self');
	}

	/**
	 * 项目是否在可见范围内。
	 *
	 * @param array $me  角色上下文
	 * @param array $p   项目
	 */
	public static function canViewProject(array $me, array $p): bool {
		return self::any($me, static fn (array $r): bool => self::viewOne($r, $p));
	}

	private static function viewOne(array $r, array $p): bool {
		$scope = (string)($r['scope'] ?? 'none');
		if ($scope === 'root') {
			return true;
		}
		if ($scope === 'self') {
			return (string)($p['ownerId'] ?? '') !== '' && (string)($p['ownerId'] ?? '') === (string)($r['uid'] ?? '');
		}
		$dept = (string)($p['deptId'] ?? '');
		if ($dept === '') {
			return false;
		}
		if ($scope === 'dept3') {
			return $dept === (string)($r['dept3'] ?? '');
		}
		if ($scope === 'dept2') {
			return Org::level2Of($dept) !== '' && Org::level2Of($dept) === (string)($r['dept2'] ?? '');
		}
		return false;
	}

	/**
	 * 是否可以改这个项目。
	 */
	public static function canEditProject(array $me, array $p): bool {
		return self::any($me, static fn (array $r): bool => self::editOne($r, $p));
	}

	private static function editOne(array $r, array $p): bool {
		$edit = (string)($r['can']['edit'] ?? 'none');
		if ($edit === 'all') {
			return true;
		}
		if ($edit === 'own') {
			return (string)($p['ownerId'] ?? '') !== '' && (string)($p['ownerId'] ?? '') === (string)($r['uid'] ?? '');
		}
		if ($edit === 'dept3' || $edit === 'dept2') {
			return self::inScopeOne($r, (string)($p['deptId'] ?? ''));
		}
		return false;
	}

	/**
	 * 是否可以删除：同一个岗位既要有删的权限，也要有改这个项目的权限。
	 * （兼岗时不拿 A 岗的删除位去配 B 岗的编辑范围。）
	 */
	public static function canDeleteProject(array $me, array $p): bool {
		return self::any($me, static fn (array $r): bool => !empty($r['can']['delete']) && self::editOne($r, $p));
	}

	/**
	 * 部门是否落在自己的管理幅度内（只表达地理范围，不含 owner 语义）。任一岗位覆盖即可。
	 */
	public static function inScope(array $me, string $deptId): bool {
		return self::any($me, static fn (array $r): bool => self::inScopeOne($r, $deptId));
	}

	private static function inScopeOne(array $r, string $deptId): bool {
		if ($deptId === '') {
			return false;
		}
		$scope = (string)($r['scope'] ?? 'none');
		if ($scope === 'root') {
			return true;
		}
		if ($scope === 'dept2') {
			return Org::level2Of($deptId) !== '' && Org::level2Of($deptId) === (string)($r['dept2'] ?? '');
		}
		if ($scope === 'dept3') {
			return $deptId === (string)($r['dept3'] ?? '');
		}
		return false;
	}

	/**
	 * 建 / 改项目时，能不能把项目放到这个部门（任一岗位允许即可）。
	 *
	 * @param string $deptId 空串表示不指定部门
	 */
	public static function canSaveProject(array $me, string $deptId): bool {
		return self::any($me, static function (array $r) use ($deptId): bool {
			$scope = (string)($r['scope'] ?? 'none');
			if ($scope === 'root') {
				return true;
			}
			if ($scope === 'self') {
				// 客户经理只能放到自己所在的三级部门
				return $deptId === '' || $deptId === (string)($r['dept3'] ?? '');
			}
			if ($scope === 'dept2' || $scope === 'dept3') {
				return $deptId !== '' && self::inScopeOne($r, $deptId);
			}
			return false;
		});
	}

	/**
	 * 能不能看到某个成员（团队名单、汇报统计、可指派成员）。
	 *
	 * 成员的部门：$m['depts'] 里的每个 [dept3, dept2]（兼岗的人在几个部门都算），
	 * 没有 depts 时用 $m['dept3'] / $m['dept2']。
	 */
	public static function canSeeMember(array $me, array $m): bool {
		$depts = [];
		if (is_array($m['depts'] ?? null) && $m['depts'] !== []) {
			foreach ($m['depts'] as $d) {
				$depts[] = [(string)($d[0] ?? $d['dept3'] ?? ''), (string)($d[1] ?? $d['dept2'] ?? '')];
			}
		} else {
			$depts[] = [(string)($m['dept3'] ?? ''), (string)($m['dept2'] ?? '')];
		}
		$uid = (string)($m['uid'] ?? '');
		return self::any($me, static function (array $r) use ($depts, $uid): bool {
			$scope = (string)($r['scope'] ?? 'none');
			if ($scope === 'root') {
				return true;
			}
			if ($scope === 'self') {
				return $uid !== '' && $uid === (string)($r['uid'] ?? '');
			}
			foreach ($depts as [$d3, $d2]) {
				if ($scope === 'dept2' && $d2 !== '' && $d2 === (string)($r['dept2'] ?? '')) {
					return true;
				}
				if ($scope === 'dept3' && $d3 !== '' && $d3 === (string)($r['dept3'] ?? '')) {
					return true;
				}
			}
			return false;
		});
	}

	/**
	 * 能不能管理别人的周报（退回、封存）。
	 */
	public static function canManageReports(array $me): bool {
		return self::any($me, static fn (array $r): bool => !empty($r['can']['manage']));
	}

	/**
	 * 能不能改组织与人员配置（组织树、成员池、信审排除组、部门归属）。岗位不在此列，见 canEditRoles。
	 */
	public static function canConfigure(array $me): bool {
		return self::any($me, static fn (array $r): bool => !empty($r['can']['configure']));
	}

	/**
	 * 能不能增删岗位：只有系统管理员（Nextcloud admin 账号）。
	 */
	public static function canEditRoles(array $me): bool {
		return (string)($me['id'] ?? '') === Role::SYSADMIN;
	}

	/**
	 * 能不能建项目 / 导项目。
	 */
	public static function canCreateProject(array $me): bool {
		return self::any($me, static fn (array $r): bool => !empty($r['can']['create']));
	}

	/**
	 * 能不能看团队周报。
	 */
	public static function canViewTeam(array $me): bool {
		return self::any($me, static fn (array $r): bool => !empty($r['can']['team']));
	}

	/**
	 * 某人能不能被指派到这个项目的任务上。
	 *
	 * $assignee 是被指派人的角色上下文（Role::context() 的结果 + uid）；
	 * null 表示此人不在可指派范围（不存在 / 不在成员池 / 在信审排除组 / 管理员账号），
	 * 由控制器 BaseApiController::assigneeContext() 判定。
	 * 系统管理员不参与业务，不可被指派；其余人必须（任一岗位）看得到这个项目。
	 */
	public static function canBeAssigned(?array $assignee, array $p): bool {
		if ($assignee === null || (string)($assignee['uid'] ?? '') === '') {
			return false;
		}
		if ((string)($assignee['id'] ?? '') === Role::SYSADMIN) {
			return false;
		}
		return self::canViewProject($assignee, $p);
	}

	/**
	 * 能不能给周报下结论之外的操作（提任务、指派）。
	 */
	public static function canManageProject(array $me, array $p): bool {
		return self::canEditProject($me, $p);
	}
}
