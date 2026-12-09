<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

use OCP\AppFramework\Http\TooManyRequestsException;

/**
 * 简单的滑动窗口限流（Redis 有序集合）。
 *
 * 顺序很重要：先清过期、再看计数，只有没超限才记一笔。
 * 如果先记再判断，被拒绝的请求也会留在窗口里，
 * 客户端不停重试时计数永远是满的，会把自己永久锁死。
 *
 * NC 35 移除了 OC\Server::getRedisFactory()，改用 DI 容器取 RedisFactory。
 * deprecated alias 仍注册着（Server.php:587），所以 \OCP\Server::get(\OC\RedisFactory::class) 可用。
 *
 * Redis 不可用（未配置、连接断开）时放行不阻断业务，但会记一条 warning：
 * 静默失效等于没有限流，出事故时必须能在日志里查到「限流从什么时候起没生效」。
 * TooManyRequestsException 是唯一向上抛的异常。
 */
class RateLimiter {

	/** Redis 失效是否已记过日志（每进程一次，避免每个请求都刷一条） */
	private static bool $downLogged = false;

	/**
	 * @throws TooManyRequestsException
	 */
	public static function hit(string $key, int $max, int $windowSec): void {
		try {
			$factory = \OCP\Server::get(\OC\RedisFactory::class);
			$redis = $factory->getInstance();
			$now = time();
			$redis->zRemRangeByScore($key, 0, $now - $windowSec);
			$current = (int)$redis->zCard($key);
			if ($current >= $max) {
				$oldest = $redis->zRange($key, 0, 0);
				$retry = $windowSec;
				if ($oldest) {
					$retry = max(1, $windowSec - ($now - (int)explode('_', $oldest[0])[0]));
				}
				throw new TooManyRequestsException('请求过于频繁，请稍后再试', null, ['Retry-After' => (string)$retry]);
			}
			$redis->zAdd($key, $now, $now . '_' . uniqid('', true));
			$redis->expire($key, $windowSec + 1);
		} catch (TooManyRequestsException $e) {
			throw $e;
		} catch (\Throwable $e) {
			// Redis 不可用时不阻断业务，但要留痕（每进程只记一次）
			if (!self::$downLogged) {
				self::$downLogged = true;
				try {
					\OCP\Server::get(\OCP\Log\LoggerInterface::class)->warning(
						'RateLimiter: Redis 不可用，限流已放行',
						['app' => 'reports', 'exception' => $e]
					);
				} catch (\Throwable) {
					// 连日志器都拿不到（如单测独立模式），只能作罢
				}
			}
		}
	}
}
