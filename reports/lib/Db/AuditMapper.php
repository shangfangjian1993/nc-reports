<?php

declare(strict_types=1);

namespace OCA\MsflReport\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Audit>
 */
class AuditMapper extends QBMapper {

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'msflreport_audit', Audit::class);
	}

	/**
	 * 记一笔。写留痕失败不应该影响主流程，所以异常在这里吞掉。
	 */
	public function log(
		string $entity,
		int $entityId,
		string $action,
		string $actorId = '',
		string $actorName = '',
		string $detail = '',
	): void {
		try {
			$row = new Audit();
			$row->setEntity($entity);
			$row->setEntityId($entityId);
			$row->setAction($action);
			$row->setActorId($actorId);
			$row->setActorName($actorName);
			$row->setDetail($detail);
			$row->setCreatedAt(time());
			$this->insert($row);
		} catch (\Throwable $e) {
			// 留痕写不进去也不能挡住业务，但要记下来以便排查
			error_log('[reports] audit write failed: ' . $e->getMessage());
		}
	}

	/**
	 * 删除早于 $before 的留痕（数据保留策略），返回行数。
	 */
	public function deleteOlderThan(int $before): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->lt('created_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/**
	 * 某条记录的操作历史（新的在前）。
	 *
	 * @return Audit[]
	 */
	public function findByEntity(string $entity, int $entityId, int $limit = 50): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('entity', $qb->createNamedParameter($entity)))
			->andWhere($qb->expr()->eq('entity_id', $qb->createNamedParameter($entityId, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * 最近的留痕（新的在前）。
	 *
	 * @return Audit[]
	 */
	public function findRecent(int $limit = 50): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}
}
