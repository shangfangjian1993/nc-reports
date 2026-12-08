<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

use DateTimeImmutable;
use DateTimeZone;

/**
 * ISO 周次工具：周次统一用 "2026-W48" 形式，与 PHP 的 o-\WW 一致
 *
 * 所有时间一律按 Asia/Shanghai 算。容器里 PHP 默认时区是 UTC，
 * 以前 range() 用了默认时区、和 current() 不一致，周报页「本周完成」
 * 在周边界会算错，这里统一。
 */
class Week {

	public const TZ = 'Asia/Shanghai';

	/** 周报截止时间：周五 17:00 */
	public const DEADLINE_HOUR = 17;

	public static function tz(): DateTimeZone {
		return new DateTimeZone(self::TZ);
	}

	public static function current(): string {
		return (new DateTimeImmutable('now', self::tz()))->format('o-\WW');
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
		$start = (new DateTimeImmutable('now', self::tz()))
			->setISODate($year, $week, 1)
			->setTime(0, 0, 0);
		return [$start, $start->modify('+6 days')->setTime(23, 59, 59)];
	}

	/**
	 * 本周提交截止时间：周五 17:00（Asia/Shanghai）的 unix 秒。
	 */
	public static function deadline(string $weekKey): int {
		[$start] = self::range($weekKey);
		// 周一 +4 天 = 周五
		return $start->modify('+4 days')->setTime(self::DEADLINE_HOUR, 0, 0)->getTimestamp();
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
		if (!preg_match('/^(\d{4})-W(\d{2})$/', $weekKey, $m)) {
			return false;
		}
		$week = (int)$m[2];
		return $week >= 1 && $week <= 53;
	}

	public static function previous(string $weekKey): string {
		[$start] = self::range($weekKey);
		return self::of($start->modify('-7 days'));
	}

	public static function next(string $weekKey): string {
		[$start] = self::range($weekKey);
		return self::of($start->modify('+7 days'));
	}

	/**
	 * 是不是未来的周（晚于本周）。周次格式固定（YYYY-Www），可直接按字符串比较。
	 */
	public static function isFuture(string $weekKey): bool {
		return $weekKey > self::current();
	}

	/** 今天（Asia/Shanghai）的 Y-m-d */
	public static function today(): string {
		return (new DateTimeImmutable('now', self::tz()))->format('Y-m-d');
	}

	/** $days 天后的 Y-m-d */
	public static function daysLater(int $days): string {
		return (new DateTimeImmutable('now', self::tz()))->modify('+' . $days . ' days')->format('Y-m-d');
	}

	/**
	 * 从 $from（默认本周）往前数 $count 周，新的在前：给团队周报页的「选周」下拉用。
	 *
	 * @return array<int, array{key: string, label: string}>
	 */
	public static function recent(int $count = 26, string $from = ''): array {
		$key = $from !== '' ? $from : self::current();
		$out = [];
		for ($i = 0; $i < max(1, $count); $i++) {
			$out[] = ['key' => $key, 'label' => self::label($key)];
			$key = self::previous($key);
		}
		return $out;
	}
}
