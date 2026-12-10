<?php

declare(strict_types=1);

namespace OCA\MsflReport\Controller;

use OCA\MsflReport\Db\AuditMapper;
use OCA\MsflReport\Db\ProjectMapper;
use OCA\MsflReport\Service\Membership;
use OCA\MsflReport\Service\NotificationPrefs;
use OCA\MsflReport\Service\Org;
use OCA\MsflReport\Service\Policy;
use OCA\MsflReport\Service\RateLimiter;
use OCA\MsflReport\Service\Reauth;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\RoleStore;
use OCA\MsflReport\Service\Settings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * 组织与岗位配置接口。
 *
 * 权限（1.32）：
 *   - 组织树、成员池、信审排除组、周目标、部门归属：configure（系统管理员与总经理/助理），同 1.31；
 *   - 岗位增删（addRole / removeRole）：只有系统管理员（Nextcloud admin 账号），后端 403 强制。
 * 人员归属见 roster / assign（部门组）与 addRole / removeRole（岗位表）；体检见 health。
 */
class SettingsController extends Controller {

	use Transactional;

	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private IGroupManager $groupManager,
		private ProjectMapper $projectMapper,
		private Membership $membership,
		private RoleStore $roleStore,
		private AuditMapper $auditMapper,
		private IUserManager $userManager,
	) {
		parent::__construct($appName, $request);
	}

	/** @var array|null 当前登录人的角色上下文（单请求缓存） */
	private ?array $meCache = null;

	private function me(): array {
		if ($this->meCache !== null) {
			return $this->meCache;
		}
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->meCache = ['id' => Role::NONE, 'scope' => 'none', 'uid' => '', 'roles' => [], 'can' => []];
		}
		$groups = $this->groupManager->getUserGroupIds($user);
		$me = Role::context($groups, $this->groupManager->isAdmin($user->getUID()), $this->roleStore->forUser($user->getUID()));
		$me['uid'] = $user->getUID();
		return $this->meCache = $me;
	}

	/**
	 * 能不能进入应用：与 BaseApiController::isStaff 同口径。
	 * SettingsController 继承的是 OCP\Controller，拿不到那个方法，这里复制一份。
	 */
	private function isStaff(): bool {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return false;
		}
		if (Role::isExcluded($this->groupManager->getUserGroupIds($user))) {
			return false;
		}
		if ($this->groupManager->isAdmin($user->getUID())) {
			return true;
		}
		return $this->inAnyGroup($user->getUID(), Settings::staffGroups());
	}

	private function canConfigure(): bool {
		return $this->isStaff() && Policy::canConfigure($this->me());
	}

	/** 岗位只有系统管理员（Nextcloud admin 账号）能改。 */
	private function canEditRoles(): bool {
		return $this->isStaff() && Policy::canEditRoles($this->me());
	}

	/** @param string[] $names */
	private function inAnyGroup(string $uid, array $names): bool {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return false;
		}
		$mine = array_map([Settings::class, 'norm'], $this->groupManager->getUserGroupIds($user));
		foreach ($names as $name) {
			if (in_array(Settings::norm($name), $mine, true)) {
				return true;
			}
		}
		return false;
	}

	#[NoAdminRequired]
	public function get(): JSONResponse {
		RateLimiter::hit('rl:settings:get:' . ($this->userSession->getUser()?->getUID() ?? 'anon'), 60, 60);
		if (!$this->canConfigure()) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		}
		$plan = Role::groupPlan();
		$missing = [];
		foreach ($plan as $row) {
			if ($this->groupManager->get($row['group']) === null) {
				$missing[] = $row['group'];
			}
		}
		return new JSONResponse([
			'config' => Settings::config(),
			'defaults' => Settings::defaults(),
			'custom' => Settings::isCustom(),
			'updatedAt' => Settings::updatedAt(),
			'roles' => Role::catalog(),
			'groupPlan' => $plan,
			'missingGroups' => $missing,
			'warnings' => Settings::warnings(),
			'impact' => $this->impact(),
			'lockedIds' => $this->usedDeptIds(),
			'canEditRoles' => $this->canEditRoles(),
		]);
	}

	#[NoAdminRequired]
	public function save(): JSONResponse {
		if (!$this->canConfigure()) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		}
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
		$payload = $this->payload();
		if (!isset($payload['tree']) || !is_array($payload['tree'])) {
			return new JSONResponse(['error' => 'invalid-payload', 'messages' => ['请求里没有部门结构。']], Http::STATUS_BAD_REQUEST);
		}

		$groupErrors = $this->groupErrors($payload);
		if ($groupErrors !== []) {
			return new JSONResponse(['error' => 'invalid-config', 'messages' => $groupErrors], Http::STATUS_BAD_REQUEST);
		}

		$result = Settings::save($payload);
		if (empty($result['ok'])) {
			return new JSONResponse(['error' => 'invalid-config', 'messages' => $result['errors']], Http::STATUS_BAD_REQUEST);
		}
		Org::flush();
		$this->audit('update', 'org_config'); // 组织配置整份覆盖留痕（旧值在 org_config_prev）
		return new JSONResponse([
			'ok' => true,
			'config' => Settings::config(),
			'updatedAt' => Settings::updatedAt(),
			'warnings' => Settings::warnings(),
			'groupPlan' => Role::groupPlan(),
		]);
	}

	#[NoAdminRequired]
	public function reset(): JSONResponse {
		if (!$this->canConfigure()) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		}
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
		$this->transactional(function (): void {
			Settings::reset();
			Org::flush();
			$this->audit('reset', 'org_config'); // 重置为出厂默认留痕（旧值在 org_config_prev）
		});
		return new JSONResponse([
			'ok' => true,
			'config' => Settings::config(),
			'warnings' => Settings::warnings(),
			'groupPlan' => Role::groupPlan(),
			'custom' => Settings::isCustom(),
		]);
	}

	/**
	 * 保存 Sentry DSN（错误上报用，仅系统管理员可配）。
	 */
	#[NoAdminRequired]
	public function saveSentryDsn(): JSONResponse {
		if (!$this->canConfigure()) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		}
		$payload = $this->payload();
		$dsn = trim((string)($payload['dsn'] ?? ''));
		if ($dsn !== '' && !filter_var($dsn, FILTER_VALIDATE_URL)) {
			return new JSONResponse(['error' => 'invalid-dsn', 'message' => 'DSN 必须是合法的 URL'], Http::STATUS_BAD_REQUEST);
		}
		$this->transactional(function () use ($dsn): void {
			Settings::setSentryDsn($dsn);
			$this->audit('update', 'sentry_dsn');
		});
		return new JSONResponse(['ok' => true, 'dsn' => Settings::sentryDsn()]);
	}

	/**
	 * 人员归属清单：每个人的部门、岗位、数据范围，以及有多少人还没归位。
	 */
	#[NoAdminRequired]
	public function roster(): JSONResponse {
		if (!$this->canConfigure()) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		}
		return new JSONResponse($this->rosterPayload());
	}

	/**
	 * 调整部门归属：批量提交，每人独立成败（只动部门组）。
	 *
	 * body: { uids: string[], dept: string }   dept = 三级 id / 省 id / 空串（移出部门组）
	 * 1.32 起岗位不在这里改：带 roleId 会 400，岗位走 POST /api/member/role（仅系统管理员）。
	 */
	#[NoAdminRequired]
	public function assign(): JSONResponse {
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
		if (!$this->canConfigure()) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		}
		$payload = $this->payload();

		$uids = $payload['uids'] ?? null;
		if (!is_array($uids)) {
			$single = trim((string)($payload['uid'] ?? ''));
			$uids = $single === '' ? [] : [$single];
		}
		$uids = array_values(array_unique(array_filter(array_map(
			static fn ($v): string => trim((string)$v),
			$uids
		), static fn (string $v): bool => $v !== '')));

		if (array_key_exists('roleId', $payload) && $payload['roleId'] !== null && $payload['roleId'] !== '') {
			return new JSONResponse(['error' => 'role-moved', 'messages' => [
				'岗位改为逐条增删（岗位 + 范围），只有系统管理员能改；这里只调部门归属。',
			]], Http::STATUS_BAD_REQUEST);
		}
		if ($uids === []) {
			return new JSONResponse(['error' => 'invalid-payload', 'messages' => ['没有选中任何人。']], Http::STATUS_BAD_REQUEST);
		}
		if (count($uids) > 200) {
			return new JSONResponse(['error' => 'too-many', 'messages' => ['一次最多调 200 人。']], Http::STATUS_BAD_REQUEST);
		}
		if (!array_key_exists('dept', $payload) || $payload['dept'] === null) {
			return new JSONResponse(['error' => 'invalid-payload', 'messages' => ['没有选部门。']], Http::STATUS_BAD_REQUEST);
		}
		$dept = (string)$payload['dept'];

		$operator = $this->userSession->getUser()?->getUID() ?? '';
		$results = [];
		$okCount = 0;
		foreach ($uids as $uid) {
			$res = $this->membership->assignDept($uid, $dept, $operator);
			if ($res['ok']) {
				$okCount++;
			}
			$results[] = $res;
		}

		$payloadOut = $this->rosterPayload();
		return new JSONResponse([
			'ok' => $okCount === count($uids),
			'done' => $okCount,
			'failed' => count($uids) - $okCount,
			'results' => $results,
			'roster' => $payloadOut['members'],
			'stats' => $payloadOut['stats'],
			'impact' => $this->impact(),
		]);
	}

	/**
	 * 加一条岗位（兼岗）：只有系统管理员。
	 *
	 * body: { uid: string, roleId: string, dept: string }
	 *   区域总监 dept = 省 id；业务主管 / 客户经理 dept = 三级部门 id；全辖岗位 dept 留空。
	 */
	#[NoAdminRequired]
	public function addRole(): JSONResponse {
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
		if (!$this->canEditRoles()) {
			return new JSONResponse(['error' => 'forbidden', 'messages' => ['岗位只有系统管理员能改。']], Http::STATUS_FORBIDDEN);
		}
		$payload = $this->payload();
		$uid = trim((string)($payload['uid'] ?? ''));
		$roleId = trim((string)($payload['roleId'] ?? ''));
		$dept = trim((string)($payload['dept'] ?? ''));
		if ($uid === '' || $roleId === '') {
			return new JSONResponse(['error' => 'invalid-payload', 'messages' => ['要指定人员和岗位。']], Http::STATUS_BAD_REQUEST);
		}
		$res = $this->membership->addRole($uid, $roleId, $dept, $this->me()['uid']);
		if (!$res['ok']) {
			return new JSONResponse(['error' => 'invalid-role', 'messages' => [$res['error']]], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse(['ok' => true, 'result' => $res] + $this->rosterOut());
	}

	/**
	 * 删一条岗位：只有系统管理员。
	 */
	#[NoAdminRequired]
	public function removeRole(int $id): JSONResponse {
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
		if (!$this->canEditRoles()) {
			return new JSONResponse(['error' => 'forbidden', 'messages' => ['岗位只有系统管理员能改。']], Http::STATUS_FORBIDDEN);
		}
		$res = $this->membership->removeRole($id, $this->me()['uid']);
		if (!$res['ok']) {
			$code = $res['row'] === null ? Http::STATUS_NOT_FOUND : Http::STATUS_BAD_REQUEST;
			return new JSONResponse(['error' => $res['row'] === null ? 'not-found' : 'invalid-role', 'messages' => [$res['error']]], $code);
		}
		return new JSONResponse(['ok' => true, 'result' => $res] + $this->rosterOut());
	}

	/**
	 * 体检：不存在的配置组、没有部门组的成员、没有业务主管的三级部门、
	 * 岗位范围与部门组不一致的人、失效的岗位记录。只读。（1.32.5 起不再列残留的旧岗位组）
	 */
	#[NoAdminRequired]
	public function health(): JSONResponse {
		if (!$this->canConfigure()) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		}
		return new JSONResponse($this->membership->health());
	}

	/**
	 * 公开健康检查（/api/health）：无需登录，供 K8s/负载均衡探活。
	 * 检查：DB 连通性、Redis 可用、配置可读。
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function publicHealth(): JSONResponse {
		$checks = [
			'db' => false,
			'redis' => false,
			'config' => false,
		];
		// 探针语义：检查失败就当这一项不可用，不向上抛。
		// 必须走公开 API：OC\Server 的 getDatabaseConnection / getRedisFactory 在 NC 35 已移除。
		$checks['db'] = $this->probeDb() === null;
		$checks['redis'] = $this->probeRedis() === null;
		$checks['config'] = $this->probeConfig() === null;

		$allOk = $checks['db'] && $checks['redis'] && $checks['config'];
		return new JSONResponse([
			'status' => $allOk ? 'ok' : 'degraded',
			'checks' => $checks,
			'timestamp' => time(),
		], $allOk ? Http::STATUS_OK : Http::STATUS_SERVICE_UNAVAILABLE);
	}

	/**
	 * 就绪检查（/api/ready）：更严格，DB + Redis 必须都通，否则 503。
	 * 用于 K8s readiness probe：Pod 就绪后才接流量。
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function readiness(): JSONResponse {
		$checks = [
			'db' => $this->probeDb() ?? 'ok',
			'redis' => $this->probeRedis() ?? 'ok',
		];

		$ready = $checks['db'] === 'ok' && $checks['redis'] === 'ok';
		return new JSONResponse([
			'ready' => $ready,
			'checks' => $checks,
			'timestamp' => time(),
		], $ready ? Http::STATUS_OK : Http::STATUS_SERVICE_UNAVAILABLE);
	}

	/** 探针：数据库连通。成功返回 null，失败返回原因。 */
	private function probeDb(): ?string {
		try {
			\OCP\Server::get(\OCP\IDBConnection::class)->executeQuery('SELECT 1');
			return null;
		} catch (\Throwable $e) {
			return 'fail: ' . $e->getMessage();
		}
	}

	/** 探针：分布式缓存（生产是 Redis）可读写。 */
	private function probeRedis(): ?string {
		try {
			$cache = \OCP\Server::get(\OCP\ICacheFactory::class)->createDistributed('reports-health');
			$cache->set('ping', '1', 5);
			return $cache->get('ping') === '1' ? null : 'fail: 读写不一致';
		} catch (\Throwable $e) {
			return 'fail: ' . $e->getMessage();
		}
	}

	/** 探针：应用配置可读。 */
	private function probeConfig(): ?string {
		try {
			\OCA\MsflReport\Service\Settings::config();
			return null;
		} catch (\Throwable $e) {
			return 'fail: ' . $e->getMessage();
		}
	}

	private function rosterOut(): array {
		$p = $this->rosterPayload();
		return ['roster' => $p['members'], 'stats' => $p['stats'], 'impact' => $this->impact()];
	}

	/**
	 * 保存配置前核对组是否存在：信审组（非空时）与每个成员池组。
	 *
	 * @return string[]
	 */
	private function groupErrors(array $payload): array {
		$errors = [];
		$credit = trim((string)($payload['creditDept'] ?? ''));
		if ($credit !== '' && $this->groupManager->get($credit) === null) {
			$errors[] = '信审组「' . $credit . '」在 Nextcloud 里不存在：先建组，或把信审组留空。';
		}
		$staff = $payload['staffGroups'] ?? [];
		foreach (is_array($staff) ? $staff : [] as $g) {
			$g = trim((string)$g);
			if ($g !== '' && $this->groupManager->get($g) === null) {
				$errors[] = '成员池组「' . $g . '」在 Nextcloud 里不存在：先建组，或从成员池里去掉。';
			}
		}
		return array_values(array_unique($errors));
	}

	private function rosterPayload(): array {
		$members = $this->membership->roster();
		$assigned = 0;
		$noDept = 0;
		$noRole = 0;
		$noPool = 0;
		$sysadmin = 0;
		foreach ($members as $m) {
			// 未归部门：Membership::needsDept 一处口径（与体检、当前影响、前端筛选一致）
			if (Membership::needsDept($m)) {
				$noDept++;
			} else {
				$assigned++;
			}
			// 未分岗位 = 岗位表里没有记录（成员池默认按客户经理算），管理员除外
			$explicit = array_filter($m['roles'] ?? [], static fn (array $r): bool => empty($r['implicit']));
			if (empty($m['isAdmin']) && $explicit === []) {
				$noRole++;
			}
			if (empty($m['inPool'])) {
				$noPool++;
			}
			if (!empty($m['isAdmin'])) {
				$sysadmin++;
			}
		}
		return [
			'members' => $members,
			'stats' => [
				'total' => count($members),
				'assigned' => $assigned,
				'noDept' => $noDept,
				'noRole' => $noRole,
				'noPool' => $noPool,
				'sysadmin' => $sysadmin,
			],
			'unassigned' => Org::unassigned(),
			'creditDept' => Settings::creditDept(),
			'canEditRoles' => $this->canEditRoles(),
		];
	}

	/**
	 * 配置影响面：当前成员各自落到哪个部门/岗位，有多少项目会因为改 id 变成孤儿。
	 */
	private function impact(): array {
		$members = $this->membership->roster();
		// 1.32.4：人数统计与「未归部门」名单只在人员归属 / 体检里出现，这里只留它独有的两项：
		// 按岗位人数（Role::countByRole，与概览「岗位构成」、组织页同口径）与部门编码失效的项目
		$byRole = Role::countByRole(array_values(array_filter($members, static fn (array $m): bool => !empty($m['inPool']))));

		$orphans = [];
		foreach ($this->projectMapper->findAllOrdered() as $p) {
			$deptId = (string)($p->getDeptId() ?? '');
			if ($deptId !== '' && !Org::isValidLeaf($deptId)) {
				$orphans[] = ['id' => (int)$p->getId(), 'name' => (string)$p->getName(), 'deptId' => $deptId];
			}
		}

		return [
			'total' => count($members),
			'byRole' => $byRole,
			'orphanProjects' => $orphans,
		];
	}

	/**
	 * 已经被项目使用的三级部门 id（这些 id 在设置页里锁住，只允许改名）。
	 *
	 * @return array<string, int>
	 */
	private function usedDeptIds(): array {
		$out = [];
		foreach ($this->projectMapper->findAllOrdered() as $p) {
			$deptId = (string)($p->getDeptId() ?? '');
			if ($deptId !== '') {
				$out[$deptId] = ($out[$deptId] ?? 0) + 1;
			}
		}
		return $out;
	}

	/**
	 * 兼容三种提交方式：表单、JSON body、以及某些环境下的空参数。
	 */
	private function payload(): array {
		$params = $this->request->getParams();
		if (is_array($params) && ($params['tree'] ?? null) !== null) {
			return $params;
		}
		if (is_array($params) && (isset($params['uids']) || isset($params['uid']) || isset($params['dept']) || isset($params['roleId']))) {
			return $params;
		}
		$raw = file_get_contents('php://input');
		$decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
		if (is_array($decoded)) {
			return $decoded;
		}
		return is_array($params) ? $params : [];
	}

	/** 记一笔配置留痕（entity=settings；失败不挡业务，见 AuditMapper::log） */
	private function audit(string $action, string $detail = ''): void {
		$u = $this->userSession->getUser();
		$this->auditMapper->log('settings', 0, $action, $u?->getUID() ?? '', $u?->getDisplayName() ?? '', $detail);
	}

	/**
	 * 二次认证：验证当前用户密码，用于敏感操作前的二次确认。
	 */
	#[NoAdminRequired]
	public function reauth(): JSONResponse {
		// 这是密码校验接口，必须限流，否则等于给人一个不限次的猜密码入口
		RateLimiter::hit('rl:reauth:' . ($this->userSession->getUser()?->getUID() ?? 'anon'), 10, 300);

		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => 'unauthorized', 'message' => '未登录'], Http::STATUS_UNAUTHORIZED);
		}
		$payload = $this->payload();
		$password = (string)($payload['password'] ?? '');
		if ($password === '') {
			return new JSONResponse(['error' => 'missing-password', 'message' => '请提供密码'], Http::STATUS_BAD_REQUEST);
		}
		// NC 35 里 IUser 没有 checkPassword()，密码校验走 IUserManager
		// （它会带上暴力破解保护；单测里的 IUser 桩掩盖过这个问题）
		if (!$this->userManager->checkPassword($user->getUID(), $password)) {
			$this->audit('reauth', '密码验证失败');
			return new JSONResponse(['error' => 'invalid-password', 'message' => '密码错误'], Http::STATUS_UNAUTHORIZED);
		}
		Reauth::mark(\OCP\Server::get(\OCP\ISession::class));
		$this->audit('reauth', '密码验证成功');
		return new JSONResponse(['ok' => true, 'window' => Reauth::WINDOW]);
	}

	/**
	 * 敏感操作前要求二次认证（改配置、调岗位、改人员归属）。
	 */
	private function requireReauth(): ?JSONResponse {
		if (Reauth::isFresh(\OCP\Server::get(\OCP\ISession::class))) {
			return null;
		}
		return new JSONResponse([
			'error' => 'reauth-required',
			'message' => '这个操作需要重新确认密码。',
		], Http::STATUS_FORBIDDEN);
	}

	/**
	 * 我的通知偏好（每用户，和配置权限无关）。
	 *
	 * body: { weekly?: bool, overdue?: bool }，只改传了的项。
	 */
	#[NoAdminRequired]
	public function notificationPrefs(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => 'unauthorized'], Http::STATUS_UNAUTHORIZED);
		}
		$uid = $user->getUID();
		$config = \OCP\Server::get(\OCP\IConfig::class);
		$payload = $this->payload();
		if (array_key_exists('weekly', $payload) || array_key_exists('overdue', $payload)) {
			RateLimiter::hit('rl:notifpref:' . $uid, 30, 60);
			if (array_key_exists('weekly', $payload)) {
				NotificationPrefs::set($config, $uid, NotificationPrefs::WEEKLY, (bool)$payload['weekly']);
			}
			if (array_key_exists('overdue', $payload)) {
				NotificationPrefs::set($config, $uid, NotificationPrefs::OVERDUE, (bool)$payload['overdue']);
			}
		}
		$prefs = NotificationPrefs::all($config, $uid);
		return new JSONResponse([
			'weekly' => $prefs[NotificationPrefs::WEEKLY],
			'overdue' => $prefs[NotificationPrefs::OVERDUE],
		]);
	}

	/**
	 * 按组织树补建缺失的 Nextcloud 部门组（省 + 三级部门）。
	 *
	 * 部门组是部门归属的唯一来源；缺组的人会落到「未分配」，部门统计就不准。
	 * 只建缺失的，不删不改已有的组。
	 *
	 * @return array{created: string[], existed: int}
	 */
	#[NoAdminRequired]
	public function syncGroups(): JSONResponse {
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
		if (!$this->canConfigure()) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		}
		RateLimiter::hit('rl:groupsync:' . ($this->userSession->getUser()?->getUID() ?? 'anon'), 10, 60);
		$created = [];
		$existed = 0;
		$failed = [];
		foreach (Role::groupPlan() as $row) {
			$name = (string)$row['group'];
			if ($name === '') {
				continue;
			}
			if ($this->groupManager->get($name) !== null) {
				$existed++;
				continue;
			}
			try {
				$this->groupManager->createGroup($name);
				$created[] = $name;
			} catch (\Throwable $e) {
				$failed[] = $name . '：' . $e->getMessage();
			}
		}
		if ($created !== []) {
			$this->audit('sync-groups', '新建 ' . count($created) . ' 个部门组：' . implode('、', $created));
		}
		return new JSONResponse([
			'ok' => $failed === [],
			'created' => $created,
			'existed' => $existed,
			'failed' => $failed,
		]);
	}

	/**
	 * 删除空的部门组。
	 *
	 * 只删「组织树里有、但一个成员都没有」的组；成员池组、信审组、管理员组永远不碰。
	 * 有人的组一律跳过（防止误删）。
	 *
	 * @return array{removed: string[], skipped: int}
	 */
	#[NoAdminRequired]
	public function pruneEmptyGroups(): JSONResponse {
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
		if (!$this->canConfigure()) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		}
		RateLimiter::hit('rl:groupprune:' . ($this->userSession->getUser()?->getUID() ?? 'anon'), 10, 60);
		$protected = array_map([Settings::class, 'norm'], array_merge(
			Settings::staffGroups(),
			Settings::creditDept() !== '' ? [Settings::creditDept()] : [],
			['admin']
		));
		$removed = [];
		$skipped = 0;
		foreach (Role::groupPlan() as $row) {
			$name = (string)$row['group'];
			if ($name === '' || in_array(Settings::norm($name), $protected, true)) {
				continue;
			}
			$g = $this->groupManager->get($name);
			if ($g === null || count($g->getUsers()) > 0) {
				if ($g !== null) {
					$skipped++;
				}
				continue;
			}
			try {
				$g->delete();
				$removed[] = $name;
			} catch (\Throwable $e) {
				$this->audit('prune-groups', '删除「' . $name . '」失败：' . $e->getMessage());
			}
		}
		if ($removed !== []) {
			$this->audit('prune-groups', '删除空部门组 ' . count($removed) . ' 个：' . implode('、', $removed));
		}
		return new JSONResponse(['ok' => true, 'removed' => $removed, 'skipped' => $skipped]);
	}

	/**
	 * 人员交接：把某人的项目与未完成任务转给别人。
	 *
	 * 离职 / 调岗时用：停用账号前先把资产转走，否则项目挂在停用账号名下没人管。
	 * 周报历史不转移（那是个人工作记录，保留原文）。
	 *
	 * body: { fromUid: string, toUid: string }
	 */
	#[NoAdminRequired]
	public function handover(): JSONResponse {
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
		if (!$this->canConfigure()) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		}
		RateLimiter::hit('rl:handover:' . ($this->userSession->getUser()?->getUID() ?? 'anon'), 10, 60);
		$payload = $this->payload();
		$from = trim((string)($payload['fromUid'] ?? ''));
		$to = trim((string)($payload['toUid'] ?? ''));
		if ($from === '' || $to === '') {
			return new JSONResponse(['error' => 'invalid-payload', 'messages' => ['要指定原负责人和接手人。']], Http::STATUS_BAD_REQUEST);
		}
		if ($from === $to) {
			return new JSONResponse(['error' => 'invalid-payload', 'messages' => ['接手人不能是自己。']], Http::STATUS_BAD_REQUEST);
		}
		$fromUser = $this->userManager->get($from);
		$toUser = $this->userManager->get($to);
		if ($fromUser === null || $toUser === null) {
			return new JSONResponse(['error' => 'not-found', 'messages' => ['账号不存在：' . ($fromUser === null ? $from : $to)]], Http::STATUS_NOT_FOUND);
		}
		// 接手人必须是能进应用的（成员池、非信审、非管理员）
		$toGroups = $this->groupManager->getUserGroupIds($toUser);
		if (Role::isExcluded($toGroups) || $this->groupManager->isAdmin($to)) {
			return new JSONResponse(['error' => 'invalid-target', 'messages' => ['接手人不能是信审组成员或系统管理员。']], Http::STATUS_BAD_REQUEST);
		}
		if (!$this->inAnyGroup($to, Settings::staffGroups())) {
			return new JSONResponse(['error' => 'invalid-target', 'messages' => ['接手人不在成员池，他打不开应用。']], Http::STATUS_BAD_REQUEST);
		}

		$projects = 0;
		$tasks = 0;
		$this->transactional(function () use ($from, $to, &$projects, &$tasks): void {
			$projects = $this->projectMapper->reassignOwner($from, $to);
			$tasks = $this->taskMapper->reassignOpenTasks($from, $to);
			$this->audit('handover', $from . ' → ' . $to . '（项目 ' . $projects . '，任务 ' . $tasks . '）');
		});
		// 项目负责人变了，缓存要清
		\OCA\MsflReport\Service\Org::flush();

		return new JSONResponse([
			'ok' => true,
			'projects' => $projects,
			'tasks' => $tasks,
			'from' => $fromUser->getDisplayName(),
			'to' => $toUser->getDisplayName(),
		]);
	}

	/**
	 * 最近的操作记录（全局）：谁、什么时候、对什么、做了什么。
	 * 只有可配置者能看；审计写入失败不影响业务，所以这里可能有缺漏（见 AuditMapper::log）。
	 *
	 * @param int $limit 最多 200
	 * @param int $offset
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function recentAudit(int $limit = 50, int $offset = 0): JSONResponse {
		if (!$this->canConfigure()) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		}
		RateLimiter::hit('rl:audit:' . ($this->userSession->getUser()?->getUID() ?? 'anon'), 60, 60);
		$limit = max(1, min(200, $limit));
		$offset = max(0, $offset);
		$rows = [];
		foreach ($this->auditMapper->findRecent($limit + $offset) as $a) {
			$rows[] = $a->toApi();
		}
		$rows = array_slice($rows, $offset, $limit);
		// 把实体 id 换成可读名字（项目名、周次），不然一串数字看不出是什么
		foreach ($rows as &$r) {
			$r['target'] = $this->auditTarget($r['entity'], (int)$r['entityId'], $r['detail'] ?? '');
		}
		unset($r);
		return new JSONResponse([
			'rows' => $rows,
			'limit' => $limit,
			'offset' => $offset,
			'hasMore' => count($rows) === $limit,
		]);
	}

	/**
	 * 审计里的实体 → 可读的对象名。
	 */
	private function auditTarget(string $entity, int $id, string $detail): string {
		if ($entity === 'project') {
			$p = $this->projectMapper->findById($id, true);
			return $p !== null ? (string)$p->getName() : ('已删除的项目 #' . $id);
		}
		if ($entity === 'report') {
			// detail 里通常是周次标签，直接用
			return $detail !== '' ? $detail : ('周报 #' . $id);
		}
		if ($entity === 'task') {
			return '任务 #' . $id;
		}
		if ($entity === 'role') {
			return '岗位记录 #' . $id;
		}
		return $entity;
	}

	/**
	 * OpenAPI 3.0 交互式 API 文档（Swagger UI）。
	 *
	 * 需登录访问，供开发者和测试人员调试接口。
	 */
	#[NoAdminRequired]
	public function apiDocs(): TemplateResponse {
		return new TemplateResponse(
			'reports',
			'api-docs',
			['baseUrl' => \OCP\Util::getAppUrl('reports')]
		);
	}
}
