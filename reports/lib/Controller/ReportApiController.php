<?php

declare(strict_types=1);

namespace OCA\MsflReport\Controller;

use OCA\MsflReport\Db\Audit;
use OCA\MsflReport\Db\AuditMapper;
use OCA\MsflReport\Db\StageLogMapper;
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
use OpenApi\Annotations as OA;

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

	/**
	 * 获取仪表盘数据
	 *
	 * @return array{
	 *   week: array{key: string, label: string},
	 *   myReport: array|null,
	 *   myLock: array,
	 *   mustReport: bool,
	 *   team: array{total: int, submitted: int, pending: string[]},
	 *   weekStats: array{invest: int, lease: int, approve: int, visit: int},
	 *   portfolio: array,
	 *   projects: array,
	 *   myTasks: array,
	 *   doneThisWeek: array,
	 *   nextActivities: array,
	 *   org: array,
	 *   myDept3: string,
	 *   myDept2: string,
	 *   myDeptLabel: string,
	 *   myRole: array,
	 *   canTeam: bool,
	 *   canConfigure: bool,
	 *   canEditRoles: bool,
	 *   isAdmin: bool,
	 *   creditDept: string,
	 *   urls: array
	 * }
	 */
	#[OA\Get(
		path: '/api/dashboard',
		parameters: [
			new OA\Parameter(name: 'weekKey', in: 'query', description: '看/补交哪一周（2026-W48），省略为本周；未来周忽略', required: false, schema: new OA\Schema(type: 'string')),
		],
		summary: '获取仪表盘数据',
		description: '返回当前用户的仪表盘数据，包括个人周报、团队统计、项目列表、任务列表等',
		tags: ['周报'],
		responses: [
			new OA\Response(
				response: 200,
				description: '成功返回仪表盘数据',
				content: new OA\JsonContent(
					properties: [
						new OA\Property(property: 'week', type: 'object', properties: [
							new OA\Property(property: 'key', type: 'string', example: '2026-W49'),
							new OA\Property(property: 'label', type: 'string', example: '第 49 周'),
						]),
						new OA\Property(property: 'myReport', type: 'object', nullable: true),
						new OA\Property(property: 'prevPlan', type: 'array', items: new OA\Items(type: 'string'),
							description: '上周周报的「计划事项」每行一条，供本周「其他推进」带入'),
						new OA\Property(property: 'stageChanges', type: 'array', items: new OA\Items(type: 'object'),
							description: '本周可见项目的阶段推进，供周报「其他推进」带入'),
						new OA\Property(property: 'hasAnyReport', type: 'boolean',
							description: '这个人历史上交过周报吗（首次填写时给引导）'),
						new OA\Property(property: 'myLock', type: 'object'),
						new OA\Property(property: 'mustReport', type: 'boolean'),
						new OA\Property(property: 'team', type: 'object'),
						new OA\Property(property: 'weekStats', type: 'object'),
						new OA\Property(property: 'projects', type: 'array', items: new OA\Items(type: 'object')),
						new OA\Property(property: 'myTasks', type: 'array', items: new OA\Items(type: 'object')),
					]
				)
			),
			new OA\Response(response: 403, description: '权限不足'),
		]
	)]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function dashboard(string $weekKey = ''): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$me = $this->me();
		$uid = $this->uid();
		// ?weekKey= 用于查看 / 补交历史周；非法或未来周一律回到本周
		$week = Week::current();
		if ($weekKey !== '' && Week::isValid($weekKey) && !Week::isFuture($weekKey)) {
			$week = $weekKey;
		}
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
		// 本周阶段推进（我可见的项目）：填周报时可一键带入「其他推进」，
		// 不用再去项目页翻「这周到底推进了什么」。
		$stageChanges = [];
		foreach ($this->stageLogMapper->findBetween($weekStart->getTimestamp(), $weekEnd->getTimestamp()) as $l) {
			$pid = (int)$l->getProjectId();
			if (!isset($projectNames[$pid])) {
				continue;
			}
			$stageChanges[] = [
				'projectId' => $pid,
				'projectName' => $projectNames[$pid],
				'from' => (string)$l->getFromStage(),
				'to' => (string)$l->getToStage(),
				'note' => (string)$l->getNote(),
				'actorName' => (string)$l->getActorName(),
				'at' => (int)$l->getCreatedAt(),
			];
		}

		$team = [
			'total' => $tally['total'],
			'submitted' => $tally['submitted'],
			'pending' => $tally['pending'],
		];
		$isManager = Policy::canViewTeam($me);
		if (!$isManager) {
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
		$depts = $this->deptBoard($projects, $members, ReportDuty::handedInReports($mustReportWeekReports), ReportDuty::handedInReports($mustReportPrevReports));
		// 目标达成率的分子按整个部门算（全部成员，1.32.4）：以前按「我能看到的成员」算，
		// 客户经理只看得到自己，「我的部门」达成率的分子就只剩本人投放，被严重低估
		$orgDepts = $this->deptBoard([], $allMembers, ReportDuty::handedInReports($mustReportAllWeekReports), [], false);

		return new JSONResponse([
			'week' => $this->weekPayloadEnd($week),
			// 这份数据会回填到编辑表单，不能再脱敏：脱敏后的手机号/身份证
			// 一旦被保存回去，原文就永久丢了。
			'myReport' => $report?->toApi(),
			// 上周的「计划事项」按行拆开：本周填「其他推进」时可以一键带入（上周说要做的，这周做了没）
			'prevPlan' => $this->prevPlanLines($uid, $prevWeek),
			// 最近 8 周的填报状态：缺的可以补交（第 3 项为 hasReport）
			'recentWeeks' => $this->recentWeeks($uid),
			// 引导用：这个人历史上交过周报吗（null = 连草稿都没有，概览页给 3 步引导）
			'hasAnyReport' => $this->hasAnyReport($uid),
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
			// 本周阶段推进（可带入周报）
			'stageChanges' => $stageChanges,
			'projects' => $projects,
			'isManager' => $isManager,
			'myDept' => $this->myDept(),
			'me' => $me,
			// 岗位构成全收管理视角：非管理者的响应里不再携带（前端面板本来也只对 CAN.team 渲染）
			'roleCounts' => $isManager ? Role::countByRole($members) : [],
		]);
	}

	/**
	 * 最近 8 周的填报状态：key / label / hasReport（有没有记录，含草稿）/ submitted。
	 *
	 * @return array<int, array{key: string, label: string, hasReport: bool, submitted: bool}>
	 */
	protected function recentWeeks(string $uid): array {
		$out = [];
		$cur = Week::current();
		foreach (Week::recent(8, $cur) as $w) {
			$r = $this->reportMapper->findByUserAndWeek($uid, $w['key']);
			$out[] = [
				'key' => $w['key'],
				'label' => $w['label'],
				'hasReport' => $r !== null,
				'submitted' => $r !== null && ReportLock::isHandedIn($r),
				'isCurrent' => $w['key'] === $cur,
			];
		}
		return $out;
	}

	/**
	 * 这个人历史上交过任何正式周报吗（用于首次引导）。
	 */
	protected function hasAnyReport(string $uid): bool {
		if ($uid === '') {
			return false;
		}
		foreach ($this->reportMapper->findByUser($uid, 1) as $r) {
			return ReportLock::isHandedIn($r);
		}
		return false;
	}

	/**
	 * 上周周报「计划事项」的每一行（去掉空行）。
	 *
	 * @return string[]
	 */
	protected function prevPlanLines(string $uid, string $prevWeek): array {
		$prev = $this->reportMapper->findByUserAndWeek($uid, $prevWeek);
		if ($prev === null) {
			return [];
		}
		$out = [];
		foreach (preg_split('/\r?\n/', (string)$prev->getPlanText()) as $line) {
			$line = trim($line);
			if ($line !== '') {
				$out[] = $line;
			}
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
	protected function deptBoard(array $projects, array $members, array $weekReports, array $prevReports = [], bool $withTrend = true): array {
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
			// 上周同期，用于部门看板的环比（1.36.2）
			'prevInvest' => 0,
			'prevLease' => 0,
			'prevSubmitted' => 0,
			// 近 8 周每周投放（旧的在前），给部门看板画迷你趋势图；数据不足时前端不画
			'trend' => [],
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
		// 上周同期：同一口径（只认正式提交、只算需要写周报的人），给前端算环比
		foreach (ReportDuty::deptInvest($members, $prevReports) as $id => $agg) {
			if (!isset($rows[$id])) {
				continue;
			}
			$rows[$id]['prevSubmitted'] += $agg['submitted'];
			$rows[$id]['prevInvest'] += $agg['weekInvest'];
			$rows[$id]['prevLease'] += $agg['weekLease'];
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

		// 近 8 周趋势：每周按部门聚合投放，拼到每行（与 weekInvest 同口径：只认正式提交、只算应交的人）
		if ($withTrend && $members !== []) {
			$weeks = array_reverse(Week::recent(8));
			$byWeek = [];
			foreach ($this->reportMapper->findSubmittedBetween($weeks[0]['key'], $weeks[count($weeks) - 1]['key']) as $r) {
				$byWeek[(string)$r->getWeekKey()][] = $r;
			}
			foreach ($weeks as $w) {
				foreach (ReportDuty::deptInvest($members, $byWeek[$w['key']] ?? []) as $id => $agg) {
					if (isset($rows[$id])) {
						$rows[$id]['trend'][] = ['week' => $w['key'], 'invest' => $agg['weekInvest']];
					}
				}
			}
			// 没有数据的周也要占位，保证每行 trend 长度一致
			foreach ($rows as $id => $r) {
				$have = array_column($r['trend'], 'week');
				foreach ($weeks as $w) {
					if (!in_array($w['key'], $have, true)) {
						$rows[$id]['trend'][] = ['week' => $w['key'], 'invest' => 0];
					}
				}
				usort($rows[$id]['trend'], static fn (array $a, array $b): int => strcmp($a['week'], $b['week']));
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

	/**
	 * 保存或提交周报
	 *
	 * @param string $weekKey 周次键 (格式: 2026-W48)
	 * @param int $investAmount 投放金额(万元)
	 * @param int $leaseCount 起租笔数
	 * @param int $approveCount 批复/上会笔数
	 * @param int $visitCount 拜访客户数
	 * @param string $visitText 拜访明细
	 * @param string $leaseText 起租明细
	 * @param int $nextLeaseCount 下周预计起租笔数
	 * @param int $nextLeaseAmount 下周预计起租金额(万元)
	 * @param string $nextLeaseText 下周起租明细
	 * @param string $doneText 其他推进
	 * @param string $planText 下周计划
	 * @param string $riskText 风险与逾期
	 * @param string $needText 需协调支持
	 * @param int $submit 是否提交 (0=草稿, 1=提交)
	 * @param int $expectedAt 乐观锁版本号
	 * @return array{ok: bool, report: object, lock: object, updatedAt: int}
	 */
	#[OA\Post(
		path: '/api/report',
		summary: '保存或提交周报',
		description: '保存周报草稿(submit=0)或正式提交周报(submit=1)，支持乐观锁并发控制',
		tags: ['周报'],
		requestBody: new OA\RequestBody(
			required: true,
			content: new OA\MediaType(
				mediaType: 'application/json',
				schema: new OA\Schema(
					required: ['weekKey'],
					properties: [
						new OA\Property(property: 'weekKey', type: 'string', pattern: '^\d{4}-W\d{2}$', example: '2026-W49'),
						new OA\Property(property: 'investAmount', type: 'integer', minimum: 0, maximum: 10000000, example: 120),
						new OA\Property(property: 'leaseCount', type: 'integer', minimum: 0, maximum: 999, example: 2),
						new OA\Property(property: 'approveCount', type: 'integer', minimum: 0, maximum: 999, example: 1),
						new OA\Property(property: 'visitCount', type: 'integer', minimum: 0, maximum: 999, example: 5),
						new OA\Property(property: 'visitText', type: 'string', maxLength: 65535, example: '客户A: 沟通进展\n客户B: 推进合同'),
						new OA\Property(property: 'leaseText', type: 'string', maxLength: 65535, example: '项目A 起租 50万'),
						new OA\Property(property: 'doneText', type: 'string', maxLength: 65535, example: '完成需求文档'),
						new OA\Property(property: 'planText', type: 'string', maxLength: 65535, example: '下周拜访客户C'),
						new OA\Property(property: 'riskText', type: 'string', maxLength: 65535, example: '项目B 逾期风险'),
						new OA\Property(property: 'needText', type: 'string', maxLength: 65535, example: '需要法务支持'),
						new OA\Property(property: 'nextLeaseCount', type: 'integer', minimum: 0, maximum: 999, example: 1),
						new OA\Property(property: 'nextLeaseAmount', type: 'integer', minimum: 0, maximum: 10000000, example: 50),
						new OA\Property(property: 'nextLeaseText', type: 'string', maxLength: 65535, example: '项目C 预计下周起租'),
						new OA\Property(property: 'submit', type: 'integer', enum: [0, 1], example: 0),
						new OA\Property(property: 'expectedAt', type: 'integer', minimum: 0, example: 1703000000),
					]
				)
			)
		),
		responses: [
			new OA\Response(
				response: 200,
				description: '保存/提交成功',
				content: new OA\JsonContent(
					properties: [
						new OA\Property(property: 'ok', type: 'boolean', example: true),
						new OA\Property(property: 'report', type: 'object'),
						new OA\Property(property: 'lock', type: 'object'),
						new OA\Property(property: 'updatedAt', type: 'integer', example: 1703000001),
					]
				)
			),
			new OA\Response(response: 400, description: '参数错误'),
			new OA\Response(response: 403, description: '权限不足'),
			new OA\Response(response: 409, description: '并发冲突，请刷新后重试'),
			new OA\Response(response: 429, description: '请求过于频繁'),
		]
	)]
	#[NoAdminRequired]
	public function saveReport(): JSONResponse {
		// 限流：30 次/分钟/用户 + 200 次/分钟/客户端IP
		$this->rateLimit('rl:report:save:' . $this->uid(), 30, 60);
		$this->rateLimit('rl:global:' . $this->getClientIp(), 200, 60);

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

		// 统一入参校验（失败返回 400，而不是把异常抛成 500）
		$data = $this->validated([
			'weekKey'        => 'required|regex:/^\d{4}-W\d{2}$/',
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
		],
			// 注意：必须用框架解析后的参数，不能用 $_POST。
			// 前端一律发 application/json，而 PHP 不会为 JSON 请求体填充 $_POST
			// （Nextcloud 只把解码结果放进 $request->post / getParams()）。
			$this->request->getParams()
		);
		if ($data instanceof JSONResponse) {
			return $data;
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

		$report->setDoneText((string)$data['doneText']);
		$report->setPlanText((string)$data['planText']);
		$report->setRiskText((string)$data['riskText']);
		$report->setNeedText((string)$data['needText']);
		$report->setInvestAmount(max(0, min(10000000, $data['investAmount'])));
		$report->setLeaseCount(max(0, min(999, $data['leaseCount'])));
		$report->setApproveCount(max(0, min(999, $data['approveCount'])));
		$report->setVisitCount(max(0, min(999, $data['visitCount'])));
		$report->setVisitText((string)$data['visitText']);
		$report->setLeaseText((string)$data['leaseText']);
		$report->setNextLeaseCount(max(0, min(999, $data['nextLeaseCount'])));
		$report->setNextLeaseAmount(max(0, min(10000000, $data['nextLeaseAmount'])));
		$report->setNextLeaseText((string)$data['nextLeaseText']);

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

		// 周报与审计一起写，避免「保存成功但没留痕」
		$saved = $this->transactional(function () use ($report, $isSubmit, $weekKey) {
			$saved = $report->getId() === null
				? $this->reportMapper->insert($report)
				: $this->reportMapper->update($report);

			if ($isSubmit) {
				$this->audit(Audit::ENTITY_REPORT, (int)$saved->getId(), Audit::ACTION_SUBMIT, Week::label($weekKey));
			} else {
				$this->audit(Audit::ENTITY_REPORT, (int)$saved->getId(), Audit::ACTION_SAVE, Week::label($weekKey));
			}
			return $saved;
		});

		return new JSONResponse([
			'ok' => true,
			'report' => $saved->toApi(),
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
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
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
		$saved = $this->transactional(function () use ($report, $uid, $weekKey) {
			$saved = $this->reportMapper->update($report);
			$this->audit(Audit::ENTITY_REPORT, (int)$saved->getId(), Audit::ACTION_UNLOCK, '退回 ' . $this->nameOf($uid) . ' 的 ' . Week::label($weekKey));
			return $saved;
		});
		return new JSONResponse(['ok' => true, 'report' => $this->maskReport($saved->toApi()), 'lock' => ReportLock::describe($saved, $me)]);
	}

	/**
	 * 封存某人的周报（管理员）。
	 */
	#[NoAdminRequired]
	public function lockReport(string $uid = '', string $weekKey = ''): JSONResponse {
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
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
		$saved = $this->transactional(function () use ($report, $uid, $weekKey) {
			$saved = $this->reportMapper->update($report);
			$this->audit(Audit::ENTITY_REPORT, (int)$saved->getId(), Audit::ACTION_LOCK, '封存 ' . $this->nameOf($uid) . ' 的 ' . Week::label($weekKey));
			return $saved;
		});
		return new JSONResponse(['ok' => true, 'report' => $this->maskReport($saved->toApi()), 'lock' => ReportLock::describe($saved, $me)]);
	}

	/**
	 * 获取当前用户的历史周报列表
	 *
	 * @param int $limit 返回数量限制 (1-60)
	 * @return array{reports: array, current: string}
	 */
	#[OA\Get(
		path: '/api/reports',
		summary: '获取当前用户的历史周报列表',
		description: '返回当前用户最近的周报记录，包含周次标签和周报数据',
		tags: ['周报'],
		parameters: [
			new OA\Parameter(
				name: 'limit',
				in: 'query',
				description: '返回数量限制 (1-60)',
				required: false,
				schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 60, default: 12)
			),
		],
		responses: [
			new OA\Response(
				response: 200,
				description: '成功返回周报列表',
				content: new OA\JsonContent(
					properties: [
						new OA\Property(property: 'reports', type: 'array', items: new OA\Items(type: 'object')),
						new OA\Property(property: 'current', type: 'string', example: '2026-W49'),
					]
				)
			),
			new OA\Response(response: 403, description: '权限不足'),
		]
	)]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function myReports(int $limit = 12, int $offset = 0): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$limit = max(1, min(60, $limit));
		$offset = max(0, $offset);
		$out = [];
		foreach ($this->reportMapper->findByUser($this->uid(), $limit, $offset) as $r) {
			// 历史汇报可以点击回填到表单，同样不能脱敏
			$out[] = $r->toApi() + ['label' => Week::label($r->getWeekKey())];
		}
		return new JSONResponse([
			'reports' => $out,
			'current' => Week::current(),
			'total' => $this->reportMapper->countByUser($this->uid()),
			'limit' => $limit,
			'offset' => $offset,
		]);
	}

	/**
	 * 获取团队周报统计
	 *
	 * @param string $weekKey 周次键 (格式: 2026-W48)
	 * @return array{week: object, nav: object, rows: array, weekStats: object, total: int, submitted: int, scope: string, scopeLabel: string, areaLabel: string}
	 */
	#[OA\Get(
		path: '/api/team',
		summary: '获取团队周报统计',
		description: '返回团队成员的周报提交情况、业绩统计和导航信息',
		tags: ['周报'],
		parameters: [
			new OA\Parameter(
				name: 'weekKey',
				in: 'query',
				description: '周次键 (格式: 2026-W48)',
				required: false,
				schema: new OA\Schema(type: 'string', pattern: '^\d{4}-W\d{2}$')
			),
		],
		responses: [
			new OA\Response(
				response: 200,
				description: '成功返回团队周报数据',
				content: new OA\JsonContent(
					properties: [
						new OA\Property(property: 'week', type: 'object'),
						new OA\Property(property: 'nav', type: 'object'),
						new OA\Property(property: 'rows', type: 'array', items: new OA\Items(type: 'object')),
						new OA\Property(property: 'weekStats', type: 'object'),
						new OA\Property(property: 'total', type: 'integer'),
						new OA\Property(property: 'submitted', type: 'integer'),
						new OA\Property(property: 'scope', type: 'string'),
						new OA\Property(property: 'scopeLabel', type: 'string'),
						new OA\Property(property: 'areaLabel', type: 'string'),
					]
				)
			),
			new OA\Response(response: 400, description: '周次格式错误或未来周'),
			new OA\Response(response: 403, description: '权限不足'),
		]
	)]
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
		// 52 周 = 保留一整年可查（原来 26 周，年底总结时 1 月的周报翻不到）
		$weeks = Week::recent(52, $current);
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

	/**
	 * 删除自己的周报（软删除，进回收站）。
	 */
	#[NoAdminRequired]
	public function deleteReport(string $weekKey = ''): JSONResponse {
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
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
		$this->transactional(function () use ($report, $weekKey): void {
			$this->reportMapper->softDelete((int)$report->getId());
			$this->audit(Audit::ENTITY_REPORT, (int)$report->getId(), Audit::ACTION_DELETE, Week::label($weekKey));
		});
		return new JSONResponse(['ok' => true]);
	}

	/**
	 * 回收站列表（自己的）。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function deletedReports(int $limit = 60, int $offset = 0): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$limit = max(1, min(200, $limit));
		$offset = max(0, $offset);
		$out = [];
		// 在 SQL 里就按本人过滤：全库取前 N 条再筛，别人删得多时会看不到自己的
		foreach ($this->reportMapper->findDeleted($limit, $this->uid(), $offset) as $r) {
			$out[] = $this->maskReport($r->toApi()) + [
				'label' => Week::label($r->getWeekKey()),
				'deletedAt' => $r->getDeletedAt(),
			];
		}
		return new JSONResponse([
			'reports' => $out,
			'total' => $this->reportMapper->countDeleted($this->uid()),
			'limit' => $limit,
			'offset' => $offset,
		]);
	}

	/**
	 * 恢复回收站里的周报（自己的）。
	 */
	#[NoAdminRequired]
	public function restoreReport(int $id = 0): JSONResponse {
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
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
		$this->transactional(function () use ($id, $row): void {
			$this->reportMapper->restore($id);
			$this->audit(Audit::ENTITY_REPORT, $id, Audit::ACTION_RESTORE, '恢复 ' . Week::label($row['week_key']));
		});
		return new JSONResponse(['ok' => true]);
	}

	/**
	 * 管理员：彻底删除某人的周报（慎用）。
	 */
	#[NoAdminRequired]
	public function hardDeleteReport(string $uid = '', string $weekKey = ''): JSONResponse {
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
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
		$this->transactional(function () use ($id, $uid, $weekKey): void {
			$this->reportMapper->hardDelete($id);
			$this->audit(Audit::ENTITY_REPORT, $id, Audit::ACTION_DELETE, '管理员彻底删除 ' . $this->nameOf($uid) . ' 的 ' . Week::label($weekKey));
		});
		return new JSONResponse(['ok' => true]);
	}
}
