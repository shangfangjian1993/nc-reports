<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\Org;

/**
 * 部门匹配的单元测试。
 *
 * 组名 → 部门的反查是「人归到哪个部门」的关键，
 * 组名写错就会有人落到「未分配」。
 */
final class OrgTest extends BaseTestCase {

	public function testMatchThirdLevelDepartment(): void {
		$this->useConfig();
		$hit = Org::matchDept('湖北一部');
		$this->assertNotNull($hit);
		$this->assertSame('hb1', $hit['dept3']);
		$this->assertSame('hb', $hit['dept2']);
	}

	public function testMatchSecondLevelDepartment(): void {
		$this->useConfig();
		$hit = Org::matchDept('江西业务部');
		$this->assertNotNull($hit);
		$this->assertSame('', $hit['dept3'], '二级部门没有三级归属');
		$this->assertSame('jx', $hit['dept2']);
	}

	public function testNonDepartmentGroupDoesNotMatch(): void {
		$this->useConfig();
		$this->assertNull(Org::matchDept('客户经理'));
		$this->assertNull(Org::matchDept('staff'));
		$this->assertNull(Org::matchDept('managers'));
	}

	public function testFromGroupsPicksDepartment(): void {
		$this->useConfig();
		$out = Org::fromGroups(['staff', '湖北二部']);
		$this->assertSame('hb2', $out['dept3']);
		$this->assertSame('hb', $out['dept2']);
	}

	public function testFromGroupsWithoutDepartment(): void {
		$this->useConfig();
		$out = Org::fromGroups(['staff']);
		$this->assertSame('', $out['dept3']);
	}

	public function testLevel2OfLeaf(): void {
		$this->useConfig();
		$this->assertSame('hb', Org::level2Of('hb1'));
		$this->assertSame('jx', Org::level2Of('jx1'));
	}

	public function testLeavesAndLevel2Counts(): void {
		$this->useConfig();
		// 测试配置：湖北（3 个三级部门）+ 江西（1 个）
		$this->assertCount(4, Org::leaves());
		$this->assertCount(2, Org::level2());
	}

	public function testLabelCombinesProvinceAndDepartment(): void {
		$this->useConfig();
		$label = Org::label('hb1');
		$this->assertStringContainsString('湖北一部', $label);
	}
}
