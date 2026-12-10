<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

use OCA\MsflReport\AppInfo\Application;
use OCA\MsflReport\Db\Audit;
use OCA\MsflReport\Db\AuditMapper;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;

/**
 * 人员归属：谁在哪个部门（Nextcloud 部门组）、兼哪些岗位（岗位表 msfl_roles）。
 *
 * 1.32 起：
 *   部门组  湖北一部 / 湖北业务部（名字取自组织配置）——仍由这里加 / 退；
 *   岗位    存岗位表，逐条增删（addRole / removeRole），只有系统管理员能改（控制器 403 把关），
 *           每次增删都写审计；不再创建、加入或删除任何「岗位-部门」组。
 *
 * 其他组（成员池、信审组、管理员组、旧岗位组、别的应用的组）一律不动。
 * 1.32.5 起体检不再列「残留的旧岗位组」（生产已于 12-02 删除，岗位组名配置与导入命令已删）。
 * 注意：managed_groups 里若记着旧岗位组名，isDeptGroup 会把它当老部门组（1.32.5 去掉了排除），调部门时会被退出。
 * 改过的部门组名记在 appconfig 的 managed_groups 里，改名后还能把老部门组清理掉。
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
		private RoleStore $roleStore,
		private AuditMapper $auditMapper,
	) {
	}

	/**
	 * 成员清单：成员池里的人、部门组里的人、岗位表里有记录的人。
	 * 信审组成员不参与本应用，不列在这里。
	 *
	 * dept3 / dept2 / deptLabel 是「部门归属」（部门组）；岗位看 roles（每条带 rowId / 范围），
	 * roleId / roleName / scope 是主岗（兼容旧前端与统计）。
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function roster(): array {
		$users = [];
		foreach (array_merge(Settings::staffGroups(), $this->appGroups()) as $name) {
			$group = $this->groupManager->get($name);
			if ($group === null) {
				continue;
			}
			foreach ($group->getUsers() as $user) {
				$users[$user->getUID()] = $user;
			}
		}
		foreach (array_keys($this->roleStore->all()) as $uid) {
			if (!isset($users[(string)$uid])) {
				$user = $this->userManager->get((string)$uid);
				if ($user !== null) {
					$users[$user->getUID()] = $user;
				}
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
				'roles' => $state['roles'],
				'inPool' => $this->inPool($state['groups']),
				'groups' => $state['appGroups'],
				'isAdmin' => $this->groupManager->isAdmin($user->getUID()),
				// 停用的账号仍然列出来：要能看到他名下的项目/周报，否则离职时没人接手
				'isEnabled' => $user->isEnabled(),
			];
			$rows[count($rows) - 1]['needsDept'] = self::needsDept($rows[count($rows) - 1]);
		}
		usort($rows, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
		return $rows;
	}

	/**
	 * 调整部门归属：只动部门组（三级 id / 二级 id / 空串 = 移出所有部门组）。岗位不在这里改。
	 *
	 * @return array{uid: string, ok: bool, error: string, name: string, dept3: string, dept2: string, deptLabel: string, added: string[], removed: string[], notes: string[]}
	 */
	public function assignDept(string $uid, string $dept, string $operator = ''): array {
		$fail = static fn (string $msg): array => [
			'uid' => $uid, 'ok' => false, 'error' => $msg, 'name' => '',
			'dept3' => '', 'dept2' => '', 'deptLabel' => '',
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
		if ($this->groupManager->isAdmin($uid)) {
			return $fail('这是 Nextcloud 管理员账号，固定为系统管理员，不参与人员归属调整');
		}

		$dept = trim($dept);
		$notes = [];
		if ($dept === '') {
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

		$target = Org::groupName($dept3, $dept2);
		$added = [];
		$removed = [];
		$errors = [];

		// 先加后删：中途出错也不会让人短暂失去所有组
		if ($target !== '') {
			$res = $this->ensureGroup($target);
			if ($res['group'] === null) {
				$errors[] = $res['error'];
			} else {
				if (!$res['group']->inGroup($user)) {
					try {
						$res['group']->addUser($user);
						$added[] = $target;
					} catch (\Throwable $e) {
						$errors[] = '加入「' . $target . '」失败：' . $e->getMessage();
					}
				}
				$this->remember($target);
			}
		}

		$keep = $target !== '' ? [Settings::norm($target) => true] : [];
		$protected = $this->protectedNorm();
		foreach ($curGroups as $group) {
			$group = (string)$group;
			$key = Settings::norm($group);
			if ($key === '' || isset($keep[$key]) || isset($protected[$key]) || !$this->isDeptGroup($group)) {
				continue;
			}
			$obj = $this->groupManager->get($group);
			if ($obj === null || !$obj->inGroup($user)) {
				continue;
			}
			try {
				$obj->removeUser($user);
				$removed[] = $group;
			} catch (\Throwable $e) {
				$errors[] = '退出「' . $group . '」失败：' . $e->getMessage();
			}
		}

		// 不在成员池的人顺手放进成员池，否则调完还是进不了应用
		if (!$this->inPool($curGroups)) {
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

		return [
			'uid' => $uid,
			'ok' => $errors === [],
			'error' => implode('；', $errors),
			'name' => $user->getDisplayName(),
			'dept3' => $dept3,
			'dept2' => $dept2,
			'deptLabel' => $dept3 !== '' ? Org::leafName($dept3) : ($dept2 !== '' ? Org::level2Name($dept2) : Org::unassigned()),
			'added' => $added,
			'removed' => $removed,
			'notes' => $notes,
		];
	}

	/**
	 * 加一条岗位（岗位 + 范围）。调用方负责确认操作人是系统管理员。
	 *
	 * @return array{ok: bool, error: string, uid: string, row: array|null, label: string}
	 */
	public function addRole(string $uid, string $roleId, string $dept, string $operator = ''): array {
		$fail = static fn (string $msg): array => ['ok' => false, 'error' => $msg, 'uid' => $uid, 'row' => null, 'label' => ''];
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return $fail('用户不存在：' . $uid);
		}
		$uid = $user->getUID();
		if ($this->groupManager->isAdmin($uid)) {
			return $fail('这是 Nextcloud 管理员账号，固定为系统管理员，不分配业务岗位');
		}
		if (Role::isExcluded($this->groupManager->getUserGroupIds($user))) {
			return $fail('该账号属于信审组，不参与本应用，不能分配岗位');
		}
		if ($operator !== '' && $operator === $uid) {
			return $fail('不能给自己改岗位');
		}
		$res = $this->roleStore->add($uid, trim($roleId), trim($dept), $operator);
		if (!$res['ok']) {
			return $fail($res['error']);
		}
		$row = $res['row'];
		$label = Role::entryLabel($row['roleId'], $row['dept']);
		$this->audit((int)$row['id'], Audit::ACTION_CREATE, $operator, $uid . ' + ' . $label);
		return ['ok' => true, 'error' => '', 'uid' => $uid, 'row' => $row, 'label' => $label];
	}

	/**
	 * 删一条岗位。调用方负责确认操作人是系统管理员。
	 *
	 * @return array{ok: bool, error: string, uid: string, row: array|null, label: string}
	 */
	public function removeRole(int $id, string $operator = ''): array {
		$row = $this->roleStore->find($id);
		if ($row === null) {
			return ['ok' => false, 'error' => '岗位记录不存在（可能已被删除，刷新再试）', 'uid' => '', 'row' => null, 'label' => ''];
		}
		if ($operator !== '' && $operator === $row['uid']) {
			return ['ok' => false, 'error' => '不能给自己改岗位', 'uid' => $row['uid'], 'row' => $row, 'label' => ''];
		}
		$this->roleStore->remove($id);
		$label = Role::entryLabel($row['roleId'], $row['dept']);
		$this->audit($id, Audit::ACTION_DELETE, $operator, $row['uid'] . ' - ' . $label);
		return ['ok' => true, 'error' => '', 'uid' => $row['uid'], 'row' => $row, 'label' => $label];
	}

	/**
	 * 当前归属：部门组、岗位（各条 + 主岗）、数据范围。
	 *
	 * @return array<string, mixed>
	 */
	public function stateOf(IUser $user): array {
		$groups = $this->groupManager->getUserGroupIds($user);
		$uid = $user->getUID();
		$isAdmin = $this->groupManager->isAdmin($uid);

		// 管理员直接是系统管理员（与页面上的角色判定保持一致）
		$role = Role::context($groups, $isAdmin, $this->roleStore->forUser($uid));
		$org = Org::fromGroups($groups);

		$appGroups = [];
		foreach ($groups as $group) {
			if ($this->isDeptGroup((string)$group)) {
				$appGroups[] = (string)$group;
			}
		}

		$roles = [];
		foreach ($role['roles'] as $r) {
			$roles[] = [
				'rowId' => (int)($r['rowId'] ?? 0),
				'id' => $r['id'],
				'name' => $r['name'],
				'scope' => $r['scope'],
				'dept' => (string)($r['dept'] ?? ''),
				'dept3' => $r['dept3'],
				'dept2' => $r['dept2'],
				'label' => $r['id'] === Role::SYSADMIN ? '系统管理员' : (!empty($r['implicit'])
					? '客户经理（成员池默认）' : Role::entryLabel($r['id'], (string)($r['dept'] ?? ''))),
				'implicit' => !empty($r['implicit']),
			];
		}

		$cross = $role['scope'] === 'root';
		if ($org['dept3'] !== '') {
			$deptLabel = Org::leafName($org['dept3']);
		} elseif ($org['dept2'] !== '') {
			$deptLabel = Org::level2Name($org['dept2']);
		} else {
			$deptLabel = $cross ? Org::root() : Org::unassigned();
		}

		return [
			'groups' => $groups,
			'appGroups' => $appGroups,
			'dept3' => $org['dept3'],
			'dept2' => $org['dept3'] !== '' ? Org::level2Of($org['dept3']) : $org['dept2'],
			'deptLabel' => $deptLabel,
			'roleId' => $role['id'],
			'roleName' => count($roles) > 1 ? $role['name'] . ' 等 ' . count($roles) . ' 岗' : $role['name'],
			'roleLabel' => $role['label'],
			'scope' => $role['scope'],
			'scopeLabel' => count($roles) > 1 ? '多岗并集' : $role['scopeLabel'],
			'roles' => $roles,
		];
	}

	/**
	 * 「未归部门」的唯一口径（1.32.4：设置页向导、人员归属统计与筛选、当前影响、体检原来是三套算法，
	 * 同一批人显示 4 / 5 不等）：在成员池、不是 Nextcloud 管理员、没有任何部门组，
	 * 且不是「只担任全辖岗位」（总经理 / 助理 / 运营 / 渠道不需要部门）。
	 *
	 * @param array $m roster() 的一行（isAdmin / inPool / dept3 / dept2 / roles）
	 */
	public static function needsDept(array $m): bool {
		if (!empty($m['isAdmin']) || empty($m['inPool'])) {
			return false;
		}
		if (($m['dept3'] ?? '') !== '' || ($m['dept2'] ?? '') !== '') {
			return false;
		}
		$roles = $m['roles'] ?? [];
		$allRoot = $roles !== [] && array_reduce(
			$roles,
			static fn (bool $c, array $r): bool => $c && ($r['scope'] ?? '') === 'root',
			true
		);
		return !$allRoot;
	}

	/**
	 * 体检：配置与人员归属里需要人工处理的地方（只读）。
	 *
	 * @return array{missingGroups: array, noDept: array, noSupervisor: array, scopeMismatch: array, badRoles: array, total: int}
	 */
	public function health(): array {
		// 1. 配置里写了、Nextcloud 里不存在的组
		$missing = [];
		foreach (Settings::staffGroups() as $g) {
			if ($this->groupManager->get($g) === null) {
				$missing[] = ['group' => $g, 'kind' => '成员池组'];
			}
		}
		if (Settings::creditDept() !== '' && $this->groupManager->get(Settings::creditDept()) === null) {
			$missing[] = ['group' => Settings::creditDept(), 'kind' => '信审排除组'];
		}
		foreach (Role::groupPlan() as $row) {
			if ($this->groupManager->get($row['group']) === null) {
				$missing[] = ['group' => $row['group'], 'kind' => $row['role']];
			}
		}

		$members = $this->roster();
		$allRows = $this->roleStore->all();

		// 2. 成员池里没有部门组的人（只有全辖岗位的人不需要部门，不列）
		$noDept = [];
		// 4. 岗位范围与部门组不一致
		$mismatch = [];
		$leafMembers = [];
		// 部门组冲突：一个人属于多个部门组（Org::fromGroups 只取第一个匹配，结果取决于组顺序）
		$multiGroup = [];
		foreach ($members as $m) {
			$deptGroups = array_values(array_filter($m['groups'] ?? [], fn (string $g): bool => $this->isDeptGroup($g)));
			if (count($deptGroups) > 1) {
				$multiGroup[] = ['uid' => $m['uid'], 'name' => $m['name'], 'groups' => implode(' / ', $deptGroups)];
			}
		}

		foreach ($members as $m) {
			if (!empty($m['isAdmin']) || empty($m['inPool'])) {
				continue;
			}
			$hasDept = $m['dept3'] !== '' || $m['dept2'] !== '';
			if (self::needsDept($m)) {
				$noDept[] = ['uid' => $m['uid'], 'name' => $m['name'], 'roleLabel' => $m['roleLabel']];
			}
			if ($m['dept3'] !== '') {
				$leafMembers[$m['dept3']][] = $m['uid'];
			}
			foreach ($m['roles'] as $r) {
				// 没有部门组的人已经列在「没有部门组」里，这里不重复列（1.32.4）
				if (!$hasDept || !empty($r['implicit']) || $r['scope'] === 'root' || $r['rowId'] === 0) {
					continue;
				}
				$ok = $r['scope'] === 'dept2'
					? ($r['dept'] !== '' && $r['dept'] === $m['dept2'])
					: ($r['dept'] !== '' && $r['dept'] === $m['dept3']);
				if (!$ok) {
					$mismatch[] = [
						'uid' => $m['uid'], 'name' => $m['name'], 'role' => $r['label'],
						'deptLabel' => $m['deptLabel'],
					];
				}
			}
		}

		// 3. 有成员但没有业务主管的三级部门
		$hasSup = [];
		foreach ($allRows as $rows) {
			foreach ($rows as $r) {
				if ($r['roleId'] === 'supervisor') {
					$hasSup[$r['dept']] = true;
				}
			}
		}
		$noSup = [];
		foreach (Org::leaves() as $id => $leaf) {
			$n = count($leafMembers[$id] ?? []);
			if ($n > 0 && !isset($hasSup[$id])) {
				$noSup[] = ['id' => $id, 'name' => $leaf['name'], 'members' => $n];
			}
		}

		// 5. 失效的岗位记录：人不存在了 / 范围不再合规（部门被删、改了 id）
		$bad = [];
		foreach ($allRows as $uid => $rows) {
			$exists = $this->userManager->get((string)$uid) !== null;
			foreach ($rows as $r) {
				$err = $exists ? Role::scopeError($r['roleId'], $r['dept']) : '账号不存在';
				if ($err !== '') {
					$bad[] = ['rowId' => $r['id'], 'uid' => (string)$uid, 'role' => Role::entryLabel($r['roleId'], $r['dept']), 'reason' => $err];
				}
			}
		}

		// 6. 空部门组：组织树里的组存在但没有任何成员（要么删掉，要么等人归位）
		$emptyGroups = [];
		foreach (Role::groupPlan() as $row) {
			$g = $this->groupManager->get($row['group']);
			if ($g !== null && count($g->getUsers()) === 0) {
				$emptyGroups[] = ['group' => $row['group'], 'kind' => $row['role']];
			}
		}

		// 7. 已停用的账号（离职）：名下可能还有项目 / 周报，需要交接
		$disabled = [];
		foreach ($members as $m) {
			if (isset($m['isEnabled']) && $m['isEnabled'] === false) {
				$disabled[] = ['uid' => $m['uid'], 'name' => $m['name'], 'roleLabel' => $m['roleLabel']];
			}
		}

		// 7. 有岗位记录但已不在成员池的人：权限已失效，但岗位行还在，应清理
		$stray = [];
		$poolUids = [];
		foreach ($members as $m) {
			if (!empty($m['inPool'])) {
				$poolUids[$m['uid']] = true;
			}
		}
		foreach ($allRows as $uid => $rows) {
			if (!isset($poolUids[(string)$uid]) && $this->userManager->get((string)$uid) !== null) {
				$stray[] = ['uid' => (string)$uid, 'rows' => count($rows),
					'label' => implode('；', array_map(static fn (array $r): string => Role::entryLabel($r['roleId'], $r['dept']), $rows))];
			}
		}

		return [
			'missingGroups' => $missing,
			'noDept' => $noDept,
			'noSupervisor' => $noSup,
			'scopeMismatch' => $mismatch,
			'badRoles' => $bad,
			'disabledAccounts' => $disabled,
			'strayRoles' => $stray,
			'multiDeptGroups' => $multiGroup,
			'emptyGroups' => $emptyGroups,
			'total' => count($missing) + count($noDept) + count($noSup) + count($mismatch) + count($bad)
				+ count($disabled) + count($stray) + count($multiGroup) + count($emptyGroups),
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
	 * 这个组是不是部门组（含改名前应用建过的老部门组）。旧岗位组不算：1.32 不再动它们。
	 */
	public function isDeptGroup(string $group): bool {
		if (Org::matchDept($group) !== null) {
			return true;
		}
		$managed = $this->managed();
		return isset($managed[Settings::norm($group)]);
	}

	/**
	 * 部门组名（二级 + 三级 + 应用动过的老部门组），用于扫描成员。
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
		foreach ($this->managed() as $name) {
			$out[] = $name;
		}
		return array_values(array_unique(array_filter($out, static fn (string $v): bool => $v !== '')));
	}

	private function audit(int $rowId, string $action, string $operator, string $detail): void {
		$name = $operator !== '' ? ($this->userManager->get($operator)?->getDisplayName() ?? $operator) : '';
		$this->auditMapper->log(Audit::ENTITY_ROLE, $rowId, $action, $operator, $name, $detail);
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
