<?php

declare(strict_types=1);

namespace OCA\MsflReport\Db;

use OCP\AppFramework\Db\Entity;

/**
 * 一条岗位记录：某人担任某岗位，管辖范围 dept（省 id / 三级部门 id / 空串 = 全辖）。
 * 一个人可以有多条（兼岗）。
 *
 * @method string getUid()
 * @method void setUid(string $uid)
 * @method string getRoleId()
 * @method void setRoleId(string $roleId)
 * @method string|null getDept()
 * @method void setDept(?string $dept)
 * @method string|null getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class RoleAssignment extends Entity {

	protected $uid;
	protected $roleId;
	protected $dept;
	protected $createdBy;
	protected $createdAt = 0;

	public function __construct() {
		$this->addType('createdAt', 'integer');
	}

	/**
	 * @return array{id: int, uid: string, roleId: string, dept: string, createdBy: string, createdAt: int}
	 */
	public function toRow(): array {
		return [
			'id' => (int)$this->getId(),
			'uid' => (string)$this->getUid(),
			'roleId' => (string)$this->getRoleId(),
			'dept' => (string)($this->getDept() ?? ''),
			'createdBy' => (string)($this->getCreatedBy() ?? ''),
			'createdAt' => (int)$this->getCreatedAt(),
		];
	}
}
