<?php

declare(strict_types=1);

namespace OCA\MsflReport\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.19.0：阶段推进留痕。
 *
 * 新建 msflreport_stage_log，记录项目每次推进阶段的时间、谁推的、为什么。
 * 原来的 msflreport_audit 只留一行摘要，这里是可查询的完整时间线。
 */
class Version11900Date20261201010000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('msflreport_stage_log')) {
			$table = $schema->createTable('msflreport_stage_log');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
				'unsigned' => true,
			]);
			$table->addColumn('project_id', Types::BIGINT, ['notnull' => true, 'length' => 20, 'unsigned' => true]);
			$table->addColumn('from_stage', Types::STRING, ['notnull' => false, 'length' => 20, 'default' => '']);
			$table->addColumn('to_stage', Types::STRING, ['notnull' => true, 'length' => 20, 'default' => '']);
			$table->addColumn('note', Types::TEXT, ['notnull' => false]);
			$table->addColumn('actor_id', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => '']);
			$table->addColumn('actor_name', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => '']);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['project_id'], 'msflstage_project');
			$table->addIndex(['created_at'], 'msflstage_time');
		}

		return $schema;
	}
}
