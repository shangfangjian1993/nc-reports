<?php

declare(strict_types=1);

namespace OCA\MsflReport\Migration;

use OCA\MsflReport\Service\RoleImporter;
use OCA\MsflReport\Service\RoleStore;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

/**
 * 升级后修复步骤（info.xml → repair-steps/post-migration，1.32.1）：
 * 岗位表 oc_msfl_roles 为空时，自动跑一次与 `occ reports:roles:import` 相同的导入；非空什么都不做。
 *
 * 目的：消除「升级到 1.32 → 手工导入」之间的空窗（表空时所有业务岗位都按客户经理算，
 * 总经理会暂时失去配置与管理权限）。幂等：表一旦有记录，之后每次升级都直接跳过。
 * 导入结果（新增几条、跳过几项）写升级输出与 Nextcloud 日志（warning 级，默认级别下也落盘），审计操作人记为 upgrade。
 */
class AutoImportRoles implements IRepairStep {

	public function __construct(
		private RoleStore $roleStore,
		private RoleImporter $importer,
		private LoggerInterface $logger,
	) {
	}

	public function getName(): string {
		return '岗位表为空时自动导入旧岗位组（reports:roles:import）';
	}

	public function run(IOutput $output): void {
		$this->roleStore->flush();
		$existing = array_sum(array_map('count', $this->roleStore->all()));
		if ($existing > 0) {
			$output->info('岗位表已有 ' . $existing . ' 条记录，跳过自动导入');
			return;
		}
		$lines = [];
		$r = $this->importer->run(false, static function (string $line) use ($output, &$lines): void {
			$lines[] = $line;
			$output->info($line);
		}, 'upgrade');
		$summary = '岗位表为空，已自动导入旧岗位组：新增 ' . $r['added'] . ' 条，已有 ' . $r['existed']
			. ' 条，跳过 ' . $r['skipped'] . ' 项' . ($r['failed'] ? '，失败 ' . $r['failed'] . ' 条' : '')
			. '（旧岗位组 ' . $r['groups'] . ' 个，涉及 ' . $r['users'] . ' 人）';
		$output->info($summary);
		if ($r['failed'] > 0) {
			$output->warning('有 ' . $r['failed'] . ' 条岗位导入失败，请运行 occ reports:roles:import --dry-run 核对');
		}
		// 用 warning 级别：Nextcloud 默认日志级别是 warning，info 不落盘；这是一次性的数据变更，值得留在日志里
		$this->logger->warning($summary, ['app' => 'reports', 'details' => $lines]);
	}
}
