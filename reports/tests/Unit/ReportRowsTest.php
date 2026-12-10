<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\ReportRows;
use PHPUnit\Framework\TestCase;

/**
 * 明细行解析：项目列在最后一格，格式变化时要有测试兜住。
 */
class ReportRowsTest extends TestCase {

	public function testProjectIdOfRow(): void {
		$this->assertSame(12, ReportRows::projectIdOfRow("华中精密制造\t李经理\t下周三出方案\t12"));
		$this->assertSame(0, ReportRows::projectIdOfRow("华中精密制造\t李经理\t下周三出方案"));
		$this->assertSame(0, ReportRows::projectIdOfRow(""));
		// 行尾空格也要认得
		$this->assertSame(7, ReportRows::projectIdOfRow("客户\t对接人\t结论\t7  "));
	}

	public function testProjectIdOnlyWhenLastCellIsNumeric(): void {
		// 最后一格是金额之类的数字但不是项目 id：只有纯数字才算
		$this->assertSame(320, ReportRows::projectIdOfRow("康泰医疗\t320\t2026-11-22\t320"));
		// 最后是日期：不是 id
		$this->assertSame(0, ReportRows::projectIdOfRow("康泰医疗\t320\t2026-11-22"));
	}

	public function testContentCellsDropsProjectColumn(): void {
		$this->assertSame(
			['康泰医疗', '320', '2026-11-22'],
			ReportRows::contentCells("康泰医疗\t320\t2026-11-22\t9")
		);
		// 约定：末尾纯数字视为项目列（带项目列的字段每行末必然是项目下拉），所以这里被去掉
		$this->assertSame(['康泰医疗'], ReportRows::contentCells("康泰医疗\t320"));
	}

	public function testLinesSkipsEmpty(): void {
		$this->assertSame([], ReportRows::lines(''));
		// 只丢空行，不改行内容（单元格里的空格可能是有意义的）
		$this->assertSame(['a', ' b '], ReportRows::lines("a\n\n b \r\n"));
		$this->assertSame(['a', 'b'], ReportRows::lines("a\r\nb"));
	}

	public function testFieldsConstants(): void {
		$this->assertSame(['visitText', 'leaseText', 'nextLeaseText'], array_keys(ReportRows::PROJECT_FIELDS));
	}
}
