<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

use OCA\MsflReport\Db\RoleAssignment;
use OCA\MsflReport\Db\RoleAssignmentMapper;

/**
 * 岗位表（msfl_roles）服务：按人取岗位、增删岗位。
 *
 * 一个人可以兼任多个岗位，每条岗位自带范围 dept：
 *   区域总监        dept = 省（二级部门）id
 *   业务主管/客户经理 dept = 三级部门 id
 *   总经理/助理/运营/渠道 dept = 空串（全辖）
 * 范围校验见 Role::scopeError()。
 *
 * 读：第一次用时整表读进来（记录数 ≈ 人数），本实例内缓存；
 * Nextcloud 的 DI 容器每个请求一份，所以就是「每请求缓存」。写操作后同步更新缓存。
 *
 * 系统管理员不进表：它只认 Nextcloud admin 账号。
 */
class RoleStore {

	/** @var array<string, array<int, array{id: int, uid: string, roleId: string, dept: string, createdBy: string, createdAt: int}>>|null */
	private ?array $byUid = null;

	public function __construct(
		private RoleAssignmentMapper $mapper,
	) {
	}

	/**
	 * 某人的全部岗位记录（按 id 升序）。
	 *
	 * @return array<int, array{id: int, uid: string, roleId: string, dept: string, createdBy: string, createdAt: int}>
	 */
	public function forUser(string $uid): array {
		if ($uid === '') {
			return [];
		}
		return $this->load()[$uid] ?? [];
	}

	/**
	 * 全部岗位记录：uid => 记录列表。
	 *
	 * @return array<string, array<int, array{id: int, uid: string, roleId: string, dept: string, createdBy: string, createdAt: int}>>
	 */
	public function all(): array {
		return $this->load();
	}

	public function find(int $id): ?array {
		foreach ($this->load() as $rows) {
			foreach ($rows as $row) {
				if ($row['id'] === $id) {
					return $row;
				}
			}
		}
		return null;
	}

	/**
	 * 加一条岗位。范围不合规 / 重复时返回 ok=false 与可读错误，不写库。
	 *
	 * @return array{ok: bool, error: string, row: array|null, existed: bool}
	 */
	public function add(string $uid, string $roleId, string $dept, string $createdBy = ''): array {
		$uid = trim($uid);
		$roleId = trim($roleId);
		$dept = trim($dept);
		if ($uid === '') {
			return ['ok' => false, 'error' => '没有指定人员', 'row' => null, 'existed' => false];
		}
		$err = Role::scopeError($roleId, $dept);
		if ($err !== '') {
			return ['ok' => false, 'error' => $err, 'row' => null, 'existed' => false];
		}
		foreach ($this->forUser($uid) as $row) {
			if ($row['roleId'] === $roleId && $row['dept'] === $dept) {
				return ['ok' => false, 'error' => '已经有这条岗位了：' . Role::entryLabel($roleId, $dept), 'row' => $row, 'existed' => true];
			}
		}
		$e = new RoleAssignment();
		$e->setUid($uid);
		$e->setRoleId($roleId);
		$e->setDept($dept);
		$e->setCreatedBy($createdBy);
		$e->setCreatedAt(time());
		try {
			$e = $this->mapper->insert($e);
		} catch (\Throwable $ex) {
			// 并发下撞上唯一键：按「已存在」处理
			$this->byUid = null;
			foreach ($this->forUser($uid) as $row) {
				if ($row['roleId'] === $roleId && $row['dept'] === $dept) {
					return ['ok' => false, 'error' => '已经有这条岗位了：' . Role::entryLabel($roleId, $dept), 'row' => $row, 'existed' => true];
				}
			}
			return ['ok' => false, 'error' => '写入岗位失败：' . $ex->getMessage(), 'row' => null, 'existed' => false];
		}
		$row = $e->toRow();
		$this->load();
		$this->byUid[$uid][] = $row;
		return ['ok' => true, 'error' => '', 'row' => $row, 'existed' => false];
	}

	/**
	 * 删一条岗位，返回被删的记录；不存在返回 null。
	 */
	public function remove(int $id): ?array {
		$row = $this->find($id);
		if ($row === null) {
			return null;
		}
		$e = $this->mapper->findOne($id);
		if ($e !== null) {
			$this->mapper->delete($e);
		}
		$uid = $row['uid'];
		$this->byUid[$uid] = array_values(array_filter(
			$this->byUid[$uid] ?? [],
			static fn (array $r): bool => $r['id'] !== $id
		));
		if ($this->byUid[$uid] === []) {
			unset($this->byUid[$uid]);
		}
		return $row;
	}

	/**
	 * 丢掉缓存（下次读重新查库）。
	 */
	public function flush(): void {
		$this->byUid = null;
	}

	/**
	 * @return array<string, array<int, array>>
	 */
	private function load(): array {
		if ($this->byUid !== null) {
			return $this->byUid;
		}
		$out = [];
		foreach ($this->mapper->findAllRows() as $e) {
			$row = $e->toRow();
			$out[$row['uid']][] = $row;
		}
		$this->byUid = $out;
		return $out;
	}
}
