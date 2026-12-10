<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

use OCA\MsflReport\AppInfo\Application;
use OCP\IConfig;

/**
 * 通知偏好（每用户）。
 *
 * 存在 Nextcloud 的用户配置里（IConfig::getUserValue），不用自己的表：
 * 一个用户两个开关，没必要建表。后台任务发通知前都先问这里。
 */
class NotificationPrefs {

	public const WEEKLY = 'notify_weekly';     // 周五催交周报
	public const OVERDUE = 'notify_overdue';   // 周一下一步逾期

	/** 默认全开 */
	public static function defaults(): array {
		return [self::WEEKLY => true, self::OVERDUE => true];
	}

	/**
	 * 某人是否接收某类通知。
	 */
	public static function wants(IConfig $config, string $uid, string $kind): bool {
		$default = self::defaults()[$kind] ?? true;
		if ($uid === '') {
			return $default;
		}
		$v = (string)$config->getUserValue($uid, Application::APP_ID, $kind, '');
		// 没存过（空串）走默认：不能因为配置后端返回空就把所有人的通知静默关掉
		return $v === '' ? $default : $v === '1';
	}

	/**
	 * @return array<string, bool>
	 */
	public static function all(IConfig $config, string $uid): array {
		$out = [];
		foreach (array_keys(self::defaults()) as $kind) {
			$out[$kind] = self::wants($config, $uid, $kind);
		}
		return $out;
	}

	public static function set(IConfig $config, string $uid, string $kind, bool $on): void {
		if (!array_key_exists($kind, self::defaults())) {
			return;
		}
		$config->setUserValue($uid, Application::APP_ID, $kind, $on ? '1' : '0');
	}
}
