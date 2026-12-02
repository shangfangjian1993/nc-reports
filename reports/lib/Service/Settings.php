<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

use OCA\MsflReport\AppInfo\Application;
use OCP\IConfig;
use OCP\Server;

/**
 * 组织与岗位配置（唯一存储点）。
 *
 * 存在 Nextcloud appconfig 的 org_config 键里，一段 JSON：
 *   root        一级部门名
 *   creditDept  信审组名（成员不参与本应用：进不来、不统计、不催报；留空 = 不排除任何组）
 *   staffGroups 成员池组名（应用只对这些人开放）
 *   tree        二级部门 + 三级部门
 *   roleGroups  角色 id => 组名别名列表
 *
 * 改配置只影响「以后怎么解释组名」，不改动任何历史项目数据：
 * 项目里存的是三级部门 id，所以改名安全，改 id 会让老项目失去归属。
 */
class Settings {

	public const ROOT_NAME = '华中业务部';

	public const UNASSIGNED_NAME = '未分配';

	public const CREDIT_DEPT_NAME = '信审团队';

	private const KEY = 'org_config';

	private const KEY_AT = 'org_config_at';

	/** 可配置组名的岗位。系统管理员不在此列：它只认 Nextcloud admin 账号。 */
	public const ROLE_IDS = ['gm', 'gm_assist', 'channel', 'ops', 'director', 'supervisor', 'am'];

	/** @var array|null 单请求缓存 */
	private static ?array $cache = null;

	/** @var array<string, string>|null */
	private static ?array $aliasCache = null;

	/**
	 * 出厂默认。
	 *
	 * @return array{root: string, creditDept: string, staffGroups: string[], tree: array, roleGroups: array<string, string[]>}
	 */
	public static function defaults(): array {
		return [
			'root' => self::ROOT_NAME,
			'creditDept' => self::CREDIT_DEPT_NAME,
			'staffGroups' => ['staff'],
			'tree' => [
				['id' => 'hb', 'name' => '湖北业务部', 'children' => [
					['id' => 'hb1', 'name' => '湖北一部'],
					['id' => 'hb2', 'name' => '湖北二部'],
					['id' => 'hb3', 'name' => '湖北三部'],
				]],
				['id' => 'he', 'name' => '河南业务部', 'children' => [
					['id' => 'he1', 'name' => '河南一部'],
					['id' => 'he2', 'name' => '河南二部'],
				]],
				['id' => 'hu', 'name' => '湖南业务部', 'children' => [
					['id' => 'hu1', 'name' => '湖南一部'],
					['id' => 'hu2', 'name' => '湖南二部'],
				]],
				['id' => 'jx', 'name' => '江西业务部', 'children' => [
					['id' => 'jx1', 'name' => '江西一部'],
					['id' => 'jx2', 'name' => '江西二部'],
				]],
			],
			// 周投放目标：部门 id → 目标金额（万元）。空数组 = 没设目标。
			'targets' => [],
			'roleGroups' => [
				'gm' => ['总经理'],
				'gm_assist' => ['总经理助理'],
				'channel' => ['渠道经理'],
				'ops' => ['运营经理'],
				'director' => ['区域总监'],
				'supervisor' => ['业务主管'],
				'am' => ['客户经理'],
			],
		];
	}

