<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

/**
 * 岗位角色（全应用唯一口径）。
 *
 * 角色决定三件事：
 *  1. 数据范围 scope：能看谁的项目和汇报
 *     root   全辖（一级本部）
 *     dept2  本省（区域总监）
 *     dept3  本部门（业务主管）
 *     self   本人（客户经理）
 *  2. 管理幅度 edit：all / dept2 / dept3 / own / none
 *  3. 附加权限：team 看团队汇报、create 新建项目、delete 删项目、
 *     configure 改配置、manage 管理他人周报（退回 / 封存）
 *
 * 角色从 Nextcloud 组识别，组名支持：
 *   总经理 / gm / role-gm
 *   区域总监-湖北 / 区域总监-湖北业务部 / director-hb
 *   业务主管-湖北一部 / supervisor-hb1
 * 不带部门的「区域总监」「业务主管」也能识别，部门取用户所在部门组。
 *
 * 信审团队不是岗位：他们不参与周报与项目流程，只是一个被排除的组
 * （Settings::creditDept()），见 isExcluded()。
 *
 * 系统管理员（sysadmin）不走组，只认 Nextcloud 的 admin 账号，
 * 通过 context($groups, $isAdmin) 的第二个参数传入。
 */
class Role {

	public const NONE = 'none';

	public const SYSADMIN = 'sysadmin';

	/**
	 * 角色目录。rank 仅用于一个人身兼多组时取最高权限。
	 *
	 * can 字段：team / create / edit / delete / configure
	 */
	private const CATALOG = [
		'sysadmin' => [
			'name' => '系统管理员', 'level' => 1, 'scope' => 'root', 'rank' => 200,
			'duty' => '维护组织、岗位与人员配置，不参与业务',
'can' => ['team' => true, 'create' => false, 'edit' => 'none', 'delete' => false, 'configure' => true, 'manage' => true],
			'fixed' => true,
		],
		'gm' => [
			'name' => '总经理', 'level' => 1, 'scope' => 'root', 'rank' => 100,
			'duty' => '全辖经营、审批与人事',
'can' => ['team' => true, 'create' => true, 'edit' => 'all', 'delete' => true, 'configure' => true, 'manage' => true],
		],
		'gm_assist' => [
			'name' => '总经理助理', 'level' => 1, 'scope' => 'root', 'rank' => 90,
			'duty' => '协助总经理督办全辖事项',
'can' => ['team' => true, 'create' => true, 'edit' => 'all', 'delete' => true, 'configure' => true, 'manage' => true],
		],
		'ops' => [
			'name' => '运营经理', 'level' => 1, 'scope' => 'root', 'rank' => 70,
			'duty' => '中后台运营，维护在管项目与投放台账',
'can' => ['team' => true, 'create' => true, 'edit' => 'all', 'delete' => false, 'configure' => false, 'manage' => false],
		],
		'channel' => [
			'name' => '渠道经理', 'level' => 1, 'scope' => 'root', 'rank' => 65,
			'duty' => '渠道与同业合作，全辖项目可见',
'can' => ['team' => true, 'create' => true, 'edit' => 'own', 'delete' => false, 'configure' => false, 'manage' => false],
		],
		'director' => [
			'name' => '区域总监', 'level' => 2, 'scope' => 'dept2', 'rank' => 60,
			'duty' => '本省经营指标与团队管理',
'can' => ['team' => true, 'create' => true, 'edit' => 'dept2', 'delete' => true, 'configure' => false, 'manage' => false],
		],
		'supervisor' => [
			'name' => '业务主管', 'level' => 3, 'scope' => 'dept3', 'rank' => 45,
			'duty' => '本部门项目推进与周报把关',
'can' => ['team' => true, 'create' => true, 'edit' => 'dept3', 'delete' => true, 'configure' => false, 'manage' => false],
		],
		'am' => [
			'name' => '客户经理', 'level' => 3, 'scope' => 'self', 'rank' => 20,
			'duty' => '自营客户拓展、项目推进与周报',
'can' => ['team' => false, 'create' => true, 'edit' => 'own', 'delete' => true, 'configure' => false, 'manage' => false],
		],
	];

	/**
	 * 岗位目录（供前端展示与选项）。按 level 从高到低。
	 *
	 * @return array<int, array{id: string, name: string, level: int, scope: string, duty: string, can: array, groups: string[], group: string, fixed: bool}>
	 */
	public static function catalog(): array {
		$groups = Settings::roleGroups();
		$out = [];
		foreach (self::CATALOG as $id => $role) {
			$out[] = [
				'id' => $id,
				'name' => $role['name'],
				'level' => $role['level'],
				'scope' => $role['scope'],
				'duty' => $role['duty'],
				'can' => $role['can'],
				'groups' => $groups[$id] ?? [],
				'group' => (($groups[$id] ?? [])[0]) ?? '',
				'fixed' => !empty($role['fixed']),
			];
		}
		// 先按 rank 降序（同一 level 内保持权限从高到低），再稳定排序
		usort($out, static fn (array $a, array $b): int => (self::CATALOG[$b['id']]['rank'] <=> self::CATALOG[$a['id']]['rank']));
		return $out;
	}

