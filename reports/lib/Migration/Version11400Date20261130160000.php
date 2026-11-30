<?php

declare(strict_types=1);

namespace OCA\MsflReport\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.14.0：台账可追溯。
 *
 *  - 项目改软删除：deleted_at / deleted_by，删错能找回，任务不连带删除
 *  - 新增操作留痕表 msflreport_audit：谁在什么时候做了什么
 *  - 周报区分草稿与提交：submitted_at，并支持封存 / 退回（lock_state）
 *      0 = 开放（过了截止时间自动封存）
 *      1 = 已封存，只有管理员能改
 *      2 = 已退回修改，不受截止时间限制
 */
class Version11400Date20261130160000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('msflreport_projects')) {
			$table = $schema->getTable('msflreport_projects');
			if (!$table->hasColumn('deleted_at')) {
				$table->addColumn('deleted_at', Types::BIGINT, [
					'notnull' => false,
					'length' => 20,
					'default' => 0,
				]);
			}
			if (!$table->hasColumn('deleted_by')) {
				$table->addColumn('deleted_by', Types::STRING, [
					'notnull' => false,
					'length' => 64,
					'default' => '',
				]);
			}
			if (!method_exists($table, 'hasIndex') || !$table->hasIndex('msflproj_deleted')) {
				$table->addIndex(['deleted_at'], 'msflproj_deleted');
			}
		}

		if ($schema->hasTable('msflreport_reports')) {
			$table = $schema->getTable('msflreport_reports');
			if (!$table->hasColumn('submitted_at')) {
				$table->addColumn('submitted_at', Types::BIGINT, [
					'notnull' => false,
					'length' => 20,
					'default' => 0,
				]);
			}
			if (!$table->hasColumn('lock_state')) {
				$table->addColumn('lock_state', Types::SMALLINT, [
					'notnull' => false,
					'default' => 0,
				]);
			}
		}

		if (!$schema->hasTable('msflreport_audit')) {
			$table = $schema->createTable('msflreport_audit');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
				'unsigned' => true,
			]);
			$table->addColumn('entity', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('entity_id', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('action', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('actor_id', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => '']);
			$table->addColumn('actor_name', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => '']);
			$table->addColumn('detail', Types::TEXT, ['notnull' => false]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['entity', 'entity_id'], 'msflaudit_entity');
			$table->addIndex(['created_at'], 'msflaudit_time');
		}

		return $schema;
	}
}
