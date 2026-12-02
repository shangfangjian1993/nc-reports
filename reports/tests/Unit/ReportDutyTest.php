<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\BackgroundJob\WeeklyReminder;
use OCA\MsflReport\Db\AuditMapper;
use OCA\MsflReport\Db\ReportMapper;
use OCA\MsflReport\Migration\AutoImportRoles;
use OCA\MsflReport\Service\Membership;
use OCA\MsflReport\Service\ReportDuty;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\RoleImporter;
use OCA\MsflReport\Service\RoleStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use Psr\Log\LoggerInterface;

/**
 * 1.32.1「只有客户经理、业务主管需要写周报」与「岗位表为空时升级自动导入」。
 *
 *   - Role::mustReport：各岗位、兼岗、无岗位记录的成员池用户、系统管理员；
 *   - ReportDuty::tally：应交 / 已交 / 未交只算需要写周报的人；
 *   - ReportDuty::dueUsers + WeeklyReminder::remind：催报名单；
 *   - AutoImportRoles：空表 → 导入；非空 → 不动；幂等。
 */
final class ReportDutyTest extends BaseTestCase {

	/** @var array<string, array{groups: string[], admin: bool}> */
	private array $people = [];

	private ?IGroupManager $gm = null;
	private ?IUserManager $um = null;

	protected function setUp(): void {
		parent::setUp();
		$this->useConfig();
		Membership::flush();
		$this->people = [];
		$people = &$this->people;

		$gm = $this->createStub(IGroupManager::class);
		$gm->method('get')->willReturnCallback(fn ($gid): IGroup => $this->group((string)$gid));
		$gm->method('search')->willReturnCallback(function () use (&$people): array {
			$all = [];
			foreach ($people as $info) {
				foreach ($info['groups'] as $g) {
					$all[$g] = true;
				}
			}
			return array_map(fn (string $g): IGroup => $this->group($g), array_keys($all));
		});
		$gm->method('getUserGroupIds')->willReturnCallback(
			static function (IUser $u) use (&$people): array {
				return $people[$u->getUID()]['groups'] ?? [];
			}
		);
		$gm->method('isAdmin')->willReturnCallback(
			static function ($uid) use (&$people): bool {
				return (bool)($people[(string)$uid]['admin'] ?? false);
			}
		);
		$this->gm = $gm;

		$um = $this->createStub(IUserManager::class);
		$um->method('get')->willReturnCallback(
			function ($uid) use (&$people): ?IUser {
				return isset($people[(string)$uid]) ? $this->user((string)$uid) : null;
			}
		);
		$this->um = $um;
	}

	protected function tearDown(): void {
		Membership::flush();
		parent::tearDown();
	}

	private function user(string $uid): IUser {
		$u = $this->createStub(IUser::class);
		$u->method('getUID')->willReturn($uid);
		$u->method('getDisplayName')->willReturn($uid);
		return $u;
	}

	private function group(string $gid): IGroup {
		$people = &$this->people;
		$g = $this->createStub(IGroup::class);
		$g->method('getGID')->willReturn($gid);
		$g->method('getUsers')->willReturnCallback(function () use (&$people, $gid): array {
			$out = [];
			foreach ($people as $uid => $info) {
				if (in_array($gid, $info['groups'], true)) {
					$out[] = $this->user((string)$uid);
				}
			}
			return $out;
		});
		return $g;
	}

	private function person(string $uid, array $groups, bool $admin = false): void {
		$this->people[$uid] = ['groups' => $groups, 'admin' => $admin];
	}

	private static function row(string $roleId, string $dept = ''): array {
		return ['id' => 0, 'roleId' => $roleId, 'dept' => $dept];
	}

	private static function must(array $rows, array $groups = ['staff', '湖北一部'], bool $admin = false): bool {
		return Role::mustReport(Role::context($groups, $admin, $rows));
	}

	// ---------------------------------------------------------------- 口径：Role::mustReport

