<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\Org;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * 测试基类：把组织配置固定住，跑完还原。
 *
 * 测试不能依赖线上配置——线上改了部门树，测试就不该跟着变。
 */
abstract class BaseTestCase extends TestCase {

	protected string $savedConfig = '';

	protected function setUp(): void {
		parent::setUp();
		$this->savedConfig = (string)Server::get(IConfig::class)->getAppValue('reports', 'org_config', '');
	}

	protected function tearDown(): void {
		Server::get(IConfig::class)->setAppValue('reports', 'org_config', $this->savedConfig);
		Org::flush();
		parent::tearDown();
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
			'roleGroups' => [
				'gm' => ['总经理'],
				'gm_assist' => ['总经理助理'],
				'channel' => ['渠道经理'],
				'ops' => ['运营经理'],
				'director' => ['区域总监'],
				'supervisor' => ['业务主管'],
				'am' => ['客户经理'],
			],
		];
		Server::get(IConfig::class)->setAppValue(
			'reports',
			'org_config',
			(string)json_encode($cfg, JSON_UNESCAPED_UNICODE)
		);
		Org::flush();
	}
}
