<?php

declare(strict_types=1);

namespace OCA\MsflReport\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 业务化改造：周报增加业绩指标，项目增加租赁业务要素与流程阶段。
 */
class Version1100Date20261128020000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('msflreport_reports')) {
			$table = $schema->getTable('msflreport_reports');
			if (!$table->hasColumn('invest_amount')) {
				$table->addColumn('invest_amount', Types::BIGINT, ['notnull' => true, 'default' => 0, 'length' => 20]);
			}
			if (!$table->hasColumn('lease_count')) {
				$table->addColumn('lease_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			}
			if (!$table->hasColumn('approve_count')) {
				$table->addColumn('approve_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			}
			if (!$table->hasColumn('visit_count')) {
				$table->addColumn('visit_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			}
		}

		if ($schema->hasTable('msflreport_projects')) {
			$table = $schema->getTable('msflreport_projects');
			if (!$table->hasColumn('client_name')) {
				$table->addColumn('client_name', Types::STRING, ['notnull' => false, 'length' => 190]);
			}
			if (!$table->hasColumn('biz_type')) {
				$table->addColumn('biz_type', Types::STRING, ['notnull' => false, 'length' => 20, 'default' => 'direct']);
			}
			if (!$table->hasColumn('asset_desc')) {
				$table->addColumn('asset_desc', Types::STRING, ['notnull' => false, 'length' => 190]);
			}
			if (!$table->hasColumn('amount')) {
				$table->addColumn('amount', Types::BIGINT, ['notnull' => true, 'default' => 0, 'length' => 20]);
			}
			if (!$table->hasColumn('term_months')) {
				$table->addColumn('term_months', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			}
			if (!$table->hasColumn('rate')) {
				$table->addColumn('rate', Types::DECIMAL, ['notnull' => true, 'default' => 0, 'precision' => 5, 'scale' => 2]);
			}
			if (!$table->hasColumn('stage')) {
				$table->addColumn('stage', Types::STRING, ['notnull' => true, 'length' => 20, 'default' => 'reserve']);
			}
			if (!$table->hasColumn('next_action')) {
				$table->addColumn('next_action', Types::STRING, ['notnull' => false, 'length' => 190]);
			}
			if (!$table->hasColumn('next_date')) {
				$table->addColumn('next_date', Types::DATE, ['notnull' => false]);
			}
		}

		return $schema;
	}
}
