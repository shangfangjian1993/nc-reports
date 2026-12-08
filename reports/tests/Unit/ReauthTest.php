<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\Reauth;
use OCA\MsflReport\Service\Settings;
use OCP\ISession;

/**
 * 二次认证窗口测试：标记、过期、设置开关。
 */
class ReauthTest extends BaseTestCase {

	public function testMarkAndIsFresh(): void {
		$this->session->remove(Reauth::SESSION_KEY);
		$this->assertFalse(Reauth::isFresh($this->session), '没验证过应该不新鲜');

		Reauth::mark($this->session);
		$this->assertTrue(Reauth::isFresh($this->session), '刚验证过应该新鲜');
	}

	public function testExpiredWindow(): void {
		$this->session->set(Reauth::SESSION_KEY, time() - Reauth::WINDOW - 1);
		$this->assertFalse(Reauth::isFresh($this->session), '超过窗口应该过期');
	}

	public function testExactlyAtWindowBoundary(): void {
		$now = time();
		$this->session->set(Reauth::SESSION_KEY, $now - Reauth::WINDOW);
		$this->assertTrue(Reauth::isFresh($this->session, $now), '恰好在窗口边界仍有效');
		$this->assertFalse(Reauth::isFresh($this->session, $now + 1), '过了一秒就过期');
	}

	public function testRemaining(): void {
		$now = time();
		$this->session->set(Reauth::SESSION_KEY, $now - 100);
		$remaining = Reauth::remaining($this->session, $now);
		$this->assertSame(Reauth::WINDOW - 100, $remaining);
	}

	public function testRemainingWhenNotVerified(): void {
		$this->session->remove(Reauth::SESSION_KEY);
		$this->assertSame(0, Reauth::remaining($this->session));
	}

	public function testRequiredRespectsSetting(): void {
		// 默认开启
		$this->assertTrue(Reauth::required());

		// 关掉后 isFresh 永远返回 true
		$this->useConfig(['reauthForSensitive' => false]);
		Settings::flush();
		$this->assertFalse(Reauth::required());
		$this->session->remove(Reauth::SESSION_KEY);
		$this->assertTrue(Reauth::isFresh($this->session), '关闭二次认证后不需要验证');
	}
}
