<?php

declare(strict_types=1);

namespace OCA\MsflReport\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.32.0：岗位表（兼岗）。
 *
 * 岗位不再从 Nextcloud 组名解析，改存应用自己的表 msfl_roles：
 * 一人可有多条岗位记录，每条自带管辖范围 dept（省 id / 三级部门 id / 空 = 全辖），
 * 权限取各条岗位的并集。部门归属仍用 Nextcloud 部门组（Org::fromGroups）。
 *
 * 唯一键 (uid, role_id, dept)：同一个人同一岗位同一范围只记一条。
 * dept 用空串而不是 NULL 表示「全辖」，这样唯一键对全辖岗位也生效
 * （NULL 在唯一索引里互不相等）。
 */
class Version13200Date20261202100000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('msfl_roles')) {
			$table = $schema->createTable('msfl_roles');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
				'unsigned' => true,
			]);
			$table->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
			$table->addColumn('role_id', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
			$table->addColumn('dept', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => '']);
			$table->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => '']);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['uid', 'role_id', 'dept'], 'msflroles_uniq');
			$table->addIndex(['uid'], 'msflroles_uid');
		}

		return $schema;
	}
}
