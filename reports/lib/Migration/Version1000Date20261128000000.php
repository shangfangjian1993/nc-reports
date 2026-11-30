<?php

declare(strict_types=1);

namespace OCA\MsflReport\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1000Date20261128000000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('msflreport_reports')) {
			$table = $schema->createTable('msflreport_reports');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
				'unsigned' => true,
			]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('week_key', Types::STRING, ['notnull' => true, 'length' => 10]);
			$table->addColumn('done_text', Types::TEXT, ['notnull' => false]);
			$table->addColumn('plan_text', Types::TEXT, ['notnull' => false]);
			$table->addColumn('risk_text', Types::TEXT, ['notnull' => false]);
			$table->addColumn('need_text', Types::TEXT, ['notnull' => false]);
			$table->addColumn('mood', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => '正常']);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['user_id', 'week_key'], 'msflrep_user_week');
			$table->addIndex(['week_key'], 'msflrep_week');
		}

		if (!$schema->hasTable('msflreport_projects')) {
			$table = $schema->createTable('msflreport_projects');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
				'unsigned' => true,
			]);
			$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 190]);
			$table->addColumn('description', Types::TEXT, ['notnull' => false]);
			$table->addColumn('owner_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 20, 'default' => 'active']);
			$table->addColumn('start_date', Types::DATE, ['notnull' => false]);
			$table->addColumn('due_date', Types::DATE, ['notnull' => false]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['status'], 'msflproj_status');
		}

		if (!$schema->hasTable('msflreport_tasks')) {
			$table = $schema->createTable('msflreport_tasks');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
				'unsigned' => true,
			]);
			$table->addColumn('project_id', Types::BIGINT, ['notnull' => true, 'length' => 20, 'unsigned' => true]);
			$table->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 190]);
			$table->addColumn('description', Types::TEXT, ['notnull' => false]);
			$table->addColumn('assignee_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 20, 'default' => 'todo']);
			$table->addColumn('priority', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('due_date', Types::DATE, ['notnull' => false]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['project_id'], 'msfltask_project');
			$table->addIndex(['assignee_id', 'status'], 'msfltask_assignee');
		}

		return $schema;
	}
}
