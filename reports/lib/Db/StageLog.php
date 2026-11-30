<?php

declare(strict_types=1);

namespace OCA\MsflReport\Db;

use OCP\AppFramework\Db\Entity;

/**
 * 阶段推进留痕：谁在什么时候把项目从哪个阶段推到了哪个阶段，为什么。
 *
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 * @method string getFromStage()
 * @method void setFromStage(string $fromStage)
 * @method string getToStage()
 * @method void setToStage(string $toStage)
 * @method string getNote()
 * @method void setNote(string $note)
 * @method string getActorId()
 * @method void setActorId(string $actorId)
 * @method string getActorName()
 * @method void setActorName(string $actorName)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class StageLog extends Entity {

	protected $projectId = 0;
	protected $fromStage = '';
	protected $toStage = '';
	protected $note;
	protected $actorId = '';
	protected $actorName = '';
	protected $createdAt = 0;

	public function __construct() {
		$this->addType('projectId', 'integer');
		$this->addType('createdAt', 'integer');
	}

	public function toApi(): array {
		return [
			'id' => (int)$this->getId(),
			'projectId' => (int)$this->getProjectId(),
			'fromStage' => (string)$this->getFromStage(),
			'toStage' => (string)$this->getToStage(),
			'note' => (string)($this->getNote() ?? ''),
			'actorId' => (string)($this->getActorId() ?? ''),
			'actorName' => (string)($this->getActorName() ?? ''),
			'createdAt' => (int)$this->getCreatedAt(),
		];
	}
}
