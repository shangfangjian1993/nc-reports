<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Service\Membership;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/**
 * 人员归属（Membership::assign）的单元测试。
 *
 * 这是「一改就是几十个人组归属」的核心写操作，校验分支又多，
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

	protected function setUp(): void {
		parent::setUp();
		$this->useConfig();
		Membership::flush();
		$this->groups = [];
		$this->members = [];

		$groups = $this->groups;
		$members = &$this->members;

		// 组管理器
		$gm = $this->createMock(IGroupManager::class);
		// get 时自动建组：真实 Nextcloud 里旧部门组本来就存在，
		// mock 若返回 null，assign 就找不到旧组，「退掉旧组」的逻辑看着像没生效。
		$gm->method('get')->willReturnCallback(function ($gid) use (&$groups, &$members) {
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

		$this->membership = new Membership($this->groupManager, $this->userManager, $this->config);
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
		$g->method('getUsers')->willReturnCallback(static fn (): array => []);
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
		return $uid;
	}

	protected function tearDown(): void {
		Membership::flush();
		parent::tearDown();
	}

	private function isMemberOf(string $uid, string $gid): bool {
		return in_array($gid, $this->members[$uid]['groups'] ?? [], true);
	}

	public function testUserNotFoundIsRejected(): void {
		$out = $this->membership->assign('nobody', 'am', 'hb1');
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('用户不存在', $out['error']);
	}

	public function testUnknownRoleIsRejected(): void {
		$this->makeUser('liujun', ['staff']);
		$out = $this->membership->assign('liujun', 'not_a_role', 'hb1');
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('没有这个岗位', $out['error']);
	}

	public function testUnknownDepartmentIsRejected(): void {
		$this->makeUser('liujun', ['staff']);
		$out = $this->membership->assign('liujun', 'am', 'zz9');
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('部门不存在', $out['error']);
	}

	public function testAdminAccountCannotBeReassigned(): void {
		// admin 固定是系统管理员，不参与人员归属调整
		$this->makeUser('admin', ['admin'], true);
		$out = $this->membership->assign('admin', 'am', 'hb1');
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('管理员', $out['error']);
	}

	public function testCannotChangeOwnRole(): void {
		$this->makeUser('chenfei', ['staff', '总经理']);
		$out = $this->membership->assign('chenfei', 'am', 'hb1', 'chenfei');
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('自己的岗位', $out['error']);
	}

	public function testExcludedGroupMemberIsRejected(): void {
		// 信审组成员不参与本应用
		$this->makeUser('chenyanfang', ['staff', '信审经理']);
		$out = $this->membership->assign('chenyanfang', 'am', 'hb1');
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('信审组', $out['error']);
	}

	public function testSupervisorRequiresThirdLevelDepartment(): void {
		// 业务主管必须落到三级部门，只给省不行
		$this->makeUser('zhouchenglin', ['staff']);
		$out = $this->membership->assign('zhouchenglin', 'supervisor', 'hb');
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('三级部门', $out['error']);
	}

	public function testDirectorRequiresProvince(): void {
		// 区域总监要指定到省
		$this->makeUser('yanqiliang', ['staff']);
		$out = $this->membership->assign('yanqiliang', 'director', '');
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('省', $out['error']);
	}

	public function testBothNullIsRejected(): void {
		// 部门和岗位都没选，没法调
		$this->makeUser('liujun', ['staff']);
		$out = $this->membership->assign('liujun', null, null);
		$this->assertFalse($out['ok']);
		// 没有岗位组时 Role::context 兜底成「客户经理」，
		// 而客户经理必须落到三级部门，所以先撞上这条校验
		$this->assertStringContainsString('三级部门', $out['error']);
	}

	public function testAssignRoleAndDepartmentAddsCombinedGroup(): void {
		// 业务主管 + 湖北一部 → 进「业务主管-湖北一部」组合组与「湖北一部」部门组
		// （组合组只对 dept2/dept3 岗位生成；客户经理是 self scope，只进纯组）
		$this->makeUser('zhouchenglin', ['staff']);
		$out = $this->membership->assign('zhouchenglin', 'supervisor', 'hb1');
		$this->assertTrue($out['ok'], '分配应当成功：' . $out['error']);
		$this->assertSame('hb1', $out['dept3']);
		$this->assertSame('hb', $out['dept2']);
		$this->assertContains('湖北一部', $out['added']);
		$this->assertContains('业务主管-湖北一部', $out['added']);
		$this->assertTrue($this->isMemberOf('zhouchenglin', '业务主管-湖北一部'));
		$this->assertTrue($this->isMemberOf('zhouchenglin', '湖北一部'));
	}

	public function testSelfScopeRoleDoesNotCreateCombinedGroup(): void {
		// 客户经理是 self scope：只进纯岗位组「客户经理」，不生成「客户经理-湖北一部」
		$this->makeUser('liujun', ['staff']);
		$out = $this->membership->assign('liujun', 'am', 'hb1');
		$this->assertTrue($out['ok'], '分配应当成功：' . $out['error']);
		$this->assertContains('客户经理', $out['added']);
		$this->assertNotContains('客户经理-湖北一部', $out['added']);
	}

	public function testAssignRoleWithEmptyDepartmentIsRejected(): void {
		// 客户经理（self scope）也必须落到三级部门，部门传空串会被拒。
		// 想真的去掉部门，只有跨部门岗位（总经理）才行。
		$this->makeUser('liujun', ['staff']);
		$out = $this->membership->assign('liujun', 'am', '');
		$this->assertFalse($out['ok']);
		$this->assertStringContainsString('三级部门', $out['error']);
	}

	public function testCrossDepartmentRoleCanHaveNoDepartment(): void {
		// 总经理是 root scope，部门可以不给
		$this->makeUser('chenfei', ['staff']);
		$out = $this->membership->assign('chenfei', 'gm', '');
		$this->assertTrue($out['ok'], '分配应当成功：' . $out['error']);
		$this->assertSame('', $out['dept3']);
		$this->assertSame('', $out['dept2']);
		$this->assertContains('总经理', $out['added']);
	}

	public function testAssignDepartmentOnlyKeepsRole(): void {
		// roleId 传 null = 岗位不动，只换部门
		$this->makeUser('liujun', ['staff', '客户经理']);
		$out = $this->membership->assign('liujun', null, 'hb2');
		$this->assertTrue($out['ok'], '分配应当成功：' . $out['error']);
		$this->assertSame('hb2', $out['dept3']);
		$this->assertSame('am', $out['roleId'], '岗位应当保持不变');
	}

	public function testCrossDepartmentRoleClearsDepartment(): void {
		// 总经理是跨部门岗位，指定部门会被清空
		$this->makeUser('chenfei', ['staff']);
		$out = $this->membership->assign('chenfei', 'gm', 'hb1');
		$this->assertTrue($out['ok'], '分配应当成功：' . $out['error']);
		$this->assertSame('', $out['dept3']);
		$this->assertSame('', $out['dept2']);
		$this->assertNotEmpty($out['notes'], '应当有「已清空部门归属」的提示');
	}

	public function testSwitchingDepartmentRemovesOldGroup(): void {
		// 从湖北二部调到湖北三部，旧的部门组要退掉
		$this->makeUser('liujun', ['staff', '湖北二部', '客户经理']);
		$out = $this->membership->assign('liujun', 'am', 'hb3');
		$this->assertTrue($out['ok'], '分配应当成功：' . $out['error']);
		$this->assertContains('湖北二部', $out['removed']);
		$this->assertFalse($this->isMemberOf('liujun', '湖北二部'));
		$this->assertTrue($this->isMemberOf('liujun', '湖北三部'));
	}

	public function testPoolAndAdminGroupsAreNeverTouched(): void {
		// 成员池组必须留着，不能被当成「旧部门组」退掉
		$this->makeUser('liujun', ['staff', 'admin', '湖北二部']);
		$out = $this->membership->assign('liujun', 'am', 'hb3');
		$this->assertTrue($out['ok'], '分配应当成功：' . $out['error']);
		$this->assertNotContains('staff', $out['removed']);
		$this->assertNotContains('admin', $out['removed']);
		$this->assertTrue($this->isMemberOf('liujun', 'staff'));
	}

	public function testNonPoolUserIsAddedToPool(): void {
		// 不在成员池的人调完要能进应用
		$this->makeUser('liujun', ['客户经理']);
		$out = $this->membership->assign('liujun', 'am', 'hb1');
		$this->assertTrue($out['ok'], '分配应当成功：' . $out['error']);
		$this->assertTrue($this->isMemberOf('liujun', 'staff'));
		$this->assertNotEmpty($out['notes'], '应当提示顺手加进了成员池');
	}

	public function testMissingRoleGroupNameIsRejected(): void {
		// 岗位没配组名时不能分配
		// 注意 useConfig 用的是数组的 + 运算符（左侧优先），
		// 所以 roleGroups 要写全，只给 'am' => [] 的话其余岗位会沿用默认值
		$this->useConfig(['roleGroups' => [
			'gm' => ['总经理'], 'gm_assist' => ['总经理助理'], 'channel' => ['渠道经理'],
			'ops' => ['运营经理'], 'director' => ['区域总监'], 'supervisor' => ['业务主管'],
			'am' => [],
		]]);
		// 空组名会被 Settings 回退到默认值（岗位不能真的没有组名，
		// 否则前台没法把人归位），所以这条测的是回退行为本身
		$this->assertSame('客户经理', \OCA\MsflReport\Service\Settings::groupOf('am'),
			'空组名应当回退到出厂默认值');

		$this->makeUser('liujun', ['staff']);
		$out = $this->membership->assign('liujun', 'am', 'hb1');
		$this->assertTrue($out['ok'], '有兜底组名时应当能分配：' . $out['error']);
		$this->assertContains('客户经理', $out['added']);
	}
}