	/**
	 * 当前生效配置（与默认值合并，容错缺字段）。
	 */
	public static function config(): array {
		if (self::$cache !== null) {
			return self::$cache;
		}
		$defaults = self::defaults();
		$raw = self::configValue();
		if ($raw === '') {
			self::$cache = $defaults;
			return self::$cache;
		}
		$saved = json_decode($raw, true);
		if (!is_array($saved)) {
			self::$cache = $defaults;
			return self::$cache;
		}
		$out = $defaults;
		if (isset($saved['root']) && is_string($saved['root']) && trim($saved['root']) !== '') {
			$out['root'] = trim($saved['root']);
		}
		// creditDept 允许存空串 = 不排除任何组
		if (isset($saved['creditDept']) && is_string($saved['creditDept'])) {
			$out['creditDept'] = trim($saved['creditDept']);
		}
		if (isset($saved['staffGroups']) && is_array($saved['staffGroups']) && $saved['staffGroups'] !== []) {
			$out['staffGroups'] = array_values(array_filter(array_map(
				static fn ($v): string => trim((string)$v),
				$saved['staffGroups']
			), static fn (string $v): bool => $v !== ''));
		}
		if (isset($saved['tree']) && is_array($saved['tree']) && $saved['tree'] !== []) {
			$out['tree'] = self::normalizeTree($saved['tree']);
		}
		if (isset($saved['targets']) && is_array($saved['targets'])) {
			$out['targets'] = self::cleanTargets($saved['targets']);
		}
		if (isset($saved['roleGroups']) && is_array($saved['roleGroups'])) {
			foreach (self::ROLE_IDS as $id) {
				if (isset($saved['roleGroups'][$id]) && is_array($saved['roleGroups'][$id])) {
					$aliases = array_values(array_filter(array_map(
						static fn ($v): string => trim((string)$v),
						$saved['roleGroups'][$id]
					), static fn (string $v): bool => $v !== ''));
					$out['roleGroups'][$id] = $aliases !== [] ? $aliases : $defaults['roleGroups'][$id];
				}
			}
		}
		self::$cache = $out;
		return self::$cache;
	}

	/**
	 * 周投放目标：部门 id → 目标金额（万元）。
	 *
	 * @return array<string, int>
	 */
	public static function targets(): array {
		return self::config()['targets'];
	}

	/**
	 * 目标值清洗：只留整数、丢掉空 id。
	 *
	 * $dropNegative：
	 *   true  负数直接丢掉（读已存配置时用，防御脏数据）
	 *   false 负数保留（保存时用）—— 这样 validate 能给出「不能是负数」的报错，
	 *         而不是让负数悄悄变成「没设目标」，用户以为填进去了其实没生效。
	 *
	 * @param array<mixed> $in
	 * @return array<string, int>
	 */
	private static function cleanTargets(array $in, bool $dropNegative = true): array {
		$out = [];
		foreach ($in as $id => $amount) {
			$id = trim((string)$id);
			if ($id === '') {
				continue;
			}
			$amount = (int)$amount;
			if ($dropNegative && $amount < 0) {
				continue;
			}
			$out[$id] = $amount;
		}
		return $out;
	}

	/**
	 * 部门 id → 部门名（用于报错文案）。
	 *
	 * @param array<int, array> $tree
	 */
	private static function deptLabelOfId(string $id, array $tree): string {
		foreach ($tree as $l2) {
			if ($l2['id'] === $id) {
				return (string)$l2['name'];
			}
			foreach ($l2['children'] as $l3) {
				if ($l3['id'] === $id) {
					return (string)$l3['name'];
				}
			}
		}
		return $id;
	}

	public static function root(): string {
		return self::config()['root'];
	}

	public static function unassigned(): string {
		return self::UNASSIGNED_NAME;
	}

	/**
	 * 信审组名。空串表示没有排除组。
	 */
	public static function creditDept(): string {
		$cfg = self::config();
		return is_string($cfg['creditDept'] ?? null) ? $cfg['creditDept'] : '';
	}

	/** @return string[] */
	public static function staffGroups(): array {
		return self::config()['staffGroups'];
	}

	/** @return array<string, string[]> */
	public static function roleGroups(): array {
		return self::config()['roleGroups'];
	}

	/**
	 * 角色的主组名（用于「建议建这些组」的提示）。
	 */
	public static function groupOf(string $roleId): string {
		$aliases = self::roleGroups()[$roleId] ?? [];
		return $aliases[0] ?? '';
	}

	/**
	 * 组名归一化：去空白、全角转半角、英文小写。
	 * 这样「湖北 一部」「湖北一部」都能命中。
	 */
	public static function norm(string $s): string {
		$s = str_replace(['（', '）', '　', '／'], ['(', ')', '', '/'], $s);
		$s = (string)preg_replace('/\s+/u', '', $s);
		return mb_strtolower($s);
	}

