<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Db\RoleAssignment;
use OCA\MsflReport\Db\RoleAssignmentMapper;
use OCA\MsflReport\Service\Org;
use OCA\MsflReport\Service\RoleStore;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * 测试基类：把组织配置固定住，跑完还原。
 *
 * 测试不能依赖线上配置——线上改了部门树，测试就不该跟着变。
 * 独立模式（默认）下 IConfig 是内存版（见 bootstrap.php），根本碰不到真实的 appconfig。
 */
abstract class BaseTestCase extends TestCase {

	protected string $savedConfig = '';

	/** 当前测试用的会话（独立模式是内存替身） */
	protected \OCP\ISession $session;

	/** 独立模式的内存 appconfig：[app][key] => value，整个测试进程共用 */
	protected static array $appValues = [];

	/** 内存用户配置：[uid][app][key] => value */
	protected static array $userValues = [];

	protected function setUp(): void {
		parent::setUp();
		// 敏感操作要二次认证：测试默认「刚刚验证过」，需要测门禁的用例自己清掉
		if (\defined('MSFL_TEST_STANDALONE') && MSFL_TEST_STANDALONE) {
			$this->session = new \OCA\MsflReport\Tests\Support\FakeSession();
			\OC::$server->set(\OCP\ISession::class, $this->session);
		} else {
			$this->session = \OCP\Server::get(\OCP\ISession::class);
		}
		$this->session->set(\OCA\MsflReport\Service\Reauth::SESSION_KEY, time());
		if (\defined('MSFL_TEST_STANDALONE') && MSFL_TEST_STANDALONE) {
			\OC::$server->set(IConfig::class, $this->memoryConfig());
		}
		$this->savedConfig = (string)Server::get(IConfig::class)->getAppValue('reports', 'org_config', '');
	}

	protected function tearDown(): void {
		Server::get(IConfig::class)->setAppValue('reports', 'org_config', $this->savedConfig);
		Org::flush();
		parent::tearDown();
	}

	/**
	 * 内存版 IConfig：只实现应用用到的 app 级读写，其余方法返回桩默认值。
	 */
	protected function memoryConfig(): IConfig {
		$cfg = $this->createStub(IConfig::class);
		$cfg->method('getAppValue')->willReturnCallback(
			static fn (string $app, string $key, $default = ''): string =>
				(string)(self::$appValues[$app][$key] ?? $default)
		);
		$cfg->method('setAppValue')->willReturnCallback(
			static function (string $app, string $key, $value): void {
				self::$appValues[$app][$key] = (string)$value;
			}
		);
		$cfg->method('deleteAppValue')->willReturnCallback(
			static function (string $app, string $key): void {
				unset(self::$appValues[$app][$key]);
			}
		);
		$cfg->method('getAppKeys')->willReturnCallback(
			static fn (string $app): array => array_keys(self::$appValues[$app] ?? [])
		);
		// 用户级配置（通知偏好等）：[uid][app][key] => value
		$cfg->method('getUserValue')->willReturnCallback(
			static fn (string $uid, string $app, string $key, $default = ''): string =>
				(string)(self::$userValues[$uid][$app][$key] ?? $default)
		);
		$cfg->method('setUserValue')->willReturnCallback(
			static function (string $uid, string $app, string $key, $value): void {
				self::$userValues[$uid][$app][$key] = (string)$value;
			}
		);
		return $cfg;
	}

	/**
	 * 写一份确定的组织配置，测试期间不受线上配置影响。
	 */
	protected function useConfig(array $over = []): void {
		$cfg = $over + [
			'root' => '华中业务部',
			'creditDept' => '信审经理',
			'staffGroups' => ['staff'],
			'tree' => [
				['id' => 'hb', 'name' => '湖北业务部', 'children' => [
					['id' => 'hb1', 'name' => '湖北一部'],
					['id' => 'hb2', 'name' => '湖北二部'],
					['id' => 'hb3', 'name' => '湖北三部'],
				]],
				['id' => 'jx', 'name' => '江西业务部', 'children' => [
					['id' => 'jx1', 'name' => '江西一部'],
				]],
			],
		];
		Server::get(IConfig::class)->setAppValue(
			'reports',
			'org_config',
			(string)json_encode($cfg, JSON_UNESCAPED_UNICODE)
		);
		Org::flush();
	}

	/** @var array<int, array{id: int, uid: string, roleId: string, dept: string}> 内存岗位表（id => 行） */
	protected array $roleRows = [];

	/** 岗位表被整表读取的次数（验证每请求缓存） */
	protected int $roleLoads = 0;

	/**
	 * 内存版岗位表：RoleStore + 假的 RoleAssignmentMapper（唯一键 uid+roleId+dept 照样生效）。
	 *
	 * @param array<int, array{0: string, 1: string, 2?: string}> $seed [uid, roleId, dept]
	 */
	protected function memoryRoleStore(array $seed = []): RoleStore {
		$this->roleRows = [];
		$this->roleLoads = 0;
		$rows = &$this->roleRows;
		$loads = &$this->roleLoads;
		foreach ($seed as $i => $r) {
			$id = $i + 1;
			$rows[$id] = ['id' => $id, 'uid' => $r[0], 'roleId' => $r[1], 'dept' => $r[2] ?? ''];
		}
		$toEntity = static function (array $r): RoleAssignment {
			$e = new RoleAssignment();
			$e->setId($r['id']);
			$e->setUid($r['uid']);
			$e->setRoleId($r['roleId']);
			$e->setDept($r['dept']);
			$e->setCreatedBy('');
			$e->setCreatedAt(0);
			return $e;
		};
		$m = $this->createStub(RoleAssignmentMapper::class);
		$m->method('findAllRows')->willReturnCallback(static function () use (&$rows, &$loads, $toEntity): array {
			$loads++;
			ksort($rows);
			return array_map($toEntity, array_values($rows));
		});
		$m->method('findOne')->willReturnCallback(static function ($id) use (&$rows, $toEntity): ?RoleAssignment {
			return isset($rows[(int)$id]) ? $toEntity($rows[(int)$id]) : null;
		});
		$m->method('insert')->willReturnCallback(static function (RoleAssignment $e) use (&$rows): RoleAssignment {
			foreach ($rows as $r) {
				if ($r['uid'] === $e->getUid() && $r['roleId'] === $e->getRoleId() && $r['dept'] === (string)$e->getDept()) {
					throw new \RuntimeException('Duplicate entry (msflroles_uniq)');
				}
			}
			$id = ($rows === [] ? 0 : max(array_keys($rows))) + 1;
			$e->setId($id);
			$rows[$id] = ['id' => $id, 'uid' => $e->getUid(), 'roleId' => $e->getRoleId(), 'dept' => (string)$e->getDept()];
			return $e;
		});
		$m->method('delete')->willReturnCallback(static function (RoleAssignment $e) use (&$rows): RoleAssignment {
			unset($rows[(int)$e->getId()]);
			return $e;
		});
		return new RoleStore($m);
	}
}
