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
use OCA\MsflReport\Service\ReportLock;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\RoleStore;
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
use OpenApi\Annotations as OA;

/**
 * 项目台账接口：增删改查、回收站、批量导入、操作留痕、被周报提及。
 *
 * 公共部分见 BaseApiController；权限判定见 Policy。
 */
class ProjectApiController extends BaseApiController {

	/**
	 * 阶段顺序：索引越大越靠后。
	 *
	 * 前端也有一份同样的顺序（app.js 的 STAGES），改的时候两边要一起改。
	 */
	public const STAGE_ORDER = ['reserve', 'initiate', 'dd', 'risk', 'approve', 'sign', 'fund', 'post'];

	/**
	 * 阶段在顺序里的位置；认不出来按 0（储备）算。
	 */
	public static function stageIndex(string $stage): int {
		$i = array_search($stage, self::STAGE_ORDER, true);
		return $i === false ? 0 : (int)$i;
	}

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
	#[OA\Post(
		path: '/api/project',
		summary: '新建或更新项目',
		description: '创建新项目或更新现有项目',
		tags: ['项目'],
		requestBody: new OA\RequestBody(
			required: true,
			content: new OA\MediaType(
				mediaType: 'application/json',
				schema: new OA\Schema(
					required: ['name'],
					properties: [
						new OA\Property(property: 'id', type: 'integer', example: 0),
						new OA\Property(property: 'name', type: 'string', example: '项目A'),
						new OA\Property(property: 'description', type: 'string', example: '项目描述'),
						new OA\Property(property: 'status', type: 'string', enum: ['planning', 'active', 'paused', 'done'], example: 'active'),
						new OA\Property(property: 'startDate', type: 'string', format: 'date', example: '2024-01-01'),
						new OA\Property(property: 'dueDate', type: 'string', format: 'date', example: '2024-12-31'),
						new OA\Property(property: 'clientName', type: 'string', example: '客户A'),
						new OA\Property(property: 'bizType', type: 'string', enum: ['direct', 'saleback', 'operating', 'sublease'], example: 'direct'),
						new OA\Property(property: 'assetDesc', type: 'string', example: '资产描述'),
						new OA\Property(property: 'amount', type: 'integer', minimum: 0, maximum: 100000000, example: 1000),
						new OA\Property(property: 'termMonths', type: 'integer', minimum: 0, maximum: 600, example: 12),
						new OA\Property(property: 'rate', type: 'number', format: 'float', minimum: 0, maximum: 100, example: 5.5),
						new OA\Property(property: 'stage', type: 'string', enum: ['reserve', 'initiate', 'dd', 'risk', 'approve', 'sign', 'fund', 'post'], example: 'initiate'),
						new OA\Property(property: 'nextAction', type: 'string', example: '跟进合同'),
						new OA\Property(property: 'nextDate', type: 'string', format: 'date', example: '2024-02-01'),
						new OA\Property(property: 'deptId', type: 'string', example: 'dept_001'),
					]
				)
			)
		),
		responses: [
			new OA\Response(
				response: 200,
				description: '保存成功',
				content: new OA\JsonContent(
					properties: [
						new OA\Property(property: 'ok', type: 'boolean', example: true),
						new OA\Property(property: 'project', type: 'object'),
					]
				)
			),
			new OA\Response(response: 400, description: '参数错误'),
			new OA\Response(response: 403, description: '权限不足'),
			new OA\Response(response: 404, description: '项目不存在'),
			new OA\Response(response: 422, description: '参数验证失败'),
		]
	)]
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
		// 长度必须在这里挡住：数据库列有宽度上限，超长会变成 500
		$checked = $this->validated([
			'name' => 'string:max:190',
			'clientName' => 'string:max:190',
			'assetDesc' => 'string:max:190',
			'nextAction' => 'string:max:190',
			'description' => 'string:max:65535',
		], [
			'name' => $name, 'clientName' => $clientName, 'assetDesc' => $assetDesc,
			'nextAction' => $nextAction, 'description' => $description,
		]);
		if ($checked instanceof JSONResponse) {
			return $checked;
		}
		$allowedStatus = ['planning', 'active', 'paused', 'done'];
		if (!in_array($status, $allowedStatus, true)) {
			$status = 'active';
		}
		$allowedBiz = ['direct', 'saleback', 'operating', 'sublease'];
		if (!in_array($bizType, $allowedBiz, true)) {
			$bizType = 'direct';
		}
		if (!in_array($stage, self::STAGE_ORDER, true)) {
			$stage = 'reserve';
		}
		$deptId = trim($deptId);
		if ($deptId !== '' && !Org::isValidLeaf($deptId)) {
			$deptId = '';
		}
		// 部门归属：总监/主管只能在自己管辖的部门，客户经理只能放自己部门
		if (!Policy::canSaveProject($me, $deptId)) {
			if (Policy::hasSelfRole($me)) {
				$deptId = Policy::selfDept($me);
			} else {
				return new JSONResponse(['error' => 'dept-required'], Http::STATUS_BAD_REQUEST);
			}
		}
		$now = time();

		if ($id > 0) {
			$project = $this->projectMapper->findById($id);
			if ($project === null) {
				return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
			}
			if (!Policy::canEditProject($me, $project->toApi())) {
				return $this->denied();
			}
		} else {
			if (!Policy::canCreateProject($me)) {
				return $this->denied();
			}
			$project = new Project();
			$project->setOwnerId($this->uid());
			$project->setCreatedAt($now);
			if ($deptId === '') {
				// 新建时没选部门，默认归到建项目的人所在的三级部门（主岗没有就用本人岗位的部门）
				$deptId = (string)$me['dept3'] !== '' ? (string)$me['dept3'] : Policy::selfDept($me);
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
		// 业务表与审计表要么一起成功、要么一起失败
		$saved = $this->transactional(function () use ($project, $isNew) {
			$saved = $isNew
				? $this->projectMapper->insert($project)
				: $this->projectMapper->update($project);
			$this->audit(
				Audit::ENTITY_PROJECT,
				(int)$saved->getId(),
				$isNew ? Audit::ACTION_CREATE : Audit::ACTION_UPDATE,
				(string)$saved->getName()
			);
			return $saved;
		});

		return new JSONResponse(['ok' => true, 'project' => $saved->toApi()]);
	}

	#[NoAdminRequired]
	#[OA\Delete(
		path: '/api/project/{id}',
		summary: '删除项目（软删除）',
		description: '软删除项目，可通过回收站恢复',
		tags: ['项目'],
		parameters: [
			new OA\Parameter(
				name: 'id',
				in: 'path',
				description: '项目ID',
				required: true,
				schema: new OA\Schema(type: 'integer')
			),
		],
		responses: [
			new OA\Response(response: 200, description: '删除成功', content: new OA\JsonContent(properties: [
				new OA\Property(property: 'ok', type: 'boolean', example: true),
				new OA\Property(property: 'restorable', type: 'boolean', example: true),
			])),
			new OA\Response(response: 403, description: '权限不足'),
			new OA\Response(response: 404, description: '项目不存在'),
		],
	)]
	#[NoAdminRequired]
	public function deleteProject(int $id): JSONResponse {
		if (($deny = $this->requireReauth()) !== null) {
			return $deny;
		}
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$project = $this->projectMapper->findById($id);
		if ($project === null) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		if (!Policy::canDeleteProject($this->me(), $project->toApi())) {
			return $this->denied();
		}
		// 软删除：记录是谁删的，任务保留，随时能恢复
		$project->setDeletedAt(time());
		$project->setDeletedBy($this->uid());
		$project->setUpdatedAt(time());
		$this->transactional(function () use ($project, $id): void {
			$this->projectMapper->update($project);
			$this->audit(Audit::ENTITY_PROJECT, $id, Audit::ACTION_DELETE, (string)$project->getName());
		});
		return new JSONResponse(['ok' => true, 'restorable' => true]);
	}

	/**
	 * 回收站：已删除的项目。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OA\Get(
		path: '/api/projects/deleted',
		summary: '获取回收站项目列表',
		description: '返回已删除的项目列表，包含删除时间和删除人',
		tags: ['项目'],
		responses: [
			new OA\Response(
				response: 200,
				description: '成功返回回收站项目列表',
				content: new OA\JsonContent(
					properties: [
						new OA\Property(property: 'projects', type: 'array', items: new OA\Items(type: 'object'))
					]
				)
			),
			new OA\Response(response: 403, description: '权限不足'),
		],
	)]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function deletedProjects(): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$me = $this->me();
		if (!Policy::canManageReports($me)) {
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
	#[OA\Post(
		path: '/api/project/{id}/restore',
		summary: '恢复被删的项目',
		description: '从回收站恢复项目',
		tags: ['项目'],
		parameters: [
			new OA\Parameter(
				name: 'id',
				in: 'path',
				description: '项目ID',
				required: true,
				schema: new OA\Schema(type: 'integer')
			),
		],
		responses: [
			new OA\Response(
				response: 200,
				description: '恢复成功',
				content: new OA\JsonContent(
					properties: [
						new OA\Property(property: 'ok', type: 'boolean', example: true),
						new OA\Property(property: 'project', type: 'object'),
					]
				)
			),
			new OA\Response(response: 403, description: '权限不足'),
			new OA\Response(response: 404, description: '项目不存在'),
			new OA\Response(response: 400, description: '项目未被删除'),
		],
	)]
	#[NoAdminRequired]
	public function restoreProject(int $id): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$me = $this->me();
		if (!Policy::canManageReports($me)) {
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
		$saved = $this->transactional(function () use ($project, $id) {
			$saved = $this->projectMapper->update($project);
			$this->audit(Audit::ENTITY_PROJECT, $id, Audit::ACTION_RESTORE, (string)$project->getName());
			return $saved;
		});
		return new JSONResponse(['ok' => true, 'project' => $saved->toApi()]);
	}

	/**
	 * 某个项目被哪些周报提到过。
	 *
	 * 周报明细的第 4 列存项目 id，这里反查最近若干周。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OA\Get(
		path: '/api/project/{id}/mentions',
		summary: '获取项目被提及的周报记录',
		description: '返回最近 12 周内提到该项目的周报明细',
		tags: ['项目'],
		parameters: [
			new OA\Parameter(
				name: 'id',
				in: 'path',
				description: '项目ID',
				required: true,
				schema: new OA\Schema(type: 'integer')
			),
		],
		responses: [
			new OA\Response(
				response: 200,
				description: '成功返回提及记录',
				content: new OA\JsonContent(
					properties: [
						new OA\Property(property: 'mentions', type: 'array', items: new OA\Items(type: 'object'))
					]
				)
			),
			new OA\Response(response: 403, description: '权限不足'),
			new OA\Response(response: 404, description: '项目不存在'),
		],
	)]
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
		if (!Policy::canViewProject($me, $project->toApi()) && !Policy::canManageReports($me)) {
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
	protected function dateOrNull(string $s): ?string {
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
	 * 某项目的操作留痕。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OA\Get(
		path: '/api/project/{id}/audit',
		summary: '获取项目操作审计日志',
		description: '返回项目的操作审计日志',
		tags: ['项目'],
		parameters: [
			new OA\Parameter(
				name: 'id',
				in: 'path',
				description: '项目ID',
				required: true,
				schema: new OA\Schema(type: 'integer')
			),
		],
		responses: [
			new OA\Response(
				response: 200,
				description: '成功返回审计日志',
				content: new OA\JsonContent(
					properties: [
						new OA\Property(property: 'audit', type: 'array', items: new OA\Items(type: 'object'))
					]
				)
			),
			new OA\Response(response: 403, description: '权限不足'),
			new OA\Response(response: 404, description: '项目不存在'),
		],
	)]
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
		if (!Policy::canViewProject($me, $project->toApi()) && !Policy::canManageReports($me)) {
			return $this->denied();
		}
		$out = [];
		foreach ($this->auditMapper->findByEntity(Audit::ENTITY_PROJECT, $id, 50) as $a) {
			$out[] = $this->dataMasker->audit($a->toApi());
		}
		return new JSONResponse(['audit' => $out]);
	}

	#[NoAdminRequired]
	#[OA\Post(
		path: '/api/project/{id}/stage',
		summary: '推进项目阶段',
		description: '推进项目到下一阶段或回退阶段',
		tags: ['项目'],
		parameters: [
			new OA\Parameter(
				name: 'id',
				in: 'path',
				description: '项目ID',
				required: true,
				schema: new OA\Schema(type: 'integer')
			),
			new OA\Parameter(
				name: 'stage',
				in: 'query',
				description: '目标阶段',
				required: false,
				schema: new OA\Schema(type: 'string', enum: ['reserve', 'initiate', 'dd', 'risk', 'approve', 'sign', 'fund', 'post'])
			),
			new OA\Parameter(
				name: 'note',
				in: 'query',
				description: '阶段变更原因',
				required: false,
				schema: new OA\Schema(type: 'string')
			),
		],
		responses: [
			new OA\Response(
				response: 200,
				description: '阶段推进成功',
				content: new OA\JsonContent(
					properties: [
						new OA\Property(property: 'ok', type: 'boolean', example: true),
						new OA\Property(property: 'project', type: 'object'),
					]
				)
			),
			new OA\Response(response: 400, description: '参数错误或阶段相同'),
			new OA\Response(response: 403, description: '权限不足'),
			new OA\Response(response: 404, description: '项目不存在'),
		],
	)]
	#[NoAdminRequired]
	public function moveStage(int $id, string $stage = 'reserve', string $note = ''): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		if (!in_array($stage, self::STAGE_ORDER, true)) {
			return new JSONResponse(['error' => 'bad-stage'], Http::STATUS_BAD_REQUEST);
		}
		$project = $this->projectMapper->findById($id);
		if ($project === null) {
			return new JSONResponse(['error' => 'not-found'], Http::STATUS_NOT_FOUND);
		}
		if (!Policy::canEditProject($this->me(), $project->toApi())) {
			return $this->denied();
		}
		$from = (string)$project->getStage();
		if ($from === $stage) {
			return new JSONResponse(['error' => 'same-stage', 'message' => '项目已经在这个阶段了。'], Http::STATUS_BAD_REQUEST);
		}
		$note = trim($note);
		// 往回退必须写明原因：台账上回退比前进更需要解释
		if (self::stageIndex($stage) < self::stageIndex($from) && $note === '') {
			return new JSONResponse(['error' => 'note-required', 'message' => '回退阶段要写明原因。'], Http::STATUS_BAD_REQUEST);
		}
		$project->setStage($stage);
		$project->setUpdatedAt(time());
		// 项目、阶段日志、审计三处一起写，必须同进同退
		$saved = $this->transactional(function () use ($project, $id, $from, $stage, $note) {
			$saved = $this->projectMapper->update($project);
			$this->stageLog($id, $from, $stage, $note);
			$this->audit(Audit::ENTITY_PROJECT, $id, Audit::ACTION_STAGE, $from . ' → ' . $stage);
			return $saved;
		});
		return new JSONResponse(['ok' => true, 'project' => $saved->toApi()]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OA\Get(
		path: '/api/project/{id}',
		summary: '获取项目详情',
		description: '返回项目详情、任务列表、成员列表、权限标识、审计日志、时间线',
		tags: ['项目'],
		parameters: [
			new OA\Parameter(
				name: 'id',
				in: 'path',
				description: '项目ID',
				required: true,
				schema: new OA\Schema(type: 'integer')
			),
		],
		responses: [
			new OA\Response(
				response: 200,
				description: '成功返回项目详情',
				content: new OA\JsonContent(
					properties: [
						new OA\Property(property: 'project', type: 'object'),
						new OA\Property(property: 'tasks', type: 'array', items: new OA\Items(type: 'object')),
						new OA\Property(property: 'members', type: 'array', items: new OA\Items(type: 'object')),
						new OA\Property(property: 'canEdit', type: 'boolean'),
						new OA\Property(property: 'canDelete', type: 'boolean'),
						new OA\Property(property: 'canManage', type: 'boolean'),
						new OA\Property(property: 'audit', type: 'array', items: new OA\Items(type: 'object')),
						new OA\Property(property: 'timeline', type: 'array', items: new OA\Items(type: 'object')),
					]
				)
			),
			new OA\Response(response: 403, description: '权限不足'),
			new OA\Response(response: 404, description: '项目不存在'),
		],
	)]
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
		if (!Policy::canViewProject($me, $base)) {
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
			'members' => $this->assignableMembers($base),
			'canEdit' => Policy::canEditProject($me, $base),
			'canDelete' => Policy::canDeleteProject($me, $base),
			'canManage' => ReportLock::canManage($me),
			'audit' => $this->auditRows(Audit::ENTITY_PROJECT, $id),
			'timeline' => $this->timelineRows($id),
			'me' => $me,
		]);
	}

	/**
	 * 下一步动作：已逾期（nextDate < 今天）与 7 天内到期（今天 ≤ nextDate ≤ 今天+7）的项目。
	 *
	 * 只列我能看到的、还没结束的、填了下一步动作的项目。
	 * 按 nextDate 升序：最早逾期的排最前。
	 *
	 * @return array{overdue: array<int, array>, upcoming: array<int, array>, today: string}
	 */
	#[OA\Get(
		path: '/api/projects/upcoming',
		summary: '下一步动作：逾期与 7 天内到期',
		description: '返回当前用户可见的、未结束且填了下一步动作的项目，分 overdue（已逾期）与 upcoming（7 天内到期）两组',
		tags: ['项目'],
		responses: [
			new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(properties: [
				new OA\Property(property: 'today', type: 'string', example: '2026-12-08'),
				new OA\Property(property: 'overdue', type: 'array', items: new OA\Items(type: 'object')),
				new OA\Property(property: 'upcoming', type: 'array', items: new OA\Items(type: 'object')),
			])),
			new OA\Response(response: 403, description: '权限不足'),
		],
	)]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function upcoming(): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$me = $this->me();
		$today = Week::today();
		$soon = Week::daysLater(7);
		$overdue = [];
		$upcoming = [];
		$stats = $this->taskMapper->statsGrouped();
		foreach ($this->projectMapper->findAllOrdered() as $p) {
			$payload = $this->projectPayload($p, $stats);
			if (!Policy::canViewProject($me, $payload) || $payload['status'] === 'done') {
				continue;
			}
			$next = trim((string)$payload['nextAction']);
			$date = (string)($payload['nextDate'] ?? '');
			if ($next === '' || $date === '') {
				continue;
			}
			$date = substr($date, 0, 10);
			$row = $payload + ['daysLate' => 0];
			if ($date < $today) {
				$row['daysLate'] = (int)((strtotime($today) - strtotime($date)) / 86400);
				$overdue[] = $row;
			} elseif ($date <= $soon) {
				$upcoming[] = $row;
			}
		}
		usort($overdue, static fn (array $a, array $b): int => strcmp($a['nextDate'], $b['nextDate']));
		usort($upcoming, static fn (array $a, array $b): int => strcmp($a['nextDate'], $b['nextDate']));
		return new JSONResponse(['today' => $today, 'overdue' => $overdue, 'upcoming' => $upcoming]);
	}

	/**
	 * 可指派任务的人：按管理幅度收敛，客户经理至少能看到本部门同事。
	 *
	 * @return array<int, array>
	 */
	/**
	 * 留痕转成给前端的数组（已脱敏）。
	 *
	 * @return array<int, array>
	 */
	protected function auditRows(string $entity, int $entityId): array {
		$out = [];
		foreach ($this->auditMapper->findByEntity($entity, $entityId, 50) as $a) {
			$out[] = $this->dataMasker->audit($a->toApi());
		}
		return $out;
	}

	/**
	 * 阶段时间线：谁在什么时候把项目推到了哪一步，为什么。
	 *
	 * @return array<int, array>
	 */
	protected function timelineRows(int $projectId): array {
		$out = [];
		foreach ($this->stageLogMapper->findByProject($projectId, 50) as $l) {
			$out[] = $l->toApi();
		}
		return $out;
	}

	/**
	 * 任务表单里可选的指派人：在我的管理幅度内，且按 Policy::canBeAssigned 能指派到这个项目
	 * （与 TaskApiController::saveTask 的校验一致，避免选了再报 bad-assignee）。
	 */
	protected function assignableMembers(array $project): array {
		$me = $this->me();
		$all = array_values(array_filter(
			$this->staffMembers(),
			static fn (array $m): bool => Policy::canBeAssigned(
				['uid' => $m['uid'], 'id' => $m['roleId'], 'scope' => $m['scope'], 'dept3' => $m['dept3'],
					'dept2' => $m['dept2'], 'roles' => $m['roles'] ?? []],
				$project
			)
		));
		// 再收窄到我的管理幅度（任一岗位看得到此人），本人总在
		return array_values(array_filter(
			$all,
			static fn (array $m): bool => $m['uid'] === $me['uid'] || Policy::canSeeMember($me, $m)
		));
	}
}
