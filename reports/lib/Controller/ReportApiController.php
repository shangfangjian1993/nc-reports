<?php

declare(strict_types=1);

namespace OCA\MsflReport\Controller;

use OCA\MsflReport\Db\Audit;
use OCA\MsflReport\Db\AuditMapper;
use OCA\MsflReport\Db\StageLogMapper;
use OCA\MsflReport\Db\Project;
use OCA\MsflReport\Db\ProjectMapper;
use OCA\MsflReport\Db\Report;
use OCA\MsflReport\Db\ReportMapper;
use OCA\MsflReport\Db\Task;
use OCA\MsflReport\Db\TaskMapper;
use OCA\MsflReport\Service\DataMasker;
use OCA\MsflReport\Service\Org;
use OCA\MsflReport\Service\Policy;
use OCA\MsflReport\Service\Portfolio;
use OCA\MsflReport\Service\ReportDuty;
use OCA\MsflReport\Service\ReportLock;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\RoleStore;
use OCA\MsflReport\Service\Settings;
use OCA\MsflReport\Service\Target;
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

/**
 * 周报相关接口：概览、保存 / 提交、团队周报、退回与封存。
 *
 * 公共部分见 BaseApiController；权限判定见 Policy。
 */
class ReportApiController extends BaseApiController {

