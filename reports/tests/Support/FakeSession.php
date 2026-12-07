<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Support;

use OCP\ISession;

/**
 * 内存版会话（独立测试模式用）。
 *
 * 只实现应用真正会用到的读写方法，其余返回无害默认值。
 */
final class FakeSession implements ISession {

	/** @var array<string, mixed> */
	private array $data = [];

	public function set(string $key, $value) {
		$this->data[$key] = $value;
	}

	public function get(string $key) {
		return $this->data[$key] ?? null;
	}

	public function exists(string $key): bool {
		return array_key_exists($key, $this->data);
	}

	public function remove(string $key) {
		unset($this->data[$key]);
	}

	public function clear() {
		$this->data = [];
	}

	public function reopen(): bool {
		return true;
	}

	public function close() {
	}

	public function regenerateId(bool $deleteOldSession = true, bool $updateToken = false) {
	}

	public function getId(): string {
		return 'fake-session';
	}
}
