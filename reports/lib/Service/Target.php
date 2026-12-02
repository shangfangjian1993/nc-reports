<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

/**
 * 周目标达成率。
 *
 * 目标存在组织配置里（appconfig 的 org_config → targets），
 * 键是部门 id，值是周投放目标，单位万元。
 *
 * 【口径：目标只配在三级部门上】
 *
 * 部门看板（deptBoard）里，省级行的 weekInvest 已经包含下属三级部门——
 * 一个在「湖北一部」的成员，他的投放既计入 hb 行，也计入 hb1 行。
 * 如果目标既能配在省又能配在部，全辖汇总时就会重复计算，分母和分子口径对不上。
 *
 * 所以：
 *   - 目标只配在三级部门（省那一层只是本省合计的只读展示）
 *   - 实际投放 = 配了目标的那些三级部门的 weekInvest 之和，每个部门只算一次
 *   - 分母 = 同样这批部门的目标之和
 *
 * 分母按「谁在看」来定（1.32.3 起按各岗位范围的并集，与 Policy 同口径）：
 *   root   全辖所有配了目标的三级部门
 *   dept2  本省所有配了目标的三级部门
 *   dept3  本部门
 *   self   本人所在部门；还没归部门就看不到目标
 * 兼岗的人取各岗位覆盖的三级部门的并集，每个三级部门只算一次（不重复计数）：
 * 例如「区域总监·河南 + 业务主管·湖北一部」= 河南各部 + 湖北一部；
 * 「业务主管·湖北一部 + 客户经理·湖北一部」= 湖北一部（只算一次）。
 */
class Target {

	/**
	 * 当前登录人看到的达成率。
	 *
	 * @param array $me 角色上下文（带 roles 时按并集；旧式单岗位上下文当作只有一个岗位）
	 * @param array $depts 部门看板（每行有 id / name / level / parent / weekInvest）
	 * @return array{target: int, actual: int, rate: int, hasTarget: bool, scope: string, label: string, deptCount: int, depts: string[]}
	 */
	public static function rateFor(array $me, array $depts): array {
		$roles = Policy::roles($me);
		$targets = Settings::targets();

		// 各岗位覆盖的范围：全辖 / 省集合 / 三级部门集合
		$all = false;
		$prov = [];
		$leaf = [];
		$scopes = [];
		foreach ($roles as $r) {
			$scope = (string)($r['scope'] ?? 'none');
			$scopes[] = $scope;
			if ($scope === 'root') {
				$all = true;
			} elseif ($scope === 'dept2') {
				$d2 = (string)($r['dept2'] ?? '');
				if ($d2 !== '') {
					$prov[$d2] = true;
				}
			} elseif ($scope === 'dept3' || $scope === 'self') {
				// 本人 / 本部门：还没归部门（dept3 为空）就看不到任何目标
				$d3 = (string)($r['dept3'] ?? '');
				if ($d3 !== '') {
					$leaf[$d3] = true;
				}
			}
		}

		$target = 0;
		$actual = 0;
		$count = 0;
		$ids = [];
		$seen = [];

		foreach ($depts as $row) {
			$id = (string)($row['id'] ?? '');
			if ($id === '' || isset($seen[$id])) {
				continue;
			}
			// 只认三级部门：省行的投放是下属之和，混进来会重复计算
			if ((int)($row['level'] ?? 3) !== 3) {
				continue;
			}
			$parent = (string)($row['parent'] ?? '');
			$amount = $targets[$id] ?? null;
			if ($amount === null) {
				continue;
			}
			// 在不在「我该看的范围」里：任一岗位覆盖即可
			if (!$all && !isset($prov[$parent]) && !isset($leaf[$id])) {
				continue;
			}
			// 防御：配置里若混进负数（老数据或手改过 appconfig），不当成有效目标
			if ((int)$amount < 0) {
				continue;
			}
			$seen[$id] = true;
			$ids[] = $id;
			$target += (int)$amount;
			$actual += (int)($row['weekInvest'] ?? 0);
			$count++;
		}

		$rate = 0;
		if ($target > 0) {
			$rate = (int)round($actual * 100 / $target);
		}

		$widest = Role::widestScope(array_map(static fn (string $s): array => ['scope' => $s], $scopes));
		return [
			'target' => $target,
			'actual' => $actual,
			'rate' => $rate,
			'hasTarget' => $target > 0,
			'scope' => $widest,
			// 单岗位或有全辖岗位：沿用原来的口径词；兼岗：列出覆盖的省 / 部
			'label' => $all || count($roles) <= 1
				? self::label($widest)
				: self::unionLabel(array_keys($prov), array_keys($leaf)),
			'deptCount' => $count,
			'depts' => $ids,
		];
	}

	/**
	 * 兼岗时的口径说明：「河南 + 湖北一部」。已被所在省覆盖的三级部门不重复列。
	 *
	 * @param string[] $prov
	 * @param string[] $leaf
	 */
	private static function unionLabel(array $prov, array $leaf): string {
		$parts = [];
		foreach ($prov as $p) {
			$parts[] = Org::level2Name((string)$p) !== '' ? Org::level2Name((string)$p) : (string)$p;
		}
		foreach ($leaf as $l) {
			if (in_array(Org::level2Of((string)$l), array_map('strval', $prov), true)) {
				continue;
			}
			$parts[] = Org::leafName((string)$l) !== '' ? Org::leafName((string)$l) : (string)$l;
		}
		return $parts === [] ? '' : implode(' + ', $parts);
	}

	/**
	 * 达成率的口径说明，给前端显示。
	 */
	private static function label(string $scope): string {
		switch ($scope) {
			case 'root':
				return '全辖';
			case 'dept2':
				return '本省';
			case 'dept3':
				return '本部门';
			case 'self':
				return '我的部门';
			default:
				return '';
		}
	}
}
