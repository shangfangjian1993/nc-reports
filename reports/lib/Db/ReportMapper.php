<?php

declare(strict_types=1);

namespace OCA\MsflReport\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Report>
 */
class ReportMapper extends QBMapper {

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'msflreport_reports', Report::class);
	}

	public function findByUserAndWeek(string $userId, string $weekKey): ?Report {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('week_key', $qb->createNamedParameter($weekKey)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return null;
		}
	}

	/**
	 * @return Report[]
	 */
	public function findByWeek(string $weekKey): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('week_key', $qb->createNamedParameter($weekKey)))
			->orderBy('updated_at', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * @return Report[]
	 */
	public function findByUser(string $userId, int $limit = 12): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('week_key', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function countByWeek(string $weekKey): int {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('id'), 'cnt')
			->from($this->getTableName())
			->where($qb->expr()->eq('week_key', $qb->createNamedParameter($weekKey)));
		$res = $qb->executeQuery();
		$row = $res->fetch();
		$res->closeCursor();
		return (int)($row['cnt'] ?? 0);
	}

	/**
	 * 本周已提交的用户 id
	 *
	 * @return string[]
	 */
	public function userIdsByWeek(string $weekKey): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('user_id')
			->from($this->getTableName())
			->where($qb->expr()->eq('week_key', $qb->createNamedParameter($weekKey)));
		$res = $qb->executeQuery();
		$ids = [];
		while ($row = $res->fetch()) {
			$ids[] = (string)$row['user_id'];
		}
		$res->closeCursor();
		return $ids;
	}

	public function deleteByUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));
		$qb->executeStatement();
	}
}
