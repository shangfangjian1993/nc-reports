<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

/**
 * 组织结构（全应用唯一口径，PHP 与前端共用）。
 *
 * 数据来自 Settings（可在「设置」页可视化编辑）：
 *   一级：华中业务部
 *   二级：湖北 / 河南 / 湖南 / 江西业务部
 *   三级：各省一部 / 二部 / 三部
 *
 * 三级部门 id 会写入项目数据，所以：
 *   改名 = 安全（只影响显示）；改 id = 老项目失联，设置页会把 id 锁住不允许改。
 */
class Org {

	/** @deprecated 用 root()，这里只是默认值的别名 */
	public const ROOT = Settings::ROOT_NAME;

	/** @deprecated 用 unassigned() */
	public const UNASSIGNED = Settings::UNASSIGNED_NAME;

	/** @var array<int, array>|null */
	private static ?array $treeCache = null;

	/** @var array<string, array>|null */
	private static ?array $leafCache = null;

	/** @var array<string, string>|null */
	private static ?array $level2Cache = null;

	public static function root(): string {
		return Settings::root();
	}

	public static function unassigned(): string {
		return Settings::unassigned();
	}

	/**
	 * @return array<int, array{id: string, name: string, children: array<int, array{id: string, name: string}>}>
	 */
	public static function tree(): array {
		if (self::$treeCache === null) {
			self::$treeCache = Settings::config()['tree'];
		}
		return self::$treeCache;
	}

	/**
	 * 二级部门表：id => 名称。
	 *
	 * @return array<string, string>
	 */
	public static function level2(): array {
		if (self::$level2Cache === null) {
			$out = [];
			foreach (self::tree() as $l2) {
				$out[$l2['id']] = $l2['name'];
			}
			self::$level2Cache = $out;
		}
		return self::$level2Cache;
	}

	/**
	 * 三级部门扁平表。
	 *
	 * @return array<string, array{id: string, name: string, dept2: string, dept2Name: string}>
	 */
	public static function leaves(): array {
		if (self::$leafCache === null) {
			self::$leafCache = Settings::flatten(self::tree());
		}
		return self::$leafCache;
	}

	/**
	 * 配置变更后清掉本请求的缓存。
	 */
	public static function flush(): void {
		self::$treeCache = null;
		self::$leafCache = null;
		self::$level2Cache = null;
		// 组织树来自配置，配置缓存也得一起清
		Settings::flush();
	}

	public static function isValidLeaf(string $id): bool {
		return $id !== '' && isset(self::leaves()[$id]);
	}

	public static function leafName(string $id): string {
		$leaves = self::leaves();
		return $leaves[$id]['name'] ?? '';
	}

	public static function level2Name(string $id): string {
		return self::level2()[$id] ?? '';
	}

	/**
	 * 三级部门所属的二级部门 id。
	 */
	public static function level2Of(string $leafId): string {
		$leaves = self::leaves();
		return $leaves[$leafId]['dept2'] ?? '';
	}

	/**
	 * 展示名：三级 > 二级 > 未分配。
	 */
	public static function label(string $leafId): string {
		if ($leafId === '') {
			return self::unassigned();
		}
		$leaves = self::leaves();
		if (isset($leaves[$leafId])) {
			return $leaves[$leafId]['name'];
		}
		return self::level2Name($leafId) !== '' ? self::level2Name($leafId) : self::unassigned();
	}

	/**
	 * 从 Nextcloud 组推断部门。组名可以写三级部门名（湖北一部）、
	 * 三级 id（hb1）、二级部门名（湖北业务部）或二级 id（hb）。
	 * 比较前做归一化，忽略空格与全半角差异。
	 *
	 * @param string[] $groups
	 * @return array{dept3: string, dept2: string, label: string}
	 */
	public static function fromGroups(array $groups): array {
		$leaves = self::leaves();
		$level2 = self::level2();

		$leafIndex = [];
		foreach ($leaves as $id => $leaf) {
			$leafIndex[Settings::norm((string)$id)] = $id;
			$leafIndex[Settings::norm($leaf['name'])] = $id;
		}
		$l2Index = [];
		foreach ($level2 as $id => $name) {
			$l2Index[Settings::norm((string)$id)] = $id;
			$l2Index[Settings::norm($name)] = $id;
		}

		$dept2 = '';
		foreach ($groups as $group) {
			$key = Settings::norm((string)$group);
			if ($key === '') {
				continue;
			}
			if (isset($leafIndex[$key])) {
				$leaf = $leaves[$leafIndex[$key]];
				return ['dept3' => $leaf['id'], 'dept2' => $leaf['dept2'], 'label' => $leaf['name']];
			}
			if ($dept2 === '' && isset($l2Index[$key])) {
				$dept2 = $l2Index[$key];
			}
		}

		return [
			'dept3' => '',
			'dept2' => $dept2,
			'label' => $dept2 !== '' ? $level2[$dept2] : self::unassigned(),
		];
	}

	/**
	 * 单个组名对应的部门（只认部门，不猜岗位）。
	 * 「湖北一部」「hb1」「湖北业务部」「hb」都能命中，其余返回 null。
	 *
	 * @return array{dept3: string, dept2: string, label: string}|null
	 */
	public static function matchDept(string $group): ?array {
		$key = Settings::norm($group);
		if ($key === '') {
			return null;
		}
		foreach (self::leaves() as $id => $leaf) {
			if (Settings::norm((string)$id) === $key || Settings::norm($leaf['name']) === $key) {
				return ['dept3' => $id, 'dept2' => $leaf['dept2'], 'label' => $leaf['name']];
			}
		}
		foreach (self::level2() as $id => $name) {
			if (Settings::norm((string)$id) === $key || Settings::norm($name) === $key) {
				return ['dept3' => '', 'dept2' => $id, 'label' => $name];
			}
		}
		return null;
	}

	/**
	 * 部门组名：三级优先，其次二级。
	 */
	public static function groupName(string $dept3, string $dept2): string {
		if ($dept3 !== '') {
			return self::leafName($dept3);
		}
		return $dept2 !== '' ? self::level2Name($dept2) : '';
	}

	/**
	 * 传给前端的结构：树 + 三级扁平表。
	 */
	public static function toJson(): array {
		return [
			'root' => self::root(),
			'unassigned' => self::unassigned(),
			'tree' => self::tree(),
			'leaves' => self::leaves(),
		];
	}
}
