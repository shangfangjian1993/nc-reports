<?php

declare(strict_types=1);

namespace OCA\MsflReport\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 周报改版：本周拜访 / 本周起租 / 下周计划 / 下周起租 四个板块。
 * 新增各板块的明细文本与下周起租的预计数字。
 */
class Version11000Date20261129010000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('msflreport_reports')) {
			return $schema;
		}
		$table = $schema->getTable('msflreport_reports');

		// 本周拜访明细
		if (!$table->hasColumn('visit_text')) {
			$table->addColumn('visit_text', Types::TEXT, [
				'notnull' => false,
			]);
		}
		// 本周起租明细
		if (!$table->hasColumn('lease_text')) {
			$table->addColumn('lease_text', Types::TEXT, [
				'notnull' => false,
			]);
		}
		// 下周预计起租
		if (!$table->hasColumn('next_lease_count')) {
			$table->addColumn('next_lease_count', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
			]);
		}
		if (!$table->hasColumn('next_lease_amount')) {
			$table->addColumn('next_lease_amount', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
			]);
		}
		if (!$table->hasColumn('next_lease_text')) {
			$table->addColumn('next_lease_text', Types::TEXT, [
				'notnull' => false,
			]);
		}

		return $schema;
	}
}
