<?php

declare(strict_types=1);

namespace OCA\MsflReport\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * 阶段推进留痕。
 *
 * @template-extends QBMapper<StageLog>
 */
class StageLogMapper extends QBMapper {

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'msflreport_stage_log', StageLog::class);
	}

	/**
	 * 记一次阶段推进。
	 *
	 * 和 AuditMapper 一样，写不进去也不能挡住业务推进本身。
	 */
	public function log(
		int $projectId,
		string $fromStage,
		string $toStage,
		string $note = '',
		string $actorId = '',
		string $actorName = '',
	): void {
		try {
			$row = new StageLog();
			$row->setProjectId($projectId);
			$row->setFromStage($fromStage);
			$row->setToStage($toStage);
			$row->setNote($note);
			$row->setActorId($actorId);
			$row->setActorName($actorName);
			$row->setCreatedAt(time());
			$this->insert($row);
		} catch (\Throwable $e) {
			// 留痕写不进去也不能挡住业务，但要记下来以便排查
			error_log('[reports] stage_log write failed: ' . $e->getMessage());
		}
	}

	/**
	 * 某段时间内的全部阶段推进（新的在前），用于「本周项目进展」。
	 *
	 * @return StageLog[]
	 */
	public function findBetween(int $from, int $to, int $limit = 500): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->gte('created_at', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('created_at', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * 删除早于 $before 的阶段日志（数据保留策略），返回行数。
	 */
	public function deleteOlderThan(int $before): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->lt('created_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/**
	 * 某个项目的阶段时间线（新的在前）。
	 *
	 * @return StageLog[]
	 */
	public function findByProject(int $projectId, int $limit = 50): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}
}