	/**
	 * 建议在 Nextcloud 里建的组（组名 = 配置里的主组名 + 部门）。
	 * 系统管理员不靠组，不在这里。
	 *
	 * @return array<int, array{group: string, role: string, scope: string}>
	 */
	public static function groupPlan(): array {
		$out = [];
		foreach (['gm', 'gm_assist', 'channel', 'ops'] as $id) {
			$name = self::groupOf($id);
			if ($name !== '') {
				$out[] = ['group' => $name, 'role' => self::roleName($id), 'scope' => '全辖'];
			}
		}
		$director = self::groupOf('director');
		if ($director !== '') {
			foreach (Org::tree() as $l2) {
				$out[] = ['group' => $director . '-' . $l2['name'], 'role' => self::roleName('director'), 'scope' => $l2['name']];
			}
		}
		$supervisor = self::groupOf('supervisor');
		if ($supervisor !== '') {
			foreach (Org::leaves() as $leaf) {
				$out[] = ['group' => $supervisor . '-' . $leaf['name'], 'role' => self::roleName('supervisor'), 'scope' => $leaf['name']];
			}
		}
		$am = self::groupOf('am');
		if ($am !== '') {
			$out[] = ['group' => $am, 'role' => self::roleName('am'), 'scope' => '本人'];
		}
		return $out;
	}

	/**
	 * 组 → 角色 + 部门，全应用统一入口。
	 *
	 * 与 resolve() 的区别：岗位组里自带的部门提示（区域总监-湖北业务部、
	 * 业务主管-湖北一部）优先于部门组，跨部门岗位一律清空部门。
	 *
	 * $isAdmin 为真时直接返回系统管理员，不再看组。
	 *
	 * @param string[] $groups
	 * @return array{id: string, name: string, level: int, scope: string, duty: string, dept3: string, dept2: string, scopeLabel: string, label: string, deptLabel: string, can: array}
	 */
	public static function context(array $groups, bool $isAdmin = false): array {
		if ($isAdmin) {
			return self::build(self::SYSADMIN, '', '');
		}
		$org = Org::fromGroups($groups);
		$role = self::resolve($groups, $org['dept3'], $org['dept2']);

		$dept3 = (string)($role['dept3'] ?? '');
		if ($dept3 === '') {
			$dept3 = $org['dept3'];
		}
		$dept2 = $dept3 !== '' ? Org::level2Of($dept3) : (string)($role['dept2'] ?? '');
		if ($dept2 === '') {
			$dept2 = $org['dept2'];
		}
		if (self::isCrossDept($role['id'])) {
			$dept3 = '';
			$dept2 = '';
		}

		$role['dept3'] = $dept3;
		$role['dept2'] = $dept2;
		$role['deptLabel'] = self::deptLabelOf($role['id'], $dept3, $dept2);
		$role['label'] = $role['deptLabel'] . ' · ' . $role['name'];
		return $role;
	}

