<?php

declare(strict_types=1);

namespace OCA\MsflReport\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getWeekKey()
 * @method void setWeekKey(string $weekKey)
 * @method string getDoneText()
 * @method void setDoneText(string $doneText)
 * @method string getPlanText()
 * @method void setPlanText(string $planText)
 * @method string getRiskText()
 * @method void setRiskText(string $riskText)
 * @method string getNeedText()
 * @method void setNeedText(string $needText)
 * @method string getMood()
 * @method void setMood(string $mood)
 * @method int getInvestAmount()
 * @method void setInvestAmount(int $investAmount)
 * @method int getLeaseCount()
 * @method void setLeaseCount(int $leaseCount)
 * @method int getApproveCount()
 * @method void setApproveCount(int $approveCount)
 * @method int getVisitCount()
 * @method void setVisitCount(int $visitCount)
 * @method string getVisitText()
 * @method void setVisitText(string $visitText)
 * @method string getLeaseText()
 * @method void setLeaseText(string $leaseText)
 * @method int getNextLeaseCount()
 * @method void setNextLeaseCount(int $nextLeaseCount)
 * @method int getNextLeaseAmount()
 * @method void setNextLeaseAmount(int $nextLeaseAmount)
 * @method string getNextLeaseText()
 * @method void setNextLeaseText(string $nextLeaseText)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 * @method int getSubmittedAt()
 * @method void setSubmittedAt(int $submittedAt)
 * @method int getLockState()
 * @method void setLockState(int $lockState)
 */
class Report extends Entity {
	protected $userId;
	protected $weekKey;
	protected $doneText;
	protected $planText;
	protected $riskText;
	protected $needText;
	protected $mood;
	/** 本周投放（万元） */
	protected $investAmount = 0;
	/** 本周起租笔数 */
	protected $leaseCount = 0;
	/** 本周批复 / 上会笔数 */
	protected $approveCount = 0;
	/** 本周拜访客户数 */
	protected $visitCount = 0;
	/** 本周拜访明细（每行一条） */
	protected $visitText;
	/** 本周起租明细（每行一条） */
	protected $leaseText;
	/** 下周预计起租笔数 */
	protected $nextLeaseCount = 0;
	/** 下周预计起租金额（万元） */
	protected $nextLeaseAmount = 0;
	/** 下周预计起租明细 */
	protected $nextLeaseText;
	protected $createdAt;
	protected $updatedAt;
	/** 正式提交时间，0 = 还是草稿 */
	protected $submittedAt = 0;
	/** 0 开放 / 1 已封存 / 2 已退回修改 */
	protected $lockState = 0;
	/** 软删除时间，0 = 未删除 */
	protected $deletedAt = 0;

	public function __construct() {
		$this->addType('investAmount', 'integer');
		$this->addType('leaseCount', 'integer');
		$this->addType('approveCount', 'integer');
		$this->addType('visitCount', 'integer');
		$this->addType('nextLeaseCount', 'integer');
		$this->addType('nextLeaseAmount', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
		$this->addType('submittedAt', 'integer');
		$this->addType('lockState', 'integer');
		$this->addType('deletedAt', 'integer');
	}

	/**
	 * @return int 软删除时间戳，0 = 未删除
	 */
	public function getDeletedAt(): int {
		return $this->deletedAt;
	}

	/**
	 * @param int $deletedAt
	 */
	public function setDeletedAt(int $deletedAt): void {
		$this->deletedAt = $deletedAt;
	}

	public function toApi(): array {
		return [
			'id' => (int)$this->getId(),
			'userId' => (string)$this->getUserId(),
			'weekKey' => (string)$this->getWeekKey(),
			'doneText' => (string)$this->getDoneText(),
			'planText' => (string)$this->getPlanText(),
			'riskText' => (string)$this->getRiskText(),
			'needText' => (string)$this->getNeedText(),
			'mood' => (string)$this->getMood(),
			'investAmount' => (int)$this->getInvestAmount(),
			'leaseCount' => (int)$this->getLeaseCount(),
			'approveCount' => (int)$this->getApproveCount(),
			'visitCount' => (int)$this->getVisitCount(),
			'visitText' => (string)$this->getVisitText(),
			'leaseText' => (string)$this->getLeaseText(),
			'nextLeaseCount' => (int)$this->getNextLeaseCount(),
			'nextLeaseAmount' => (int)$this->getNextLeaseAmount(),
			'nextLeaseText' => (string)$this->getNextLeaseText(),
			'updatedAt' => (int)$this->getUpdatedAt(),
			'submittedAt' => (int)$this->getSubmittedAt(),
			'lockState' => (int)$this->getLockState(),
		];
	}
}
