<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

use OCA\MsflReport\Db\AuditMapper;
use OCA\MsflReport\Db\ReportMapper;
use OCA\MsflReport\Db\StageLogMapper;

/**
 * 数据保留策略：按设置里的天数清理永远增长的三类数据。
 *
 *   auditDays    审计留痕（msflreport_audit）
 *   deletedDays  回收站里的周报（deleted_at 超过这个天数就彻底删除）
 *   stageLogDays 阶段日志（msflreport_stage_log）
 *
 * 0 = 永久保留。由后台任务 RetentionPruner 每天执行。
 * 只删「过期的」，不碰任何未删除的业务数据。
 */
class Retention {

	public function __construct(
		private AuditMapper $auditMapper,
		private ReportMapper $reportMapper,
		private StageLogMapper $stageLogMapper,
	) {
	}

	/**
	 * 执行一次清理，返回各表删除的行数。
	 *
	 * @return array{audit: int, reports: int, stageLog: int}
	 */
	public function prune(int $now = 0): array {
		$now = $now > 0 ? $now : time();
		$cfg = Settings::retention();
		$out = ['audit' => 0, 'reports' => 0, 'stageLog' => 0];
		if (($cfg['auditDays'] ?? 0) > 0) {
			$out['audit'] = $this->auditMapper->deleteOlderThan($now - $cfg['auditDays'] * 86400);
		}
		if (($cfg['deletedDays'] ?? 0) > 0) {
			$out['reports'] = $this->reportMapper->purgeDeletedBefore($now - $cfg['deletedDays'] * 86400);
		}
		if (($cfg['stageLogDays'] ?? 0) > 0) {
			$out['stageLog'] = $this->stageLogMapper->deleteOlderThan($now - $cfg['stageLogDays'] * 86400);
		}
		return $out;
	}
}