	public function testOnlyCustomerManagerAndSupervisorMustReport(): void {
		$this->assertTrue(self::must([self::row('am', 'hb1')]), '客户经理要写');
		$this->assertTrue(self::must([self::row('supervisor', 'hb1')]), '业务主管要写');
		$this->assertFalse(self::must([self::row('gm')]), '总经理不写');
		$this->assertFalse(self::must([self::row('gm_assist')]), '总经理助理不写');
		$this->assertFalse(self::must([self::row('ops')]), '运营经理不写');
		$this->assertFalse(self::must([self::row('channel')]), '渠道经理不写');
		$this->assertFalse(self::must([self::row('director', 'hb')]), '区域总监不写');
	}

	public function testCatalogCarriesReportsFlag(): void {
		$flags = [];
		foreach (Role::catalog() as $r) {
			$flags[$r['id']] = $r['reports'];
		}
		$this->assertSame(['supervisor', 'am'], array_keys(array_filter($flags)));
		$this->assertFalse($flags['sysadmin']);
	}

	public function testDualRoleMustReportIfAnyRoleReports(): void {
		$this->assertTrue(self::must([self::row('director', 'hb'), self::row('am', 'hb1')]), '总监 + 客户经理 → 要写');
		$this->assertFalse(self::must([self::row('director', 'he'), self::row('channel')]), '总监 + 渠道经理 → 不写');
		$this->assertTrue(self::must([self::row('gm'), self::row('supervisor', 'hb2')]), '总经理 + 业务主管 → 要写');
		$this->assertTrue(self::must([self::row('supervisor', 'hb1'), self::row('am', 'hb2')]), '主管 + 客户经理 → 要写');
	}

	public function testStaffWithoutRowsMustReport(): void {
		$ctx = Role::context(['staff', '湖北二部']);
		$this->assertSame('am', $ctx['id']);
		$this->assertTrue($ctx['mustReport'], '无岗位记录、按客户经理算的成员池用户 → 要写');
		$this->assertTrue(self::must([], ['staff']), '连部门组都没有也要写');
	}

	public function testSysadminAndGuestDoNotReport(): void {
		$this->assertFalse(self::must([], ['admin'], true), '系统管理员不写');
		$this->assertFalse(self::must([self::row('am', 'hb1')], ['admin', 'staff'], true), 'NC 管理员即使表里有客户经理也不写');
		$this->assertFalse(self::must([], ['其他组']), '不在成员池、没有岗位的人不写');
	}

	public function testContextExposesMustReport(): void {
		$this->assertFalse(Role::context(['staff'], false, [self::row('gm')])['mustReport']);
		$this->assertTrue(Role::context(['staff'], false, [self::row('am', 'hb1')])['mustReport']);
		$this->assertArrayHasKey('mustReport', Role::context(['x']));
	}

	// ---------------------------------------------------------------- 团队统计：ReportDuty::tally

	public function testTallyCountsOnlyMembersWhoMustReport(): void {
		$members = [
			['uid' => 'am1', 'mustReport' => true],
			['uid' => 'sup1', 'mustReport' => true],
			['uid' => 'am2', 'mustReport' => true],
			['uid' => 'dir', 'mustReport' => false],
			['uid' => 'gm', 'mustReport' => false],
		];
		// dir 以前交过（历史数据）：照常保留，但不进分子分母
		$t = ReportDuty::tally($members, ['am1', 'dir']);
		$this->assertSame(3, $t['total']);
		$this->assertSame(1, $t['submitted']);
		$this->assertSame(['sup1', 'am2'], array_column($t['pending'], 'uid'));
		$this->assertSame(['am1', 'sup1', 'am2'], array_column($t['due'], 'uid'));
	}

	public function testTallyFallsBackToRolesWhenFlagMissing(): void {
		$members = [
			['uid' => 'a', 'roleId' => 'director', 'roles' => [['id' => 'director'], ['id' => 'am']]],
			['uid' => 'b', 'roleId' => 'director', 'roles' => [['id' => 'director'], ['id' => 'channel']]],
			['uid' => 'c', 'roleId' => 'supervisor'],
		];
		$t = ReportDuty::tally($members, []);
		$this->assertSame(['a', 'c'], array_column($t['pending'], 'uid'));
	}

