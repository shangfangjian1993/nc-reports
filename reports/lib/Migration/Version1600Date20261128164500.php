<?php

declare(strict_types=1);

namespace OCA\MsflReport\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 组织架构：项目增加归属部门（三级部门 id）。
 */
class Version1600Date20261128164500 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('msflreport_projects')) {
			$table = $schema->getTable('msflreport_projects');
			if (!$table->hasColumn('dept_id')) {
				$table->addColumn('dept_id', Types::STRING, [
					'notnull' => false,
					'length' => 20,
					'default' => '',
				]);
			}
			if (!$table->hasIndex('msflproj_dept')) {
				$table->addIndex(['dept_id'], 'msflproj_dept');
			}
		}

		return $schema;
	}
}
