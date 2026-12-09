<?php

declare(strict_types=1);

namespace OCA\MsflReport\Controller;

use OCA\MsflReport\Db\Audit;
use OCA\MsflReport\Db\AuditMapper;
use OCA\MsflReport\Db\Project;
use OCA\MsflReport\Db\StageLogMapper;
use OCA\MsflReport\Db\ProjectMapper;
use OCA\MsflReport\Db\TaskMapper;
use OCA\MsflReport\Service\Policy;
use OCA\MsflReport\Service\RateLimiter;
use OCA\MsflReport\Service\Reauth;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\RoleStore;
use OCA\MsflReport\Service\Settings;
use OCP\AppFramework\Controller;
use InvalidArgumentException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TooManyRequestsException;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\ISession;
use OCP\Security\ICrypto;

/**
 * 业务接口的公共部分。
 *
 * 拆成几个控制器之后，这些共用的判断只在这里写一份：
 *   - 身份：me()（角色上下文，单请求缓存；岗位来自岗位表 RoleStore，可兼岗）
 *   - 准入：isStaff()（成员池且不在信审组）
 *   - 权限：交给 Policy，这里不再散落 scope 判断
 */
abstract class BaseApiController extends Controller {

	use Transactional;

	/** @var array|null 当前登录人的角色上下文，单次请求内缓存 */
	protected ?array $meCache = null;

	public function __construct(
		string $appName,
		IRequest $request,
		protected IUserSession $userSession,
		protected IGroupManager $groupManager,
		protected IUserManager $userManager,
		protected ProjectMapper $projectMapper,
		protected TaskMapper $taskMapper,
		protected AuditMapper $auditMapper,
		protected StageLogMapper $stageLogMapper,
		protected RoleStore $roleStore,
	) {
		parent::__construct($appName, $request);
	}

	protected function uid(): string {
		return $this->userSession->getUser()?->getUID() ?? '';
	}

	protected function isAdmin(): bool {
		$uid = $this->uid();
		return $uid !== '' && $this->groupManager->isAdmin($uid);
	}

