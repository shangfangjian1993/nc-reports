<?php

declare(strict_types=1);

namespace OCA\MsflReport\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method string getDescription()
 * @method void setDescription(string $description)
 * @method string|null getAssigneeId()
 * @method void setAssigneeId(?string $assigneeId)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method int getPriority()
 * @method void setPriority(int $priority)
 * @method string|null getDueDate()
 * @method void setDueDate(?string $dueDate)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Task extends Entity {
	protected $projectId;
	protected $title;
	protected $description;
	protected $assigneeId;
	protected $status;
	protected $priority;
	protected $dueDate;
	protected $createdAt;
	protected $updatedAt;

	public function __construct() {
		$this->addType('projectId', 'integer');
		$this->addType('priority', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function toApi(): array {
		return [
			'id' => (int)$this->getId(),
			'projectId' => (int)$this->getProjectId(),
			'title' => (string)$this->getTitle(),
			'description' => (string)$this->getDescription(),
			'assigneeId' => $this->getAssigneeId(),
			'status' => (string)$this->getStatus(),
			'priority' => (int)$this->getPriority(),
			'dueDate' => $this->getDueDate(),
			'updatedAt' => (int)$this->getUpdatedAt(),
		];
	}
}
