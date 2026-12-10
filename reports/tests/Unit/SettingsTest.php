<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\Org;
use OCA\MsflReport\Service\Settings;

/**
 * 组织配置保存（Settings::save）的单元测试。
 *
 * save() 是「设置 → 岗位与组名」那个面板的落盘入口，一改就是几十个人的
 * 识别口径变了。校验分支多，所以每条都锁住。
 *
 * 真实写入 appconfig，BaseTestCase 会在 tearDown 还原。
 */
final class SettingsTest extends BaseTestCase {

	/**
	 * 一份合法的配置，改哪项就覆盖哪项。
	 *
	 * @param array<string, mixed> $over
	 * @return array<string, mixed>
	 */
	private function cfg(array $over = []): array {
		$base = [
			'root' => '华中业务部',
			'creditDept' => '信审经理',
			'staffGroups' => ['staff'],
			'tree' => [
				['id' => 'hb', 'name' => '湖北业务部', 'children' => [
					['id' => 'hb1', 'name' => '湖北一部'],
					['id' => 'hb2', 'name' => '湖北二部'],
				]],
				['id' => 'jx', 'name' => '江西业务部', 'children' => [
					['id' => 'jx1', 'name' => '江西一部'],
				]],
			],
			'targets' => [],
		];
		return $over + $base;
	}

	/**
	 * 保存并返回结果。
	 *
	 * @param array<string, mixed> $over
	 * @return array{ok: bool, errors: string[]}
	 */
	private function save(array $over = []): array {
		$result = Settings::save($this->cfg($over));
		Settings::flush();
		Org::flush();
		return $result;
	}


	/* ---------- 整份覆盖前留备份 org_config_prev ---------- */

	public function testSaveBacksUpPreviousConfig(): void {
		// 第一次保存：覆盖前没有旧值，org_config_prev 保持为空（1.33.1 起不再写空串，也就不会冲掉已有备份）
		$cfg = \OCP\Server::get(\OCP\IConfig::class);
		$cfg->deleteAppValue('reports', 'org_config_prev'); // 内存版 appconfig 跨用例共享，先清掉别的用例留下的备份
		$cfg->deleteAppValue('reports', 'org_config');
		Settings::flush();
		$this->save(['root' => '华中业务部']);
		$this->assertSame('', $cfg->getAppValue('reports', 'org_config_prev', ''), '首次保存前没有旧配置可备份');

		// 第二次保存：org_config_prev 应是「覆盖前那份完整配置」
		$this->save(['root' => '新本部']);
		$prev = json_decode($cfg->getAppValue('reports', 'org_config_prev', ''), true);
		$this->assertIsArray($prev, 'org_config_prev 应是完整 JSON');
		$this->assertSame('华中业务部', $prev['root'] ?? null, 'org_config_prev 应保留覆盖前的 root');
		// 当前 org_config 已是新值
		$this->assertSame('新本部', Settings::config()['root']);
	}

	public function testResetThenSaveKeepsBackupOfLastRealConfig(): void {
		// 恢复出厂会把当前配置存进 org_config_prev 再删 org_config；
		// 之后的第一次保存不能用空串把这份备份冲掉（1.33.1）
		$this->save(['root' => '甲本部']);
		$this->save(['root' => '乙本部']);
		Settings::reset();
		Settings::flush();
		$cfg = \OCP\Server::get(\OCP\IConfig::class);
		$prev = json_decode($cfg->getAppValue('reports', 'org_config_prev', ''), true);
		$this->assertSame('乙本部', $prev['root'] ?? null, 'reset 前应把当前配置备份到 org_config_prev');

		$this->save(['root' => '丙本部']);
		$prev = json_decode($cfg->getAppValue('reports', 'org_config_prev', ''), true);
		$this->assertIsArray($prev, 'reset 后第一次保存不能把 org_config_prev 写成空串');
		$this->assertSame('乙本部', $prev['root'] ?? null);
		$this->assertSame('丙本部', Settings::config()['root']);
	}

	/* ---------- 出厂默认信审组（1.33.2） ---------- */

