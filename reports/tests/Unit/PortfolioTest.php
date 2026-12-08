<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\Portfolio;
use PHPUnit\Framework\TestCase;

/**
 * 项目组合口径测试：阶段分桶、已结束排除、汇总。
 */
class PortfolioTest extends TestCase {

	public function testBucketReserve(): void {
		$this->assertSame(Portfolio::RESERVE, Portfolio::bucket('reserve'));
		$this->assertSame(Portfolio::RESERVE, Portfolio::bucket(''), '空阶段按储备算');
	}

	public function testBucketPipeline(): void {
		foreach (['initiate', 'dd', 'risk', 'approve', 'sign'] as $stage) {
			$this->assertSame(Portfolio::PIPELINE, Portfolio::bucket($stage), "$stage 应在推进中");
		}
	}

	public function testBucketActive(): void {
		$this->assertSame(Portfolio::ACTIVE, Portfolio::bucket('fund'));
		$this->assertSame(Portfolio::ACTIVE, Portfolio::bucket('post'));
	}

	public function testIsClosed(): void {
		$this->assertTrue(Portfolio::isClosed(['status' => 'done']));
		$this->assertFalse(Portfolio::isClosed(['status' => 'active']));
		$this->assertFalse(Portfolio::isClosed([]));
	}

	public function testSummarizeExcludesDone(): void {
		$projects = [
			['stage' => 'fund', 'amount' => 100, 'status' => 'active'],
			['stage' => 'reserve', 'amount' => 50, 'status' => 'done'], // 已结束，不计
			['stage' => 'initiate', 'amount' => 200, 'status' => 'active'],
		];
		$s = Portfolio::summarize($projects);
		$this->assertSame(100, $s['activeAmount']);
		$this->assertSame(1, $s['activeCount']);
		$this->assertSame(0, $s['reserveAmount'], '已结束的储备不算');
		$this->assertSame(0, $s['reserveCount']);
		$this->assertSame(200, $s['pipelineAmount']);
		$this->assertSame(1, $s['pipelineCount']);
	}

	public function testSummarizeEmpty(): void {
		$s = Portfolio::summarize([]);
		$this->assertSame(0, $s['activeAmount']);
		$this->assertSame(0, $s['pipelineCount']);
		$this->assertSame([], $s['byStage']);
	}

	public function testByStageBreakdown(): void {
		$projects = [
			['stage' => 'fund', 'amount' => 100],
			['stage' => 'fund', 'amount' => 200],
			['stage' => 'post', 'amount' => 300],
		];
		$s = Portfolio::summarize($projects);
		$this->assertSame(2, $s['byStage']['fund']['count']);
		$this->assertSame(300, $s['byStage']['fund']['amount']);
		$this->assertSame(1, $s['byStage']['post']['count']);
		$this->assertSame(600, $s['activeAmount']);
	}
}
