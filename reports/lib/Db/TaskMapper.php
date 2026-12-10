<?php

declare(strict_types=1);

namespace OCA\MsflReport\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Task>
 */
class TaskMapper extends QBMapper {

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'msflreport_tasks', Task::class);
	}

	public function findById(int $id): ?Task {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * @return Task[]
	 */
	public function findByProject(int $projectId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('status', 'ASC')
			->addOrderBy('priority', 'DESC')
			->addOrderBy('due_date', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * 某人未完成的任务（跨项目）
	 *
	 * @return Task[]
	 */
	public function findOpenByAssignee(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('assignee_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->neq('status', $qb->createNamedParameter('done')))
			->orderBy('due_date', 'ASC')
			->addOrderBy('priority', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * 某人在指定时间区间内完成的任务（用于周报回填）
	 *
	 * @return Task[]
	 */
	public function findDoneBetween(string $userId, int $from, int $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('assignee_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('done')))
			->andWhere($qb->expr()->gte('updated_at', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('updated_at', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)))
			->orderBy('updated_at', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * 每个项目的任务总数与已完成数
	 *
	 * @return array<int, array{total:int, done:int}>
	 */
	public function statsGrouped(): array {
		$out = [];

		$qb = $this->db->getQueryBuilder();
		$qb->select('project_id')
			->selectAlias($qb->func()->count('id'), 'total')
			->from($this->getTableName())
			->groupBy('project_id');
		$res = $qb->executeQuery();
		while ($row = $res->fetch()) {
			$out[(int)$row['project_id']] = ['total' => (int)$row['total'], 'done' => 0];
		}
		$res->closeCursor();

		$qb = $this->db->getQueryBuilder();
		$qb->select('project_id')
			->selectAlias($qb->func()->count('id'), 'done')
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter('done')))
			->groupBy('project_id');
		$res = $qb->executeQuery();
		while ($row = $res->fetch()) {
			$pid = (int)$row['project_id'];
			if (isset($out[$pid])) {
				$out[$pid]['done'] = (int)$row['done'];
			}
		}
		$res->closeCursor();

		return $out;
	}

	/**
	 * 把某人名下未完成的任务转给别人（交接），已完成的不动，返回行数。
	 */
	public function reassignOpenTasks(string $fromUid, string $toUid): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('assignee_id', $qb->createNamedParameter($toUid))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('assignee_id', $qb->createNamedParameter($fromUid)))
			->andWhere($qb->expr()->neq('status', $qb->createNamedParameter('done')));
		return $qb->executeStatement();
	}

	public function deleteByProject(int $projectId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