	public function testFactoryDefaultCreditDeptIsXinShenJingLi(): void {
		// 生产的信审组是「信审经理」；出厂默认若是不存在的组，恢复出厂后信审排除会失效
		$this->assertSame('信审经理', Settings::CREDIT_DEPT_NAME);
		$this->assertSame('信审经理', Settings::defaults()['creditDept']);
	}

	public function testResetRestoresCreditDeptToXinShenJingLi(): void {
		$this->save(['creditDept' => '别的信审组']);
		$this->assertSame('别的信审组', Settings::creditDept());
		Settings::reset();
		Settings::flush();
		$this->assertSame('信审经理', Settings::creditDept(), '恢复出厂后信审组应为「信审经理」');
		$this->assertTrue(\OCA\MsflReport\Service\Role::isExcluded(['staff', '信审经理']), '恢复出厂后信审经理组仍被排除');
	}

	/* ---------- 乐观锁 expectedAt ---------- */

	public function testSaveWithoutExpectedAtStillWorks(): void {
		// 未传 expectedAt：向后兼容，直接保存
		$out = $this->save(['root' => '不带乐观锁']);
		$this->assertTrue($out['ok'], '不带 expectedAt 应仍能保存：' . implode('；', $out['errors']));
	}

	public function testSaveWithMatchingExpectedAtSucceeds(): void {
		// 先保存一次，读出 org_config_at
		$this->save(['root' => '初始值']);
		$cfg = \OCP\Server::get(\OCP\IConfig::class);
		$at = $cfg->getAppValue('reports', 'org_config_at', '0');

		// 带上刚读到的 at 再次保存：应成功
		$out = $this->save(['root' => '带正确 at', 'expectedAt' => $at]);
		$this->assertTrue($out['ok'], 'expectedAt 匹配时应保存成功：' . implode('；', $out['errors']));
		$this->assertSame('带正确 at', Settings::config()['root']);
	}

	public function testSaveWithStaleExpectedAtFails(): void {
		// 先保存一次，读出 org_config_at
		$this->save(['root' => '初始值']);
		$cfg = \OCP\Server::get(\OCP\IConfig::class);
		$oldAt = $cfg->getAppValue('reports', 'org_config_at', '0');

		// 模拟他人已修改配置：把 at 改成一个不同的值（time() 秒级精度，单测里两次连续保存可能同秒）
		$cfg->setAppValue('reports', 'org_config_at', '9999999999');

		// 用旧的 at 尝试保存：应失败
		$out = $this->save(['root' => '基于旧 at 的保存', 'expectedAt' => $oldAt]);
		$this->assertFalse($out['ok'], 'expectedAt 过期时应拒绝保存');
		$this->assertStringContainsString('已被他人修改', implode('；', $out['errors']));
		// 配置不应被覆盖：仍是「初始值」
		$this->assertSame('初始值', Settings::config()['root']);
	}

	public function testSaveAdvancesAtMonotonically(): void {
		// 同一秒内的两次保存也必须让 org_config_at 变化，否则第二个人能拿旧值绕过乐观锁
		$cfg = \OCP\Server::get(\OCP\IConfig::class);
		$old = time() + 100;
		$cfg->setAppValue('reports', 'org_config_at', (string)$old);
		$out = $this->save();
		$this->assertTrue($out['ok'], implode('；', $out['errors']));
		$this->assertSame($old + 1, Settings::updatedAt());
	}

	/* ---------- 正常保存 ---------- */

	public function testSavesValidConfig(): void {
		$out = $this->save();
		$this->assertTrue($out['ok'], '合法配置应当保存成功：' . implode('；', $out['errors']));
		$this->assertSame([], $out['errors']);
	}

	public function testSavedConfigIsReadable(): void {
		$this->save(['root' => '华东业务部']);
		$this->assertSame('华东业务部', Settings::config()['root']);
	}

	public function testKeepsTreeStructure(): void {
		$this->save();
		$tree = Settings::config()['tree'];
		$this->assertCount(2, $tree);
		$this->assertSame('hb', $tree[0]['id']);
		$this->assertCount(2, $tree[0]['children']);
		$this->assertSame('hb2', $tree[0]['children'][1]['id']);
	}

