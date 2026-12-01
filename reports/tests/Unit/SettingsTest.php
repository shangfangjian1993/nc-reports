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

	/* ---------- 岗位组名校验 ---------- */

	public function testGroupNameWithSeparatorIsRejected(): void {
		// 组名里的 - : / 会被拆成「岗位-部门」两段
		$roles = $this->cfg()['roleGroups'];
		$roles['gm'] = ['总经理-部'];
		$out = $this->save(['roleGroups' => $roles]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('不要带', implode('；', $out['errors']));
	}

	public function testSameGroupNameCannotServeTwoRoles(): void {
		// 一个组名同时给两个岗位，按组名识人时会打架
		$roles = $this->cfg()['roleGroups'];
		$roles['am'] = ['总经理'];
		$out = $this->save(['roleGroups' => $roles]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('不能同时给', implode('；', $out['errors']));
	}

	public function testCreditDeptCannotBeRoleGroup(): void {
		// 信审组同时是岗位组 = 这个岗位的人被整个排除出应用
		$roles = $this->cfg()['roleGroups'];
		$roles['am'] = ['信审经理'];
		$out = $this->save(['creditDept' => '信审经理', 'roleGroups' => $roles]);
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('不能同时是信审组', implode('；', $out['errors']));
	}

	public function testEmptyRoleGroupFallsBackToDefault(): void {
		// 岗位不能真的没有组名，否则前台没法把人归位
		$roles = $this->cfg()['roleGroups'];
		$roles['am'] = [];
		$out = $this->save(['roleGroups' => $roles]);
		$this->assertTrue($out['ok'], '空组名应当回退默认值：' . implode('；', $out['errors']));
		$this->assertSame(['客户经理'], Settings::config()['roleGroups']['am']);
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

	public function testUnknownRoleIdIsDropped(): void {
		// 角色 id 白名单之外的要丢掉，不能存进配置
		$roles = $this->cfg()['roleGroups'];
		$roles['not_a_role'] = ['某组'];
		$this->save(['roleGroups' => $roles]);
		$this->assertArrayNotHasKey('not_a_role', Settings::config()['roleGroups']);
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
}
