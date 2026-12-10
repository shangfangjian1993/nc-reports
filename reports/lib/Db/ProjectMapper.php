<?php

declare(strict_types=1);

namespace OCA\MsflReport\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Project>
 */
class ProjectMapper extends QBMapper {

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'msflreport_projects', Project::class);
	}

	/**
	 * 在用的项目（未软删除）。
	 *
	 * @return Project[]
	 */
	public function findAllOrdered(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('deleted_at', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('status', 'ASC')
			->addOrderBy('updated_at', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * 回收站：已软删除的项目。
	 *
	 * @return Project[]
	 */
	public function findDeleted(int $limit = 100): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->gt('deleted_at', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('deleted_at', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * 下一步动作已逾期的在用项目（next_date < $today，且未结束、填了下一步）。
	 *
	 * @return Project[]
	 */
	public function findOverdue(string $today): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('deleted_at', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('status', $qb->createNamedParameter('done')))
			->andWhere($qb->expr()->isNotNull('next_action'))
			->andWhere($qb->expr()->neq('next_action', $qb->createNamedParameter('')))
			->andWhere($qb->expr()->isNotNull('next_date'))
			->andWhere($qb->expr()->lt('next_date', $qb->createNamedParameter($today)))
			->orderBy('next_date', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * 把某人的项目转给别人（人员交接用），返回受影响的行数。
	 */
	public function reassignOwner(string $fromUid, string $toUid): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('owner_id', $qb->createNamedParameter($toUid))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('owner_id', $qb->createNamedParameter($fromUid)));
		return $qb->executeStatement();
	}

	/**
	 * 取项目（含已软删除的）。恢复操作要用。
	 */
	public function findById(int $id, bool $includeDeleted = false): ?Project {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		if (!$includeDeleted) {
			$qb->andWhere($qb->expr()->eq('deleted_at', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		}
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}
}