	public function testKeepsTargets(): void {
		// 周目标：配在三级部门上
		$this->save(['targets' => ['hb1' => 500, 'jx1' => 300]]);
		$targets = Settings::targets();
		$this->assertSame(500, $targets['hb1']);
		$this->assertSame(300, $targets['jx1']);
	}

	/* ---------- 根级字段校验 ---------- */

	public function testEmptyRootIsRejected(): void {
		$out = $this->save(['root' => '']);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('一级部门名称不能为空', implode('；', $out['errors']));
	}

	public function testTooLongRootIsRejected(): void {
		$out = $this->save(['root' => str_repeat('部', 41)]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('最多 40 个字', implode('；', $out['errors']));
	}

	public function testEmptyStaffPoolIsRejected(): void {
		// 成员池空了没人能进应用
		$out = $this->save(['staffGroups' => []]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('成员池组名至少要填一个', implode('；', $out['errors']));
	}

	public function testCreditDeptCannotBeStaffPool(): void {
		// 信审组同时是成员池 = 所有人都进不了应用
		$out = $this->save(['creditDept' => 'staff', 'staffGroups' => ['staff']]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('不能同时是成员池组', implode('；', $out['errors']));
	}

	public function testTooLongCreditDeptIsRejected(): void {
		$out = $this->save(['creditDept' => str_repeat('组', 31)]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('最多 30 个字', implode('；', $out['errors']));
	}

	/* ---------- 部门结构校验 ---------- */

	public function testEmptyTreeIsRejected(): void {
		$out = $this->save(['tree' => []]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('至少要有一个二级部门', implode('；', $out['errors']));
	}

	public function testEmptyDepartmentNameIsRejected(): void {
		$out = $this->save(['tree' => [
			['id' => 'hb', 'name' => '', 'children' => [['id' => 'hb1', 'name' => '湖北一部']]],
		]]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('没填名称', implode('；', $out['errors']));
	}

	public function testDuplicateLevel2NameIsRejected(): void {
		$out = $this->save(['tree' => [
			['id' => 'hb', 'name' => '华中', 'children' => [['id' => 'hb1', 'name' => '一部']]],
			['id' => 'jx', 'name' => '华中', 'children' => [['id' => 'jx1', 'name' => '一部']]],
		]]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('重名', implode('；', $out['errors']));
	}

	public function testDuplicateDepartmentIdIsRejected(): void {
		// id 重复会让老项目失去归属，必须报错而不是悄悄改名
		$out = $this->save(['tree' => [
			['id' => 'hb', 'name' => '湖北业务部', 'children' => [['id' => 'x', 'name' => '一部']]],
			['id' => 'jx', 'name' => '江西业务部', 'children' => [['id' => 'x', 'name' => '一部']]],
		]]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('id「x」重复', implode('；', $out['errors']));
	}

	public function testDuplicateLevel3NameWithinSameLevel2IsRejected(): void {
		$out = $this->save(['tree' => [
			['id' => 'hb', 'name' => '湖北业务部', 'children' => [
				['id' => 'hb1', 'name' => '一部'],
				['id' => 'hb2', 'name' => '一部'],
			]],
		]]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('重名', implode('；', $out['errors']));
	}

	/* ---------- 周目标校验 ---------- */

	public function testTargetOnLevel2DepartmentIsRejected(): void {
		// 目标只能配三级部门：省行的投放是下属之和，配在省上会重复计算
		$out = $this->save(['targets' => ['hb' => 1000]]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('要配在它下面的三级部门上', implode('；', $out['errors']));
	}

	public function testTargetOnUnknownDepartmentIsRejected(): void {
		$out = $this->save(['targets' => ['zz9' => 1000]]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('不存在', implode('；', $out['errors']));
	}

	public function testNegativeTargetIsRejected(): void {
		// 负数必须报错，不能被静默丢掉 —— 丢了的话用户以为填了 -100，
		// 实际存进去是「没设目标」，达成率口径就悄悄变了。
		$out = $this->save(['targets' => ['hb1' => -100]]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('不能是负数', implode('；', $out['errors']));
	}

	public function testNegativeTargetIsNotSilentlyDropped(): void {
		// 负数被 validate 拦下后，配置里不该出现这个键
		$this->save(['targets' => ['hb1' => -100]]);
		$this->assertArrayNotHasKey('hb1', Settings::targets());
	}

	public function testHugeTargetIsRejected(): void {
		$out = $this->save(['targets' => ['hb1' => 99999999]]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('太大了', implode('；', $out['errors']));
	}

	/* ---------- 清洗行为 ---------- */

	public function testGeneratedIdWhenMissing(): void {
		// id 留空要自动生成一个，不能是空串
		$this->save(['tree' => [
			['id' => '', 'name' => '湖北业务部', 'children' => [['id' => '', 'name' => '一部']]],
		]]);
		$tree = Settings::config()['tree'];
		$this->assertNotSame('', $tree[0]['id']);
		$this->assertNotSame('', $tree[0]['children'][0]['id']);
	}

	public function testIdIsLowercasedAndSanitized(): void {
		// id 只允许小写字母数字下划线横线
		$this->save(['tree' => [
			['id' => 'HB-1', 'name' => '湖北业务部', 'children' => []],
		]]);
		$this->assertSame('hb-1', Settings::config()['tree'][0]['id']);
	}

	public function testStaffGroupsAreDedupedAndTrimmed(): void {
		$this->save(['staffGroups' => [' staff ', 'staff', '', '员工组']]);
		$this->assertSame(['staff', '员工组'], Settings::config()['staffGroups']);
	}

	/* ---------- 失败时不落盘 ---------- */

	public function testFailedSaveDoesNotOverwriteConfig(): void {
		// 校验没过要保持原样，不能写半份配置进去
		Settings::flush();
		Org::flush();
		$this->useConfig(['root' => '原来的名字']);
		$before = Settings::config()['root'];

		$out = Settings::save($this->cfg(['root' => '']));
		Settings::flush();
		Org::flush();

		$this->assertFalse($out['ok']);
		$this->assertSame($before, Settings::config()['root'], '校验失败不该改动配置');
	}

	public function testRetentionDefaults(): void {
		$this->useConfig();
		$r = \OCA\MsflReport\Service\Settings::retention();
		$this->assertSame(730, $r['auditDays'], '审计默认两年');
		$this->assertSame(90, $r['deletedDays'], '回收站默认 90 天');
		$this->assertSame(0, $r['stageLogDays'], '阶段日志默认永久');
	}

	public function testRetentionSaved(): void {
		$this->useConfig();
		$res = \OCA\MsflReport\Service\Settings::save([
			'tree' => [['id' => 'hb', 'name' => '湖北业务部', 'children' => []]],
			'retention' => ['auditDays' => 365, 'deletedDays' => 30, 'stageLogDays' => 0],
		]);
		$this->assertTrue($res['ok'], implode('；', $res['errors']));
		\OCA\MsflReport\Service\Settings::flush();
		$r = \OCA\MsflReport\Service\Settings::retention();
		$this->assertSame(365, $r['auditDays']);
		$this->assertSame(30, $r['deletedDays']);
	}

	public function testRetentionRejectsTooShort(): void {
		$this->useConfig();
		$res = \OCA\MsflReport\Service\Settings::save([
			'tree' => [['id' => 'hb', 'name' => '湖北业务部', 'children' => []]],
			'retention' => ['auditDays' => 7, 'deletedDays' => 90, 'stageLogDays' => 0],
		]);
		$this->assertFalse($res['ok'], '7 天太短（刚记就删）');
		$this->assertStringContainsString('至少 30 天', implode('；', $res['errors']));
	}

	public function testRetentionClampsToRange(): void {
		$r = \OCA\MsflReport\Service\Settings::cleanRetention(['auditDays' => -5, 'deletedDays' => 99999, 'stageLogDays' => 'abc']);
		$this->assertSame(0, $r['auditDays'], '负数变 0');
		$this->assertSame(3650, $r['deletedDays'], '上限 10 年');
		$this->assertSame(0, $r['stageLogDays'], '非数字变 0');
	}
}
