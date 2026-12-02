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
 * 1.32 起岗位存在应用自己的表 msfl_roles（见 RoleStore），不再从 Nextcloud 组名解析：
 *   - 一个人可以兼任多个岗位，每条岗位自带管辖范围（省 id / 三级部门 id / 空 = 全辖）；
 *   - 权限取各岗位的并集（Policy 逐条岗位判断，任一允许即允许）；
 *   - 没有任何岗位记录但在成员池里 → 客户经理，部门取部门组（Org::fromGroups）。
 * 部门归属仍然是 Nextcloud 部门组。旧的「岗位组」解析只留在一次性导入器里
 * （LegacyRoleGroups，occ reports:roles:import），运行时不再用。
 *
 * 信审团队不是岗位：他们不参与周报与项目流程，只是一个被排除的组
 * （Settings::creditDept()），见 isExcluded()。
 *
 * 系统管理员（sysadmin）不进岗位表，只认 Nextcloud 的 admin 账号，
 * 通过 context($groups, $isAdmin) 的第二个参数传入。
 */
class Role {

	public const NONE = 'none';

	public const SYSADMIN = 'sysadmin';

	/**
	 * 角色目录。rank 用于兼岗时挑「主岗」（兼容字段 id/name/scope… 取主岗）；权限本身取并集。
	 *
	 * can 字段：team / create / edit / delete / configure
	 *
	 * reports：这个岗位要不要每周写周报（1.32.1 起只有客户经理、业务主管要写）。
	 * 「谁该写周报」的唯一口径是 mustReport()，催报、团队应交/已交/未交、写周报接口都走它。
	 */
	private const CATALOG = [
		'sysadmin' => [
			'name' => '系统管理员', 'level' => 1, 'scope' => 'root', 'rank' => 200, 'reports' => false,
			'duty' => '维护组织、岗位与人员配置，不参与业务',
'can' => ['team' => true, 'create' => false, 'edit' => 'none', 'delete' => false, 'configure' => true, 'manage' => true],
			'fixed' => true,
		],
		'gm' => [
			'name' => '总经理', 'level' => 1, 'scope' => 'root', 'rank' => 100, 'reports' => false,
			'duty' => '全辖经营、审批与人事',
'can' => ['team' => true, 'create' => true, 'edit' => 'all', 'delete' => true, 'configure' => true, 'manage' => true],
		],
		'gm_assist' => [
			'name' => '总经理助理', 'level' => 1, 'scope' => 'root', 'rank' => 90, 'reports' => false,
			'duty' => '协助总经理督办全辖事项',
'can' => ['team' => true, 'create' => true, 'edit' => 'all', 'delete' => true, 'configure' => true, 'manage' => true],
		],
		'ops' => [
			'name' => '运营经理', 'level' => 1, 'scope' => 'root', 'rank' => 70, 'reports' => false,
			'duty' => '中后台运营，维护在管项目与投放台账',
'can' => ['team' => true, 'create' => true, 'edit' => 'all', 'delete' => false, 'configure' => false, 'manage' => false],
		],
		'channel' => [
			'name' => '渠道经理', 'level' => 1, 'scope' => 'root', 'rank' => 65, 'reports' => false,
			'duty' => '渠道与同业合作，全辖项目可见',
'can' => ['team' => true, 'create' => true, 'edit' => 'own', 'delete' => false, 'configure' => false, 'manage' => false],
		],
		'director' => [
			'name' => '区域总监', 'level' => 2, 'scope' => 'dept2', 'rank' => 60, 'reports' => false,
			'duty' => '本省经营指标与团队管理',
'can' => ['team' => true, 'create' => true, 'edit' => 'dept2', 'delete' => true, 'configure' => false, 'manage' => false],
		],
		'supervisor' => [
			'name' => '业务主管', 'level' => 3, 'scope' => 'dept3', 'rank' => 45, 'reports' => true,
			'duty' => '本部门项目推进与周报把关',
'can' => ['team' => true, 'create' => true, 'edit' => 'dept3', 'delete' => true, 'configure' => false, 'manage' => false],
		],
		'am' => [
			'name' => '客户经理', 'level' => 3, 'scope' => 'self', 'rank' => 20, 'reports' => true,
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
				'reports' => !empty($role['reports']),
			];
		}
		// 先按 rank 降序（同一 level 内保持权限从高到低），再稳定排序
		usort($out, static fn (array $a, array $b): int => (self::CATALOG[$b['id']]['rank'] <=> self::CATALOG[$a['id']]['rank']));
		return $out;
	}

	/**
	 * 建议在 Nextcloud 里建的组：只剩部门组（二级 + 三级部门名）。
	 * 1.32 起岗位存表，不再需要「岗位组」。系统管理员不靠组。
	 *
	 * @return array<int, array{group: string, role: string, scope: string}>
	 */
	public static function groupPlan(): array {
		$out = [];
		foreach (Org::tree() as $l2) {
			$out[] = ['group' => $l2['name'], 'role' => '部门组（省）', 'scope' => $l2['name']];
			foreach ($l2['children'] as $l3) {
				$out[] = ['group' => $l3['name'], 'role' => '部门组', 'scope' => $l3['name']];
			}
		}
		return $out;
	}

	/**
	 * 「我是谁」：岗位记录 + 部门组 → 角色上下文，全应用统一入口。
	 *
	 * $rows 是 RoleStore::forUser() 的结果（每条 roleId + dept）。返回：
	 *   roles   每条岗位一项：id / name / scope / dept3 / dept2 / can / label / deptLabel / scopeLabel / rowId / dept
	 *   兼容字段 id / name / level / scope / duty / dept3 / dept2 / deptLabel / scopeLabel / label / can
	 *           —— 取 rank 最高的岗位为主岗；can 为各岗位并集（edit 取最大的那档，
	 *           具体范围以 roles 为准，Policy 逐条判断）。
	 *
	 * $isAdmin 为真时直接返回系统管理员，不看岗位表也不看组。
	 * 没有岗位记录：在成员池 → 客户经理（部门取部门组）；否则「未分配角色」。
	 *
	 * @param string[] $groups
	 * @param array<int, array{roleId?: string, role_id?: string, dept?: string|null, id?: int}> $rows
	 * @return array<string, mixed>
	 */
	public static function context(array $groups, bool $isAdmin = false, array $rows = []): array {
		if ($isAdmin) {
			return self::compose([self::entry(self::SYSADMIN, '', 0)]);
		}
		$entries = [];
		$seen = [];
		foreach ($rows as $row) {
			$id = (string)($row['roleId'] ?? $row['role_id'] ?? '');
			if ($id === '' || $id === self::SYSADMIN || !isset(self::CATALOG[$id])) {
				continue;
			}
			$dept = trim((string)($row['dept'] ?? ''));
			$key = $id . '|' . $dept;
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$entries[] = self::entry($id, $dept, (int)($row['id'] ?? 0));
		}
		if ($entries === []) {
			if (!self::inStaff($groups)) {
				return self::guest();
			}
			// 无岗位记录的成员 = 客户经理，部门看部门组
			$org = Org::fromGroups($groups);
			$e = self::build('am', $org['dept3'], $org['dept3'] !== '' ? Org::level2Of($org['dept3']) : $org['dept2']);
			$e['rowId'] = 0;
			$e['dept'] = $org['dept3'];
			$e['implicit'] = true;
			$entries[] = $e;
		}
		return self::compose($entries);
	}

	/**
	 * 一条岗位记录 → 岗位项（范围按岗位口径落到省 / 部 / 全辖）。
	 */
	public static function entry(string $id, string $dept, int $rowId = 0): array {
		$dept3 = '';
		$dept2 = '';
		$scope = self::scopeOf($id);
		if ($scope === 'dept2') {
			$dept2 = Org::level2Name($dept) !== '' ? $dept : '';
		} elseif ($scope === 'dept3' || $scope === 'self') {
			if (Org::isValidLeaf($dept)) {
				$dept3 = $dept;
				$dept2 = Org::level2Of($dept);
			}
		}
		$e = self::build($id, $dept3, $dept2);
		$e['rowId'] = $rowId;
		$e['dept'] = $dept;
		return $e;
	}

	/**
	 * 岗位范围校验：区域总监 → 省 id；业务主管 / 客户经理 → 三级部门 id；全辖岗位 → 空。
	 * 返回可读错误，合规返回空串。
	 */
	public static function scopeError(string $id, string $dept): string {
		if ($id === self::SYSADMIN) {
			return '系统管理员由 Nextcloud 管理员账号决定，不能作为岗位分配';
		}
		if (!in_array($id, Settings::ROLE_IDS, true) || !isset(self::CATALOG[$id])) {
			return '没有这个岗位：' . $id;
		}
		$name = self::roleName($id);
		return match (self::scopeOf($id)) {
			'root' => $dept === '' ? '' : '「' . $name . '」是全辖岗位，范围要留空',
			'dept2' => $dept !== '' && Org::level2Name($dept) !== ''
				? '' : '「' . $name . '」的范围必须是一个省（二级部门）' . ($dept !== '' ? '，「' . $dept . '」不是' : ''),
			default => Org::isValidLeaf($dept)
				? '' : '「' . $name . '」的范围必须是一个三级部门' . ($dept !== '' ? '，「' . $dept . '」不是' : ''),
		};
	}

	/**
	 * 岗位条目的展示名：「业务主管 · 湖北一部」「总经理 · 全辖」。
	 */
	public static function entryLabel(string $id, string $dept): string {
		$scope = self::scopeOf($id);
		$where = match ($scope) {
			'root' => '全辖',
			'dept2' => Org::level2Name($dept) !== '' ? Org::level2Name($dept) : ($dept !== '' ? $dept . '（已失效）' : '未指定'),
			default => Org::leafName($dept) !== '' ? Org::leafName($dept) : ($dept !== '' ? $dept . '（已失效）' : '未指定'),
		};
		return self::roleName($id) . ' · ' . $where;
	}

	/**
	 * 各岗位项 → 上下文：主岗（rank 最高）给兼容字段，can 取并集，roles 全量带上。
	 *
	 * @param array<int, array> $entries
	 */
	private static function compose(array $entries): array {
		$order = [];
		foreach ($entries as $i => $e) {
			$order[] = [self::CATALOG[$e['id']]['rank'] ?? 0, -$i, $e];
		}
		usort($order, static fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
		$entries = array_map(static fn (array $x): array => $x[2], $order);

		$primary = $entries[0];
		$can = ['team' => false, 'create' => false, 'edit' => 'none', 'delete' => false, 'configure' => false, 'manage' => false];
		$editRank = ['none' => 0, 'own' => 1, 'dept3' => 2, 'dept2' => 3, 'all' => 4];
		foreach ($entries as $e) {
			foreach (['team', 'create', 'delete', 'configure', 'manage'] as $flag) {
				$can[$flag] = $can[$flag] || !empty($e['can'][$flag]);
			}
			$edit = (string)($e['can']['edit'] ?? 'none');
			if (($editRank[$edit] ?? 0) > ($editRank[$can['edit']] ?? 0)) {
				$can['edit'] = $edit;
			}
		}

		$out = $primary;
		unset($out['rowId'], $out['dept'], $out['implicit']);
		$out['can'] = $can;
		$out['roles'] = array_values($entries);
		$out['mustReport'] = self::mustReport($out);
		// 1.32.3 显示层并集：最宽的范围、各岗位范围合起来的说明、全部岗位名（与 Policy 的并集一致）
		$out['scopeAll'] = self::widestScope($entries);
		$out['area'] = self::areaOf($entries);
		$out['areaLabel'] = self::areaLabel($out['area']);
		$out['names'] = implode(' + ', array_values(array_unique(array_map(static fn (array $e): string => (string)$e['name'], $entries))));
		if (count($entries) > 1) {
			$out['label'] = implode('；', array_map(static fn (array $e): string => $e['label'], $entries));
		}
		return $out;
	}

	private const SCOPE_RANK = ['none' => 0, 'self' => 1, 'dept3' => 2, 'dept2' => 3, 'root' => 4];

	/**
	 * 各岗位里最宽的数据范围（root > dept2 > dept3 > self > none）。
	 *
	 * @param array<int, array> $entries
	 */
	public static function widestScope(array $entries): string {
		$best = 'none';
		foreach ($entries as $e) {
			$s = (string)($e['scope'] ?? 'none');
			if ((self::SCOPE_RANK[$s] ?? 0) > (self::SCOPE_RANK[$best] ?? 0)) {
				$best = $s;
			}
		}
		return $best;
	}

	/**
	 * 各岗位的管辖范围并集（显示层用，与 Policy::inScope / canSeeMember 同口径）：
	 *   all     有全辖岗位
	 *   dept2   各省 id（区域总监岗位）
	 *   dept3   各三级部门 id（业务主管岗位；已被所在省覆盖的不重复列）
	 *   self    有没有「本人」岗位（客户经理），selfDept 是它的三级部门
	 *
	 * @param array<int, array> $entries
	 * @return array{all: bool, dept2: string[], dept3: string[], self: bool, selfDept: string}
	 */
	public static function areaOf(array $entries): array {
		$all = false;
		$d2 = [];
		$d3 = [];
		$self = false;
		$selfDept = '';
		foreach ($entries as $e) {
			$s = (string)($e['scope'] ?? 'none');
			if ($s === 'root') {
				$all = true;
			} elseif ($s === 'dept2' && (string)($e['dept2'] ?? '') !== '') {
				$d2[(string)$e['dept2']] = true;
			} elseif ($s === 'dept3' && (string)($e['dept3'] ?? '') !== '') {
				$d3[(string)$e['dept3']] = true;
			} elseif ($s === 'self') {
				$self = true;
				if ($selfDept === '') {
					$selfDept = (string)($e['dept3'] ?? '');
				}
			}
		}
		foreach (array_keys($d3) as $leaf) {
			if (isset($d2[Org::level2Of((string)$leaf)])) {
				unset($d3[$leaf]);
			}
		}
		return [
			'all' => $all,
			'dept2' => array_map('strval', array_keys($d2)),
			'dept3' => array_map('strval', array_keys($d3)),
			'self' => $self,
			'selfDept' => $selfDept,
		];
	}

	/**
	 * 范围并集的说明：「全辖」「湖北」「湖北二部、湖北三部」「湖北一部 + 本人」。
	 */
	public static function areaLabel(array $area): string {
		if (!empty($area['all'])) {
			return '全辖';
		}
		$parts = [];
		foreach ($area['dept2'] ?? [] as $id) {
			$parts[] = Org::level2Name((string)$id) !== '' ? Org::level2Name((string)$id) : (string)$id;
		}
		foreach ($area['dept3'] ?? [] as $id) {
			$parts[] = Org::leafName((string)$id) !== '' ? Org::leafName((string)$id) : (string)$id;
		}
		$label = implode('、', $parts);
		if (!empty($area['self'])) {
			$label = $label === '' ? '本人' : $label . ' + 本人';
		}
		return $label === '' ? '无' : $label;
	}

	/**
	 * @param string[] $groups
	 */
	private static function inStaff(array $groups): bool {
		$mine = array_map([Settings::class, 'norm'], array_map('strval', $groups));
		return array_intersect($mine, array_map([Settings::class, 'norm'], Settings::staffGroups())) !== [];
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
			'reports' => !empty($role['reports']),
		];
	}

	private static function guest(): array {
		return [
			'id' => self::NONE,
			'name' => '未分配角色',
			'level' => 0,
			'scope' => 'none',
			'duty' => '等待系统管理员分配岗位',
			'dept3' => '',
			'dept2' => '',
			'deptLabel' => Org::unassigned(),
			'scopeLabel' => '无',
			'label' => '未分配角色',
'can' => ['team' => false, 'create' => false, 'edit' => 'none', 'delete' => false, 'configure' => false, 'manage' => false],
			'roles' => [],
			'mustReport' => false,
			'scopeAll' => 'none',
			'area' => ['all' => false, 'dept2' => [], 'dept3' => [], 'self' => false, 'selfDept' => ''],
			'areaLabel' => '无',
			'names' => '未分配角色',
		];
	}

	/**
	 * 这个岗位本身要不要写周报（目录里的 reports 字段）。
	 */
	public static function reportsFor(string $id): bool {
		return !empty(self::CATALOG[$id]['reports']);
	}

	/**
	 * 「谁该写周报」的唯一口径（1.32.1）：只有客户经理、业务主管要写周报。
	 *
	 *   - 兼岗：任一岗位是客户经理或业务主管就要写（总监 + 客户经理 → 要写；总监 + 渠道经理 → 不用）；
	 *   - 没有岗位记录、按客户经理算的成员池用户（context 里的 implicit am）→ 要写；
	 *   - 系统管理员、未分配角色的人 → 不用。
	 *
	 * $me 是 context() 的结果（或带 roles / id 的同形数组，如 staffMembers 的一行）。
	 */
	public static function mustReport(array $me): bool {
		if (($me['id'] ?? '') === self::SYSADMIN || ($me['id'] ?? '') === self::NONE) {
			return false;
		}
		$roles = is_array($me['roles'] ?? null) && $me['roles'] !== [] ? $me['roles'] : [['id' => (string)($me['id'] ?? '')]];
		foreach ($roles as $r) {
			if (self::reportsFor((string)($r['id'] ?? ''))) {
				return true;
			}
		}
		return false;
	}

	public static function roleName(string $id): string {
		return self::CATALOG[$id]['name'] ?? '未分配角色';
	}

	/**
	 * 按岗位数人（1.32.4 起概览「岗位构成」、组织页、设置「当前影响」共用）：
	 * 每人担任的每个岗位各计一次（兼岗的人在几个岗位下都算，同一岗位兼两个部门只算一次）；
	 * 没有 roles 的旧式行按 roleId 算。系统管理员、未分配不计。
	 *
	 * @param array<int, array> $members 带 roles（或 roleId）的成员行
	 * @return array<string, int>
	 */
	public static function countByRole(array $members): array {
		$out = [];
		foreach ($members as $m) {
			$ids = [];
			foreach (($m['roles'] ?? []) as $r) {
				$ids[(string)($r['id'] ?? '')] = true;
			}
			if ($ids === []) {
				$ids[(string)($m['roleId'] ?? '')] = true;
			}
			foreach (array_keys($ids) as $id) {
				if ($id === '' || $id === self::NONE || $id === self::SYSADMIN) {
					continue;
				}
				$out[$id] = ($out[$id] ?? 0) + 1;
			}
		}
		return $out;
	}

	/**
	 * 数据范围描述，用于页面提示。
	 */
	public static function scopeHint(array $me): string {
		$roles = is_array($me['roles'] ?? null) ? $me['roles'] : [];
		if (count($roles) > 1) {
			return '兼任 ' . count($roles) . ' 个岗位，权限取并集：' . implode('；', array_map(
				static fn (array $r): string => self::scopeHint(['roles' => []] + $r),
				$roles
			));
		}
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

