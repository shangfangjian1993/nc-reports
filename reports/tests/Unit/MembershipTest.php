<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Db\AuditMapper;
use OCA\MsflReport\Service\Membership;
use OCA\MsflReport\Service\RoleStore;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/**
 * 人员归属（Membership）的单元测试：部门归属（assignDept，写部门组）、
 * 岗位增删（addRole / removeRole，写岗位表 + 审计，不碰任何组）、体检（health）。
 *
 * 这是「一改就是几十个人归属」的核心写操作，校验分支又多，
 * 光靠手工点很容易漏掉一条，所以这里把每条拒绝路径都锁住。
 *
 * 用 PHPUnit 的 createMock 造一个内存版的 Nextcloud：
 * 不碰线上组，跑完不留痕迹。
 */
final class MembershipTest extends BaseTestCase {

	/** @var array<string, FakeGroup> 组名 => 组 */
	private array $groups = [];

	/** @var array<string, array{groups: string[], admin: bool}> */
	private array $members = [];

	private ?IGroupManager $groupManager = null;
	private ?IUserManager $userManager = null;
	private ?IConfig $config = null;
	private ?Membership $membership = null;
	private ?RoleStore $store = null;

	/** @var string[] Nextcloud 里不存在的组（get 返回 null） */
	private array $absent = [];

	/** @var array<int, array> 审计记录 */
	private array $audits = [];

	protected function setUp(): void {
		parent::setUp();
		$this->useConfig();
		Membership::flush();
		$this->groups = [];
		$this->members = [];
		$this->absent = [];
		$this->audits = [];

		$groups = &$this->groups;
		$members = &$this->members;
		$absent = &$this->absent;

		// 组管理器
		$gm = $this->createMock(IGroupManager::class);
		// get 时自动建组：真实 Nextcloud 里旧部门组本来就存在，
		// mock 若返回 null，assign 就找不到旧组，「退掉旧组」的逻辑看着像没生效。
		$gm->method('get')->willReturnCallback(function ($gid) use (&$groups, &$members, &$absent) {
			if (in_array((string)$gid, $absent, true)) {
				return null;
			}
			if (!isset($groups[$gid])) {
				$groups[$gid] = $this->makeFakeGroup((string)$gid, $members);
			}
			return $groups[$gid];
		});
		$gm->method('createGroup')->willReturnCallback(function ($gid) use (&$groups, &$members) {
			if (!isset($groups[$gid])) {
				$groups[$gid] = $this->makeFakeGroup((string)$gid, $members);
			}
			return $groups[$gid];
		});
		// 注意：必须用 use (&$members) 按引用捕获。
		// 按值捕获的话闭包看到的是「捕获那一刻」的数组快照，
		// 后面 makeUser() 加进去的用户它看不见，mock 会静默返回空。
		$gm->method('getUserGroupIds')->willReturnCallback(
			static function (IUser $user) use (&$members): array {
				return $members[$user->getUID()]['groups'] ?? [];
			}
		);
		$gm->method('search')->willReturnCallback(static function () use (&$groups): array {
			return array_values($groups);
		});
		$gm->method('isAdmin')->willReturnCallback(
			static function ($uid) use (&$members): bool {
				return (bool)($members[(string)$uid]['admin'] ?? false);
			}
		);
		$this->groupManager = $gm;

		// 用户管理器
		$um = $this->createMock(IUserManager::class);
		$um->method('get')->willReturnCallback(function ($uid) use (&$members): ?IUser {
			if (!isset($members[(string)$uid])) {
				return null;
			}
			return $this->makeFakeUser((string)$uid);
		});
		$this->userManager = $um;

		// 配置：只关心 appconfig 的读写
		$store = [];
		$cfg = $this->createMock(IConfig::class);
		$cfg->method('getAppValue')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use (&$store): string {
				return $store[$app][$key] ?? $default;
			}
		);
		$cfg->method('setAppValue')->willReturnCallback(
			static function (string $app, string $key, string $value) use (&$store): void {
				$store[$app][$key] = $value;
			}
		);
		$this->config = $cfg;

