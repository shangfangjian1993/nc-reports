<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

use DateTimeImmutable;

/**
 * ISO 周次工具：周次统一用 "2026-W48" 形式，与 PHP 的 o-\WW 一致
 */
class Week {

	public static function current(): string {
		return (new DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai')))->format('o-\WW');
	}

	public static function of(DateTimeImmutable $date): string {
		return $date->format('o-\WW');
	}

	/**
	 * @return array{0: DateTimeImmutable, 1: DateTimeImmutable} 周一 00:00 与 周日 23:59:59
	 */
	public static function range(string $weekKey): array {
		$parts = explode('-W', $weekKey);
		$year = (int)($parts[0] ?? date('o'));
		$week = (int)($parts[1] ?? date('W'));
		$start = (new DateTimeImmutable())->setISODate($year, $week, 1)->setTime(0, 0, 0);
		return [$start, $start->modify('+6 days')->setTime(23, 59, 59)];
	}

	public static function label(string $weekKey): string {
		try {
			[$start, $end] = self::range($weekKey);
		} catch (\Throwable) {
			return $weekKey;
		}
		$week = (int)explode('-W', $weekKey)[1];
		return sprintf('第 %d 周 · %s - %s', $week, $start->format('m/d'), $end->format('m/d'));
	}

	public static function isValid(string $weekKey): bool {
		return (bool)preg_match('/^\d{4}-W\d{2}$/', $weekKey);
	}

	public static function previous(string $weekKey): string {
		[$start] = self::range($weekKey);
		return self::of($start->modify('-7 days'));
	}
}