	public function __construct(
		string $appName,
		IRequest $request,
		IUserSession $userSession,
		IGroupManager $groupManager,
		IUserManager $userManager,
		ProjectMapper $projectMapper,
		TaskMapper $taskMapper,
		AuditMapper $auditMapper,
		StageLogMapper $stageLogMapper,
		RoleStore $roleStore,
		private ReportMapper $reportMapper,
		private DataMasker $dataMasker,

	) {
		parent::__construct(
			$appName,
			$request,
			$userSession,
			$groupManager,
			$userManager,
			$projectMapper,
			$taskMapper,
			$auditMapper,
			$stageLogMapper,
			$roleStore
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
		$members = array_values(array_filter($allMembers, fn (array $m): bool => $this->canSeeMember($me, $m)));
		// 只算「我能看到的成员 + 本人」的周报（1.32.4：与团队周报页同一口径，全辖也不再把名单外的人算进来）
		$allWeekReports = $this->reportMapper->findByWeek($week);
		$weekReports = ReportDuty::reportsOf($members, $allWeekReports, $uid);
		// 已交只认正式提交 / 封存 / 退回，草稿不算（ReportLock::isHandedIn，1.32.2）
		$submitted = ReportDuty::handedInUids($weekReports);
		// 应交 / 已交 / 未交只算需要写周报的人（客户经理、业务主管，见 Role::mustReport）
		$tally = ReportDuty::tally($members, $submitted);

		$stats = $this->taskMapper->statsGrouped();

		// 上周同期：用于概览上的环比（涨红跌绿）
		$prevWeek = Week::previous($week);
		$prevReports = ReportDuty::reportsOf($members, $this->reportMapper->findByWeek($prevWeek), $uid);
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
			'total' => $tally['total'],
			'submitted' => $tally['submitted'],
			'pending' => $tally['pending'],
		];
		if (!Policy::canViewTeam($me)) {
			// 没有管理幅度的人只看自己的提交状态，看不到名单
			$team['pending'] = [];
		}

		// 业绩合计只算正式提交过的周报：草稿（含被封存 / 过了截止的）不计入（1.32.2）
		// 且只算需要写周报的人（mustReport，1.32.5）：gm / director / channel / ops / sysadmin 的历史周报不计入任何合计
		// 1.33.0 修：全辖分子（$allWeekReports）按全部成员筛，不再按「我能看到的成员」筛（否则又回到 1.32.4 修掉的达成率分子被低估）；
		// 团队周报 teamWeek 用同一函数，保证「团队周报 = 概览」
		$mustReportWeekReports = ReportDuty::dueReportsOf($members, $weekReports);
		$mustReportAllWeekReports = ReportDuty::dueReportsOf($allMembers, $allWeekReports);
		$mustReportPrevReports = ReportDuty::dueReportsOf($members, $prevReports);

		// 业绩合计只算正式提交过的周报：草稿（含被封存 / 过了截止的）不计入（1.32.2）
		$depts = $this->deptBoard($projects, $members, ReportDuty::handedInReports($mustReportWeekReports));
		// 目标达成率的分子按整个部门算（全部成员，1.32.4）：以前按「我能看到的成员」算，
		// 客户经理只看得到自己，「我的部门」达成率的分子就只剩本人投放，被严重低估
		$orgDepts = $this->deptBoard([], $allMembers, ReportDuty::handedInReports($mustReportAllWeekReports));

		return new JSONResponse([
			'week' => $this->weekPayloadEnd($week),
			'myReport' => $report ? $this->maskReport($report->toApi()) : null,
			'myLock' => ReportLock::describe($report, $me),
			'mustReport' => Role::mustReport($me),
			'team' => $team,
			'weekStats' => ReportDuty::weekStats($mustReportWeekReports) + [
				'prev' => ReportDuty::weekStats($mustReportPrevReports),
				'prevWeek' => $prevWeek,
			],
			'portfolio' => $this->portfolio($projects),
			'depts' => $depts,
			// 「按部门看」差额：省、部两级不相加，总差额 = 应交 - 已交（1.32.2）
			'submitGaps' => ReportDuty::deptGaps($depts),
			'target' => Target::rateFor($me, $orgDepts),
			'myTasks' => $myTasks,
			'doneThisWeek' => $doneThisWeek,
			'projects' => $projects,
			'isManager' => !!Policy::canViewTeam($me),
			'myDept' => $this->myDept(),
			'me' => $me,
			'roleCounts' => Role::countByRole($members),
		]);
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
			'due' => 0,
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

		foreach ($members as $m) {
			$key = $m['dept2'] !== '' ? $m['dept2'] : '';
			if (!isset($rows[$key])) {
				continue;
			}
			$due = ReportDuty::isDue($m);
			$rows[$key]['members']++;
			$rows[$key]['due'] += $due ? 1 : 0;
			$leaf = (string)($m['dept3'] ?? '');
			if ($leaf !== '' && isset($rows[$leaf])) {
				$rows[$leaf]['members']++;
				$rows[$leaf]['due'] += $due ? 1 : 0;
			}
		}
		// 已交人数与本周业绩：ReportDuty::deptInvest（只认正式提交；目标达成率用同一函数的结果）
		foreach (ReportDuty::deptInvest($members, $weekReports) as $id => $agg) {
			if (!isset($rows[$id])) {
				continue;
			}
			$rows[$id]['submitted'] += $agg['submitted'];
			$rows[$id]['weekInvest'] += $agg['weekInvest'];
			$rows[$id]['weekLease'] += $agg['weekLease'];
		}

		foreach ($projects as $p) {
			$leafId = (string)($p['deptId'] ?? '');
			$key = Org::level2Of($leafId);
			if ($key === '') {
				$key = '';
			}
			if (Portfolio::isClosed($p)) {
				continue;
			}
			$bucket = Portfolio::bucket((string)($p['stage'] ?? 'reserve'));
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
				$rows[$k][$bucket . 'Count']++;
				$rows[$k][$bucket . 'Amount'] += $amount;
			}
		}