	public function testTallyEmpty(): void {
		$t = ReportDuty::tally([['uid' => 'gm', 'mustReport' => false]], ['gm']);
		$this->assertSame(0, $t['total']);
		$this->assertSame(0, $t['submitted']);
		$this->assertSame([], $t['pending']);
	}

	// ---------------------------------------------------------------- 催报名单

	private function seedPool(): RoleStore {
		$this->person('am1', ['staff', '湖北一部']);
		$this->person('sup1', ['staff', '湖北一部']);
		$this->person('dir', ['staff']);
		$this->person('dual_da', ['staff']);
		$this->person('dual_dc', ['staff']);
		$this->person('chn', ['staff']);
		$this->person('gm', ['staff']);
		$this->person('norow', ['staff', '湖北二部']);
		$this->person('boss', ['staff', 'admin'], true);
		$this->person('credit', ['staff', '信审经理']);
		$this->person('outsider', ['其他组']);
		return $this->memoryRoleStore([
			['am1', 'am', 'hb1'],
			['sup1', 'supervisor', 'hb1'],
			['dir', 'director', 'hb'],
			['dual_da', 'director', 'hb'], ['dual_da', 'am', 'hb2'],
			['dual_dc', 'director', 'he'], ['dual_dc', 'channel', ''],
			['chn', 'channel', ''],
			['gm', 'gm', ''],
			['boss', 'am', 'hb1'],
			['credit', 'am', 'hb1'],
			['outsider', 'am', 'hb1'],
		]);
	}

	public function testDueUsersAreCustomerManagersAndSupervisorsOnly(): void {
		$duty = new ReportDuty($this->gm, $this->seedPool());
		$this->assertSame(['am1', 'dual_da', 'norow', 'sup1'], array_map('strval', array_keys($duty->dueUsers())));
	}

	public function testWeeklyReminderNotifiesOnlyDueUsersWhoHaveNotSubmitted(): void {
		$duty = new ReportDuty($this->gm, $this->seedPool());
		$reports = $this->createStub(ReportMapper::class);
		$reports->method('userIdsByWeek')->willReturn(['sup1', 'gm']);

		$notified = [];
		$nm = $this->createStub(INotificationManager::class);
		$nm->method('createNotification')->willReturnCallback(function () use (&$notified): INotification {
			$n = $this->createStub(INotification::class);
			foreach (['setApp', 'setDateTime', 'setObject', 'setSubject'] as $m) {
				$n->method($m)->willReturnSelf();
			}
			$n->method('setUser')->willReturnCallback(static function (string $uid) use (&$notified, $n): INotification {
				$notified[] = $uid;
				return $n;
			});
			return $n;
		});
		$job = new WeeklyReminder($this->createStub(ITimeFactory::class), $reports, $duty, $nm, $this->createStub(IConfig::class));
		$sent = $job->remind('2026-W49');
		$this->assertSame(['am1', 'dual_da', 'norow'], $notified, '总监、渠道、总经理、管理员、信审、成员池外的人都不催');
		$this->assertSame(3, $sent);
	}

	public function testWeeklyReminderWithNobodyDue(): void {
		$this->person('gm', ['staff']);
		$duty = new ReportDuty($this->gm, $this->memoryRoleStore([['gm', 'gm', '']]));
		$nm = $this->createMock(INotificationManager::class);
		$nm->expects($this->never())->method('notify');
		$job = new WeeklyReminder($this->createStub(ITimeFactory::class), $this->createStub(ReportMapper::class), $duty, $nm, $this->createStub(IConfig::class));
		$this->assertSame(-1, $job->remind('2026-W49'));
	}

	// ---------------------------------------------------------------- 升级时岗位表为空自动导入

