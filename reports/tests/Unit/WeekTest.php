<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\Week;
use PHPUnit\Framework\TestCase;

/**
 * ISO 周次工具测试：格式校验、范围边界、截止时间、前后周。
 */
class WeekTest extends TestCase {

	public function testIsValidAcceptsNormalWeeks(): void {
		$this->assertTrue(Week::isValid('2026-W01'));
		$this->assertTrue(Week::isValid('2026-W49'));
		$this->assertTrue(Week::isValid('2026-W53'));
		$this->assertTrue(Week::isValid('2024-W52'));
	}

	public function testIsValidRejectsBadFormat(): void {
		$this->assertFalse(Week::isValid(''));
		$this->assertFalse(Week::isValid('2026W01'));
		$this->assertFalse(Week::isValid('2026-01'));
		$this->assertFalse(Week::isValid('26-W01'));
		$this->assertFalse(Week::isValid('2026-W1'));
		$this->assertFalse(Week::isValid('2026-W001'));
		$this->assertFalse(Week::isValid('abcd-W01'));
	}

	public function testIsValidRejectsOutOfRangeWeek(): void {
		$this->assertFalse(Week::isValid('2026-W00'), 'W00 不是合法 ISO 周');
		$this->assertFalse(Week::isValid('2026-W54'), 'W54 超出 ISO 上限');
		$this->assertFalse(Week::isValid('2026-W99'));
	}

	public function testCurrentReturnsValidFormat(): void {
		$cur = Week::current();
		$this->assertTrue(Week::isValid($cur));
		$this->assertMatchesRegularExpression('/^\d{4}-W\d{2}$/', $cur);
	}

	public function testPreviousAndNextAreInverse(): void {
		$key = '2026-W10';
		$this->assertSame($key, Week::next(Week::previous($key)));
		$this->assertSame($key, Week::previous(Week::next($key)));
	}

	public function testYearBoundary(): void {
		// 2026-W01 的上一周应该是 2025 年的最后一周
		$prev = Week::previous('2026-W01');
		$this->assertStringStartsWith('2025-W', $prev);
		// 下一周回到 2026-W01
		$this->assertSame('2026-W01', Week::next($prev));
	}

	public function testDeadlineIsFriday17(): void {
		[$start] = Week::range('2026-W49');
		$deadline = Week::deadline('2026-W49');
		$friday = $start->modify('+4 days')->setTime(17, 0, 0);
		$this->assertSame($friday->getTimestamp(), $deadline);
		// 确认是周五
		$this->assertSame('5', (new \DateTimeImmutable('@' . $deadline))->setTimezone(Week::tz())->format('N'));
	}

	public function testRangeCoversFullWeek(): void {
		[$start, $end] = Week::range('2026-W49');
		$this->assertSame('1', $start->format('N'), '周一开头');
		$this->assertSame('7', $end->format('N'), '周日结尾');
		$this->assertSame(6, (int)$start->diff($end)->days);
	}

	public function testIsFuture(): void {
		$cur = Week::current();
		$this->assertFalse(Week::isFuture($cur));
		$this->assertFalse(Week::isFuture(Week::previous($cur)));
		$this->assertTrue(Week::isFuture(Week::next($cur)));
	}

	public function testRecentReturnsCorrectCount(): void {
		$weeks = Week::recent(5, '2026-W10');
		$this->assertCount(5, $weeks);
		$this->assertSame('2026-W10', $weeks[0]['key']);
		$this->assertSame('2026-W09', $weeks[1]['key']);
		$this->assertSame('2026-W06', $weeks[4]['key']);
	}

	public function testLabelContainsWeekNumber(): void {
		$label = Week::label('2026-W49');
		$this->assertStringContainsString('49', $label);
		$this->assertStringContainsString('周', $label);
	}
}
