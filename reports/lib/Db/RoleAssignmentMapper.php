<?php

declare(strict_types=1);

namespace OCA\MsflReport\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * 岗位表 msfl_roles 的读写。缓存与校验在 Service\RoleStore。
 *
 * @template-extends QBMapper<RoleAssignment>
 */
class RoleAssignmentMapper extends QBMapper {

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'msfl_roles', RoleAssignment::class);
	}

	/**
	 * 全表（岗位记录量 ≈ 人数，一次读完比逐人查便宜）。
	 *
	 * @return RoleAssignment[]
	 */
	public function findAllRows(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * @return RoleAssignment[]
	 */
	public function findByUid(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	public function findOne(int $id): ?RoleAssignment {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$rows = $this->findEntities($qb);
		return $rows[0] ?? null;
	}
}
