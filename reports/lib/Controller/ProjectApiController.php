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
use OCA\MsflReport\Service\Org;
use OCA\MsflReport\Service\Policy;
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
			$auditMapper,
			$stageLogMapper
		);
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
		if (!in_array($stage, self::STAGE_ORDER, true)) {
			$stage = 'reserve';
		}
		$deptId = trim($deptId);
		if ($deptId !== '' && !Org::isValidLeaf($deptId)) {
			$deptId = '';
		}
		// 部门归属：总监/主管只能在自己管辖的部门，客户经理只能放自己部门
		if (!Policy::canSaveProject($me, $deptId)) {
			if ($me['scope'] === 'self') {
				$deptId = (string)$me['dept3'];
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
		if (!Policy::canDeleteProject($this->me(), $project->toApi())) {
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
		if (!Policy::canCreateProject($me)) {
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
			if (!Policy::canSaveProject($me, $deptId)) {
				if ($me['scope'] === 'self') {
					$deptId = (string)$me['dept3'];
				} else {
					$results[] = ['index' => $idx, 'ok' => false, 'error' => '只能在管辖部门内建项目', 'name' => $name];
					continue;
				}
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
			if (!in_array($stage, self::STAGE_ORDER, true)) {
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
	 * 导入接口的入参：兼容 JSON body 与表单提交。
	 */
	protected function importPayload(): array {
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
		if (!Policy::canViewProject($me, $project->toApi()) && !Policy::canManageReports($me)) {
			return $this->denied();
		}
		$out = [];
		foreach ($this->auditMapper->findByEntity(Audit::ENTITY_PROJECT, $id, 50) as $a) {
			$out[] = $a->toApi();
		}
		return new JSONResponse(['audit' => $out]);
	}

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
		$saved = $this->projectMapper->update($project);
		$this->stageLog($id, $from, $stage, $note);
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
			'members' => $this->assignableMembers(),
			'canEdit' => Policy::canEditProject($me, $base),
			'canDelete' => Policy::canDeleteProject($me, $base),
			'canManage' => ReportLock::canManage($me),
			'audit' => $this->auditRows(Audit::ENTITY_PROJECT, $id),
			'timeline' => $this->timelineRows($id),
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
	protected function auditRows(string $entity, int $entityId): array {
		$out = [];
		foreach ($this->auditMapper->findByEntity($entity, $entityId, 50) as $a) {
			$out[] = $a->toApi();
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

	protected function assignableMembers(): array {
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
}