		return array_values($rows);
	}

	/**
	 * 项目组合口径：储备（未立项）、推进中（立项到签约）、在管（已起租：起租 + 租后），见 Portfolio。
	 *
	 * @param array<int, array> $projects
	 */
	protected function portfolio(array $projects): array {
		return Portfolio::summarize($projects);
	}

	protected function weekPayloadEnd(string $week): array {
		return ['key' => $week, 'label' => Week::label($week)];
	}

	#[NoAdminRequired]
	public function saveReport(): JSONResponse {
		// 限流：30 次/分钟/用户 + 200 次/分钟/客户端IP
		$this->rateLimit('rl:report:save:' . $this->uid(), 30, 60);
		$this->rateLimit('rl:global:' . $this->getClientIp(), 200, 60);

		// 统一入参校验
		$data = $this->validate([
			'weekKey'        => 'required|regex:/^\d{4}-W\d{2}$/',
			'mood'           => 'in:顺利,正常,有风险,受阻',
			'investAmount'   => 'integer:min:0:max:10000000',
			'leaseCount'     => 'integer:min:0:max:999',
			'approveCount'   => 'integer:min:0:max:999',
			'visitCount'     => 'integer:min:0:max:999',
			'nextLeaseCount' => 'integer:min:0:max:999',
			'nextLeaseAmount'=> 'integer:min:0:max:10000000',
			'visitText'      => 'string:max:65535',
			'leaseText'      => 'string:max:65535',
			'doneText'       => 'string:max:65535',
			'planText'       => 'string:max:65535',
			'riskText'       => 'string:max:65535',
			'needText'       => 'string:max:65535',
			'nextLeaseText'  => 'string:max:65535',
			'submit'         => 'in:0,1',
			'expectedAt'     => 'integer:min:0',
		], $_POST);

		if (!$this->isStaff()) {
			return $this->denied();
		}
		// 只有客户经理、业务主管需要写周报
		if (!Role::mustReport($this->me())) {
			return new JSONResponse([
				'error' => 'no-report-duty',
				'message' => '你的岗位不需要填写周报（只有客户经理、业务主管需要）。',
			], Http::STATUS_FORBIDDEN);
		}

		$weekKey = $data['weekKey'];
		if ($weekKey > Week::current()) {
			return new JSONResponse(['error' => 'future-week'], Http::STATUS_BAD_REQUEST);
		}

		$uid = $this->uid();
		$now = time();
		$report = $this->reportMapper->findByUserAndWeek($uid, $weekKey);

		// 乐观锁：expectedAt 必须匹配当前 updatedAt
		if ($report !== null) {
			$expectedAt = (int)($data['expectedAt'] ?? 0);
			if ($expectedAt > 0 && $report->getUpdatedAt() !== $expectedAt) {
				return new JSONResponse([
					'error' => 'conflict',
					'message' => '汇报已被他人修改，请刷新后重试',
					'currentUpdatedAt' => $report->getUpdatedAt(),
				], 409);
			}
			// 封存后本人不能改；管理员可以
			if (ReportLock::isLocked($report, $this->me(), $now)) {
				return new JSONResponse(['error' => 'locked', 'message' => '本周汇报已锁定，如需修改请联系总经理退回。'], Http::STATUS_FORBIDDEN);
			}
		} else {
			$report = new Report();
			$report->setUserId($uid);
			$report->setWeekKey($weekKey);
			$report->setCreatedAt($now);
		}

		$report->setDoneText($data['doneText']);
		$report->setPlanText($data['planText']);
		$report->setRiskText($data['riskText']);
		$report->setNeedText($data['needText']);
		$report->setMood($data['mood']);
		$report->setInvestAmount(max(0, min(10000000, $data['investAmount'])));
		$report->setLeaseCount(max(0, min(999, $data['leaseCount'])));
		$report->setApproveCount(max(0, min(999, $data['approveCount'])));
		$report->setVisitCount(max(0, min(999, $data['visitCount'])));
		$report->setVisitText($data['visitText']);
		$report->setLeaseText($data['leaseText']);
		$report->setNextLeaseCount(max(0, min(999, $data['nextLeaseCount'])));
		$report->setNextLeaseAmount(max(0, min(10000000, $data['nextLeaseAmount'])));
		$report->setNextLeaseText($data['nextLeaseText']);

		// 乐观锁更新：updatedAt 单调递增
		$newUpdatedAt = max($now, ($report->getUpdatedAt() ?? 0) + 1);
		$report->setUpdatedAt($newUpdatedAt);

		$isSubmit = (bool)$data['submit'];
		if ($isSubmit) {
			$report->setSubmittedAt($now);
			if ((int)$report->getLockState() === ReportLock::RETURNED) {
				$report->setLockState(ReportLock::OPEN);
			}
		}

		$saved = $report->getId() === null
			? $this->reportMapper->insert($report)
			: $this->reportMapper->update($report);

		if ($isSubmit) {
			$this->audit(Audit::ENTITY_REPORT, (int)$saved->getId(), Audit::ACTION_SUBMIT, Week::label($weekKey));
		} else {
			$this->audit(Audit::ENTITY_REPORT, (int)$saved->getId(), Audit::ACTION_SAVE, Week::label($weekKey));
		}

		return new JSONResponse([
			'ok' => true,
			'report' => $this->maskReport($saved->toApi()),
			'lock' => ReportLock::describe($saved, $this->me(), $now),
			'updatedAt' => $newUpdatedAt, // 返回新版本号供前端下次 expectedAt
		]);
	}

	/**
	 * 脱敏周报数据（手机号、身份证号等）。
	 */
	private function maskReport(array $report): array {
		return $this->dataMasker->report($report);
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
		return new JSONResponse(['ok' => true, 'report' => $this->maskReport($saved->toApi()), 'lock' => ReportLock::describe($saved, $me)]);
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
		return new JSONResponse(['ok' => true, 'report' => $this->maskReport($saved->toApi()), 'lock' => ReportLock::describe($saved, $me)]);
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
			$out[] = $this->maskReport($r->toApi()) + ['label' => Week::label($r->getWeekKey())];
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
		// 1.32.3：团队周报页可以切换周次；格式不对 400，未来周不可选（400 future-week）
		if ($weekKey !== '' && !Week::isValid($weekKey)) {
			return new JSONResponse(['error' => 'bad-week', 'message' => '周次格式应为 2026-W48'], Http::STATUS_BAD_REQUEST);
		}
		$weekKey = $weekKey !== '' ? $weekKey : Week::current();
		if (Week::isFuture($weekKey)) {
			return new JSONResponse(['error' => 'future-week', 'message' => '不能查看未来的周'], Http::STATUS_BAD_REQUEST);
		}
		$byUser = [];
		$entities = [];
		foreach ($this->reportMapper->findByWeek($weekKey) as $r) {
			$byUser[$r->getUserId()] = $this->maskReport($r->toApi());
			$entities[$r->getUserId()] = $r;
		}
		$members = array_values(array_filter($this->staffMembers(), fn (array $m): bool => $this->canSeeMember($me, $m)));
		// 已交只认正式提交 / 封存 / 退回；没有记录（未提交）和只存了草稿都算未交（1.32.2）
		$tally = ReportDuty::tally($members, ReportDuty::handedInUids($entities));
		$rows = [];
		foreach ($members as $m) {
			$due = ReportDuty::isDue($m);
			$entity = $entities[$m['uid']] ?? null;
			$handedIn = ReportLock::isHandedIn($entity);
			// 作废的草稿（从没提交、已封存或过了截止）按「未提交」处理：不给内容，不算有周报（1.32.2）
			$has = $entity !== null && !ReportLock::isDiscardedDraft($entity);
			// 不需要写周报的人：只有这周确实正式交过（历史数据）才列出来，且不计入应交/已交
			if (!$due && !$handedIn) {
				continue;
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
				'due' => $due,
				'submitted' => $handedIn,
				'hasReport' => $has,
				'report' => $has ? ($byUser[$m['uid']] ?? null) : null,
				'lock' => ReportLock::describe($entity, $me, 0, $weekKey),
			];
		}
		$current = Week::current();
		$weeks = Week::recent(26, $current);
		if (!in_array($weekKey, array_column($weeks, 'key'), true)) {
			$weeks[] = ['key' => $weekKey, 'label' => Week::label($weekKey)];
		}
		return new JSONResponse([
			'week' => $this->weekPayloadEnd($weekKey),
			// 切周：上一周 / 下一周（未来周不给）/ 本周 / 最近 26 周可选
			'nav' => [
				'current' => $current,
				'prev' => Week::previous($weekKey),
				'next' => $weekKey < $current ? Week::next($weekKey) : '',
				'isCurrent' => $weekKey === $current,
				'weeks' => $weeks,
			],
			'rows' => $rows,
			// 该周业绩：与概览同一函数、同一成员口径（1.32.4 起前端不再自己累加）
			'weekStats' => ReportDuty::weekStats(ReportDuty::dueReportsOf($members, $entities)),
			'total' => $tally['total'],
			'submitted' => $tally['submitted'],
			// 范围：各岗位的并集（兼岗时不只看主岗），与 Policy::canSeeMember 一致
			'scope' => $me['scopeAll'] ?? $me['scope'],
			'scopeLabel' => (count($me['roles'] ?? []) > 1 ? ($me['areaLabel'] ?? $me['scopeLabel']) : $me['scopeLabel']),
			'areaLabel' => $me['areaLabel'] ?? '',
		]);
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

	/**
	 * 删除自己的周报（软删除，进回收站）。
	 */
	#[NoAdminRequired]
	public function deleteReport(string $weekKey = ''): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$weekKey = $weekKey !== '' && Week::isValid($weekKey) ? $weekKey : Week::current();
		$report = $this->reportMapper->findByUserAndWeek($this->uid(), $weekKey);
		if ($report === null) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		// 封存后不能删；管理员可走后台硬删
		if (ReportLock::isLocked($report, $this->me(), time())) {
			return new JSONResponse(['error' => 'locked', 'message' => '已封存的周报不可删除，请联系管理员'], Http::STATUS_FORBIDDEN);
		}
		$this->reportMapper->softDelete((int)$report->getId(), $this->uid());
		$this->audit(Audit::ENTITY_REPORT, (int)$report->getId(), Audit::ACTION_DELETE, Week::label($weekKey));
		return new JSONResponse(['ok' => true]);
	}

	/**
	 * 回收站列表（自己的）。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function deletedReports(int $limit = 60): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$limit = max(1, min(200, $limit));
		$out = [];
		foreach ($this->reportMapper->findDeleted($limit) as $r) {
			if ($r->getUserId() !== $this->uid()) {
				continue; // 只看自己的
			}
			$out[] = $this->maskReport($r->toApi()) + [
				'label' => Week::label($r->getWeekKey()),
				'deletedAt' => $r->getDeletedAt(),
			];
		}
		return new JSONResponse(['reports' => $out]);
	}

	/**
	 * 恢复回收站里的周报（自己的）。
	 */
	#[NoAdminRequired]
	public function restoreReport(int $id = 0): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		if ($id <= 0) {
			return new JSONResponse(['error' => 'bad-id'], Http::STATUS_BAD_REQUEST);
		}
		// 需要不带 deleted_at 过滤查到
		$qb = $this->reportMapper->getDatabaseConnection()->getQueryBuilder();
		$qb->select('*')
			->from('msflreport_reports')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		$row = $qb->executeQuery()->fetchAssociative();
		if (!$row || (int)$row['deleted_at'] === 0) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		if ((string)$row['user_id'] !== $this->uid()) {
			return $this->denied();
		}
		$this->reportMapper->restore($id, $this->uid());
		$this->audit(Audit::ENTITY_REPORT, $id, Audit::ACTION_RESTORE, '恢复 ' . Week::label($row['week_key']));
		return new JSONResponse(['ok' => true]);
	}

	/**
	 * 管理员：彻底删除某人的周报（慎用）。
	 */
	#[NoAdminRequired]
	public function hardDeleteReport(string $uid = '', string $weekKey = ''): JSONResponse {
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
			// 也可能在回收站里，查一下
			$qb = $this->reportMapper->getDatabaseConnection()->getQueryBuilder();
			$qb->select('id')
				->from('msflreport_reports')
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
				->andWhere($qb->expr()->eq('week_key', $qb->createNamedParameter($weekKey)))
				->andWhere($qb->expr()->gt('deleted_at', $qb->createNamedParameter(0)));
			$row = $qb->executeQuery()->fetchAssociative();
			if (!$row) {
				return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
			}
			$id = (int)$row['id'];
		} else {
			$id = (int)$report->getId();
		}
		$this->reportMapper->hardDelete($id);
		$this->audit(Audit::ENTITY_REPORT, $id, Audit::ACTION_DELETE, '管理员彻底删除 ' . $this->nameOf($uid) . ' 的 ' . Week::label($weekKey));
		return new JSONResponse(['ok' => true]);
	}
}
