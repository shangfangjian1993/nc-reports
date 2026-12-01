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
 * 分母按「谁在看」来定：
 *   root   全辖所有配了目标的三级部门
 *   dept2  本省所有配了目标的三级部门
 *   dept3  本部门
 *   self   本人所在部门；还没归部门就看不到目标
 */
class Target {

	/**
	 * 当前登录人看到的达成率。
	 *
	 * @param array $me 角色上下文
	 * @param array $depts 部门看板（每行有 id / name / level / parent / weekInvest）
	 * @return array{target: int, actual: int, rate: int, hasTarget: bool, scope: string, label: string, deptCount: int}
	 */
	public static function rateFor(array $me, array $depts): array {
		$scope = (string)($me['scope'] ?? 'none');
		$targets = Settings::targets();
		$dept2 = (string)($me['dept2'] ?? '');
		$dept3 = (string)($me['dept3'] ?? '');

		$target = 0;
		$actual = 0;
		$count = 0;

		foreach ($depts as $row) {
			$id = (string)($row['id'] ?? '');
			if ($id === '') {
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

			// 在不在「我该看的范围」里
			if ($scope === 'dept2') {
				if ($parent !== $dept2) {
					continue;
				}
			} elseif ($scope === 'dept3' || $scope === 'self') {
				if ($id !== $dept3) {
					continue;
				}
			} elseif ($scope !== 'root') {
				continue;
			}

			// 防御：配置里若混进负数（老数据或手改过 appconfig），不当成有效目标
			if ((int)$amount < 0) {
				continue;
			}
			$target += (int)$amount;
			$actual += (int)($row['weekInvest'] ?? 0);
			$count++;
		}

		// 本人还没归部门，看不到任何目标
		if (($scope === 'self' || $scope === 'dept3') && $dept3 === '') {
			$target = 0;
			$actual = 0;
			$count = 0;
		}

		$rate = 0;
		if ($target > 0) {
			$rate = (int)round($actual * 100 / $target);
		}

		return [
			'target' => $target,
			'actual' => $actual,
			'rate' => $rate,
			'hasTarget' => $target > 0,
			'scope' => $scope,
			'label' => self::label($scope),
			'deptCount' => $count,
		];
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
