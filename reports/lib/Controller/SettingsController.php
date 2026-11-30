<?php

declare(strict_types=1);

namespace OCA\MsflReport\Controller;

use OCA\MsflReport\Db\ProjectMapper;
use OCA\MsflReport\Service\Membership;
use OCA\MsflReport\Service\Org;
use OCA\MsflReport\Service\Policy;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\Settings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * 组织与岗位配置接口：读写都在这里，只有系统管理员与总经理/助理能改。
 * 人员归属（谁在哪个部门、什么岗位）也走这里，见 roster / assign。
 */
class SettingsController extends Controller {

	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private IGroupManager $groupManager,
		private ProjectMapper $projectMapper,
		private Membership $membership,
	) {
		parent::__construct($appName, $request);
	}

	private function canConfigure(): bool {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return false;
		}
		$groups = $this->groupManager->getUserGroupIds($user);
		$me = Role::context($groups, $this->groupManager->isAdmin($user->getUID()));
		return Policy::canConfigure($me);
	}

	#[NoAdminRequired]
	public function get(): JSONResponse {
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
		]);
	}

	#[NoAdminRequired]
	public function save(): JSONResponse {
		if (!$this->canConfigure()) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		}
		$payload = $this->payload();
		if (!isset($payload['tree']) || !is_array($payload['tree'])) {
			return new JSONResponse(['error' => 'invalid-payload', 'messages' => ['请求里没有部门结构。']], Http::STATUS_BAD_REQUEST);
		}

		$result = Settings::save($payload);
		if (empty($result['ok'])) {
			return new JSONResponse(['error' => 'invalid-config', 'messages' => $result['errors']], Http::STATUS_BAD_REQUEST);
		}
		Org::flush();
		return new JSONResponse([
			'ok' => true,
			'config' => Settings::config(),
			'warnings' => Settings::warnings(),
			'groupPlan' => Role::groupPlan(),
		]);
	}

	#[NoAdminRequired]
	public function reset(): JSONResponse {
		if (!$this->canConfigure()) {
			return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
		}
		Settings::reset();
		Org::flush();
		return new JSONResponse([
			'ok' => true,
			'config' => Settings::config(),
			'warnings' => Settings::warnings(),
			'groupPlan' => Role::groupPlan(),
			'custom' => Settings::isCustom(),
		]);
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
	 * 调整人员归属：批量提交，每人独立成败。
	 *
	 * body: { uids: string[], roleId?: string|null, dept?: string|null }
	 * 字段缺省表示「这一项不动」，至少要给一项。
	 */
	#[NoAdminRequired]
	public function assign(): JSONResponse {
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

		if ($uids === []) {
			return new JSONResponse(['error' => 'invalid-payload', 'messages' => ['没有选中任何人。']], Http::STATUS_BAD_REQUEST);
		}
		if (count($uids) > 200) {
			return new JSONResponse(['error' => 'too-many', 'messages' => ['一次最多调 200 人。']], Http::STATUS_BAD_REQUEST);
		}

		$roleId = array_key_exists('roleId', $payload) && $payload['roleId'] !== null
			? (string)$payload['roleId'] : null;
		$dept = array_key_exists('dept', $payload) && $payload['dept'] !== null
			? (string)$payload['dept'] : null;
		if ($roleId === null && $dept === null) {
			return new JSONResponse(['error' => 'invalid-payload', 'messages' => ['部门和岗位都没选。']], Http::STATUS_BAD_REQUEST);
		}

		$operator = $this->userSession->getUser()?->getUID() ?? '';
		$results = [];
		$okCount = 0;
		foreach ($uids as $uid) {
			$res = $this->membership->assign($uid, $roleId, $dept, $operator);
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

	private function rosterPayload(): array {
		$members = $this->membership->roster();
		$assigned = 0;
		$noDept = 0;
		$noRole = 0;
		$noPool = 0;
		$sysadmin = 0;
		foreach ($members as $m) {
			$cross = $m['scope'] === 'root';
			if ($m['dept3'] !== '' || $m['dept2'] !== '' || $cross) {
				$assigned++;
			} else {
				$noDept++;
			}
			if ($m['roleId'] === Role::NONE) {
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
		];
	}

	/**
	 * 配置影响面：当前成员各自落到哪个部门/岗位，有多少项目会因为改 id 变成孤儿。
	 */
	private function impact(): array {
		$members = $this->membership->roster();
		$byRole = [];
		$byDept = [];
		$noDept = 0;
		$noRole = 0;
		$noDeptMembers = [];

		foreach ($members as $m) {
			$byRole[$m['roleId']] = ($byRole[$m['roleId']] ?? 0) + 1;
			$cross = $m['scope'] === 'root';
			if ($m['dept3'] !== '') {
				$byDept[$m['dept3']] = ($byDept[$m['dept3']] ?? 0) + 1;
			} elseif (!$cross) {
				$noDept++;
				$noDeptMembers[] = [
					'uid' => $m['uid'],
					'name' => $m['name'],
					'roleName' => $m['roleName'],
					'deptLabel' => $m['deptLabel'],
				];
			}
			if ($m['roleId'] === Role::NONE) {
				$noRole++;
			}
		}

		$orphans = [];
		foreach ($this->projectMapper->findAllOrdered() as $p) {
			$deptId = (string)($p->getDeptId() ?? '');
			if ($deptId !== '' && !Org::isValidLeaf($deptId)) {
				$orphans[] = ['id' => (int)$p->getId(), 'name' => (string)$p->getName(), 'deptId' => $deptId];
			}
		}

		return [
			'total' => count($members),
			'assigned' => count($members) - $noDept,
			'noDept' => $noDept,
			'noRole' => $noRole,
			'byRole' => $byRole,
			'byDept' => $byDept,
			'orphanProjects' => $orphans,
			'noDeptMembers' => $noDeptMembers,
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
}
