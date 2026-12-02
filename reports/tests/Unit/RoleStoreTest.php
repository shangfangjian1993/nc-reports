<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

/**
 * 岗位表服务（RoleStore）：按人取岗位（每请求缓存）、增删、范围校验、唯一键。
 * 底层 mapper 是内存替身（BaseTestCase::memoryRoleStore），不连数据库。
 */
final class RoleStoreTest extends BaseTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->useConfig();
	}

	public function testForUserReturnsAllRowsOfThatUser(): void {
		$store = $this->memoryRoleStore([['u1', 'supervisor', 'hb1'], ['u1', 'am', 'hb2'], ['u2', 'gm', '']]);
		$this->assertSame([['supervisor', 'hb1'], ['am', 'hb2']], array_map(
			static fn (array $r): array => [$r['roleId'], $r['dept']],
			$store->forUser('u1')
		));
		$this->assertCount(1, $store->forUser('u2'));
		$this->assertSame([], $store->forUser('nobody'));
		$this->assertSame([], $store->forUser(''));
	}

	public function testTableIsReadOncePerRequest(): void {
		$store = $this->memoryRoleStore([['u1', 'gm', '']]);
		$store->forUser('u1');
		$store->forUser('u2');
		$store->all();
		$store->find(1);
		$this->assertSame(1, $this->roleLoads, '同一实例内只读一次表');
		$store->flush();
		$store->forUser('u1');
		$this->assertSame(2, $this->roleLoads);
	}

	public function testAddWritesRowAndUpdatesCache(): void {
		$store = $this->memoryRoleStore();
		$res = $store->add('u1', 'director', 'hb', 'admin');
		$this->assertTrue($res['ok'], $res['error']);
		$this->assertSame('director', $res['row']['roleId']);
		$this->assertCount(1, $this->roleRows);
		$this->assertCount(1, $store->forUser('u1'), '缓存跟着更新，不用重读');
		$this->assertSame(1, $this->roleLoads);
	}

	public function testDualRolesAreAllowed(): void {
		$store = $this->memoryRoleStore();
		$this->assertTrue($store->add('u1', 'supervisor', 'hb1')['ok']);
		$this->assertTrue($store->add('u1', 'am', 'hb2')['ok']);
		$this->assertTrue($store->add('u1', 'supervisor', 'hb3')['ok'], '同岗位不同范围也可以兼');
		$this->assertCount(3, $store->forUser('u1'));
	}

	public function testDuplicateIsRejected(): void {
		$store = $this->memoryRoleStore([['u1', 'am', 'hb1']]);
		$res = $store->add('u1', 'am', 'hb1');
		$this->assertFalse($res['ok']);
		$this->assertTrue($res['existed']);
		$this->assertStringContainsString('已经有', $res['error']);
		$this->assertCount(1, $this->roleRows);
	}

	public function testUniqueKeyRaceIsReportedAsExisting(): void {
		// 缓存里没有、库里已有（另一个请求刚写入）→ 撞唯一键，按已存在处理
		$store = $this->memoryRoleStore();
		$store->forUser('u1');
		$this->roleRows[9] = ['id' => 9, 'uid' => 'u1', 'roleId' => 'gm', 'dept' => ''];
		$res = $store->add('u1', 'gm', '');
		$this->assertFalse($res['ok']);
		$this->assertTrue($res['existed']);
	}

	public function testScopeIsValidated(): void {
		$store = $this->memoryRoleStore();
		foreach ([['director', 'hb1'], ['supervisor', 'hb'], ['am', ''], ['gm', 'hb1'], ['sysadmin', ''], ['boss', '']] as [$role, $dept]) {
			$res = $store->add('u1', $role, $dept);
			$this->assertFalse($res['ok'], $role . '/' . $dept . ' 应被拒');
			$this->assertNotSame('', $res['error']);
		}
		$this->assertSame([], $this->roleRows, '校验失败不写库');
		$this->assertFalse($store->add('', 'gm', '')['ok']);
	}

	public function testRemove(): void {
		$store = $this->memoryRoleStore([['u1', 'supervisor', 'hb1'], ['u1', 'am', 'hb2']]);
		$row = $store->remove(1);
		$this->assertSame('supervisor', $row['roleId']);
		$this->assertSame([2], array_keys($this->roleRows));
		$this->assertSame(['am'], array_column($store->forUser('u1'), 'roleId'));
		$this->assertNull($store->remove(1), '删过的再删返回 null');
		$this->assertNull($store->remove(99));
	}
}
