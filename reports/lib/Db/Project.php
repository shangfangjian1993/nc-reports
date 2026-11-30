<?php

declare(strict_types=1);

namespace OCA\MsflReport\Db;

use OCP\AppFramework\Db\Entity;

/**
 * 租赁项目。
 *
 * @method string getName()
 * @method void setName(string $name)
 * @method string getDescription()
 * @method void setDescription(string $description)
 * @method string getOwnerId()
 * @method void setOwnerId(string $ownerId)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method string|null getStartDate()
 * @method void setStartDate(?string $startDate)
 * @method string|null getDueDate()
 * @method void setDueDate(?string $dueDate)
 * @method string|null getClientName()
 * @method void setClientName(?string $clientName)
 * @method string|null getBizType()
 * @method void setBizType(?string $bizType)
 * @method string|null getAssetDesc()
 * @method void setAssetDesc(?string $assetDesc)
 * @method int getAmount()
 * @method void setAmount(int $amount)
 * @method int getTermMonths()
 * @method void setTermMonths(int $termMonths)
 * @method string getRate()
 * @method void setRate(string $rate)
 * @method string getStage()
 * @method void setStage(string $stage)
 * @method string|null getNextAction()
 * @method void setNextAction(?string $nextAction)
 * @method string|null getNextDate()
 * @method void setNextDate(?string $nextDate)
 * @method string|null getDeptId()
 * @method void setDeptId(?string $deptId)
 * @method string|null getReviewStatus()
 * @method void setReviewStatus(?string $reviewStatus)
 * @method string|null getReviewNote()
 * @method void setReviewNote(?string $reviewNote)
 * @method string|null getReviewerId()
 * @method void setReviewerId(?string $reviewerId)
 * @method int getReviewedAt()
 * @method void setReviewedAt(int $reviewedAt)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 * @method int getDeletedAt()
 * @method void setDeletedAt(int $deletedAt)
 * @method string getDeletedBy()
 * @method void setDeletedBy(string $deletedBy)
 */
class Project extends Entity {
	protected $name;
	protected $description;
	protected $ownerId;
	protected $status;
	protected $startDate;
	protected $dueDate;
	protected $clientName;
	protected $bizType;
	protected $assetDesc;
	protected $amount = 0;
	protected $termMonths = 0;
	protected $rate = '0.00';
	protected $stage = 'reserve';
	protected $nextAction;
	protected $nextDate;
	protected $deptId;
	protected $reviewStatus;
	protected $reviewNote;
	protected $reviewerId;
	protected $reviewedAt = 0;
	protected $createdAt;
	protected $updatedAt;
	/** 软删除时间戳，0 = 未删除 */
	protected $deletedAt = 0;
	/** 谁删的 */
	protected $deletedBy = '';

	public function __construct() {
		$this->addType('amount', 'integer');
		$this->addType('termMonths', 'integer');
		$this->addType('reviewedAt', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
		$this->addType('deletedAt', 'integer');
	}

	public function toApi(): array {
		return [
			'id' => (int)$this->getId(),
			'name' => (string)$this->getName(),
			'description' => (string)$this->getDescription(),
			'ownerId' => (string)$this->getOwnerId(),
			'status' => (string)$this->getStatus(),
			'startDate' => $this->getStartDate(),
			'dueDate' => $this->getDueDate(),
			'clientName' => (string)($this->getClientName() ?? ''),
			'bizType' => (string)($this->getBizType() ?: 'direct'),
			'assetDesc' => (string)($this->getAssetDesc() ?? ''),
			'amount' => (int)$this->getAmount(),
			'termMonths' => (int)$this->getTermMonths(),
			'rate' => (float)$this->getRate(),
			'stage' => (string)($this->getStage() ?: 'reserve'),
			'nextAction' => (string)($this->getNextAction() ?? ''),
			'nextDate' => $this->getNextDate(),
			'deptId' => (string)($this->getDeptId() ?? ''),
			'reviewStatus' => (string)($this->getReviewStatus() ?? ''),
			'reviewNote' => (string)($this->getReviewNote() ?? ''),
			'reviewerId' => (string)($this->getReviewerId() ?? ''),
			'reviewedAt' => (int)$this->getReviewedAt(),
			'updatedAt' => (int)$this->getUpdatedAt(),
			'deletedAt' => (int)$this->getDeletedAt(),
			'deletedBy' => (string)($this->getDeletedBy() ?? ''),
		];
	}
}