		$audits = &$this->audits;
		$am = $this->createStub(AuditMapper::class);
		$am->method('log')->willReturnCallback(static function (...$args) use (&$audits): void {
			$audits[] = $args;
		});

		$this->store = $this->memoryRoleStore();
		$this->membership = new Membership($this->groupManager, $this->userManager, $this->config, $this->store, $am);
	}

	/**
	 * 造一个内存版的组：加退成员时同步到测试用的成员表。
	 *
	 * 用 createMock 而不是手写实现类——IGroup 有十几个方法，
	 * 手写漏一个就是 fatal error，mock 由 PHPUnit 补齐其余的。
	 *
	 * @param array<string, array{groups: string[], admin: bool}> $registry 共享的成员表引用
	 */
	private function makeFakeGroup(string $gid, array &$registry): IGroup {
		$members = [];
		$g = $this->createMock(IGroup::class);
		$g->method('getGID')->willReturn($gid);
		// inGroup 查共享的成员表：测试里的用户是先在成员表里建好的，
		// 组对象本身不知道他。查组自己的名单会误判「不在组」，
		// 于是 assign 认为旧组不用退，看着像代码没生效。
		$g->method('inGroup')->willReturnCallback(
			static function (IUser $u) use (&$registry, $gid): bool {
				return in_array($gid, $registry[$u->getUID()]['groups'] ?? [], true);
			}
		);
		$g->method('addUser')->willReturnCallback(static function (IUser $u) use (&$members, &$registry, $gid): void {
			$members[$u->getUID()] = true;
			$uid = $u->getUID();
			if (!isset($registry[$uid])) {
				$registry[$uid] = ['groups' => [], 'admin' => false];
			}
			if (!in_array($gid, $registry[$uid]['groups'], true)) {
				$registry[$uid]['groups'][] = $gid;
			}
		});
		$g->method('removeUser')->willReturnCallback(static function (IUser $u) use (&$members, &$registry, $gid): void {
			unset($members[$u->getUID()]);
			$uid = $u->getUID();
			if (isset($registry[$uid])) {
				$registry[$uid]['groups'] = array_values(array_filter(
					$registry[$uid]['groups'],
					static fn (string $x): bool => $x !== $gid
				));
			}
		});
		$g->method('getUsers')->willReturnCallback(function () use (&$registry, $gid): array {
			$out = [];
			foreach ($registry as $uid => $info) {
				if (in_array($gid, $info['groups'], true)) {
					$out[] = $this->makeFakeUser((string)$uid);
				}
			}
			return $out;
		});
		$g->method('count')->willReturnCallback(static function () use (&$registry, $gid): int {
			$n = 0;
			foreach ($registry as $info) {
				$n += in_array($gid, $info['groups'], true) ? 1 : 0;
			}
			return $n;
		});
		return $g;
	}

	/**
	 * 造一个内存版的用户。
	 */
	private function makeFakeUser(string $uid): IUser {
		$u = $this->createMock(IUser::class);
		$u->method('getUID')->willReturn($uid);
		$u->method('getDisplayName')->willReturn($uid);
		return $u;
	}

	/**
	 * 建一个用户，groups 是他所在的组。
	 */
	private function makeUser(string $uid, array $groups = [], bool $isAdmin = false): string {
		$this->members[$uid] = ['groups' => array_values($groups), 'admin' => $isAdmin];
		// 组在 Nextcloud 里本来就存在：建出组对象，体检的 search() 才能列出它
		foreach ($groups as $g) {
			$this->groupManager->get($g);
		}
		return $uid;
	}

	protected function tearDown(): void {
		Membership::flush();
		parent::tearDown();
	}

	private function isMemberOf(string $uid, string $gid): bool {
		return in_array($gid, $this->members[$uid]['groups'] ?? [], true);
	}

	// ---------------------------------------------------------------- 部门归属（部门组）

	public function testUserNotFoundIsRejected(): void {
		$out = $this->membership->assignDept('nobody', 'hb1');
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('用户不存在', $out['error']);
	}

	public function testUnknownDepartmentIsRejected(): void {
		$this->makeUser('liujun', ['staff']);
		$out = $this->membership->assignDept('liujun', 'zz9');
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('部门不存在', $out['error']);
	}

	public function testAdminAccountCannotBeReassigned(): void {
		$this->makeUser('admin', ['admin'], true);
		$out = $this->membership->assignDept('admin', 'hb1');
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('管理员', $out['error']);
	}

	public function testExcludedGroupMemberIsRejected(): void {
		$this->makeUser('chenyanfang', ['staff', '信审经理']);
		$out = $this->membership->assignDept('chenyanfang', 'hb1');
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('信审组', $out['error']);
	}

	public function testAssignLeafAddsDeptGroupOnly(): void {
		// 1.32：只进部门组，不再建 / 加任何「岗位-部门」组
		$this->makeUser('zhouchenglin', ['staff']);
		$out = $this->membership->assignDept('zhouchenglin', 'hb1');
		$this->assertTrue($out['ok'], $out['error']);
		$this->assertSame(['湖北一部'], $out['added']);
		$this->assertSame('hb1', $out['dept3']);
		$this->assertSame('hb', $out['dept2']);
		$this->assertSame(['staff', '湖北一部'], $this->members['zhouchenglin']['groups']);
		$this->assertArrayNotHasKey('业务主管-湖北一部', $this->groups);
	}

	public function testAssignProvinceUsesProvinceGroup(): void {
		$this->makeUser('yanqiliang', ['staff', '湖北一部']);
		$out = $this->membership->assignDept('yanqiliang', 'hb');
		$this->assertTrue($out['ok'], $out['error']);
		$this->assertSame(['湖北业务部'], $out['added']);
		$this->assertSame(['湖北一部'], $out['removed']);
		$this->assertSame('', $out['dept3']);
	}

	public function testEmptyDeptLeavesAllDeptGroups(): void {
		$this->makeUser('chenfei', ['staff', '湖北一部', '江西业务部']);
		$out = $this->membership->assignDept('chenfei', '');
		$this->assertTrue($out['ok'], $out['error']);
		$this->assertSame([], $out['added']);
		$this->assertEqualsCanonicalizing(['湖北一部', '江西业务部'], $out['removed']);
		$this->assertSame(['staff'], $this->members['chenfei']['groups']);
	}

	public function testSwitchingDepartmentRemovesOldGroup(): void {
		$this->makeUser('liujun', ['staff', '湖北二部']);
		$out = $this->membership->assignDept('liujun', 'hb3');
		$this->assertTrue($out['ok'], $out['error']);
		$this->assertContains('湖北二部', $out['removed']);
		$this->assertFalse($this->isMemberOf('liujun', '湖北二部'));
		$this->assertTrue($this->isMemberOf('liujun', '湖北三部'));
	}

	public function testOldRoleGroupsAreNeverTouched(): void {
		// 旧岗位组留着（回滚 1.31.7 要用），调部门不退它们
		$this->makeUser('liujun', ['staff', '业务主管-湖北二部', '客户经理', '湖北二部']);
		$out = $this->membership->assignDept('liujun', 'hb3');
		$this->assertTrue($out['ok'], $out['error']);
		$this->assertSame(['湖北二部'], $out['removed']);
		$this->assertTrue($this->isMemberOf('liujun', '业务主管-湖北二部'));
		$this->assertTrue($this->isMemberOf('liujun', '客户经理'));
	}

	public function testPoolAndAdminGroupsAreNeverTouched(): void {
		$this->makeUser('liujun', ['staff', 'admin', '湖北二部']);
		$out = $this->membership->assignDept('liujun', 'hb3');
		$this->assertTrue($out['ok'], $out['error']);
		$this->assertNotContains('staff', $out['removed']);
		$this->assertNotContains('admin', $out['removed']);
		$this->assertTrue($this->isMemberOf('liujun', 'staff'));
	}

	public function testNonPoolUserIsAddedToPool(): void {
		$this->makeUser('liujun', []);
		$out = $this->membership->assignDept('liujun', 'hb1');
		$this->assertTrue($out['ok'], $out['error']);
		$this->assertTrue($this->isMemberOf('liujun', 'staff'));
		$this->assertNotEmpty($out['notes'], '应当提示顺手加进了成员池');
	}

	public function testAssignDeptDoesNotChangeRoles(): void {
		$this->makeUser('liujun', ['staff', '湖北一部']);
		$this->membership->addRole('liujun', 'supervisor', 'hb1', 'admin');
		$this->membership->assignDept('liujun', 'hb2');
		$this->assertSame([['supervisor', 'hb1']], array_map(
			static fn (array $r): array => [$r['roleId'], $r['dept']],
			$this->store->forUser('liujun')
		), '部门变了，岗位记录不动（体检里会提示范围不一致）');
	}

	// ---------------------------------------------------------------- 岗位（岗位表 + 审计）

	public function testAddRoleWritesTableAndAuditButNoGroups(): void {
		$this->makeUser('zhouchenglin', ['staff', '湖北一部']);
		$before = array_keys($this->groups);
		$out = $this->membership->addRole('zhouchenglin', 'supervisor', 'hb1', 'admin');
		$this->assertTrue($out['ok'], $out['error']);
		$this->assertSame('业务主管 · 湖北一部', $out['label']);
		$this->assertCount(1, $this->roleRows);
		$this->assertSame($before, array_keys($this->groups), '加岗位不建组');
		$this->assertSame(['staff', '湖北一部'], $this->members['zhouchenglin']['groups'], '加岗位不改组');
		$this->assertCount(1, $this->audits);
		[$entity, $entityId, $action, $actor] = $this->audits[0];
		$this->assertSame('role', $entity);
		$this->assertSame($out['row']['id'], $entityId);
		$this->assertSame('create', $action);
		$this->assertSame('admin', $actor);
	}

	public function testAddSecondRoleMakesDualRole(): void {
		$this->makeUser('u5', ['staff', '湖北一部']);
		$this->assertTrue($this->membership->addRole('u5', 'supervisor', 'hb1', 'admin')['ok']);
		$this->assertTrue($this->membership->addRole('u5', 'am', 'hb2', 'admin')['ok']);
		$state = $this->membership->stateOf($this->makeFakeUser('u5'));
		$this->assertSame(['supervisor', 'am'], array_column($state['roles'], 'id'));
		$this->assertSame('supervisor', $state['roleId'], '主岗');
		$this->assertSame('hb1', $state['dept3'], '部门归属来自部门组');
		$this->assertSame('多岗并集', $state['scopeLabel']);
	}

	public function testAddRoleRejections(): void {
		$this->makeUser('admin', ['admin'], true);
		$this->makeUser('cm', ['staff', '信审经理']);
		$this->makeUser('liujun', ['staff']);
		$this->assertStringContainsString('管理员', $this->membership->addRole('admin', 'gm', '', 'x')['error']);
		$this->assertStringContainsString('信审组', $this->membership->addRole('cm', 'am', 'hb1', 'x')['error']);
		$this->assertStringContainsString('用户不存在', $this->membership->addRole('nobody', 'am', 'hb1', 'x')['error']);
		$this->assertStringContainsString('自己', $this->membership->addRole('liujun', 'am', 'hb1', 'liujun')['error']);
		$this->assertStringContainsString('三级部门', $this->membership->addRole('liujun', 'supervisor', 'hb', 'x')['error']);
		$this->assertStringContainsString('省', $this->membership->addRole('liujun', 'director', 'hb1', 'x')['error']);
		$this->assertStringContainsString('没有这个岗位', $this->membership->addRole('liujun', 'boss', '', 'x')['error']);
		$this->assertTrue($this->membership->addRole('liujun', 'am', 'hb1', 'x')['ok']);
		$this->assertStringContainsString('已经有', $this->membership->addRole('liujun', 'am', 'hb1', 'x')['error']);
		$this->assertCount(1, $this->roleRows);
		$this->assertCount(1, $this->audits, '失败的不记审计');
	}

	public function testRemoveRoleAudits(): void {
		$this->makeUser('liujun', ['staff']);
		$id = $this->membership->addRole('liujun', 'gm', '', 'admin')['row']['id'];
		$out = $this->membership->removeRole($id, 'admin');
		$this->assertTrue($out['ok'], $out['error']);
		$this->assertSame([], $this->roleRows);
		$this->assertSame('delete', $this->audits[1][2]);
		$this->assertSame($id, $this->audits[1][1]);
		$this->assertFalse($this->membership->removeRole($id, 'admin')['ok'], '删过的再删报不存在');
	}

	public function testCannotRemoveOwnRole(): void {
		$this->makeUser('liujun', ['staff']);
		$id = $this->membership->addRole('liujun', 'gm', '', 'admin')['row']['id'];
		$out = $this->membership->removeRole($id, 'liujun');
		$this->assertFalse($out['ok']);
		$this->assertCount(1, $this->roleRows);
	}

	public function testRosterListsTableOnlyUsersAndRoles(): void {
		$this->makeUser('outpool', ['其他']);
		$this->makeUser('am1', ['staff', '湖北一部']);
		$this->membership->addRole('outpool', 'channel', '', 'admin');
		$rows = [];
		foreach ($this->membership->roster() as $m) {
			$rows[$m['uid']] = $m;
		}
		$this->assertArrayHasKey('outpool', $rows, '岗位表里有记录的人也列出来');
		$this->assertFalse($rows['outpool']['inPool']);
		$this->assertSame('channel', $rows['outpool']['roles'][0]['id']);
		$this->assertTrue($rows['am1']['roles'][0]['implicit'], '无记录的成员池成员 = 默认客户经理');
	}

	// ---------------------------------------------------------------- 体检

	public function testHealthReport(): void {
		// 配置组：staff 存在，信审组不存在
		$this->absent = ['信审经理', '江西一部'];
		$this->makeUser('sup', ['staff', '湖北一部']);
		$this->makeUser('am1', ['staff', '湖北一部']);
		$this->makeUser('am2', ['staff', '湖北二部']);          // 湖北二部有人没主管
		$this->makeUser('nodept', ['staff']);                    // 没部门组
		$this->makeUser('boss', ['staff']);                      // 只有全辖岗位：不算没部门
		$this->makeUser('dual', ['staff', '湖北三部']);          // 兼岗：主管·湖北一部 → 与部门组不一致
		$this->makeUser('legacy', ['staff', '业务主管-湖北三部', '湖北三部']);   // 残留旧岗位组
		$this->membership->addRole('sup', 'supervisor', 'hb1', 'admin');
		$this->membership->addRole('boss', 'gm', '', 'admin');
		$this->membership->addRole('dual', 'supervisor', 'hb1', 'admin');
		$this->membership->addRole('dual', 'am', 'hb3', 'admin');
		$this->membership->addRole('legacy', 'supervisor', 'hb3', 'admin');
		$this->roleRows[99] = ['id' => 99, 'uid' => 'ghost', 'roleId' => 'am', 'dept' => 'hb1'];   // 账号已不存在
		$this->store->flush();

		$h = $this->membership->health();
		$this->assertContains('信审经理', array_column($h['missingGroups'], 'group'));
		$this->assertContains('江西一部', array_column($h['missingGroups'], 'group'));
		$this->assertNotContains('staff', array_column($h['missingGroups'], 'group'));
		$this->assertSame(['nodept'], array_column($h['noDept'], 'uid'));
		$this->assertSame(['hb2'], array_column($h['noSupervisor'], 'id'));
		$this->assertSame(['dual'], array_column($h['scopeMismatch'], 'uid'));
		$this->assertSame(['ghost'], array_column($h['badRoles'], 'uid'));
		$this->assertSame(['业务主管-湖北三部'], array_column($h['legacyGroups'], 'group'));
		$this->assertSame(1, $h['legacyGroups'][0]['members']);
		$this->assertGreaterThan(0, $h['total']);
	}
}