	/**
	 * 组名 => 角色 id 的反查表（归一化后的 key）。
	 *
	 * @return array<string, string>
	 */
	public static function roleAliasIndex(): array {
		if (self::$aliasCache !== null) {
			return self::$aliasCache;
		}
		$out = [];
		foreach (self::roleGroups() as $id => $aliases) {
			foreach ($aliases as $alias) {
				$key = self::norm($alias);
				if ($key !== '' && !isset($out[$key])) {
					$out[$key] = $id;
				}
			}
			// 英文 id 本身也算别名
			$out[self::norm($id)] = $id;
		}
		self::$aliasCache = $out;
		return $out;
	}

	public static function isCustom(): bool {
		return self::configValue() !== '';
	}

	public static function updatedAt(): int {
		self::config(); // 触发读取（config() 返回数组；1.32.3 及以前误写成 ->root，每次 GET /api/settings 报 warning）
		$raw = (string)Server::get(IConfig::class)->getAppValue(Application::APP_ID, self::KEY_AT, '0');
		return (int)$raw;
	}

	/**
	 * 保存配置。返回 ['ok' => bool, 'errors' => string[]]。
	 *
	 * @param array $in 允许 root / creditDept / staffGroups / tree / roleGroups
	 */
	public static function save(array $in): array {
		$defaults = self::defaults();
		$clean = [
			'root' => isset($in['root']) ? trim((string)$in['root']) : $defaults['root'],
			'creditDept' => array_key_exists('creditDept', $in) ? trim((string)$in['creditDept']) : $defaults['creditDept'],
			'staffGroups' => self::cleanList($in['staffGroups'] ?? $defaults['staffGroups']),
			'tree' => self::normalizeTree(is_array($in['tree'] ?? null) ? $in['tree'] : $defaults['tree']),
			'targets' => self::cleanTargets(is_array($in['targets'] ?? null) ? $in['targets'] : [], false),
			'roleGroups' => [],
		];

		$roleIn = is_array($in['roleGroups'] ?? null) ? $in['roleGroups'] : $defaults['roleGroups'];
		foreach (self::ROLE_IDS as $id) {
			$aliases = self::cleanList(is_array($roleIn[$id] ?? null) ? $roleIn[$id] : []);
			$clean['roleGroups'][$id] = $aliases !== [] ? $aliases : $defaults['roleGroups'][$id];
		}

		$errors = self::validate($clean);
		if ($errors !== []) {
			return ['ok' => false, 'errors' => $errors];
		}

		$config = Server::get(IConfig::class);
		$config->setAppValue(
			Application::APP_ID,
			self::KEY,
			(string)json_encode($clean, JSON_UNESCAPED_UNICODE)
		);
		$config->setAppValue(Application::APP_ID, self::KEY_AT, (string)time());
		self::$cache = null;
		self::$aliasCache = null;
		return ['ok' => true, 'errors' => []];
	}

	public static function reset(): void {
		$config = Server::get(IConfig::class);
		$config->deleteAppValue(Application::APP_ID, self::KEY);
		$config->deleteAppValue(Application::APP_ID, self::KEY_AT);
		self::$cache = null;
		self::$aliasCache = null;
	}

	/**
	 * 清掉本请求内的配置缓存。
	 *
	 * 配置改了但本请求内还想读到新值时调用；
	 * 单测直接改 appconfig 后也需要它，否则读到的是上一份缓存。
	 */
	public static function flush(): void {
		self::$cache = null;
		self::$aliasCache = null;
	}

