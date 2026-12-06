<?php

declare(strict_types=1);

namespace OCA\MsflReport\Db;

use OCP\AppFramework\Db\Entity;

/**
 * 操作留痕：谁、在什么时候、对哪条记录做了什么。
 *
 * @method string getEntity()
 * @method void setEntity(string $entity)
 * @method int getEntityId()
 * @method void setEntityId(int $entityId)
 * @method string getAction()
 * @method void setAction(string $action)
 * @method string getActorId()
 * @method void setActorId(string $actorId)
 * @method string getActorName()
 * @method void setActorName(string $actorName)
 * @method string getDetail()
 * @method void setDetail(string $detail)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Audit extends Entity {

	public const ENTITY_PROJECT = 'project';
	public const ENTITY_REPORT = 'report';
	public const ENTITY_ROLE = 'role';
	public const ENTITY_TASK = 'task';

	public const ACTION_CREATE = 'create';
	public const ACTION_UPDATE = 'update';
	public const ACTION_DELETE = 'delete';
	public const ACTION_RESTORE = 'restore';
	public const ACTION_STAGE = 'stage';
	public const ACTION_SUBMIT = 'submit';
	public const ACTION_SAVE = 'save';
	public const ACTION_UNLOCK = 'unlock';
	public const ACTION_LOCK = 'lock';

	protected $entity;
	protected $entityId = 0;
	protected $action;
	protected $actorId;
	protected $actorName;
	protected $detail;
	protected $createdAt;

	public function __construct() {
		$this->addType('entityId', 'integer');
		$this->addType('createdAt', 'integer');
	}

	public function toApi(): array {
		return [
			'id' => (int)$this->getId(),
			'entity' => (string)$this->getEntity(),
			'entityId' => (int)$this->getEntityId(),
			'action' => (string)$this->getAction(),
			'actorId' => (string)($this->getActorId() ?? ''),
			'actorName' => (string)($this->getActorName() ?? ''),
			'detail' => (string)($this->getDetail() ?? ''),
			'createdAt' => (int)$this->getCreatedAt(),
		];
	}
}
