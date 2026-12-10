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

	/**
	 * 所有正常查询自动加上 deleted_at = 0 条件
	 */
	protected function baseQb(): \OCP\DB\QueryBuilder\IQueryBuilder {
		$qb = $this->db->getQueryBuilder();
		$qb->where($qb->expr()->eq('deleted_at', $qb->createNamedParameter(0)));
		return $qb;
	}

	public function findByUserAndWeek(string $userId, string $weekKey): ?Report {
		$qb = $this->baseQb();
		$qb->select('*')
			->from($this->getTableName())
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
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
		$qb = $this->baseQb();
		$qb->select('*')
			->from($this->getTableName())
			->andWhere($qb->expr()->eq('week_key', $qb->createNamedParameter($weekKey)))
			->orderBy('updated_at', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * @return Report[]
	 */
	public function findByUser(string $userId, int $limit = 12, int $offset = 0): array {
		$qb = $this->baseQb();
		$qb->select('*')
			->from($this->getTableName())
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('week_key', 'DESC')
			->setMaxResults($limit)
			->setFirstResult(max(0, $offset));
		return $this->findEntities($qb);
	}

	/**
	 * 某人一共交过多少份周报（分页要用）。
	 */
	public function countByUser(string $userId): int {
		$qb = $this->baseQb();
		$qb->selectAlias($qb->func()->count('id'), 'cnt')
			->from($this->getTableName())
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$res = $qb->executeQuery();
		$row = $res->fetch();
		$res->closeCursor();
		return (int)($row['cnt'] ?? 0);
	}

	public function countByWeek(string $weekKey): int {
		$qb = $this->baseQb();
		$qb->selectAlias($qb->func()->count('id'), 'cnt')
			->from($this->getTableName())
			->andWhere($qb->expr()->eq('week_key', $qb->createNamedParameter($weekKey)));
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
		$qb = $this->baseQb();
		$qb->select('user_id')
			->from($this->getTableName())
			->andWhere($qb->expr()->eq('week_key', $qb->createNamedParameter($weekKey)));
		$res = $qb->executeQuery();
		$ids = [];
		while ($row = $res->fetch()) {
			$ids[] = (string)$row['user_id'];
		}
		$res->closeCursor();
		return $ids;
	}

	/**
	 * 最近若干周、指定用户的周报。
	 *
	 * week_key 是 '2026-W48' 形式，字典序即时间序，可以直接比大小。
	 *
	 * @param string[] $userIds
	 * @return Report[]
	 */
	public function findRecentByUsers(array $userIds, int $weeks = 12): array {
		if ($userIds === []) {
			return [];
		}
		$from = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai')))
			->modify('-' . max(0, $weeks - 1) . ' weeks')
			->format('o-\WW');
		$qb = $this->baseQb();
		$qb->select('*')
			->from($this->getTableName())
			->andWhere($qb->expr()->in('user_id', $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->gte('week_key', $qb->createNamedParameter($from)))
			->orderBy('week_key', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * 某段时间内（含两端）所有已提交的周报，用于按周聚合趋势。
	 *
	 * @return Report[]
	 */
	public function findSubmittedBetween(string $fromWeek, string $toWeek): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('deleted_at', $qb->createNamedParameter(0)))
			->andWhere($qb->expr()->gt('submitted_at', $qb->createNamedParameter(0)))
			->andWhere($qb->expr()->gte('week_key', $qb->createNamedParameter($fromWeek)))
			->andWhere($qb->expr()->lte('week_key', $qb->createNamedParameter($toWeek)));
		return $this->findEntities($qb);
	}

	/**
	 * 软删除：标记 deleted_at = now
	 *
	 * 不记「谁删的」：reports 表没有 deleted_by 列，
	 * 操作人记在审计表（audit）里，所以这里不需要 actor 参数。
	 */
	public function softDelete(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('deleted_at', $qb->createNamedParameter(time()))
			->set('updated_at', $qb->createNamedParameter(time()))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		$qb->executeStatement();
	}

	/**
	 * 恢复：deleted_at = 0
	 */
	public function restore(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('deleted_at', $qb->createNamedParameter(0))
			->set('updated_at', $qb->createNamedParameter(time()))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		$qb->executeStatement();
	}

	/**
	 * 回收站列表：只查 deleted_at > 0。
	 *
	 * $userId 非空时只查这个人的：以前是全库取前 N 条再在 PHP 里过滤，
	 * 别人删得多的时候，自己的记录会被挤出窗口、看起来像「回收站是空的」。
	 *
	 * @return Report[]
	 */
	public function findDeleted(int $limit = 60, string $userId = '', int $offset = 0): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->gt('deleted_at', $qb->createNamedParameter(0)))
			->orderBy('deleted_at', 'DESC')
			->setMaxResults($limit)
			->setFirstResult(max(0, $offset));
		if ($userId !== '') {
			$qb->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * 回收站里某人一共有多少份（分页要用）。
	 */
	public function countDeleted(string $userId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('id'), 'cnt')
			->from($this->getTableName())
			->where($qb->expr()->gt('deleted_at', $qb->createNamedParameter(0)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$res = $qb->executeQuery();
		$row = $res->fetch();
		$res->closeCursor();
		return (int)($row['cnt'] ?? 0);
	}

	/**
	 * 彻底删除软删除时间早于 $before 的周报（回收站保留期），返回行数。
	 */
	public function purgeDeletedBefore(int $before): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->gt('deleted_at', $qb->createNamedParameter(0)))
			->andWhere($qb->expr()->lt('deleted_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/**
	 * 彻底删除（仅管理员，谨慎使用）
	 */
	public function hardDelete(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		$qb->executeStatement();
	}

	/**
	 * 兼容旧接口：按用户彻底删除（迁移/测试用）
	 */
	public function deleteByUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));
		$qb->executeStatement();
	}
}
