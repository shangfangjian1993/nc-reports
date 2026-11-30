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
 * 项目下的任务接口：新增、改状态、删除。
 *
 * 公共部分见 BaseApiController；权限判定见 Policy。
 */
class TaskApiController extends BaseApiController {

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
		$canEdit = Policy::canEditProject($this->me(), $project->toApi());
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
		$canEdit = $project !== null && Policy::canEditProject($this->me(), $project->toApi());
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
		if ($project === null || !Policy::canEditProject($this->me(), $project->toApi())) {
			return $this->denied();
		}
		$this->taskMapper->delete($task);
		return new JSONResponse(['ok' => true]);
	}
}