	/**
	 * 是否在「不参与本应用」的组里（信审团队）。
	 *
	 * @param string[] $groups
	 */
	public static function isExcluded(array $groups): bool {
		$credit = Settings::creditDept();
		if ($credit === '') {
			return false;
		}
		$key = Settings::norm($credit);
		foreach ($groups as $g) {
			if (Settings::norm((string)$g) === $key) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 部门展示名：本部 / 三级 / 二级 / 未分配。
	 */
	public static function deptLabelOf(string $id, string $dept3, string $dept2): string {
		return match (self::scopeOf($id)) {
			'root' => Org::root(),
			'dept2' => Org::level2Name($dept2) !== '' ? Org::level2Name($dept2) : Org::unassigned(),
			default => $dept3 !== ''
				? Org::leafName($dept3)
				: (Org::level2Name($dept2) !== '' ? Org::level2Name($dept2) : Org::unassigned()),
		};
	}

	/**
	 * 角色的主组名。
	 */
	public static function groupOf(string $id): string {
		return Settings::groupOf($id);
	}

	/**
	 * 岗位定义（含 id），用于前端选项与后端校验。
	 */
	public static function meta(string $id): ?array {
		if (!isset(self::CATALOG[$id])) {
			return null;
		}
		return ['id' => $id] + self::CATALOG[$id];
	}

	public static function scopeOf(string $id): string {
		return self::CATALOG[$id]['scope'] ?? 'none';
	}

	/**
	 * 是否跨部门岗位（本部与系统管理员不落到具体省市）。
	 */
	public static function isCrossDept(string $id): bool {
		return self::scopeOf($id) === 'root';
	}

	/**
	 * 单个组名对应的角色 id（不做成员池兜底）。
	 * 用于判断「这个组是不是应用在管的岗位组」。
	 */
	public static function groupRole(string $group): ?string {
		$parsed = self::parseGroup($group);
		return $parsed === null ? null : $parsed[0];
	}

	/**
	 * 能否改组织与人员配置：系统管理员、总经理、总经理助理。
	 *
	 * @param string[] $groups
	 */
	public static function canConfigure(array $groups, bool $isAdmin): bool {
		return !empty(self::context($groups, $isAdmin)['can']['configure']);
	}

	/**
	 * 从组推断角色。没有岗位组时：staff → 客户经理（未分配部门）。
	 *
	 * 注意：这里没有「管理组兜底成总经理」了。管理权必须显式通过岗位组授予，
	 * 否则任何被顺手加进某个通用管理组的人都会拿到全辖删除权。
	 *
	 * @param string[] $groups
	 * @return array{id: string, name: string, level: int, scope: string, duty: string, dept3: string, dept2: string, scopeLabel: string, label: string, can: array}
	 */
	public static function resolve(array $groups, string $dept3 = '', string $dept2 = ''): array {
		$best = null;
		$bestRank = -1;
		$bestDept = ['dept3' => '', 'dept2' => ''];

		foreach ($groups as $raw) {
			$parsed = self::parseGroup((string)$raw);
			if ($parsed === null) {
				continue;
			}
			[$id, $hint] = $parsed;
			$role = self::CATALOG[$id];
			if ($role['rank'] <= $bestRank) {
				continue;
			}
			$best = $id;
			$bestRank = $role['rank'];
			$bestDept = self::deptFor($id, $hint, $dept3, $dept2);
		}

		if ($best === null) {
			$mine = array_map([Settings::class, 'norm'], array_map('strval', $groups));
			$hasStaff = array_intersect($mine, array_map([Settings::class, 'norm'], Settings::staffGroups())) !== [];
			if (!$hasStaff) {
				return self::guest();
			}
			$best = 'am';
			$bestDept = self::deptFor($best, '', $dept3, $dept2);
		}

		return self::build($best, $bestDept['dept3'], $bestDept['dept2']);
	}

	/**
	 * 组名 → [角色 id, 部门提示]。
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private static function parseGroup(string $group): ?array {
		$group = trim($group);
		if ($group === '') {
			return null;
		}
		foreach (['role-', 'role_', '角色-', '角色_'] as $prefix) {
			if (stripos($group, $prefix) === 0) {
				$group = substr($group, strlen($prefix));
				break;
			}
		}
		$index = Settings::roleAliasIndex();
		// 先按「岗位-部门」拆开，部门部分交给 deptFor 解析
		$parts = preg_split('/\s*[-－–:：\/·]\s*/u', $group, 2);
		$head = trim((string)($parts[0] ?? ''));
		$hint = trim((string)($parts[1] ?? ''));
		$key = Settings::norm($head);
		if ($key !== '' && isset($index[$key])) {
			return [$index[$key], $hint];
		}
		// 组名本身就是一个完整别名（可能含空格）
		$key = Settings::norm($group);
		if ($key !== '' && isset($index[$key])) {
			return [$index[$key], ''];
		}
		return null;
	}

	/**
	 * 角色对应部门：区域总监落二级，业务主管落三级，其余按用户部门兜底。
	 *
	 * @return array{dept3: string, dept2: string}
	 */
	private static function deptFor(string $id, string $hint, string $dept3, string $dept2): array {
		$leaves = Org::leaves();
		$level2 = Org::level2();
		$norm = static fn (string $s): string => str_replace(['业务部', '部门'], '', trim($s));
		$hintLeaf = '';
		$hintDept2 = '';
		if ($hint !== '') {
			if (isset($leaves[$hint])) {
				$hintLeaf = $hint;
				$hintDept2 = $leaves[$hint]['dept2'];
			} else {
				foreach ($leaves as $leaf) {
					if ($leaf['name'] === $hint || $norm($leaf['name']) === $norm($hint)) {
						$hintLeaf = $leaf['id'];
						$hintDept2 = $leaf['dept2'];
						break;
					}
				}
			}
			if ($hintLeaf === '' && $hintDept2 === '') {
				if (isset($level2[$hint])) {
					$hintDept2 = $hint;
				} else {
					foreach ($level2 as $lid => $lname) {
						if ($lname === $hint || $norm($lname) === $norm($hint)) {
							$hintDept2 = $lid;
							break;
						}
					}
				}
			}
		}

		if ($id === 'director') {
			return ['dept3' => '', 'dept2' => $hintDept2 !== '' ? $hintDept2 : $dept2];
		}
		if ($id === 'supervisor') {
			$leaf = $hintLeaf !== '' ? $hintLeaf : $dept3;
			return ['dept3' => $leaf, 'dept2' => $leaf !== '' ? Org::level2Of($leaf) : $hintDept2];
		}
		if ($id === 'am') {
			// 组名写成「客户经理-湖北一部」时，部门直接由组名决定
			$leaf = $hintLeaf !== '' ? $hintLeaf : $dept3;
			return ['dept3' => $leaf, 'dept2' => $leaf !== '' ? Org::level2Of($leaf) : ($hintDept2 !== '' ? $hintDept2 : $dept2)];
		}
		// 本部与系统管理员是跨部门岗位
		return ['dept3' => '', 'dept2' => ''];
	}

	private static function build(string $id, string $dept3, string $dept2): array {
		$role = self::CATALOG[$id];
		$deptLabel = match ($role['scope']) {
			'root' => Org::root(),
			'dept2' => Org::level2Name($dept2) !== '' ? Org::level2Name($dept2) : Org::unassigned(),
			default => $dept3 !== '' ? Org::leafName($dept3) : (Org::level2Name($dept2) !== '' ? Org::level2Name($dept2) : Org::unassigned()),
		};
		$scopeLabel = match ($role['scope']) {
			'root' => '全辖',
			'dept2' => '本省',
			'dept3' => '本部门',
			'self' => '本人',
			default => '无',
		};
		return [
			'id' => $id,
			'name' => $role['name'],
			'level' => $role['level'],
			'scope' => $role['scope'],
			'duty' => $role['duty'],
			'dept3' => $dept3,
			'dept2' => $dept2,
			'deptLabel' => $deptLabel,
			'scopeLabel' => $scopeLabel,
			'label' => $deptLabel . ' · ' . $role['name'],
'can' => $role['can'] + ['configure' => false, 'manage' => false],
		];
	}

	private static function guest(): array {
		return [
			'id' => self::NONE,
			'name' => '未分配角色',
			'level' => 0,
			'scope' => 'none',
			'duty' => '等待管理员配置岗位组',
			'dept3' => '',
			'dept2' => '',
			'deptLabel' => Org::unassigned(),
			'scopeLabel' => '无',
			'label' => '未分配角色',
'can' => ['team' => false, 'create' => false, 'edit' => 'none', 'delete' => false, 'configure' => false, 'manage' => false],
		];
	}

	public static function roleName(string $id): string {
		return self::CATALOG[$id]['name'] ?? '未分配角色';
	}

	/**
	 * 项目是否在可见范围内。
	 *
	 * @param array{scope: string, dept3: string, dept2: string} $me
	 */
	public static function canViewProject(array $me, array $p): bool {
		$scope = $me['scope'] ?? 'none';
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
			return $dept === ($me['dept3'] ?? '');
		}
		if ($scope === 'dept2') {
			return Org::level2Of($dept) === ($me['dept2'] ?? '');
		}
		return false;
	}

