<?php

declare(strict_types=1);

namespace OCA\MsflReport\Service;

/**
 * 周报明细行（纯文本，一行一条、制表符分列）的解析。
 *
 * 明细行存在 reports 表的 *_text 列里，最后可能有一列是项目 id
 * （前端 ROW_COLS 里 {label: '项目', type: 'project'} 的那一列）。
 * 这个格式以前在两个地方各自用 substr/explode 解析，格式一变就断；
 * 现在统一走这里，并有单测护住。
 */
class ReportRows {

	/** 带「项目」列的明细字段 => 中文名（团队周报 / 项目详情都按这个列） */
	public const PROJECT_FIELDS = [
		'visitText' => '本周拜访',
		'leaseText' => '本周起租',
		'nextLeaseText' => '下周起租',
	];

	/**
	 * 一行拆成单元格（去首尾空白的空行返回 []）。
	 *
	 * @return string[]
	 */
	public static function cells(string $line): array {
		$line = rtrim($line, "\r");
		if (trim($line) === '') {
			return [];
		}
		return explode("\t", $line);
	}

	/**
	 * 这一行关联的项目 id；没有返回 0。
	 *
	 * 规则：最后一列必须是纯数字（项目 id）。以前用「行尾等于 \t<id>」判断，
	 * 等价但更脆；这里按单元格判断，容忍行尾空格。
	 *
	 * 约定：带项目列的明细字段，每行最后一定是项目下拉的值（没选就是空串），
	 * 所以「末尾是纯数字」即可视为项目 id。没有项目列的字段不要调用这个。
	 */
	public static function projectIdOfRow(string $line): int {
		$cells = self::cells($line);
		if ($cells === []) {
			return 0;
		}
		$last = trim((string)$cells[count($cells) - 1]);
		return ctype_digit($last) ? (int)$last : 0;
	}

	/**
	 * 这一行去掉项目列之后的内容（给「被写进周报」的展示用）。
	 *
	 * @return string[]
	 */
	public static function contentCells(string $line): array {
		$cells = self::cells($line);
		if ($cells !== [] && ctype_digit(trim((string)$cells[count($cells) - 1]))) {
			array_pop($cells);
		}
		return $cells;
	}

	/**
	 * 一段明细文本按行拆开（跳过空行）。
	 *
	 * @return string[]
	 */
	public static function lines(string $text): array {
		if (trim($text) === '') {
			return [];
		}
		$out = [];
		foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
			if (trim($line) !== '') {
				$out[] = $line;
			}
		}
		return $out;
	}
}
