<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\NotificationPrefs;
use OCP\IConfig;

/**
 * 通知偏好：默认全开、按用户保存、只认已知类型。
 */
class NotificationPrefsTest extends BaseTestCase {

	public function testDefaultsAreOn(): void {
		$cfg = \OCP\Server::get(IConfig::class);
		$this->assertTrue(NotificationPrefs::wants($cfg, 'someone', NotificationPrefs::WEEKLY));
		$this->assertTrue(NotificationPrefs::wants($cfg, 'someone', NotificationPrefs::OVERDUE));
	}

	public function testSetAndRead(): void {
		$cfg = \OCP\Server::get(IConfig::class);
		NotificationPrefs::set($cfg, 'u1', NotificationPrefs::WEEKLY, false);
		$this->assertFalse(NotificationPrefs::wants($cfg, 'u1', NotificationPrefs::WEEKLY));
		$this->assertTrue(NotificationPrefs::wants($cfg, 'u1', NotificationPrefs::OVERDUE), '只关一个不影响另一个');

		$all = NotificationPrefs::all($cfg, 'u1');
		$this->assertFalse($all[NotificationPrefs::WEEKLY]);
		$this->assertTrue($all[NotificationPrefs::OVERDUE]);

		NotificationPrefs::set($cfg, 'u1', NotificationPrefs::WEEKLY, true);
		$this->assertTrue(NotificationPrefs::wants($cfg, 'u1', NotificationPrefs::WEEKLY));
	}

	public function testUnknownKindIgnored(): void {
		$cfg = \OCP\Server::get(IConfig::class);
		NotificationPrefs::set($cfg, 'u2', 'not-a-kind', false);
		$this->assertTrue(NotificationPrefs::wants($cfg, 'u2', NotificationPrefs::WEEKLY));
	}

	public function testEmptyUidGetsDefault(): void {
		$cfg = \OCP\Server::get(IConfig::class);
		$this->assertTrue(NotificationPrefs::wants($cfg, '', NotificationPrefs::WEEKLY));
	}
}