	/**
	 * 能不能进入应用：管理员，或成员池成员；信审组成员一律不算。
	 */
	protected function isStaff(): bool {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return false;
		}
		$groups = $this->groupManager->getUserGroupIds($user);
		if (Role::isExcluded($groups)) {
			return false;
		}
		if ($this->groupManager->isAdmin($user->getUID())) {
			return true;
		}
		return $this->inAnyGroup($user->getUID(), Settings::staffGroups());
	}

	/**
	 * @param string[] $names
	 */
	protected function inAnyGroup(string $uid, array $names): bool {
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

	/**
	 * 当前登录人的角色上下文：角色、部门、数据范围、权限位。
	 */
	protected function me(): array {
		if ($this->meCache !== null) {
			return $this->meCache;
		}
		$user = $this->userSession->getUser();
		if ($user === null) {
			$this->meCache = [
				'id' => Role::NONE, 'name' => '未登录', 'level' => 0, 'scope' => 'none',
				'duty' => '', 'dept3' => '', 'dept2' => '', 'scopeLabel' => '无',
				'label' => '未登录', 'uid' => '', 'displayName' => '', 'deptLabel' => '',
				'hint' => '未登录',
				'can' => ['team' => false, 'create' => false, 'edit' => 'none', 'delete' => false, 'configure' => false, 'manage' => false],
			];
			return $this->meCache;
		}
		$groups = $this->groupManager->getUserGroupIds($user);
		$role = Role::context($groups, $this->groupManager->isAdmin($user->getUID()), $this->roleStore->forUser($user->getUID()));
		$role['uid'] = $user->getUID();
		$role['displayName'] = $user->getDisplayName();
		$role['hint'] = Role::scopeHint($role);
		$this->meCache = $role;
		return $this->meCache;
	}

	/**
	 * 可被指派任务的人的角色上下文；不可指派时返回 null。
	 *
	 * 可指派 = 用户存在 + 在成员池 + 不在信审排除组 + 不是管理员账号（系统管理员不参与业务）。
	 * 「看不看得到项目」交给 Policy::canBeAssigned()。
	 */
	protected function assigneeContext(string $uid): ?array {
		$user = $uid !== '' ? $this->userManager->get($uid) : null;
		if ($user === null) {
			return null;
		}
		$uid = $user->getUID();
		$groups = $this->groupManager->getUserGroupIds($user);
		if (Role::isExcluded($groups) || $this->groupManager->isAdmin($uid)) {
			return null;
		}
		if (!$this->inAnyGroup($uid, Settings::staffGroups())) {
			return null;
		}
		$role = Role::context($groups, false, $this->roleStore->forUser($uid));
		$role['uid'] = $uid;
		return $role;
	}

	protected function denied(): JSONResponse {
		return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
	}

	/** @var array<string, string> 本请求内已查过的 uid => 显示名（避免 N+1） */
	private array $nameCache = [];

	protected function nameOf(string $uid): string {
		if ($uid === '') {
			return '';
		}
		if (!array_key_exists($uid, $this->nameCache)) {
			$user = $this->userManager->get($uid);
			$this->nameCache[$uid] = $user?->getDisplayName() ?? $uid;
		}
		return $this->nameCache[$uid];
	}

	/**
	 * 记一笔操作留痕。
	 */
	protected function audit(string $entity, int $entityId, string $action, string $detail = ''): void {
		$user = $this->userSession->getUser();
		$this->auditMapper->log(
			$entity,
			$entityId,
			$action,
			$user?->getUID() ?? '',
			$user?->getDisplayName() ?? '',
			$detail
		);
	}

	/**
	 * 记一笔阶段推进留痕：谁在什么时候把项目从哪个阶段推到了哪个阶段，为什么。
	 */
	protected function stageLog(int $projectId, string $fromStage, string $toStage, string $note = ''): void {
		$user = $this->userSession->getUser();
		$this->stageLogMapper->log(
			$projectId,
			$fromStage,
			$toStage,
			$note,
			$user?->getUID() ?? '',
			$user?->getDisplayName() ?? ''
		);
	}

	/**
	 * 项目行（概览 / 项目列表 / 下一步动作共用）：toApi + 负责人名 + 任务进度。
	 *
	 * @param array<int, array{total: int, done: int}> $stats taskMapper->statsGrouped() 的结果
	 */
	protected function projectPayload(Project $p, array $stats): array {
		$st = $stats[(int)$p->getId()] ?? ['total' => 0, 'done' => 0];
		return $p->toApi() + [
			'ownerName' => $this->nameOf($p->getOwnerId()),
			'taskTotal' => $st['total'],
			'taskDone' => $st['done'],
			'progress' => $this->progress($st['total'], $st['done']),
		];
	}

	protected function progress(int $total, int $done): int {
		return $total === 0 ? 0 : (int)round($done * 100 / $total);
	}

	/**
	 * 某个成员是否在可见范围内。
	 */
	protected function canSeeMember(array $me, array $m): bool {
		return Policy::canSeeMember($me, $m);
	}

	/**
	 * 业务人员名单：成员池里的人，去掉信审组成员与系统管理员（他们不参与汇报统计）。
	 *
	 * @return array<int, array{uid: string, name: string, dept3: string, dept2: string, deptName: string, roleId: string, roleName: string, roleLevel: int, roleLabel: string, scope: string}>
	 */
	/** @var array<int, array>|null 本请求内的成员名单缓存（staffMembers 要遍历成员池并逐人查组，比较贵） */
	private ?array $staffMembersCache = null;

	protected function staffMembers(): array {
		if ($this->staffMembersCache !== null) {
			return $this->staffMembersCache;
		}
		$out = [];
		$seen = [];

		// 性能优化：预先加载排除组和管理员集合，避免逐人调用 getUserGroupIds
		$excludedUids = [];
		$creditGroup = Settings::creditDept();
		if ($creditGroup !== '') {
			$cg = $this->groupManager->get($creditGroup);
			if ($cg !== null) {
				foreach ($cg->getUsers() as $u) {
					$excludedUids[$u->getUID()] = true;
				}
			}
		}
		$adminGroup = $this->groupManager->get('admin');
		$adminUids = [];
		if ($adminGroup !== null) {
			foreach ($adminGroup->getUsers() as $u) {
				$adminUids[$u->getUID()] = true;
			}
		}

		foreach (Settings::staffGroups() as $groupName) {
			$group = $this->groupManager->get($groupName);
			if ($group === null) {
				continue;
			}
			foreach ($group->getUsers() as $user) {
				$uid = $user->getUID();
				if (isset($seen[$uid])) {
					continue;
				}
				$seen[$uid] = true;
				// 快速排除：信审组成员和管理员不需要查 getUserGroupIds
				if (isset($excludedUids[$uid]) || isset($adminUids[$uid])) {
					continue;
				}
				$groups = $this->groupManager->getUserGroupIds($user);
				if (Role::isExcluded($groups) || $this->groupManager->isAdmin($uid)) {
					continue;
				}
				$role = Role::context($groups, false, $this->roleStore->forUser($uid));
				$out[] = [
					'uid' => $uid,
					'name' => $user->getDisplayName(),
					'dept3' => $role['dept3'],
					'dept2' => $role['dept2'],
					'deptName' => $role['deptLabel'],
					'roleId' => $role['id'],
					'roleName' => $role['name'],
					'roleLevel' => $role['level'],
					'roleLabel' => $role['label'],
					'scope' => $role['scope'],
					'roles' => $role['roles'],
					'mustReport' => Role::mustReport($role),
					'depts' => $this->memberDepts($role, $groups),
				];
			}
		}
		usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
		$this->staffMembersCache = $out;
		return $out;
	}

	/**
	 * 成员所在的部门（兼岗的人在几处都算）：各岗位的范围 + 部门组。
	 * 给 Policy::canSeeMember 用：主管 B 部能看到「主管 A 部 + 客户经理 B 部」的这个人。
	 *
	 * @param string[] $groups
	 * @return array<int, array{0: string, 1: string}>
	 */
	protected function memberDepts(array $role, array $groups): array {
		$out = [];
		$add = static function (string $d3, string $d2) use (&$out): void {
			if ($d3 === '' && $d2 === '') {
				return;
			}
			$out[$d3 . '|' . $d2] = [$d3, $d2];
		};
		foreach ($role['roles'] ?? [] as $r) {
			if (($r['scope'] ?? '') !== 'root') {
				$add((string)($r['dept3'] ?? ''), (string)($r['dept2'] ?? ''));
			}
		}
		$org = \OCA\MsflReport\Service\Org::fromGroups($groups);
		$add($org['dept3'], $org['dept3'] !== '' ? \OCA\MsflReport\Service\Org::level2Of($org['dept3']) : $org['dept2']);
		return array_values($out);
	}

	/**
	 * 团队角色构成（按角色 id 计数）。
	 *
	 * @param array<int, array> $members
	 * @return array<string, int>
	 */
	protected function roleCounts(array $members): array {
		return \OCA\MsflReport\Service\Role::countByRole($members);
	}

	/**
	 * 限流（实现见 Service\RateLimiter）。
	 *
	 * @throws TooManyRequestsException
	 */
	protected function rateLimit(string $key, int $max, int $windowSec): void {
		RateLimiter::hit($key, $max, $windowSec);
	}

	/**
	 * 敏感操作前要求二次认证；不满足时返回 403 响应，前端据此弹密码框。
	 */
	protected function requireReauth(): ?JSONResponse {
		if (Reauth::isFresh(\OCP\Server::get(ISession::class))) {
			return null;
		}
		return new JSONResponse([
			'error' => 'reauth-required',
			'message' => '这个操作需要重新确认密码。',
		], Http::STATUS_FORBIDDEN);
	}

	/**
	 * 获取客户端 IP。
	 *
	 * 不要自己读 X-Forwarded-For：那个头任何客户端都能伪造，
	 * 拿来当限流键等于没限流。Nextcloud 的 getRemoteAddress() 已经会在
	 * 请求来自 trusted_proxies 时才采用转发头（见 Request::getRemoteAddress）。
	 */
	protected function getClientIp(): string {
		$ip = $this->request->getRemoteAddress();
		return $ip !== '' ? $ip : 'unknown';
	}

	/**
	 * 统一入参校验（极简、零依赖）。
	 * 支持规则：required、integer:min:N:max:M、in:a,b,c、string:max:N、email、regex:/pattern/
	 *
	 * @param array<string, string> $rules  字段 -> 规则字符串（用 | 分隔多条）
	 * @param array $input                来源（通常是 $_POST 或 $_GET）
	 * @return array  清洗后的数据
	 * @throws \InvalidArgumentException  校验失败
	 */
	/**
	 * 校验入参；失败时返回 400 响应而不是抛异常。
	 *
	 * validate() 抛的是 InvalidArgumentException，Nextcloud 不会把它映射成 400，
	 * 未捕获的话用户看到的是 500 错误页。
	 *
	 * @return array|JSONResponse 校验通过返回数据，失败返回 400 响应
	 */
	protected function validated(array $rules, array $input): array|JSONResponse {
		try {
			return $this->validate($rules, $input);
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(
				['error' => 'invalid-argument', 'message' => $e->getMessage()],
				Http::STATUS_BAD_REQUEST
			);
		}
	}

	protected function validate(array $rules, array $input): array {
		$out = [];
		foreach ($rules as $field => $rule) {
			$val = $input[$field] ?? null;
			foreach (explode('|', $rule) as $r) {
				$r = trim($r);
				if ($r === 'required' && ($val === null || $val === '')) {
					throw new \InvalidArgumentException("字段 {$field} 不能为空");
				}
				if ($val === null || $val === '') {
					continue; // 非 required 的空值跳过后续校验
				}
				if (preg_match('/^integer(?::min:(\d+))?(?::max:(\d+))?$/', $r, $m)) {
					$val = filter_var($val, FILTER_VALIDATE_INT);
					if ($val === false) {
						throw new \InvalidArgumentException("字段 {$field} 必须是整数");
					}
					if (isset($m[1]) && $val < (int)$m[1]) {
						throw new \InvalidArgumentException("字段 {$field} 最小 {$m[1]}");
					}
					if (isset($m[2]) && $val > (int)$m[2]) {
						throw new \InvalidArgumentException("字段 {$field} 最大 {$m[2]}");
					}
				}
				if (preg_match('/^in:(.+)$/', $r, $m)) {
					$allowed = explode(',', $m[1]);
					if (!in_array($val, $allowed, true)) {
						throw new \InvalidArgumentException("字段 {$field} 值不合法");
					}
				}
				if (preg_match('/^string(?::max:(\d+))?$/', $r, $m)) {
					$val = (string)$val;
					if (isset($m[1]) && mb_strlen($val) > (int)$m[1]) {
						throw new \InvalidArgumentException("字段 {$field} 超长（最大 {$m[1]} 字符）");
					}
				}
				if ($r === 'email' && !filter_var($val, FILTER_VALIDATE_EMAIL)) {
					throw new \InvalidArgumentException("字段 {$field} 不是合法邮箱");
				}
				if (preg_match('/^regex:(.+)$/', $r, $m)) {
					if (!preg_match($m[1], $val)) {
						throw new \InvalidArgumentException("字段 {$field} 格式错误");
					}
				}
			}
			$out[$field] = $val;
		}
		return $out;
	}
}
