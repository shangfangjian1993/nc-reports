<?php

declare(strict_types=1);

namespace OCA\MsflReport\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.42.0：删掉从未启用的字段。
 *
 *  - projects.review_status / review_note / reviewer_id / reviewed_at
 *      1.7.0 加的「主管复核项目」，前端和接口都没接，业务上也确认不做（2026-12-08）。
 *  - reports.mood
 *      建表时留的「本周状态」枚举，前端没有输入框，任何地方也不展示。
 *
 * 留着只会误导后来人以为有这个功能。删列不可逆，部署前备份由 deploy.sh 做。
 */
class Version14200Date20261208190000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('msflreport_projects')) {
			$table = $schema->getTable('msflreport_projects');
			foreach (['review_status', 'review_note', 'reviewer_id', 'reviewed_at'] as $col) {
				if ($table->hasColumn($col)) {
					$table->dropColumn($col);
					$output->info('dropped projects.' . $col);
				}
			}
		}

		if ($schema->hasTable('msflreport_reports')) {
			$table = $schema->getTable('msflreport_reports');
			if ($table->hasColumn('mood')) {
				$table->dropColumn('mood');
				$output->info('dropped reports.mood');
			}
		}

		return $schema;
	}
}
