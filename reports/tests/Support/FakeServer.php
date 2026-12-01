<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Support;

use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * \OC::$server 的最小替身（独立模式用）：按类名存取服务。
 *
 * 应用代码通过 OCP\Server::get() 取服务，nextcloud/ocp 里的实现是
 * \OC::$server->get()。测试在 setUp 里 set() 需要的服务（见 BaseTestCase）。
 */
final class FakeServer implements ContainerInterface {

	/** @var array<string, mixed> */
	private array $services = [];

	public function set(string $id, mixed $service): void {
		$this->services[$id] = $service;
	}

	public function get(string $id): mixed {
		if (!array_key_exists($id, $this->services)) {
			throw new RuntimeException('FakeServer: 测试没有注入服务 ' . $id);
		}
		return $this->services[$id];
	}

	public function has(string $id): bool {
		return array_key_exists($id, $this->services);
	}
}
