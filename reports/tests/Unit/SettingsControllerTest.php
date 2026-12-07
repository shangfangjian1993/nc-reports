<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Controller\SettingsController;
use OCA\MsflReport\Db\AuditMapper;
use OCA\MsflReport\Db\ProjectMapper;
use OCA\MsflReport\Service\Membership;
use OCA\MsflReport\Service\RoleStore;
use OCA\MsflReport\Service\Settings;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * 设置接口（SettingsController）：
 *   - 岗位增删只有系统管理员（Nextcloud admin）能做，总经理（configure）也 403；
 *   - 组织配置仍是 configure 权限；保存时信审组（非空）与成员池组必须在 Nextcloud 里存在，否则 400；
 *   - 部门归属接口不再接受 roleId。
 */
final class SettingsControllerTest extends BaseTestCase {

	/** @var array<string, array{groups: string[], admin: bool}> */
	private array $users = [
		'admin' => ['groups' => ['admin'], 'admin' => true],
		'gm' => ['groups' => ['staff'], 'admin' => false],
		'sup' => ['groups' => ['staff', '湖北一部'], 'admin' => false],
		'am' => ['groups' => ['staff', '湖北二部'], 'admin' => false],
	];

	/** Nextcloud 里存在的组 */
	private array $existing = ['admin', 'staff', '信审经理', '湖北一部', '湖北二部'];

	private ?RoleStore $store = null;

	protected function setUp(): void {
		parent::setUp();
		$this->useConfig();
		$this->store = $this->memoryRoleStore([['gm', 'gm', ''], ['sup', 'supervisor', 'hb1']]);
	}

	private function controller(string $as, array $params = []): SettingsController {
		$users = &$this->users;
		$existing = $this->existing;
		$mkUser = function (string $uid): IUser {
			$u = $this->createStub(IUser::class);
			$u->method('getUID')->willReturn($uid);
			$u->method('getDisplayName')->willReturn($uid);
			return $u;
		};
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($mkUser($as));

		$gm = $this->createStub(IGroupManager::class);
		$gm->method('getUserGroupIds')->willReturnCallback(static fn (IUser $u): array => $users[$u->getUID()]['groups'] ?? []);
		$gm->method('isAdmin')->willReturnCallback(static fn ($uid): bool => (bool)($users[(string)$uid]['admin'] ?? false));
		$gm->method('get')->willReturnCallback(function ($gid) use ($existing): ?IGroup {
			if (!in_array((string)$gid, $existing, true)) {
				return null;
			}
			$g = $this->createStub(IGroup::class);
			$g->method('getGID')->willReturn((string)$gid);
			$g->method('getUsers')->willReturn([]);
			return $g;
		});
		$gm->method('search')->willReturn([]);

		$um = $this->createStub(IUserManager::class);
		$um->method('get')->willReturnCallback(fn ($uid): ?IUser => isset($users[(string)$uid]) ? $mkUser((string)$uid) : null);

		$request = $this->createStub(IRequest::class);
		$request->method('getParams')->willReturn($params);

		$membership = new Membership($gm, $um, $this->createStub(IConfig::class), $this->store, $this->createStub(AuditMapper::class));
		return new SettingsController('reports', $request, $session, $gm, $this->createStub(ProjectMapper::class), $membership, $this->store, $this->createStub(AuditMapper::class));
	}

	public function testOnlySysadminCanAddRole(): void {
		$body = ['uid' => 'am', 'roleId' => 'am', 'dept' => 'hb2'];
		$this->assertSame(403, $this->controller('gm', $body)->addRole()->getStatus(), '总经理能配置组织但不能改岗位');
		$this->assertSame(403, $this->controller('sup', $body)->addRole()->getStatus());
		$this->assertSame(403, $this->controller('am', $body)->addRole()->getStatus());
		$this->assertCount(2, $this->roleRows);

		$r = $this->controller('admin', $body)->addRole();
		$this->assertSame(200, $r->getStatus());
		$this->assertCount(3, $this->roleRows);
		$this->assertSame('客户经理 · 湖北二部', $r->getData()['result']['label']);
	}

	public function testAddRoleWithBadScopeIs400(): void {
		$r = $this->controller('admin', ['uid' => 'am', 'roleId' => 'supervisor', 'dept' => 'hb'])->addRole();
		$this->assertSame(400, $r->getStatus());
		$this->assertStringContainsString('三级部门', $r->getData()['messages'][0]);
	}