	/**
	 * 配置体检：返回 human readable 的问题列表（不含致命错误）。
	 *
	 * @return string[]
	 */
	public static function warnings(): array {
		$cfg = self::config();
		$out = [];
		$leaves = self::flatten($cfg['tree']);
		if ($leaves === []) {
			$out[] = '还没有配置任何三级部门，项目无法归属，部门看板会全落在「' . self::UNASSIGNED_NAME . '」。';
		}
		foreach (self::ROLE_IDS as $id) {
			if (($cfg['roleGroups'][$id] ?? []) === []) {
				$out[] = '角色「' . Role::roleName($id) . '」没有配置组名，该岗位不会被识别。';
			}
		}
		$all = [];
		foreach ($cfg['roleGroups'] as $id => $aliases) {
			foreach ($aliases as $alias) {
				$key = self::norm($alias);
				if (isset($all[$key]) && $all[$key] !== $id) {
					$out[] = '组名「' . $alias . '」同时映射到「' . Role::roleName($all[$key]) . '」和「' . Role::roleName($id) . '」，只会按优先级取一个。';
				}
				$all[$key] = $id;
			}
		}
		if (count(array_unique(array_map([self::class, 'norm'], $leaves ? array_column($leaves, 'name') : []))) !== count($leaves)) {
			$out[] = '存在重名的三级部门，按组名匹配时可能落到错误的部门。';
		}
		return $out;
	}

	/**
	 * @param array $tree
	 * @return string[]
	 */
	private static function validate(array $clean): array {
		$errors = [];
		if ($clean['root'] === '') {
			$errors[] = '一级部门名称不能为空。';
		} elseif (mb_strlen($clean['root']) > 40) {
			$errors[] = '一级部门名称最多 40 个字。';
		}
		if (mb_strlen($clean['creditDept']) > 30) {
			$errors[] = '信审组名称最多 30 个字。';
		}
		if ($clean['staffGroups'] === []) {
			$errors[] = '成员池组名至少要填一个，否则没人能进入应用。';
		}
		$creditKey = self::norm($clean['creditDept']);
		if ($creditKey !== '') {
			foreach ($clean['staffGroups'] as $g) {
				if (self::norm($g) === $creditKey) {
					$errors[] = '信审组「' . $clean['creditDept'] . '」不能同时是成员池组，否则所有人都进不了应用。';
				}
			}
		}

		$tree = $clean['tree'];
		if ($tree === []) {
			$errors[] = '至少要有一个二级部门。';
		}

		$ids = [];
		$l2names = [];
		foreach ($tree as $i => $l2) {
			$no = $i + 1;
			if ($l2['name'] === '') {
				$errors[] = '第 ' . $no . ' 个二级部门没填名称。';
			}
			$nameKey = self::norm($l2['name']);
			if ($nameKey !== '' && isset($l2names[$nameKey])) {
				$errors[] = '二级部门「' . $l2['name'] . '」重名了。';
			}
			$l2names[$nameKey] = true;
			if (isset($ids[$l2['id']])) {
				$errors[] = '部门 id「' . $l2['id'] . '」重复，每个部门必须有唯一 id。';
			}
			$ids[$l2['id']] = true;

			$l3names = [];
			foreach ($l2['children'] as $l3) {
				if ($l3['name'] === '') {
					$errors[] = '「' . $l2['name'] . '」下面有三级部门没填名称。';
				}
				$k = self::norm($l3['name']);
				if ($k !== '' && isset($l3names[$k])) {
					$errors[] = '「' . $l2['name'] . '」下面有重名的三级部门「' . $l3['name'] . '」。';
				}
				$l3names[$k] = true;
				if (isset($ids[$l3['id']])) {
					$errors[] = '部门 id「' . $l3['id'] . '」重复，每个部门必须有唯一 id。';
				}
				$ids[$l3['id']] = true;
			}
		}

		// 周目标：只能配在三级部门上，金额不能为负
		$leafIds = [];
		$l2Ids = [];
		foreach ($tree as $l2) {
			$l2Ids[$l2['id']] = true;
			foreach ($l2['children'] as $l3) {
				$leafIds[$l3['id']] = true;
			}
		}
		foreach ($clean['targets'] as $id => $amount) {
			if (isset($l2Ids[$id])) {
				$errors[] = '「' . self::deptLabelOfId($id, $tree) . '」是二级部门，周目标要配在它下面的三级部门上。';
				continue;
			}
			if (!isset($leafIds[$id])) {
				$errors[] = '周目标里的部门 id「' . $id . '」不存在（可能是部门被删了）。';
				continue;
			}
			if ($amount < 0) {
				$errors[] = '「' . self::deptLabelOfId($id, $tree) . '」的周目标不能是负数。';
			}
			if ($amount > 1000000) {
				$errors[] = '「' . self::deptLabelOfId($id, $tree) . '」的周目标太大了（上限 1000000 万元）。';
			}
		}

		$aliasOwner = [];
		foreach ($clean['roleGroups'] as $id => $aliases) {
			foreach ($aliases as $alias) {
				if (mb_strlen($alias) > 60) {
					$errors[] = '组名「' . $alias . '」太长。';
					continue;
				}
				if (preg_match('/[-－–:：\/·,，]/u', $alias)) {
					$errors[] = '组名「' . $alias . '」里不要带 - : / 等分隔符，否则会被拆成「岗位-部门」两段。';
				}
				$key = self::norm($alias);
				if (isset($aliasOwner[$key]) && $aliasOwner[$key] !== $id) {
					$errors[] = '组名「' . $alias . '」不能同时给「' . Role::roleName($aliasOwner[$key]) . '」和「' . Role::roleName($id) . '」。';
				}
				if ($creditKey !== '' && $key === $creditKey) {
					$errors[] = '组名「' . $alias . '」不能同时是信审组，否则这个岗位的人会被整个排除出应用。';
				}
				$aliasOwner[$key] = $id;
			}
		}

		return $errors;
	}

