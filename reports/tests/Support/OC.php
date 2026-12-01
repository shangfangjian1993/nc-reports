<?php

declare(strict_types=1);

/**
 * Nextcloud 核心 \OC 类的测试替身（独立模式用）：只保留 OCP\Server::get() 用到的 $server。
 */
class OC {
	/** @var \OCA\MsflReport\Tests\Support\FakeServer */
	public static $server;
}
