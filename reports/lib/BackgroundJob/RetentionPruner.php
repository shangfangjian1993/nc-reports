<?php

declare(strict_types=1);

namespace OCA\MsflReport\BackgroundJob;

use OCA\MsflReport\AppInfo\Application;
use OCA\MsflReport\Service\Retention;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IConfig;

/**
 * 每天跑一次数据保留清理（见 Retention）。
 *
 * 没有需要清理的配置时（全为 0）什么都不做。
 * 执行结果记到 appconfig，运维可以在设置页/日志里看到最近一次清理了多少。
 */
class RetentionPruner extends TimedJob {

	public function __construct(
		ITimeFactory $time,
		private Retention $retention,
		private IConfig $config,
	) {
		parent::__construct($time);
		$this->setInterval(86400);
	}

	protected function run($argument): void {
		$res = $this->retention->prune();
		$total = array_sum($res);
		$this->config->setAppValue(Application::APP_ID, 'last_retention_at', (string)time());
		$this->config->setAppValue(Application::APP_ID, 'last_retention_result', json_encode($res) ?: '{}');
		if ($total > 0) {
			error_log('[reports] retention pruned: ' . json_encode($res));
		}
	}
}
