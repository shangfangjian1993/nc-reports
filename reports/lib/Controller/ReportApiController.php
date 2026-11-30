<?php

declare(strict_types=1);

namespace OCA\MsflReport\Controller;

use OCA\MsflReport\Db\Report;
use OCA\MsflReport\Db\ReportMapper;
use OCA\MsflReport\Service\Policy;
use OCA\MsflReport\Service\ReportLock;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\Settings;
use OCA\MsflReport\Service\Week;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;

/**
 * 周报相关接口：概览、保存 / 提交、团队周报、退回与封存。
 *
 * 公共部分见 BaseApiController；权限判定见 Policy。
 */
class ReportApiController extends BaseApiController {

	public function __construct(
		string $appName,
		\OCP\AppFramework\IRequest $request,
		\OCP\IUserSession $userSession,
		\OCP\IGroupManager $groupManager,
		\OCP\IUserManager $userManager,
		\OCA\MsflReport\Db\ProjectMapper $projectMapper,
		\OCA\MsflReport\Db\TaskMapper $taskMapper,
		\OCA\MsflReport\Db\AuditMapper $auditMapper,
		private ReportMapper $reportMapper,

	) {
		parent::__construct(
			$appName,
			$request,
			$userSession,
			$groupManager,
			$userManager,
			$projectMapper,
			$taskMapper,
			$auditMapper
		);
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
			if (Policy::canViewProject($me, $payload)) {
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
		if (!Policy::canViewTeam($me)) {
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
			'isManager' => !!Policy::canViewTeam($me),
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
	protected function roleCounts(array $members): array {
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
	protected function myDept(): array {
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
	protected function deptBoard(array $projects, array $members, array $weekReports): array {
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
	protected function weekStatsOf(array $reports): array {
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
	protected function portfolio(array $projects): array {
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

	protected function weekPayloadEnd(string $week): array {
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
		if (!Policy::canViewTeam($me)) {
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

	/**
	 * 业务人员名单：成员池里的人，去掉信审组成员与系统管理员（他们不参与汇报统计）。
	 *
	 * @return array<int, array{uid: string, name: string, dept3: string, dept2: string, deptName: string, roleId: string, roleName: string, roleLevel: int, roleLabel: string, scope: string}>
	 */
	protected function staffMembers(): array {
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

	protected function projectPayload(Project $p, array $stats): array {
		$st = $stats[(int)$p->getId()] ?? ['total' => 0, 'done' => 0];
		return $p->toApi() + [
			'ownerName' => $this->nameOf($p->getOwnerId()),
			'taskTotal' => $st['total'],
			'taskDone' => $st['done'],
			'progress' => $this->progress($st['total'], $st['done']),
		];
	}
}
