<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

/**
 * 敏感数据脱敏工具。
 *
 * 用于 API 响应、审计日志、错误上报、导出等场景的最小化输出。
 * 原则：
 * - 手机号：中间 4 位打码（138****1234）
 * - 身份证号：前 6 后 4 保留，中间打码
 * - 用户 ID / UID：仅保留后 4 位（****abcd）
 * - 金额（万元）：≥ 1000 万显示为「1000+」，其他正常显示
 * - 通用文本：正则替换其中的手机号/身份证号
 */
class DataMasker {

	/** 手机号正则：11 位，1 开头 */
	private const PHONE_RE = '/\b1[3-9]\d{9}\b/';

	/** 身份证号正则：18 位（最后一位可能是 X） */
	private const IDCARD_RE = '/\b\d{17}[\dXx]\b/';

	/**
	 * 脱敏手机号：138****1234
	 */
	public static function phone(string $phone): string {
		// 对「匹配到的号码」脱敏，而不是对整串做 substr：
		// 「电话:13812345678」原来会被截成「电话:****5678」。
		return (string)preg_replace_callback(
			self::PHONE_RE,
			static fn (array $m): string => substr($m[0], 0, 3) . '****' . substr($m[0], -4),
			$phone
		);
	}

	/**
	 * 脱敏身份证号：前 6 后 4 保留
	 */
	public static function idCard(string $id): string {
		return (string)preg_replace_callback(
			self::IDCARD_RE,
			static fn (array $m): string => substr($m[0], 0, 6) . '********' . substr($m[0], -4),
			$id
		);
	}

	/**
	 * 脱敏用户 ID / UID：仅显示后 4 位
	 */
	public static function uid(string $uid): string {
		if ($uid === '' || strlen($uid) <= 4) {
			return '****';
		}
		return '****' . substr($uid, -4);
	}

	/**
	 * 脱敏金额（万元）：≥ 10000 显示为「10000+」
	 */
	public static function amount(int $amount): string {
		if ($amount >= 10000) {
			return '10000+';
		}
		return (string)$amount;
	}

	/**
	 * 通用文本脱敏：替换其中的手机号、身份证号
	 */
	public static function text(string $text): string {
		$text = preg_replace_callback(self::PHONE_RE, static fn ($m) => self::phone($m[0]), $text);
		$text = preg_replace_callback(self::IDCARD_RE, static fn ($m) => self::idCard($m[0]), $text);
		return $text;
	}

	/**
	 * 批量脱敏文本字段（用于 toApi 等数组场景）
	 *
	 * @param array<string, mixed> $data
	 * @param string[]             $textFields  需要脱敏的文本字段名
	 * @return array<string, mixed>
	 */
	public static function maskTextFields(array $data, array $textFields): array {
		foreach ($textFields as $field) {
			if (isset($data[$field]) && is_string($data[$field])) {
				$data[$field] = self::text($data[$field]);
			}
		}
		return $data;
	}

	/**
	 * 审计详情脱敏：actorId、detail 中的敏感信息
	 *
	 * @param array<string, mixed> $audit
	 * @return array<string, mixed>
	 */
	public static function audit(array $audit): array {
		if (isset($audit['actorId']) && is_string($audit['actorId'])) {
			$audit['actorId'] = self::uid($audit['actorId']);
		}
		if (isset($audit['detail']) && is_string($audit['detail'])) {
			$audit['detail'] = self::text($audit['detail']);
		}
		return $audit;
	}

	/**
	 * 周报 API 响应脱敏
	 *
	 * @param array<string, mixed> $report
	 * @return array<string, mixed>
	 */
	public static function report(array $report): array {
		// 金额脱敏
		if (isset($report['investAmount']) && is_int($report['investAmount'])) {
			$report['investAmount'] = (int)$report['investAmount']; // 保持 int，前端自己格式化
		}
		if (isset($report['nextLeaseAmount']) && is_int($report['nextLeaseAmount'])) {
			$report['nextLeaseAmount'] = (int)$report['nextLeaseAmount'];
		}
		// 文本字段脱敏手机号/身份证
		$textFields = ['visitText', 'leaseText', 'doneText', 'planText', 'riskText', 'needText', 'nextLeaseText'];
		return self::maskTextFields($report, $textFields);
	}
}