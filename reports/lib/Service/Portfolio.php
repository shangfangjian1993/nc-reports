<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

/**
 * 项目组合口径（1.32.4 起全站唯一一处）：
 *   储备   reserve                         未立项
 *   推进中 initiate / dd / risk / approve / sign   立项到签约
 *   在管   fund / post                     已起租（起租 + 租后）
 * 已结束（status = done）的项目不进任何一类，也不进阶段分布。
 *
 * 1.32.3 及以前只把「租后」算在管，「起租」被算进推进中，与注释和「在管租赁资产」的含义相反；
 * 概览 KPI、部门看板、项目页汇总条三处都受影响，现在都走这里。
 */
class Portfolio {

	public const RESERVE = 'reserve';
	public const PIPELINE = 'pipeline';
	public const ACTIVE = 'active';

	private const ACTIVE_STAGES = ['fund', 'post'];

	/** 阶段 → 储备 / 推进中 / 在管 */
	public static function bucket(string $stage): string {
		if ($stage === '' || $stage === 'reserve') {
			return self::RESERVE;
		}
		if (in_array($stage, self::ACTIVE_STAGES, true)) {
			return self::ACTIVE;
		}
		return self::PIPELINE;
	}

	/** 项目是否已结束（不计入组合） */
	public static function isClosed(array $project): bool {
		return ($project['status'] ?? '') === 'done';
	}

	/**
	 * 汇总一批项目（projectPayload 的行）。
	 *
	 * @param iterable<array> $projects
	 * @return array{reserveAmount: int, reserveCount: int, pipelineAmount: int, pipelineCount: int, activeAmount: int, activeCount: int, byStage: array<string, array{count: int, amount: int}>}
	 */
	public static function summarize(iterable $projects): array {
		$out = [
			'reserveAmount' => 0, 'reserveCount' => 0,
			'pipelineAmount' => 0, 'pipelineCount' => 0,
			'activeAmount' => 0, 'activeCount' => 0,
			'byStage' => [],
		];
		foreach ($projects as $p) {
			if (self::isClosed($p)) {
				continue;
			}
			$stage = (string)($p['stage'] ?? 'reserve');
			$amount = (int)($p['amount'] ?? 0);
			if (!isset($out['byStage'][$stage])) {
				$out['byStage'][$stage] = ['count' => 0, 'amount' => 0];
			}
			$out['byStage'][$stage]['count']++;
			$out['byStage'][$stage]['amount'] += $amount;
			$b = self::bucket($stage);
			$out[$b . 'Amount'] += $amount;
			$out[$b . 'Count']++;
		}
		return $out;
	}
}
