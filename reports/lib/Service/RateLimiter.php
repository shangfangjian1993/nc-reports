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
 * Redis 不可用（未配置、连接断开）时静默放行，不阻断业务。
 * TooManyRequestsException 是唯一向上抛的异常。
 */
class RateLimiter {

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
		} catch (\Throwable) {
			// Redis 不可用时不阻断业务
		}
	}
}
