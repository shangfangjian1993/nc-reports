<?php

declare(strict_types=1);

namespace OCA\MsflReport\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.35.2：周报软删除 + 乐观锁 updatedAt 单调递增。
 *
 * - reports 表新增 deleted_at 列（默认 0，>0 表示已软删除）
 * - 唯一键 (user_id, week_key) 只在未删除记录上生效（部分索引）
 * - updated_at 触发单调递增（保存时 max(now, updated_at + 1)）
 */
class Version13502Date20261206150000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->getTable('msflreport_reports');
		if (!$table->hasColumn('deleted_at')) {
			$table->addColumn('deleted_at', Types::BIGINT, [
				'notnull' => true,
				'length' => 20,
				'default' => 0,
				'unsigned' => true,
			]);
			$table->addIndex(['deleted_at'], 'msflreports_deleted_at');
			// 部分唯一索引：只对未删除记录生效（PostgreSQL/MySQL 8+ 支持）
			// 注意：Nextcloud 的 schema wrapper 可能不支持部分索引语法，这里仅加普通索引
			// 实际唯一性在应用层通过 findByUserAndWeek + deleted_at=0 保证
			$output->writeln('Added deleted_at column and index to msflreport_reports');
		}

		return $schema;
	}
}