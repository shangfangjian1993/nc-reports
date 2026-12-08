<?php

declare(strict_types=1);

namespace OCA\MsflReport\Controller;

/**
 * 数据库事务助手。
 *
 * 多表写入（业务表 + 审计表、项目 + 阶段日志）必须整体成功或整体失败，
 * 否则中途出错会留下「数据改了但没留痕」这种半截状态。
 *
 * 用 trait 而不是放在 BaseApiController 里：SettingsController 继承的是
 * OCP\Controller，不经过 BaseApiController。
 */
trait Transactional {

	/**
	 * 在一个数据库事务里执行；异常时回滚。
	 *
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	protected function transactional(callable $fn): mixed {
		// 独立单测环境没有数据库（IDBConnection 依赖 Doctrine），直接执行
		if (\defined('MSFL_TEST_STANDALONE') && MSFL_TEST_STANDALONE) {
			return $fn();
		}
		$db = \OCP\Server::get(\OCP\IDBConnection::class);
		$db->beginTransaction();
		try {
			$result = $fn();
			$db->commit();
			return $result;
		} catch (\Throwable $e) {
			$db->rollBack();
			throw $e;
		}
	}
}