	public function testOnlySysadminCanRemoveRole(): void {
		$this->assertSame(403, $this->controller('gm')->removeRole(2)->getStatus());
		$this->assertCount(2, $this->roleRows);
		$this->assertSame(200, $this->controller('admin')->removeRole(2)->getStatus());
		$this->assertSame([1], array_keys($this->roleRows));
		$this->assertSame(404, $this->controller('admin')->removeRole(2)->getStatus());
	}

	public function testRosterAndHealthNeedConfigure(): void {
		$this->assertSame(200, $this->controller('gm')->roster()->getStatus());
		$this->assertSame(200, $this->controller('gm')->health()->getStatus());
		$this->assertSame(403, $this->controller('sup')->roster()->getStatus());
		$this->assertSame(403, $this->controller('sup')->health()->getStatus());
		$this->assertFalse($this->controller('gm')->roster()->getData()['canEditRoles']);
		$this->assertTrue($this->controller('admin')->roster()->getData()['canEditRoles']);
	}

	public function testAssignNoLongerTakesRole(): void {
		$r = $this->controller('gm', ['uids' => ['am'], 'roleId' => 'supervisor', 'dept' => 'hb1'])->assign();
		$this->assertSame(400, $r->getStatus());
		$this->assertSame('role-moved', $r->getData()['error']);
	}

	public function testSaveRejectsMissingCreditGroup(): void {
		$cfg = Settings::config();
		$cfg['creditDept'] = '不存在的信审组';
		$r = $this->controller('gm', $cfg)->save();
		$this->assertSame(400, $r->getStatus());
		$this->assertStringContainsString('不存在的信审组', implode('', $r->getData()['messages']));
	}

	public function testSaveRejectsMissingStaffGroup(): void {
		$cfg = Settings::config();
		$cfg['staffGroups'] = ['staff', '没建的组'];
		$r = $this->controller('gm', $cfg)->save();
		$this->assertSame(400, $r->getStatus());
		$this->assertStringContainsString('没建的组', implode('', $r->getData()['messages']));
	}

	public function testSaveAcceptsEmptyCreditAndExistingGroups(): void {
		$cfg = Settings::config();
		$cfg['creditDept'] = '';
		$this->assertSame(200, $this->controller('gm', $cfg)->save()->getStatus());
		$cfg['creditDept'] = '信审经理';
		$this->assertSame(200, $this->controller('gm', $cfg)->save()->getStatus());
		$this->assertSame(403, $this->controller('sup', $cfg)->save()->getStatus(), '保存组织配置仍要 configure');
	}

	public function testSaveRejectsStaleExpectedAt(): void {
		// 设置页先 GET（拿 updatedAt）再 POST；另一人先保存后，本页的 at 就过期了
		$cfg = Settings::config();
		$this->assertSame(200, $this->controller('gm', $cfg)->save()->getStatus());
		$stale = Settings::updatedAt();
		\OCP\Server::get(\OCP\IConfig::class)->setAppValue('reports', 'org_config_at', (string)(time() + 5));

		$cfg['root'] = '基于旧时间戳的保存';
		$cfg['expectedAt'] = $stale;
		$r = $this->controller('gm', $cfg)->save();
		$this->assertSame(400, $r->getStatus(), 'expectedAt 过期时应拒绝');
		$this->assertStringContainsString('已被他人修改', implode('', $r->getData()['messages']));
		Settings::flush();
		$this->assertSame('华中业务部', Settings::config()['root'], '被拒绝的保存不能覆盖配置');
	}

	/**
	 * 二次认证：会话里没有验证记录时，改配置必须 403 reauth-required。
	 */
	public function testSensitiveOperationRequiresReauth(): void {
		$session = $this->session;
		$session->remove(\OCA\MsflReport\Service\Reauth::SESSION_KEY);

		$c = $this->controller('admin');
		$res = $c->save();
		$this->assertSame(403, $res->getStatus());
		$this->assertSame('reauth-required', $res->getData()['error']);

		// 验证过之后就能正常走到权限判断
		$session->set(\OCA\MsflReport\Service\Reauth::SESSION_KEY, time());
		$res2 = $c->save();
		$this->assertNotSame('reauth-required', $res2->getData()['error'] ?? '');
	}
}