	private function importer(RoleStore $store): RoleImporter {
		$cfg = $this->createStub(IConfig::class);
		$audit = $this->createStub(AuditMapper::class);
		$membership = new Membership($this->gm, $this->um, $cfg, $store, $audit);
		return new RoleImporter($this->gm, $store, $membership);
	}

	private function legacyPeople(): void {
		$this->person('sup_a', ['staff', '湖北一部', '业务主管']);
		$this->person('dual', ['staff', '湖北二部', '区域总监-湖北业务部', '客户经理']);
		$this->person('boss', ['staff', '总经理'], true);
		$this->person('nodept', ['staff', '业务主管']);
		$this->person('plain', ['staff', '湖北三部']);
	}

	/** @return array{0: IOutput, 1: array<int, string>} */
	private function fakeOutput(): array {
		$lines = new \ArrayObject();
		$out = $this->createStub(IOutput::class);
		$out->method('info')->willReturnCallback(static function (string $m) use ($lines): void {
			$lines[] = $m;
		});
		$out->method('warning')->willReturnCallback(static function (string $m) use ($lines): void {
			$lines[] = 'WARN ' . $m;
		});
		return [$out, $lines];
	}

	public function testRepairStepImportsWhenTableIsEmpty(): void {
		$this->legacyPeople();
		$store = $this->memoryRoleStore();
		$logged = [];
		$logger = $this->createStub(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function ($msg) use (&$logged): void {
			$logged[] = (string)$msg;
		});
		[$out, $lines] = $this->fakeOutput();
		(new AutoImportRoles($store, $this->importer($store), $logger))->run($out);

		$rows = array_map(static fn (array $r): string => $r['uid'] . ':' . $r['roleId'] . ':' . $r['dept'], array_values($this->roleRows));
		sort($rows);
		$this->assertSame(['dual:am:hb2', 'dual:director:hb', 'sup_a:supervisor:hb1'], $rows,
			'与 occ reports:roles:import 同一逻辑：兼岗两条，管理员与范围不合规的跳过');
		$this->assertCount(1, $logged);
		$this->assertStringContainsString('新增 3 条', $logged[0]);
		$this->assertStringContainsString('跳过 2 项', $logged[0]);
		$this->assertStringContainsString('新增 3 条', implode("\n", (array)$lines));
	}

	public function testRepairStepLeavesNonEmptyTableAlone(): void {
		$this->legacyPeople();
		$store = $this->memoryRoleStore([['sup_a', 'am', 'hb1']]);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');
		$logger->expects($this->never())->method('info');
		[$out, $lines] = $this->fakeOutput();
		(new AutoImportRoles($store, $this->importer($store), $logger))->run($out);
		$this->assertCount(1, $this->roleRows, '非空：一条都不加');
		$this->assertSame('am', array_values($this->roleRows)[0]['roleId']);
		$this->assertStringContainsString('跳过自动导入', implode("\n", (array)$lines));
	}

	public function testRepairStepIsIdempotent(): void {
		$this->legacyPeople();
		$store = $this->memoryRoleStore();
		$logger = $this->createStub(LoggerInterface::class);
		[$out] = $this->fakeOutput();
		$step = new AutoImportRoles($store, $this->importer($store), $logger);
		$step->run($out);
		$after = $this->roleRows;
		$step->run($out);
		$this->assertSame($after, $this->roleRows, '第二次升级：表已非空，什么都不做');
	}

	public function testImporterDryRunMatchesRealImport(): void {
		$this->legacyPeople();
		$store = $this->memoryRoleStore();
		$dry = $this->importer($store)->run(true, static function (): void {
		});
		$this->assertSame([], $this->roleRows, 'dry-run 不写表');
		$real = $this->importer($store)->run(false, static function (): void {
		}, 'upgrade');
		$this->assertSame($dry['added'], $real['added']);
		$this->assertSame($dry['skipped'], $real['skipped']);
		$this->assertCount($real['added'], $this->roleRows);
	}
}
