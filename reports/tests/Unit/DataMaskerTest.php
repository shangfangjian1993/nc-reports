<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\DataMasker;
use PHPUnit\Framework\TestCase;

/**
 * 脱敏工具的单元测试。
 *
 * 背景：脱敏结果曾经被写回可编辑的数据（周报回填表单），导致原文永久丢失。
 * 现在脱敏只用于只读展示，但工具本身的边界仍然要钉住：
 * 对混合文本只脱敏其中匹配到的部分，不能把整串截断。
 */
final class DataMaskerTest extends TestCase {

	public function testPhoneMasksOnlyTheNumber(): void {
		$this->assertSame('电话:138****5678', DataMasker::phone('电话:13812345678'));
		$this->assertSame('138****5678', DataMasker::phone('13812345678'));
		$this->assertSame('没有号码', DataMasker::phone('没有号码'));
	}

	public function testIdCardMasksOnlyTheNumber(): void {
		$this->assertSame('身份证110101********1234', DataMasker::idCard('身份证110101199001011234'));
		$this->assertSame('110101********1234', DataMasker::idCard('110101199001011234'));
	}

	/**
	 * 审计记录不能被脱敏到认不出人：actorId 原样保留，只处理 detail。
	 */
	public function testAuditKeepsActorIdAndMasksDetail(): void {
		$out = DataMasker::audit([
			'actorId' => 'liujun',
			'actorName' => '刘军',
			'detail' => '联系 13812345678',
		]);
		$this->assertSame('liujun', $out['actorId'], '审计的意义是追责，不能把操作人打码');
		$this->assertSame('刘军', $out['actorName']);
		$this->assertSame('联系 138****5678', $out['detail']);
	}
}
