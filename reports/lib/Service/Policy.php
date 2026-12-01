<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

/**
 * 权限判定（全应用唯一出口）。
 *
 * 「我是谁」由 Role::context($groups, $isAdmin) 回答；
 * 「我能做什么」全部在这里回答，控制器不再散落 in_array($me['scope'], ...)。
 *
 * 这样改权限只需要动这一个文件，测试也只需要测这一个文件。
 */
class Policy {

	/**
	 * 项目是否在可见范围内。
	 *
	 * @param array $me  角色上下文
	 * @param array $p   项目
	 */
	public static function canViewProject(array $me, array $p): bool {
		$scope = (string)($me['scope'] ?? 'none');
		if ($scope === 'root') {
			return true;
		}
		if ($scope === 'self') {
			return (string)($p['ownerId'] ?? '') === (string)($me['uid'] ?? '');
		}
		$dept = (string)($p['deptId'] ?? '');
		if ($dept === '') {
			return false;
		}
		if ($scope === 'dept3') {
			return $dept === (string)($me['dept3'] ?? '');
		}
		if ($scope === 'dept2') {
			return Org::level2Of($dept) === (string)($me['dept2'] ?? '');
		}
		return false;
	}

	/**
	 * 是否可以改这个项目。
	 */
	public static function canEditProject(array $me, array $p): bool {
		$edit = (string)($me['can']['edit'] ?? 'none');
		if ($edit === 'all') {
			return true;
		}
		if ($edit === 'own') {
			return (string)($p['ownerId'] ?? '') === (string)($me['uid'] ?? '');
		}
		if ($edit === 'dept3' || $edit === 'dept2') {
			return self::inScope($me, (string)($p['deptId'] ?? ''));
		}
		return false;
	}

	/**
	 * 是否可以删除：既要有删的权限，也要有改的权限。
	 */
	public static function canDeleteProject(array $me, array $p): bool {
		return !empty($me['can']['delete']) && self::canEditProject($me, $p);
	}

	/**
	 * 部门是否落在自己的管理幅度内（只表达地理范围，不含 owner 语义）。
	 */
	public static function inScope(array $me, string $deptId): bool {
		if ($deptId === '') {
			return false;
		}
		$scope = (string)($me['scope'] ?? 'none');
		if ($scope === 'root') {
			return true;
		}
		if ($scope === 'dept2') {
			return Org::level2Of($deptId) === (string)($me['dept2'] ?? '');
		}
		if ($scope === 'dept3') {
			return $deptId === (string)($me['dept3'] ?? '');
		}
		return false;
	}

	/**
	 * 建 / 改项目时，能不能把项目放到这个部门。
	 *
	 * @param string $deptId 空串表示不指定部门
	 */
	public static function canSaveProject(array $me, string $deptId): bool {
		$scope = (string)($me['scope'] ?? 'none');
		if ($scope === 'root') {
			return true;
		}
		if ($scope === 'self') {
			// 客户经理只能放到自己所在的三级部门
			return $deptId === '' || $deptId === (string)($me['dept3'] ?? '');
		}
		if ($scope === 'dept2' || $scope === 'dept3') {
			return $deptId !== '' && self::inScope($me, $deptId);
		}
		return false;
	}

	/**
	 * 能不能看到某个成员（团队名单、汇报统计、可指派成员）。
	 */
	public static function canSeeMember(array $me, array $m): bool {
		return match ((string)($me['scope'] ?? 'none')) {
			'root' => true,
			'dept2' => ($m['dept2'] ?? '') !== '' && $m['dept2'] === ($me['dept2'] ?? ''),
			'dept3' => ($m['dept3'] ?? '') !== '' && $m['dept3'] === ($me['dept3'] ?? ''),
			'self' => ($m['uid'] ?? '') === ($me['uid'] ?? ''),
			default => false,
		};
	}

	/**
	 * 能不能管理别人的周报（退回、封存）。
	 */
	public static function canManageReports(array $me): bool {
		return !empty($me['can']['manage']);
	}

	/**
	 * 能不能改组织与人员配置。
	 */
	public static function canConfigure(array $me): bool {
		return !empty($me['can']['configure']);
	}

	/**
	 * 能不能建项目 / 导项目。
	 */
	public static function canCreateProject(array $me): bool {
		return !empty($me['can']['create']);
	}

	/**
	 * 能不能看团队周报。
	 */
	public static function canViewTeam(array $me): bool {
		return !empty($me['can']['team']);
	}

	/**
	 * 某人能不能被指派到这个项目的任务上。
	 *
	 * $assignee 是被指派人的角色上下文（Role::context() 的结果 + uid）；
	 * null 表示此人不在可指派范围（不存在 / 不在成员池 / 在信审排除组 / 管理员账号），
	 * 由控制器 BaseApiController::assigneeContext() 判定。
	 * 系统管理员不参与业务，不可被指派；其余人必须看得到这个项目。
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
