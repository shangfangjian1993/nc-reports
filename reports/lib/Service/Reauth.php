<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

use OCP\ISession;

/**
 * 二次认证：敏感操作前再验一次密码。
 *
 * 以前只有一个 /api/reauth 接口返回 ok:true，服务端什么都不记，
 * 前端也不调用，所以「敏感操作需再认证」这个开关完全没生效。
 * 现在验证成功后把时间戳写进会话，敏感接口用 isFresh() 判断，
 * 超过 WINDOW 秒就要求重新验证。
 */
class Reauth {

	/** 会话里存「上次验证密码的时间」 */
	public const SESSION_KEY = 'msfl_reauth_at';

	/** 验证一次管多久（秒） */
	public const WINDOW = 900;

	/**
	 * 这次操作要不要二次认证（设置里可以关）。
	 */
	public static function required(): bool {
		return Settings::reauthForSensitive();
	}

	/**
	 * 记下「刚刚验证过」。
	 */
	public static function mark(ISession $session): void {
		$session->set(self::SESSION_KEY, time());
	}

	/**
	 * 会话里的验证是否还有效。
	 */
	public static function isFresh(ISession $session, int $now = 0): bool {
		if (!self::required()) {
			return true;
		}
		$at = (int)$session->get(self::SESSION_KEY);
		if ($at <= 0) {
			return false;
		}
		$now = $now > 0 ? $now : time();
		return ($now - $at) <= self::WINDOW;
	}

	/**
	 * 还要多久过期（秒），0 表示要重新验证。
	 */
	public static function remaining(ISession $session, int $now = 0): int {
		$at = (int)$session->get(self::SESSION_KEY);
		if ($at <= 0) {
			return 0;
		}
		$now = $now > 0 ? $now : time();
		return max(0, self::WINDOW - ($now - $at));
	}
}