	/**
	 * 是否可以改这个项目。
	 */
	public static function canEditProject(array $me, array $p): bool {
		$edit = $me['can']['edit'] ?? 'none';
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
	 * 部门是否落在自己的管理幅度内（不带 owner 语义）。
	 *
	 * 只表达地理范围：root 全辖、dept2 本省、dept3 本部门。
	 * self / none 一律 false——「能不能改自己的项目」由 canEditProject 的 edit=own 决定。
	 */
	public static function inScope(array $me, string $deptId): bool {
		if ($deptId === '') {
			return false;
		}
		$scope = $me['scope'] ?? 'none';
		if ($scope === 'root') {
			return true;
		}
		if ($scope === 'dept2') {
			return Org::level2Of($deptId) === ($me['dept2'] ?? '');
		}
		if ($scope === 'dept3') {
			return $deptId === ($me['dept3'] ?? '');
		}
		return false;
	}

	/**
	 * 数据范围描述，用于页面提示。
	 */
	public static function scopeHint(array $me): string {
		$scope = $me['scope'] ?? 'none';
		return match ($scope) {
			'root' => ($me['id'] ?? '') === self::SYSADMIN
				? '系统管理员：可见全辖项目与周报，可维护组织、岗位与人员配置，不参与业务操作'
				: '可见全辖 ' . count(Org::level2()) . ' 个二级部门、' . count(Org::leaves()) . ' 个三级部门的项目与周报',
			'dept2' => '可见本省（' . (Org::level2Name($me['dept2'] ?? '') ?: '未设置') . '）全部项目与周报',
			'dept3' => '可见本部门（' . (Org::leafName($me['dept3'] ?? '') ?: '未设置') . '）的项目与周报',
			'self' => '只可见本人主办的项目与本人周报',
			default => '未配置角色，暂无数据权限',
		};
	}
}