	/**
	 * @param array $tree
	 * @return array<int, array{id: string, name: string, children: array}>
	 */
	public static function normalizeTree(array $tree): array {
		$out = [];
		$used = [];
		foreach ($tree as $l2) {
			if (!is_array($l2)) {
				continue;
			}
			$name = trim((string)($l2['name'] ?? ''));
			$id = self::cleanId((string)($l2['id'] ?? ''), $name, $used);
			$children = [];
			foreach ((array)($l2['children'] ?? []) as $l3) {
				if (!is_array($l3)) {
					continue;
				}
				$cname = trim((string)($l3['name'] ?? ''));
				$cid = self::cleanId((string)($l3['id'] ?? ''), $cname, $used);
				$children[] = ['id' => $cid, 'name' => $cname];
			}
			$out[] = ['id' => $id, 'name' => $name, 'children' => $children];
		}
		return $out;
	}

	/**
	 * 三级部门扁平表。
	 *
	 * @param array|null $tree
	 * @return array<string, array{id: string, name: string, dept2: string, dept2Name: string}>
	 */
	public static function flatten(?array $tree = null): array {
		$tree ??= self::config()['tree'];
		$out = [];
		foreach ($tree as $l2) {
			foreach ($l2['children'] as $l3) {
				$out[$l3['id']] = [
					'id' => $l3['id'],
					'name' => $l3['name'],
					'dept2' => $l2['id'],
					'dept2Name' => $l2['name'],
				];
			}
		}
		return $out;
	}

	/**
	 * @param string[] $list
	 * @return string[]
	 */
	private static function cleanList($list): array {
		if (!is_array($list)) {
			return [];
		}
		$out = [];
		foreach ($list as $v) {
			$v = trim((string)$v);
			if ($v !== '' && !in_array($v, $out, true)) {
				$out[] = $v;
			}
		}
		return $out;
	}

	/**
	 * id 合法化：只允许小写字母数字下划线横线。
	 * 只有空 id 才自动生成；显式写了重复 id 时不悄悄改名，交给 validate 报错，
	 * 否则用户会以为存进去的是自己填的编码。
	 *
	 * @param array<string, bool> $used
	 */
	private static function cleanId(string $id, string $name, array &$used): string {
		$id = strtolower(trim($id));
		$id = (string)preg_replace('/[^a-z0-9_-]/', '', $id);
		if ($id === '') {
			$base = 'd' . substr((string)abs(crc32($name . microtime())), 0, 6);
			$id = $base;
			$n = 2;
			while (isset($used[$id])) {
				$id = $base . $n;
				$n++;
			}
		}
		$used[$id] = true;
		return $id;
	}

	private static function configValue(): string {
		$raw = (string)Server::get(IConfig::class)->getAppValue(Application::APP_ID, self::KEY, '');
		return $raw === 'null' ? '' : $raw;
	}
}
