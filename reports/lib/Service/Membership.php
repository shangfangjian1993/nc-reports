<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

use OCA\MsflReport\AppInfo\Application;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;

/**
 * 人员归属：谁在哪个部门、什么岗位。
 *
 * 底层仍然是 Nextcloud 组，但应用只维护两类组：
 *   部门组  湖北一部 / 湖北业务部        （名字取自组织配置）
 *   岗位组  客户经理 / 区域总监-湖北业务部（名字取自岗位配置）
 *
 * 其他组（成员池、信审组、管理员组、别的应用的组）一律不动。
 * 改过的组名会记在 appconfig 的 managed_groups 里，这样以后在设置页改了
 * 部门名或组名，前台调整时还能把老组清理掉，不会留下两套归属。
 */
class Membership {

	/** 应用动过的组名（JSON 数组） */
	private const KEY_MANAGED = 'managed_groups';

	/** @var array<string, bool>|null 单请求缓存 */
	private static ?array $protectedCache = null;

	/** @var array<string, bool>|null */
	private static ?array $managedCache = null;

	public function __construct(
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private IConfig $config,
	) {
	}

	/**
	 * 成员清单：成员池里的人，加上已经落在部门组/岗位组里的人。
	 * 信审组成员不参与本应用，不列在这里。
	 *
	 * @return array<int, array{uid: string, name: string, dept3: string, dept2: string, deptLabel: string, roleId: string, roleName: string, roleLabel: string, scope: string, scopeLabel: string, inPool: bool, groups: string[], isAdmin: bool}>
	 */
	public function roster(): array {
		$users = [];
		foreach (Settings::staffGroups() as $name) {
			$group = $this->groupManager->get($name);
			if ($group === null) {
				continue;
			}
			foreach ($group->getUsers() as $user) {
				$users[$user->getUID()] = $user;
			}
		}
		foreach ($this->appGroups() as $name) {
			$group = $this->groupManager->get($name);
			if ($group === null) {
				continue;
			}
			foreach ($group->getUsers() as $user) {
				$users[$user->getUID()] = $user;
			}
		}

		$rows = [];
		foreach ($users as $user) {
			if (Role::isExcluded($this->groupManager->getUserGroupIds($user))) {
				continue;
			}
			$state = $this->stateOf($user);
			$rows[] = [
				'uid' => $user->getUID(),
				'name' => $user->getDisplayName(),
				'dept3' => $state['dept3'],
				'dept2' => $state['dept2'],
				'deptLabel' => $state['deptLabel'],
				'roleId' => $state['roleId'],
				'roleName' => $state['roleName'],
				'roleLabel' => $state['roleLabel'],
				'scope' => $state['scope'],
				'scopeLabel' => $state['scopeLabel'],
				'inPool' => $this->inPool($state['groups']),
				'groups' => $state['appGroups'],
				'isAdmin' => $this->groupManager->isAdmin($user->getUID()),
			];
		}
		usort($rows, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
		return $rows;
	}

	/**
	 * 单人归属：部门名 + 岗位。
	 *
	 * dept 传三级 id / 二级 id / 空串；
	 * 传 null 表示「部门不动」，roleId 传 null 表示「岗位不动」，两个都 null 会被拒绝。
	 *
	 * @return array{uid: string, ok: bool, error: string, name: string, dept3: string, dept2: string, deptLabel: string, roleId: string, roleName: string, added: string[], removed: string[], notes: string[]}
	 */
	public function assign(string $uid, ?string $roleId, ?string $dept, string $operator = ''): array {
		$fail = static fn (string $msg): array => [
			'uid' => $uid, 'ok' => false, 'error' => $msg, 'name' => '',
			'dept3' => '', 'dept2' => '', 'deptLabel' => '', 'roleId' => '', 'roleName' => '',
			'added' => [], 'removed' => [], 'notes' => [],
		];

		$user = $this->userManager->get($uid);
		if ($user === null) {
			return $fail('用户不存在：' . $uid);
		}
		$curGroups = $this->groupManager->getUserGroupIds($user);
		if (Role::isExcluded($curGroups)) {
			return $fail('该账号属于信审组，不参与本应用；要做业务请先在 Nextcloud 里把他移出该组');
		}
		$cur = $this->stateOf($user);
		$isAdmin = $this->groupManager->isAdmin($uid);

		// 管理员固定为系统管理员：不靠组，岗位与部门都不在这里调
		if ($isAdmin) {
			return $fail('这是 Nextcloud 管理员账号，固定为系统管理员，不参与人员归属调整');
		}

		$wantRole = $roleId === null ? $cur['roleId'] : trim($roleId);
		if ($wantRole !== '' && $wantRole !== Role::NONE && !in_array($wantRole, Settings::ROLE_IDS, true)) {
			return $fail('没有这个岗位：' . $wantRole);
		}
		// 不给自己改岗位，避免把最后一个能配置的人改瞎
		if ($operator !== '' && $operator === $uid && $roleId !== null && $wantRole !== $cur['roleId']) {
			return $fail('不能在这里改自己的岗位，请让另一位管理员或总经理操作');
		}

		$scope = $wantRole === '' ? 'none' : Role::scopeOf($wantRole);
		$notes = [];

		$dept = $dept === null ? null : trim($dept);
		if ($dept === null) {
			$dept3 = $cur['dept3'];
			$dept2 = $cur['dept2'];
		} elseif ($dept === '') {
			$dept3 = '';
			$dept2 = '';
		} elseif (Org::isValidLeaf($dept)) {
			$dept3 = $dept;
			$dept2 = Org::level2Of($dept);
		} elseif (Org::level2Name($dept) !== '') {
			$dept3 = '';
			$dept2 = $dept;
		} else {
			return $fail('部门不存在：' . $dept . '（可能刚被删掉，刷新页面再试）');
		}

		// 按岗位口径收敛部门：本部跨部门，总监到省，主管与客户经理到部
		if ($scope === 'root') {
			if ($dept3 !== '' || $dept2 !== '') {
				$notes[] = '「' . Role::roleName($wantRole) . '」是跨部门岗位，已清空部门归属';
			}
			$dept3 = '';
			$dept2 = '';
		} elseif ($scope === 'dept2') {
			if ($dept2 === '') {
				return $fail('「' . Role::roleName($wantRole) . '」要指定到哪个省');
			}
			if ($dept3 !== '') {
				$notes[] = '「' . Role::roleName($wantRole) . '」按省管理，已归到 ' . Org::level2Name($dept2);
			}
			$dept3 = '';
		} elseif ($scope === 'dept3' || $scope === 'self') {
			if ($dept3 === '') {
				return $fail('「' . Role::roleName($wantRole) . '」要指定到具体三级部门');
			}
		}

		$deptName = Org::groupName($dept3, $dept2);
		$targets = [];
		if ($deptName !== '') {
			$targets[] = $deptName;
		}
		if ($wantRole !== '' && $wantRole !== Role::NONE) {
			$roleGroup = Settings::groupOf($wantRole);
			if ($roleGroup === '') {
				return $fail('岗位「' . Role::roleName($wantRole) . '」还没配置组名，先去上面的「岗位与组名」补一个');
			}
			if ($deptName !== '' && ($scope === 'dept2' || $scope === 'dept3')) {
				// 与设置页「建议建的组」保持一致：区域总监-湖北业务部 / 业务主管-湖北一部
				$targets[] = $roleGroup . '-' . $deptName;
			} else {
				$targets[] = $roleGroup;
			}
		}
		$targets = array_values(array_unique(array_filter($targets, static fn (string $v): bool => $v !== '')));
		if ($targets === []) {
			return $fail('部门和岗位都没选，没法调');
		}

		$added = [];
		$removed = [];
		$errors = [];

		// 先加后删：中途出错也不会让人短暂失去所有组
		foreach ($targets as $name) {
			$res = $this->ensureGroup($name);
			if ($res['group'] === null) {
				$errors[] = $res['error'];
				continue;
			}
			if (!$res['group']->inGroup($user)) {
				try {
					$res['group']->addUser($user);
					$added[] = $name;
				} catch (\Throwable $e) {
					$errors[] = '加入「' . $name . '」失败：' . $e->getMessage();
				}
			}
			$this->remember($name);
		}

		$keep = [];
		foreach ($targets as $name) {
			$keep[Settings::norm($name)] = true;
		}
		$protected = $this->protectedNorm();
		foreach ($cur['groups'] as $group) {
			$key = Settings::norm((string)$group);
			if ($key === '' || isset($keep[$key]) || isset($protected[$key])) {
				continue;
			}
			if (!$this->isAppGroup((string)$group)) {
				continue;
			}
			$obj = $this->groupManager->get((string)$group);
			if ($obj === null || !$obj->inGroup($user)) {
				continue;
			}
			try {
				$obj->removeUser($user);
				$removed[] = (string)$group;
			} catch (\Throwable $e) {
				$errors[] = '退出「' . $group . '」失败：' . $e->getMessage();
			}
		}

		// 不在成员池的人顺手放进成员池，否则调完还是进不了应用
		if (!$this->inPool($cur['groups'])) {
			$poolName = Settings::staffGroups()[0] ?? '';
			if ($poolName !== '') {
				$pool = $this->ensureGroup($poolName);
				if ($pool['group'] !== null && !$pool['group']->inGroup($user)) {
					try {
						$pool['group']->addUser($user);
						$added[] = $poolName;
						$notes[] = '顺手加进了成员池「' . $poolName . '」';
					} catch (\Throwable $e) {
						$errors[] = '加入成员池失败：' . $e->getMessage();
					}
				}
			}
		}

		$deptLabel = Role::deptLabelOf($wantRole, $dept3, $dept2);

		return [
			'uid' => $uid,
			'ok' => $errors === [],
			'error' => implode('；', $errors),
			'name' => $user->getDisplayName(),
			'dept3' => $dept3,
			'dept2' => $dept2,
			'deptLabel' => $deptLabel,
			'roleId' => $wantRole,
			'roleName' => $wantRole === '' ? $cur['roleName'] : Role::roleName($wantRole),
			'added' => $added,
			'removed' => $removed,
			'notes' => $notes,
		];
	}

	/**
	 * 当前归属：部门、岗位、数据范围。
	 *
	 * @return array{groups: string[], appGroups: string[], dept3: string, dept2: string, deptLabel: string, roleId: string, roleName: string, roleLabel: string, scope: string, scopeLabel: string}
	 */
	public function stateOf(IUser $user): array {
		$groups = $this->groupManager->getUserGroupIds($user);

		// 管理员直接是系统管理员（与页面上的角色判定保持一致）
		$role = Role::context($groups, $this->groupManager->isAdmin($user->getUID()));

		$appGroups = [];
		foreach ($groups as $group) {
			if ($this->isAppGroup((string)$group)) {
				$appGroups[] = (string)$group;
			}
		}

		return [
			'groups' => $groups,
			'appGroups' => $appGroups,
			'dept3' => $role['dept3'],
			'dept2' => $role['dept2'],
			'deptLabel' => $role['deptLabel'],
			'roleId' => $role['id'],
			'roleName' => $role['name'],
			'roleLabel' => $role['label'],
			'scope' => $role['scope'],
			'scopeLabel' => $role['scopeLabel'],
		];
	}

	/**
	 * 清掉静态缓存。
	 *
	 * 缓存里存的是「按当前配置算出来的不许动的组」和「应用动过的组名」，
	 * 配置改了或单元测试之间要重置，否则拿到的是上一份配置的旧值。
	 */
	public static function flush(): void {
		self::$protectedCache = null;
		self::$managedCache = null;
	}

	/**
	 * @param string[] $groups
	 */
	public function inPool(array $groups): bool {
		$mine = array_map([Settings::class, 'norm'], $groups);
		foreach (Settings::staffGroups() as $name) {
			if (in_array(Settings::norm($name), $mine, true)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 这个组是不是应用在管的（部门组 / 岗位组 / 曾经改过的组）。
	 */
	public function isAppGroup(string $group): bool {
		if (Org::matchDept($group) !== null || Role::groupRole($group) !== null) {
			return true;
		}
		$managed = $this->managed();
		return isset($managed[Settings::norm($group)]);
	}

	/**
	 * 配置里推荐的组名（部门组 + 岗位组，含「岗位-部门」组合），用于扫描成员。
	 *
	 * @return string[]
	 */
	public function appGroups(): array {
		$out = [];
		foreach (Org::tree() as $l2) {
			$out[] = $l2['name'];
			foreach ($l2['children'] as $l3) {
				$out[] = $l3['name'];
			}
		}
		foreach (Role::groupPlan() as $row) {
			$out[] = $row['group'];
		}
		foreach ($this->managed() as $name => $_) {
			$out[] = $name;
		}
		return array_values(array_unique(array_filter($out, static fn (string $v): bool => $v !== '')));
	}

	/**
	 * @return array{group: \OCP\IGroup|null, error: string}
	 */
	private function ensureGroup(string $name): array {
		$group = $this->groupManager->get($name);
		if ($group !== null) {
			return ['group' => $group, 'error' => ''];
		}
		try {
			$group = $this->groupManager->createGroup($name);
		} catch (\Throwable $e) {
			return ['group' => null, 'error' => '建组「' . $name . '」失败：' . $e->getMessage()];
		}
		if ($group === null) {
			return ['group' => null, 'error' => '建组「' . $name . '」失败'];
		}
		return ['group' => $group, 'error' => ''];
	}

	/**
	 * 记一下应用动过的组名，配置改名后还能清理。
	 */
	private function remember(string $name): void {
		$key = Settings::norm($name);
		$managed = $this->managed();
		if (isset($managed[$key])) {
			return;
		}
		$managed[$key] = $name;
		self::$managedCache = $managed;
		$this->config->setAppValue(
			Application::APP_ID,
			self::KEY_MANAGED,
			(string)json_encode(array_values($managed), JSON_UNESCAPED_UNICODE)
		);
	}

	/**
	 * @return array<string, string> 归一化组名 => 原始组名
	 */
	private function managed(): array {
		if (self::$managedCache !== null) {
			return self::$managedCache;
		}
		$out = [];
		$raw = (string)$this->config->getAppValue(Application::APP_ID, self::KEY_MANAGED, '');
		if ($raw !== '' && $raw !== 'null') {
			$list = json_decode($raw, true);
			if (is_array($list)) {
				foreach ($list as $name) {
					$name = trim((string)$name);
					if ($name !== '') {
						$out[Settings::norm($name)] = $name;
					}
				}
			}
		}
		self::$managedCache = $out;
		return self::$managedCache;
	}

	/**
	 * 绝对不动的组：成员池、信审组、管理员组。
	 *
	 * @return array<string, bool>
	 */
	private function protectedNorm(): array {
		if (self::$protectedCache !== null) {
			return self::$protectedCache;
		}
		$out = ['admin' => true];
		$names = Settings::staffGroups();
		if (Settings::creditDept() !== '') {
			$names[] = Settings::creditDept();
		}
		foreach ($names as $name) {
			$out[Settings::norm($name)] = true;
		}
		self::$protectedCache = $out;
		return self::$protectedCache;
	}
}
