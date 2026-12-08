<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\RateLimiter;
use OCP\AppFramework\Http\TooManyRequestsException;
use PHPUnit\Framework\TestCase;

/**
 * 限流器测试。
 *
 * 独立模式没有 Redis，hit() 应该静默放行（不阻断业务）。
 * 有 Redis 时的滑动窗口逻辑靠 staging permcheck 集成验证。
 */
class RateLimiterTest extends TestCase {

	public function testHitWithoutRedisDoesNotThrow(): void {
		// 独立模式下 \OCP\Server::get(\OC\RedisFactory::class) 会抛异常，
		// hit() 应该 catch 住并 return，不阻断业务
		RateLimiter::hit('test:no-redis', 1, 60);
		$this->assertTrue(true, '没有 Redis 时不应抛异常');
	}

	public function testHitMultipleTimesWithoutRedisDoesNotThrow(): void {
		for ($i = 0; $i < 20; $i++) {
			RateLimiter::hit('test:burst', 5, 60);
		}
		$this->assertTrue(true, '连续调用也不应抛异常');
	}
}
