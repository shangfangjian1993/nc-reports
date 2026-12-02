<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

/**
 * 1.31 及以前的「岗位组」解析（总经理 / 区域总监-湖北业务部 / 业务主管-湖北一部 / director-hb …）。
 *
 * 1.32 起岗位存表，运行时不再用组名判岗位。这里保留旧解析，只给两处用：
 *   - 一次性导入 occ reports:roles:import（Command\ImportRoles）：把每个能识别的岗位组导成一条岗位记录；
 *   - 设置页体检：列出还残留着的旧岗位组，等用户确认后再删（回滚到 1.31.7 时它们还要用）。
 *
 * 解析口径与 1.31.7 的 Role::parseGroup / deptFor 逐行一致（别名表来自 org_config.roleGroups）。
 */
class LegacyRoleGroups {

	/**
	 * 组名是不是旧的岗位组（能被旧解析识别）。
	 */
	public static function isRoleGroup(string $group): bool {
		return self::parseGroup($group) !== null;
	}

	/**
	 * 一个人的组 → 应导入的岗位记录（每个能识别的岗位组一条，去重）。
	 *
	 * 部门：组名自带的部门提示优先（区域总监-湖北业务部），否则用此人的部门组；
	 * 区域总监落省、业务主管 / 客户经理落三级部门、全辖岗位范围为空。
	 * 落不到合规范围的（如「业务主管」但此人没有部门组）放进 skipped，附原因。
	 *
	 * @param string[] $groups
	 * @return array{rows: array<int, array{roleId: string, dept: string, group: string}>, skipped: array<int, array{group: string, roleId: string, reason: string}>}
	 */
	public static function rowsFor(array $groups): array {
		$org = Org::fromGroups($groups);
		$rows = [];
		$skipped = [];
		$seen = [];
		foreach ($groups as $raw) {
			$group = (string)$raw;
			$parsed = self::parseGroup($group);
			if ($parsed === null) {
				continue;
			}
			[$id, $hint] = $parsed;
			$d = self::deptFor($id, $hint, $org['dept3'], $org['dept2']);
			$scope = Role::scopeOf($id);
			$dept = match ($scope) {
				'root' => '',
				'dept2' => $d['dept2'],
				default => $d['dept3'],
			};
			$err = Role::scopeError($id, $dept);
			if ($err !== '') {
				$skipped[] = ['group' => $group, 'roleId' => $id, 'reason' => $err];
				continue;
			}
			$key = $id . '|' . $dept;
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$rows[] = ['roleId' => $id, 'dept' => $dept, 'group' => $group];
		}
		return ['rows' => $rows, 'skipped' => $skipped];
	}

	/**
	 * 组名 → [角色 id, 部门提示]。
	 *
	 * @return array{0: string, 1: string}|null
	 */
	public static function parseGroup(string $group): ?array {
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
	public static function deptFor(string $id, string $hint, string $dept3, string $dept2): array {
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

}
