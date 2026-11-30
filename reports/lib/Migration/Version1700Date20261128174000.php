<?php

declare(strict_types=1);

namespace OCA\MsflReport\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 信审团队：项目增加审查结论与意见。
 */
class Version1700Date20261128174000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('msflreport_projects')) {
			$table = $schema->getTable('msflreport_projects');
			if (!$table->hasColumn('review_status')) {
				$table->addColumn('review_status', Types::STRING, [
					'notnull' => false,
					'length' => 16,
					'default' => '',
				]);
			}
			if (!$table->hasColumn('review_note')) {
				$table->addColumn('review_note', Types::TEXT, [
					'notnull' => false,
				]);
			}
			if (!$table->hasColumn('reviewer_id')) {
				$table->addColumn('reviewer_id', Types::STRING, [
					'notnull' => false,
					'length' => 64,
					'default' => '',
				]);
			}
			if (!$table->hasColumn('reviewed_at')) {
				$table->addColumn('reviewed_at', Types::INTEGER, [
					'notnull' => false,
					'default' => 0,
				]);
			}
		}

		return $schema;
	}
}
