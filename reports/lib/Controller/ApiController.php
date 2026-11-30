<?php

declare(strict_types=1);

namespace OCA\MsflReport\Controller;

use OCA\MsflReport\AppInfo\Application;
use OCA\MsflReport\Db\Project;
use OCA\MsflReport\Db\Audit;
use OCA\MsflReport\Db\AuditMapper;
use OCA\MsflReport\Db\ProjectMapper;
use OCA\MsflReport\Db\Report;
use OCA\MsflReport\Db\ReportMapper;
use OCA\MsflReport\Db\Task;
use OCA\MsflReport\Db\TaskMapper;
use OCA\MsflReport\Service\Org;
use OCA\MsflReport\Service\ReportLock;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\Settings;
use OCA\MsflReport\Service\Week;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;

class ApiController extends Controller {

	/** @var array|null 当前登录人的角色上下文，单次请求内缓存 */
	private ?array $meCache = null;

	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private ReportMapper $reportMapper,
		private ProjectMapper $projectMapper,
		private TaskMapper $taskMapper,
		private AuditMapper $auditMapper,
	) {
		parent::__construct($appName, $request);
	}

	private function uid(): string {
		return $this->userSession->getUser()?->getUID() ?? '';
	}

	private function isAdmin(): bool {
		$uid = $this->uid();
		return $uid !== '' && $this->groupManager->isAdmin($uid);
	}

	/**
	 * 能否进入应用：管理员，或成员池成员；信审组成员一律不算。
	 */
	private function isStaff(): bool {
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

	/**
	 * 当前登录人的角色上下文：角色、部门、数据范围、权限位。
	 */
	private function me(): array {
		if ($this->meCache !== null) {
			return $this->meCache;
		}
		$user = $this->userSession->getUser();
		if ($user === null) {
			$this->meCache = [
				'id' => Role::NONE, 'name' => '未登录', 'level' => 0, 'scope' => 'none',
				'duty' => '', 'dept3' => '', 'dept2' => '', 'scopeLabel' => '无',
				'label' => '未登录', 'uid' => '', 'displayName' => '', 'deptLabel' => '',
				'hint' => '未登录', 'can' => ['team' => false, 'create' => false, 'edit' => 'none', 'delete' => false, 'configure' => false],
			];
			return $this->meCache;
		}
		$groups = $this->groupManager->getUserGroupIds($user);
		$role = Role::context($groups, $this->groupManager->isAdmin($user->getUID()));
		$role['uid'] = $user->getUID();
		$role['displayName'] = $user->getDisplayName();
		$role['hint'] = Role::scopeHint($role);
		$this->meCache = $role;
		return $this->meCache;
	}

	/**
	 * 某个成员是否在当前登录人的可见范围内。
	 */
	private function canSeeMember(array $me, array $m): bool {
		return match ($me['scope']) {
			'root' => true,
			'dept2' => ($m['dept2'] ?? '') !== '' && $m['dept2'] === $me['dept2'],
			'dept3' => ($m['dept3'] ?? '') !== '' && $m['dept3'] === $me['dept3'],
			'self' => ($m['uid'] ?? '') === $me['uid'],
			default => false,
		};
	}

	private function denied(): JSONResponse {
		return new JSONResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
	}

	private function nameOf(string $uid): string {
		$user = $this->userManager->get($uid);
		return $user?->getDisplayName() ?? $uid;
	}

	/**
	 * 业务人员名单：成员池里的人，去掉信审组成员与系统管理员（他们不参与汇报统计）。
	 *
	 * @return array<int, array{uid: string, name: string, dept3: string, dept2: string, deptName: string, roleId: string, roleName: string, roleLevel: int, roleLabel: string, scope: string}>
	 */
	private function staffMembers(): array {
		$out = [];
		$seen = [];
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
				$groups = $this->groupManager->getUserGroupIds($user);
				if (Role::isExcluded($groups) || $this->groupManager->isAdmin($uid)) {
					continue;
				}
				$role = Role::context($groups);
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
				];
			}
		}
		usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
		return $out;
	}

	/**
	 * 记一笔操作留痕。
	 */
	private function audit(string $entity, int $entityId, string $action, string $detail = ''): void {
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

	private function progress(int $total, int $done): int {
		return $total === 0 ? 0 : (int)round($done * 100 / $total);
	}

	private function projectPayload(Project $p, array $stats): array {
		$st = $stats[(int)$p->getId()] ?? ['total' => 0, 'done' => 0];
		return $p->toApi() + [
			'ownerName' => $this->nameOf($p->getOwnerId()),
			'taskTotal' => $st['total'],
			'taskDone' => $st['done'],
			'progress' => $this->progress($st['total'], $st['done']),
		];
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function dashboard(): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$me = $this->me();
		$uid = $this->uid();
		$week = Week::current();
		$report = $this->reportMapper->findByUserAndWeek($uid, $week);

		$allMembers = $this->staffMembers();
		$memberByUid = [];
		foreach ($allMembers as $m) {
			$memberByUid[$m['uid']] = $m;
		}
		$members = array_values(array_filter($allMembers, fn (array $m): bool => $this->canSeeMember($me, $m)));
		$weekReports = array_values(array_filter(
			$this->reportMapper->findByWeek($week),
			function (Report $r) use ($me, $memberByUid): bool {
				if ($me['scope'] === 'root' || $r->getUserId() === $me['uid']) {
					return true;
				}
				$m = $memberByUid[$r->getUserId()] ?? null;
				return $m !== null && $this->canSeeMember($me, $m);
			}
		));
		$submitted = [];
		foreach ($weekReports as $r) {
			$submitted[] = $r->getUserId();
		}
		$total = count($members);
		$done = 0;
		foreach ($members as $m) {
			if (in_array($m['uid'], $submitted, true)) {
				$done++;
			}
		}

		$stats = $this->taskMapper->statsGrouped();

		// 上周同期：用于概览上的环比（涨红跌绿）
		$prevWeek = Week::previous($week);
		$prevReports = array_values(array_filter(
			$this->reportMapper->findByWeek($prevWeek),
			function (Report $r) use ($me, $memberByUid): bool {
				if ($me['scope'] === 'root' || $r->getUserId() === $me['uid']) {
					return true;
				}
				$m = $memberByUid[$r->getUserId()] ?? null;
				return $m !== null && $this->canSeeMember($me, $m);
			}
		));
		$projects = [];
		foreach ($this->projectMapper->findAllOrdered() as $p) {
			$payload = $this->projectPayload($p, $stats);
			if (Role::canViewProject($me, $payload)) {
				$projects[] = $payload;
			}
		}

		$myTasks = [];
		$doneThisWeek = [];
		$projectNames = [];
		foreach ($projects as $p) {
			$projectNames[$p['id']] = $p['name'];
		}
		foreach ($this->taskMapper->findOpenByAssignee($uid) as $t) {
			$myTasks[] = $t->toApi() + ['projectName' => $projectNames[$t->getProjectId()] ?? ''];
		}
		[$weekStart, $weekEnd] = Week::range($week);
		foreach ($this->taskMapper->findDoneBetween($uid, $weekStart->getTimestamp(), $weekEnd->getTimestamp()) as $t) {
			$doneThisWeek[] = $t->toApi() + ['projectName' => $projectNames[$t->getProjectId()] ?? ''];
		}

		$team = [
			'total' => $total,
			'submitted' => $done,
			'pending' => array_values(array_filter(
				$members,
				static fn (array $m): bool => !in_array($m['uid'], $submitted, true)
			)),
		];
		if (empty($me['can']['team'])) {
			// 没有管理幅度的人只看自己的提交状态，看不到名单
			$team['pending'] = [];
		}

		return new JSONResponse([
			'week' => $this->weekPayloadEnd($week),
			'myReport' => $report?->toApi(),
			'myLock' => ReportLock::describe($report, $me),
			'team' => $team,
			'weekStats' => $this->weekStatsOf($weekReports) + [
				'prev' => $this->weekStatsOf($prevReports),
				'prevWeek' => $prevWeek,
			],
			'portfolio' => $this->portfolio($projects),
			'depts' => $this->deptBoard($projects, $members, $weekReports),
			'myTasks' => $myTasks,
			'doneThisWeek' => $doneThisWeek,
			'projects' => $projects,
			'isManager' => !empty($me['can']['team']),
			'myDept' => $this->myDept(),
			'me' => $me,
			'roleCounts' => $this->roleCounts($members),
		]);
	}

	/**
	 * 团队角色构成（按角色 id 计数）。
	 *
	 * @param array<int, array> $members
	 * @return array<string, int>
	 */
	private function roleCounts(array $members): array {
		$out = [];
		foreach ($members as $m) {
			$id = (string)($m['roleId'] ?? '');
			if ($id === '') {
				continue;
			}
			$out[$id] = ($out[$id] ?? 0) + 1;
		}
		return $out;
	}

	/**
	 * 当前登录人所属部门。
	 *
	 * @return array{dept3: string, dept2: string, label: string}
	 */
	private function myDept(): array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return ['dept3' => '', 'dept2' => '', 'label' => Org::unassigned()];
		}
		return Org::fromGroups($this->groupManager->getUserGroupIds($user));
	}

	/**
	 * 部门看板：按二级部门汇总项目组合、本周业绩与汇报提交。
	 *
	 * @param array<int, array> $projects
	 * @param array<int, array> $members
	 * @param array<int, \OCA\MsflReport\Db\Report> $weekReports
	 * @return array<int, array<string, mixed>>
	 */
	private function deptBoard(array $projects, array $members, array $weekReports): array {
		$rows = [];
		$blank = static fn (string $id, string $name, int $level, string $parent): array => [
			'id' => $id,
			'name' => $name,
			'level' => $level,
			'parent' => $parent,
			'members' => 0,
			'submitted' => 0,
			'projectCount' => 0,
			'reserveCount' => 0,
			'reserveAmount' => 0,
			'pipelineCount' => 0,
			'pipelineAmount' => 0,
			'activeCount' => 0,
			'activeAmount' => 0,
			'weekInvest' => 0,
			'weekLease' => 0,
		];

		foreach (Org::tree() as $l2) {
			$rows[$l2['id']] = $blank($l2['id'], $l2['name'], 2, '');
			foreach ($l2['children'] as $l3) {
				$rows[$l3['id']] = $blank($l3['id'], $l3['name'], 3, $l2['id']);
			}
		}
		$rows[''] = $blank('', Org::unassigned(), 2, '');

		$userDept = [];
		foreach ($members as $m) {
			$key = $m['dept2'] !== '' ? $m['dept2'] : '';
			$userDept[$m['uid']] = $key;
			$rows[$key]['members']++;
			$leaf = (string)($m['dept3'] ?? '');
			if ($leaf !== '' && isset($rows[$leaf])) {
				$rows[$leaf]['members']++;
			}
		}
		$memberLeaf = [];
		foreach ($members as $m) {
			$memberLeaf[$m['uid']] = (string)($m['dept3'] ?? '');
		}
		foreach ($weekReports as $r) {
			$key = $userDept[$r->getUserId()] ?? '';
			if (!isset($rows[$key])) {
				continue;
			}
			$rows[$key]['submitted']++;
			$rows[$key]['weekInvest'] += $r->getInvestAmount();
			$rows[$key]['weekLease'] += $r->getLeaseCount();
			$leaf = $memberLeaf[$r->getUserId()] ?? '';
			if ($leaf !== '' && isset($rows[$leaf])) {
				$rows[$leaf]['submitted']++;
				$rows[$leaf]['weekInvest'] += $r->getInvestAmount();
				$rows[$leaf]['weekLease'] += $r->getLeaseCount();
			}
		}

		foreach ($projects as $p) {
			$leafId = (string)($p['deptId'] ?? '');
			$key = Org::level2Of($leafId);
			if ($key === '') {
				$key = '';
			}
			if (($p['status'] ?? '') === 'done') {
				continue;
			}
			$stage = (string)($p['stage'] ?? 'reserve');
			$amount = (int)($p['amount'] ?? 0);
			$targets = [$key];
			if ($leafId !== '' && isset($rows[$leafId])) {
				$targets[] = $leafId;
			}
			foreach ($targets as $k) {
				if (!isset($rows[$k])) {
					continue;
				}
				$rows[$k]['projectCount']++;
				if ($stage === 'reserve') {
					$rows[$k]['reserveCount']++;
					$rows[$k]['reserveAmount'] += $amount;
				} elseif ($stage === 'post') {
					$rows[$k]['activeCount']++;
					$rows[$k]['activeAmount'] += $amount;
				} else {
					$rows[$k]['pipelineCount']++;
					$rows[$k]['pipelineAmount'] += $amount;
				}
			}
		}

		return array_values($rows);
	}

	/**
	 * 团队本周业绩汇总：由各成员自己填的数字相加。
	 *
	 * @param array<int, \OCA\MsflReport\Db\Report> $reports
	 * @return array{invest: int, lease: int, approve: int, visit: int, nextLease: int, nextLeaseAmount: int, reporters: int}
	 */
	private function weekStatsOf(array $reports): array {
		$out = [
			'invest' => 0, 'lease' => 0, 'approve' => 0, 'visit' => 0,
			'nextLease' => 0, 'nextLeaseAmount' => 0, 'reporters' => 0,
		];
		foreach ($reports as $r) {
			$out['invest'] += $r->getInvestAmount();
			$out['lease'] += $r->getLeaseCount();
			$out['approve'] += $r->getApproveCount();
			$out['visit'] += $r->getVisitCount();
			$out['nextLease'] += $r->getNextLeaseCount();
			$out['nextLeaseAmount'] += $r->getNextLeaseAmount();
			$out['reporters']++;
		}
		return $out;
	}

	/**
	 * 项目组合口径：储备（未立项）、推进中（立项到签约）、在管（已起租）。
	 *
	 * @param array<int, array> $projects
	 */
	private function portfolio(array $projects): array {
		$out = [
			'reserveAmount' => 0, 'reserveCount' => 0,
			'pipelineAmount' => 0, 'pipelineCount' => 0,
			'activeAmount' => 0, 'activeCount' => 0,
			'byStage' => [],
		];
		foreach ($projects as $p) {
			$stage = (string)($p['stage'] ?? 'reserve');
			$amount = (int)($p['amount'] ?? 0);
			$closed = ($p['status'] ?? '') === 'done';
			if (!isset($out['byStage'][$stage])) {
				$out['byStage'][$stage] = ['count' => 0, 'amount' => 0];
			}
			$out['byStage'][$stage]['count']++;
			$out['byStage'][$stage]['amount'] += $amount;
			if ($closed) {
				continue;
			}
			if ($stage === 'reserve') {
				$out['reserveAmount'] += $amount;
				$out['reserveCount']++;
			} elseif ($stage === 'post') {
				$out['activeAmount'] += $amount;
				$out['activeCount']++;
			} else {
				$out['pipelineAmount'] += $amount;
				$out['pipelineCount']++;
			}
		}
		return $out;
	}

	private function weekPayloadEnd(string $week): array {
		return ['key' => $week, 'label' => Week::label($week)];
	}

	#[NoAdminRequired]
	public function saveReport(
		string $weekKey = '',
		string $doneText = '',
		string $planText = '',
		string $riskText = '',
		string $needText = '',
		string $mood = '正常',
		int $investAmount = 0,
		int $leaseCount = 0,
		int $approveCount = 0,
		int $visitCount = 0,
		string $visitText = '',
		string $leaseText = '',
		int $nextLeaseCount = 0,
		int $nextLeaseAmount = 0,
		string $nextLeaseText = '',
		bool $submit = false,
	): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		// 系统管理员不参与汇报
		if ($this->me()['id'] === Role::SYSADMIN) {
			return $this->denied();
		}
		$weekKey = $weekKey !== '' ? $weekKey : Week::current();
		if (!Week::isValid($weekKey)) {
			return new JSONResponse(['error' => 'bad-week'], Http::STATUS_BAD_REQUEST);
		}
		if ($weekKey > Week::current()) {
			return new JSONResponse(['error' => 'future-week'], Http::STATUS_BAD_REQUEST);
		}
		$allowedMoods = ['顺利', '正常', '有风险', '受阻'];
		if (!in_array($mood, $allowedMoods, true)) {
			$mood = '正常';
		}

		$uid = $this->uid();
		$now = time();
		$report = $this->reportMapper->findByUserAndWeek($uid, $weekKey);
		if ($report === null) {
			$report = new Report();
			$report->setUserId($uid);
			$report->setWeekKey($weekKey);
			$report->setCreatedAt($now);
		} else {
			// 封存后本人不能改；管理员可以（用于代改与修正）
			if (ReportLock::isLocked($report, $this->me(), $now)) {
				return new JSONResponse(['error' => 'locked', 'message' => '本周汇报已锁定，如需修改请联系总经理退回。'], Http::STATUS_FORBIDDEN);
			}
		}
		$report->setDoneText($doneText);
		$report->setPlanText($planText);
		$report->setRiskText($riskText);
		$report->setNeedText($needText);
		$report->setMood($mood);
		$report->setInvestAmount(max(0, min(10000000, $investAmount)));
		$report->setLeaseCount(max(0, min(999, $leaseCount)));
		$report->setApproveCount(max(0, min(999, $approveCount)));
		$report->setVisitCount(max(0, min(999, $visitCount)));
		$report->setVisitText($visitText);
		$report->setLeaseText($leaseText);
		$report->setNextLeaseCount(max(0, min(999, $nextLeaseCount)));
		$report->setNextLeaseAmount(max(0, min(10000000, $nextLeaseAmount)));
		$report->setNextLeaseText($nextLeaseText);
		$report->setUpdatedAt($now);

		if ($submit) {
			$report->setSubmittedAt($now);
			// 提交后回到「开放」态：下次过了截止时间仍会自动封存
			if ((int)$report->getLockState() === ReportLock::RETURNED) {
				$report->setLockState(ReportLock::OPEN);
			}
		}

		$saved = $report->getId() === null
			? $this->reportMapper->insert($report)
			: $this->reportMapper->update($report);

		if ($submit) {
			$this->audit(Audit::ENTITY_REPORT, (int)$saved->getId(), Audit::ACTION_SUBMIT, Week::label($weekKey));
		}

		return new JSONResponse([
			'ok' => true,
			'report' => $saved->toApi(),
			'lock' => ReportLock::describe($saved, $this->me(), $now),
		]);
	}

	/**
	 * 退回某人的周报让他改（管理员）。
	 */
	#[NoAdminRequired]
	public function returnReport(string $uid = '', string $weekKey = ''): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$me = $this->me();
		if (!ReportLock::canManage($me)) {
			return $this->denied();
		}
		$weekKey = $weekKey !== '' && Week::isValid($weekKey) ? $weekKey : Week::current();
		$report = $this->reportMapper->findByUserAndWeek($uid, $weekKey);
		if ($report === null) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		$report->setLockState(ReportLock::RETURNED);
		$report->setUpdatedAt(time());
		$saved = $this->reportMapper->update($report);
		$this->audit(Audit::ENTITY_REPORT, (int)$saved->getId(), Audit::ACTION_UNLOCK, '退回 ' . $this->nameOf($uid) . ' 的 ' . Week::label($weekKey));
		return new JSONResponse(['ok' => true, 'report' => $saved->toApi(), 'lock' => ReportLock::describe($saved, $me)]);
	}

	/**
	 * 封存某人的周报（管理员）。
	 */
	#[NoAdminRequired]
	public function lockReport(string $uid = '', string $weekKey = ''): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$me = $this->me();
		if (!ReportLock::canManage($me)) {
			return $this->denied();
		}
		$weekKey = $weekKey !== '' && Week::isValid($weekKey) ? $weekKey : Week::current();
		$report = $this->reportMapper->findByUserAndWeek($uid, $weekKey);
		if ($report === null) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		$report->setLockState(ReportLock::LOCKED);
		$report->setUpdatedAt(time());
		$saved = $this->reportMapper->update($report);
		$this->audit(Audit::ENTITY_REPORT, (int)$saved->getId(), Audit::ACTION_LOCK, '封存 ' . $this->nameOf($uid) . ' 的 ' . Week::label($weekKey));
		return new JSONResponse(['ok' => true, 'report' => $saved->toApi(), 'lock' => ReportLock::describe($saved, $me)]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function myReports(int $limit = 12): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$limit = max(1, min(60, $limit));
		$out = [];
		foreach ($this->reportMapper->findByUser($this->uid(), $limit) as $r) {
			$out[] = $r->toApi() + ['label' => Week::label($r->getWeekKey())];
		}
		return new JSONResponse(['reports' => $out, 'current' => Week::current()]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function teamWeek(string $weekKey = ''): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$me = $this->me();
		if (empty($me['can']['team'])) {
			return $this->denied();
		}
		$weekKey = $weekKey !== '' && Week::isValid($weekKey) ? $weekKey : Week::current();
		$byUser = [];
		foreach ($this->reportMapper->findByWeek($weekKey) as $r) {
			$byUser[$r->getUserId()] = $r->toApi();
		}
		$members = array_values(array_filter($this->staffMembers(), fn (array $m): bool => $this->canSeeMember($me, $m)));
		$rows = [];
		$done = 0;
		foreach ($members as $m) {
			$has = isset($byUser[$m['uid']]);
			if ($has) {
				$done++;
			}
			$rows[] = [
				'uid' => $m['uid'],
				'name' => $m['name'],
				'dept3' => $m['dept3'],
				'dept2' => $m['dept2'],
				'deptName' => $m['deptName'],
				'roleId' => $m['roleId'],
				'roleName' => $m['roleName'],
				'roleLevel' => $m['roleLevel'],
				'submitted' => $has,
				'report' => $byUser[$m['uid']] ?? null,
				'lock' => ReportLock::describe($byUser[$m['uid']] ?? null, $me),
			];
		}
		return new JSONResponse([
			'week' => $this->weekPayloadEnd($weekKey),
			'rows' => $rows,
			'total' => count($members),
			'submitted' => $done,
			'scope' => $me['scope'],
			'scopeLabel' => $me['scopeLabel'],
		]);
	}

	#[NoAdminRequired]
	public function saveProject(
		int $id = 0,
		string $name = '',
		string $description = '',
		string $status = 'active',
		string $startDate = '',
		string $dueDate = '',
		string $clientName = '',
		string $bizType = 'direct',
		string $assetDesc = '',
		int $amount = 0,
		int $termMonths = 0,
		float $rate = 0.0,
		string $stage = 'reserve',
		string $nextAction = '',
		string $nextDate = '',
		string $deptId = '',
	): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$me = $this->me();
		$name = trim($name);
		if ($name === '') {
			return new JSONResponse(['error' => 'name-required'], Http::STATUS_BAD_REQUEST);
		}
		$allowedStatus = ['planning', 'active', 'paused', 'done'];
		if (!in_array($status, $allowedStatus, true)) {
			$status = 'active';
		}
		$allowedBiz = ['direct', 'saleback', 'operating', 'sublease'];
		if (!in_array($bizType, $allowedBiz, true)) {
			$bizType = 'direct';
		}
		$allowedStage = ['reserve', 'initiate', 'dd', 'risk', 'approve', 'sign', 'fund', 'post'];
		if (!in_array($stage, $allowedStage, true)) {
			$stage = 'reserve';
		}
		$deptId = trim($deptId);
		if ($deptId !== '' && !Org::isValidLeaf($deptId)) {
			$deptId = '';
		}
		// 区域总监 / 业务主管只能在管辖部门内建项目
		if (in_array($me['scope'], ['dept2', 'dept3'], true) && !Role::inScope($me, $deptId)) {
			return new JSONResponse(['error' => 'dept-required'], Http::STATUS_BAD_REQUEST);
		}
		// 客户经理的部门不能填到别处
		if ($me['scope'] === 'self' && $deptId !== '' && !Role::inScope($me, $deptId)) {
			$deptId = (string)$me['dept3'];
		}
		$now = time();

		if ($id > 0) {
			$project = $this->projectMapper->findById($id);
			if ($project === null) {
				return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
			}
			if (!Role::canEditProject($me, $project->toApi())) {
				return $this->denied();
			}
		} else {
			if (empty($me['can']['create'])) {
				return $this->denied();
			}
			$project = new Project();
			$project->setOwnerId($this->uid());
			$project->setCreatedAt($now);
			if ($deptId === '') {
				// 新建时没选部门，默认归到建项目的人所在的三级部门
				$deptId = (string)$me['dept3'];
			}
		}

		$project->setName($name);
		$project->setDescription($description);
		$project->setStatus($status);
		$project->setStartDate($startDate !== '' ? $startDate : null);
		$project->setDueDate($dueDate !== '' ? $dueDate : null);
		$project->setClientName($clientName !== '' ? trim($clientName) : null);
		$project->setBizType($bizType);
		$project->setAssetDesc($assetDesc !== '' ? trim($assetDesc) : null);
		$project->setAmount(max(0, min(100000000, $amount)));
		$project->setTermMonths(max(0, min(600, $termMonths)));
		$project->setRate(number_format(max(0.0, min(100.0, $rate)), 2, '.', ''));
		$project->setStage($stage);
		$project->setNextAction($nextAction !== '' ? trim($nextAction) : null);
		$project->setNextDate($nextDate !== '' ? $nextDate : null);
		$project->setDeptId($deptId);
		$project->setUpdatedAt($now);

		$isNew = $project->getId() === null;
		$saved = $isNew
			? $this->projectMapper->insert($project)
			: $this->projectMapper->update($project);
		$this->audit(
			Audit::ENTITY_PROJECT,
			(int)$saved->getId(),
			$isNew ? Audit::ACTION_CREATE : Audit::ACTION_UPDATE,
			(string)$saved->getName()
		);

		return new JSONResponse(['ok' => true, 'project' => $saved->toApi()]);
	}

	#[NoAdminRequired]
	public function deleteProject(int $id): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$project = $this->projectMapper->findById($id);
		if ($project === null) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		if (!Role::canDeleteProject($this->me(), $project->toApi())) {
			return $this->denied();
		}
		// 软删除：记录是谁删的，任务保留，随时能恢复
		$project->setDeletedAt(time());
		$project->setDeletedBy($this->uid());
		$project->setUpdatedAt(time());
		$this->projectMapper->update($project);
		$this->audit(Audit::ENTITY_PROJECT, $id, Audit::ACTION_DELETE, (string)$project->getName());
		return new JSONResponse(['ok' => true, 'restorable' => true]);
	}

	/**
	 * 回收站：已删除的项目。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function deletedProjects(): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$me = $this->me();
		if (empty($me['can']['manage'])) {
			return $this->denied();
		}
		$out = [];
		foreach ($this->projectMapper->findDeleted(100) as $p) {
			$out[] = $p->toApi() + [
				'ownerName' => $this->nameOf($p->getOwnerId()),
				'deletedByName' => $this->nameOf((string)$p->getDeletedBy()),
			];
		}
		return new JSONResponse(['projects' => $out]);
	}

	/**
	 * 恢复被删的项目。
	 */
	#[NoAdminRequired]
	public function restoreProject(int $id): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$me = $this->me();
		if (empty($me['can']['manage'])) {
			return $this->denied();
		}
		$project = $this->projectMapper->findById($id, true);
		if ($project === null) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		if ((int)$project->getDeletedAt() === 0) {
			return new JSONResponse(['error' => 'not-deleted'], Http::STATUS_BAD_REQUEST);
		}
		$project->setDeletedAt(0);
		$project->setDeletedBy('');
		$project->setUpdatedAt(time());
		$saved = $this->projectMapper->update($project);
		$this->audit(Audit::ENTITY_PROJECT, $id, Audit::ACTION_RESTORE, (string)$project->getName());
		return new JSONResponse(['ok' => true, 'project' => $saved->toApi()]);
	}

	/**
	 * 批量导入项目：逐行独立成败，返回每行的结果。
	 *
	 * body: { rows: [{ name, clientName, bizType, assetDesc, amount, termMonths,
	 *                  rate, stage, deptId, ownerId, startDate, dueDate,
	 *                  nextAction, nextDate }] }
	 */
	#[NoAdminRequired]
	public function importProjects(): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$me = $this->me();
		if (empty($me['can']['create'])) {
			return $this->denied();
		}
		$payload = $this->importPayload();
		$rows = $payload['rows'] ?? null;
		if (!is_array($rows) || $rows === []) {
			return new JSONResponse(['error' => 'invalid-payload', 'message' => '没有可导入的数据行。'], Http::STATUS_BAD_REQUEST);
		}
		if (count($rows) > 500) {
			return new JSONResponse(['error' => 'too-many', 'message' => '一次最多导入 500 行。'], Http::STATUS_BAD_REQUEST);
		}

		$allowedBiz = ['direct', 'saleback', 'operating', 'sublease'];
		$allowedStage = ['reserve', 'initiate', 'dd', 'risk', 'approve', 'sign', 'fund', 'post'];
		$allowedStatus = ['planning', 'active', 'paused', 'done'];
		$now = time();
		$results = [];
		$okCount = 0;

		foreach (array_values($rows) as $i => $row) {
			$idx = $i + 1;
			if (!is_array($row)) {
				$results[] = ['index' => $idx, 'ok' => false, 'error' => '这一行不是有效数据', 'name' => ''];
				continue;
			}
			$name = trim((string)($row['name'] ?? ''));
			if ($name === '') {
				$results[] = ['index' => $idx, 'ok' => false, 'error' => '缺项目名称', 'name' => ''];
				continue;
			}

			// 部门
			$deptId = trim((string)($row['deptId'] ?? ''));
			if ($deptId !== '' && !Org::isValidLeaf($deptId)) {
				$results[] = ['index' => $idx, 'ok' => false, 'error' => '部门不存在：' . $deptId, 'name' => $name];
				continue;
			}
			if (in_array($me['scope'], ['dept2', 'dept3'], true) && !Role::inScope($me, $deptId)) {
				$results[] = ['index' => $idx, 'ok' => false, 'error' => '只能在管辖部门内建项目', 'name' => $name];
				continue;
			}
			if ($me['scope'] === 'self') {
				$deptId = (string)$me['dept3'];
			}

			// 负责人
			$ownerId = trim((string)($row['ownerId'] ?? ''));
			if ($ownerId === '') {
				$ownerId = $this->uid();
			}
			if ($this->userManager->get($ownerId) === null) {
				$results[] = ['index' => $idx, 'ok' => false, 'error' => '负责人账号不存在：' . $ownerId, 'name' => $name];
				continue;
			}

			$bizType = (string)($row['bizType'] ?? 'direct');
			if (!in_array($bizType, $allowedBiz, true)) {
				$bizType = 'direct';
			}
			$stage = (string)($row['stage'] ?? 'reserve');
			if (!in_array($stage, $allowedStage, true)) {
				$stage = 'reserve';
			}
			$status = (string)($row['status'] ?? 'active');
			if (!in_array($status, $allowedStatus, true)) {
				$status = 'active';
			}

			$project = new Project();
			$project->setName($name);
			$project->setOwnerId($ownerId);
			$project->setDescription(trim((string)($row['description'] ?? '')));
			$project->setClientName(trim((string)($row['clientName'] ?? '')));
			$project->setBizType($bizType);
			$project->setAssetDesc(trim((string)($row['assetDesc'] ?? '')));
			$project->setAmount(max(0, min(100000000, (int)($row['amount'] ?? 0))));
			$project->setTermMonths(max(0, min(600, (int)($row['termMonths'] ?? 0))));
			$project->setRate(number_format(max(0.0, min(100.0, (float)($row['rate'] ?? 0))), 2, '.', ''));
			$project->setStage($stage);
			$project->setStatus($status);
			$project->setDeptId($deptId);
			$project->setNextAction(trim((string)($row['nextAction'] ?? '')));
			$project->setStartDate($this->dateOrNull((string)($row['startDate'] ?? '')));
			$project->setDueDate($this->dateOrNull((string)($row['dueDate'] ?? '')));
			$project->setNextDate($this->dateOrNull((string)($row['nextDate'] ?? '')));
			$project->setCreatedAt($now);
			$project->setUpdatedAt($now);

			try {
				$saved = $this->projectMapper->insert($project);
				$this->audit(Audit::ENTITY_PROJECT, (int)$saved->getId(), Audit::ACTION_CREATE, (string)$saved->getName());
				$okCount++;
				$results[] = ['index' => $idx, 'ok' => true, 'error' => '', 'name' => (string)$saved->getName(), 'id' => (int)$saved->getId()];
			} catch (\Throwable $e) {
				$results[] = ['index' => $idx, 'ok' => false, 'error' => '写入失败：' . $e->getMessage(), 'name' => $name];
			}
		}

		return new JSONResponse([
			'ok' => $okCount === count($rows),
			'done' => $okCount,
			'failed' => count($rows) - $okCount,
			'results' => $results,
		]);
	}

	/**
	 * 某个项目被哪些周报提到过。
	 *
	 * 周报明细的第 4 列存项目 id，这里反查最近若干周。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function projectMentions(int $id): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$project = $this->projectMapper->findById($id, true);
		if ($project === null) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		$me = $this->me();
		if (!Role::canViewProject($me, $project->toApi()) && empty($me['can']['manage'])) {
			return $this->denied();
		}
		$members = array_values(array_filter(
			$this->staffMembers(),
			fn (array $m): bool => $this->canSeeMember($me, $m)
		));
		$uids = array_map(static fn (array $m): string => $m['uid'], $members);
		if ($uids === []) {
			$uids = [$this->uid()];
		}
		$needle = "\t" . $id;
		$out = [];
		foreach ($this->reportMapper->findRecentByUsers($uids, 12) as $r) {
			foreach (['visitText' => '本周拜访', 'leaseText' => '本周起租', 'nextLeaseText' => '下周起租'] as $field => $label) {
				$text = (string)$r->getVisitText();
				if ($field === 'leaseText') {
					$text = (string)$r->getLeaseText();
				} elseif ($field === 'nextLeaseText') {
					$text = (string)$r->getNextLeaseText();
				}
				if ($text === '') {
					continue;
				}
				foreach (preg_split('/\r?\n/', $text) as $line) {
					if ($line === '' || substr($line, -strlen($needle)) !== $needle) {
						continue;
					}
					$cells = explode("\t", $line);
					array_pop($cells);
					$out[] = [
						'weekKey' => (string)$r->getWeekKey(),
						'weekLabel' => Week::label((string)$r->getWeekKey()),
						'userId' => (string)$r->getUserId(),
						'userName' => $this->nameOf((string)$r->getUserId()),
						'field' => $field,
						'fieldLabel' => $label,
						'text' => implode(' · ', $cells),
					];
				}
			}
		}
		usort($out, static fn (array $a, array $b): int => strcmp($b['weekKey'], $a['weekKey']));
		return new JSONResponse(['mentions' => $out]);
	}

	/**
	 * 日期字符串 → Y-m-d，非法值返回 null。
	 */
	private function dateOrNull(string $s): ?string {
		$s = trim($s);
		if ($s === '') {
			return null;
		}
		$ts = strtotime($s);
		if ($ts === false) {
			return null;
		}
		return date('Y-m-d', $ts);
	}

	/**
	 * 导入接口的入参：兼容 JSON body 与表单提交。
	 */
	private function importPayload(): array {
		$params = $this->request->getParams();
		if (is_array($params) && isset($params['rows']) && is_array($params['rows'])) {
			return $params;
		}
		$raw = file_get_contents('php://input');
		$decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
		if (is_array($decoded) && isset($decoded['rows']) && is_array($decoded['rows'])) {
			return $decoded;
		}
		return is_array($params) ? $params : [];
	}

	/**
	 * 某项目的操作留痕。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function projectAudit(int $id): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$project = $this->projectMapper->findById($id, true);
		if ($project === null) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		$me = $this->me();
		if (!Role::canViewProject($me, $project->toApi()) && empty($me['can']['manage'])) {
			return $this->denied();
		}
		$out = [];
		foreach ($this->auditMapper->findByEntity(Audit::ENTITY_PROJECT, $id, 50) as $a) {
			$out[] = $a->toApi();
		}
		return new JSONResponse(['audit' => $out]);
	}

	#[NoAdminRequired]
	public function moveStage(int $id, string $stage = 'reserve'): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$allowed = ['reserve', 'initiate', 'dd', 'risk', 'approve', 'sign', 'fund', 'post'];
		if (!in_array($stage, $allowed, true)) {
			return new JSONResponse(['error' => 'bad-stage'], Http::STATUS_BAD_REQUEST);
		}
		$project = $this->projectMapper->findById($id);
		if ($project === null) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		if (!Role::canEditProject($this->me(), $project->toApi())) {
			return $this->denied();
		}
		$from = (string)$project->getStage();
		$project->setStage($stage);
		$project->setUpdatedAt(time());
		$saved = $this->projectMapper->update($project);
		$this->audit(Audit::ENTITY_PROJECT, $id, Audit::ACTION_STAGE, $from . ' → ' . $stage);
		return new JSONResponse(['ok' => true, 'project' => $saved->toApi()]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function projectDetail(int $id): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$me = $this->me();
		$project = $this->projectMapper->findById($id);
		if ($project === null) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		$base = $project->toApi();
		if (!Role::canViewProject($me, $base)) {
			return $this->denied();
		}
		$tasks = [];
		$stats = ['total' => 0, 'done' => 0];
		foreach ($this->taskMapper->findByProject($id) as $t) {
			/** @var Task $t */
			$tasks[] = $t->toApi() + ['assigneeName' => $t->getAssigneeId() ? $this->nameOf($t->getAssigneeId()) : ''];
			$stats['total']++;
			if ($t->getStatus() === 'done') {
				$stats['done']++;
			}
		}
		return new JSONResponse([
			'project' => $base + [
				'ownerName' => $this->nameOf($project->getOwnerId()),
				'progress' => $this->progress($stats['total'], $stats['done']),
				'taskTotal' => $stats['total'],
				'taskDone' => $stats['done'],
			],
			'tasks' => $tasks,
			'members' => $this->assignableMembers(),
			'canEdit' => Role::canEditProject($me, $base),
			'canDelete' => Role::canDeleteProject($me, $base),
			'canManage' => ReportLock::canManage($me),
			'audit' => $this->auditRows(Audit::ENTITY_PROJECT, $id),
			'me' => $me,
		]);
	}

	/**
	 * 可指派任务的人：按管理幅度收敛，客户经理至少能看到本部门同事。
	 *
	 * @return array<int, array>
	 */
	/**
	 * 留痕转成给前端的数组。
	 *
	 * @return array<int, array>
	 */
	private function auditRows(string $entity, int $entityId): array {
		$out = [];
		foreach ($this->auditMapper->findByEntity($entity, $entityId, 50) as $a) {
			$out[] = $a->toApi();
		}
		return $out;
	}

	private function assignableMembers(): array {
		$me = $this->me();
		$all = $this->staffMembers();
		$scope = $me['scope'];
		if ($scope === 'root') {
			return $all;
		}
		if ($scope === 'dept2') {
			return array_values(array_filter($all, static fn (array $m): bool => $m['dept2'] !== '' && $m['dept2'] === $me['dept2']));
		}
		if ($me['dept3'] !== '') {
			return array_values(array_filter($all, static fn (array $m): bool => $m['dept3'] === $me['dept3']));
		}
		return array_values(array_filter($all, static fn (array $m): bool => $m['uid'] === $me['uid']));
	}

	#[NoAdminRequired]
	public function saveTask(
		int $id = 0,
		int $projectId = 0,
		string $title = '',
		string $description = '',
		string $assigneeId = '',
		string $status = 'todo',
		int $priority = 0,
		string $dueDate = '',
	): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$title = trim($title);
		if ($title === '') {
			return new JSONResponse(['error' => 'title-required'], Http::STATUS_BAD_REQUEST);
		}
		$allowedStatus = ['todo', 'doing', 'done'];
		if (!in_array($status, $allowedStatus, true)) {
			$status = 'todo';
		}
		$now = time();

		if ($id > 0) {
			$task = $this->taskMapper->findById($id);
			if ($task === null) {
				return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
			}
			$projectId = (int)$task->getProjectId();
		} else {
			if ($projectId <= 0) {
				return new JSONResponse(['error' => 'project-required'], Http::STATUS_BAD_REQUEST);
			}
			$task = new Task();
			$task->setProjectId($projectId);
			$task->setCreatedAt($now);
		}

		$project = $this->projectMapper->findById($projectId);
		if ($project === null) {
			return new JSONResponse(['error' => 'project-not-found'], Http::STATUS_NOT_FOUND);
		}
		$canEdit = Role::canEditProject($this->me(), $project->toApi());
		if (!$canEdit && $task->getAssigneeId() !== $this->uid()) {
			return $this->denied();
		}

		$task->setTitle($title);
		$task->setDescription($description);
		$task->setAssigneeId($assigneeId !== '' ? $assigneeId : null);
		$task->setStatus($status);
		$task->setPriority(max(0, min(2, $priority)));
		$task->setDueDate($dueDate !== '' ? $dueDate : null);
		$task->setUpdatedAt($now);

		$saved = $task->getId() === null
			? $this->taskMapper->insert($task)
			: $this->taskMapper->update($task);

		return new JSONResponse(['ok' => true, 'task' => $saved->toApi()]);
	}

	#[NoAdminRequired]
	public function moveTask(int $id, string $status = 'todo'): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$allowedStatus = ['todo', 'doing', 'done'];
		if (!in_array($status, $allowedStatus, true)) {
			return new JSONResponse(['error' => 'bad-status'], Http::STATUS_BAD_REQUEST);
		}
		$task = $this->taskMapper->findById($id);
		if ($task === null) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		$project = $this->projectMapper->findById((int)$task->getProjectId());
		$canEdit = $project !== null && Role::canEditProject($this->me(), $project->toApi());
		if (!$canEdit && $task->getAssigneeId() !== $this->uid()) {
			return $this->denied();
		}
		$task->setStatus($status);
		$task->setUpdatedAt(time());
		return new JSONResponse(['ok' => true, 'task' => $this->taskMapper->update($task)->toApi()]);
	}

	#[NoAdminRequired]
	public function deleteTask(int $id): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$task = $this->taskMapper->findById($id);
		if ($task === null) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		$project = $this->projectMapper->findById((int)$task->getProjectId());
		if ($project === null || !Role::canEditProject($this->me(), $project->toApi())) {
			return $this->denied();
		}
		$this->taskMapper->delete($task);
		return new JSONResponse(['ok' => true]);
	}

	/**
	 * 组织架构：一级本部、各省（含三级部门）、未配置人员。
	 * 信审组不是业务岗位，不在这里出现。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function orgChart(): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$members = $this->staffMembers();
		$hq = [];
		$depts = [];
		foreach (Org::tree() as $l2) {
			$children = [];
			foreach ($l2['children'] as $l3) {
				$children[$l3['id']] = ['id' => $l3['id'], 'name' => $l3['name'], 'supervisors' => [], 'members' => []];
			}
			$depts[$l2['id']] = [
				'id' => $l2['id'],
				'name' => $l2['name'],
				'directors' => [],
				'members' => [],
				'children' => $children,
			];
		}
		$unassigned = [];

		foreach ($members as $m) {
			$row = [
				'uid' => $m['uid'],
				'name' => $m['name'],
				'roleName' => $m['roleName'],
				'roleLabel' => $m['roleLabel'],
				'deptName' => $m['deptName'],
			];
			switch ($m['roleId']) {
				case 'gm':
				case 'gm_assist':
				case 'ops':
				case 'channel':
					$hq[] = $row;
					break;
				case 'director':
					if ($m['dept2'] !== '' && isset($depts[$m['dept2']])) {
						$depts[$m['dept2']]['directors'][] = $row;
					} else {
						$unassigned[] = $row;
					}
					break;
				case 'supervisor':
					if ($m['dept2'] !== '' && isset($depts[$m['dept2']]['children'][$m['dept3']])) {
						$depts[$m['dept2']]['children'][$m['dept3']]['supervisors'][] = $row;
					} else {
						$unassigned[] = $row;
					}
					break;
				case 'am':
					if ($m['dept2'] !== '' && isset($depts[$m['dept2']]['children'][$m['dept3']])) {
						$depts[$m['dept2']]['children'][$m['dept3']]['members'][] = $row;
					} elseif ($m['dept2'] !== '' && isset($depts[$m['dept2']])) {
						$depts[$m['dept2']]['members'][] = $row;
					} else {
						$unassigned[] = $row;
					}
					break;
				default:
					$unassigned[] = $row;
			}
		}

		$list = [];
		foreach ($depts as $dept) {
			$dept['children'] = array_values($dept['children']);
			$list[] = $dept;
		}

		return new JSONResponse([
			'root' => Org::root(),
			'hq' => $hq,
			'depts' => $list,
			'unassigned' => $unassigned,
			'total' => count($members),
			'roles' => $this->roleCounts($members),
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function members(): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		return new JSONResponse(['members' => $this->staffMembers()]);
	}
}
