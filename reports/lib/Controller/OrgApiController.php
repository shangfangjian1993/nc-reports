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
 * 组织与人员接口：组织架构图、可指派成员。
 *
 * 公共部分见 BaseApiController；权限判定见 Policy。
 */
class OrgApiController extends BaseApiController {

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

	/**
	 * 组织架构：一级本部、各省（含三级部门）、未配置人员。
	 * 信审组不是业务岗位，不在这里出现。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function orgChart(): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		$members = $this->staffMembers();
		$hq = [];
		$depts = [];
		foreach (Org::tree() as $l2) {
			$children = [];
			foreach ($l2['children'] as $l3) {
				$children[$l3['id']] = ['id' => $l3['id'], 'name' => $l3['name'], 'supervisors' => [], 'members' => []];
			}
			$depts[$l2['id']] = [
				'id' => $l2['id'],
				'name' => $l2['name'],
				'directors' => [],
				'members' => [],
				'children' => $children,
			];
		}
		$unassigned = [];

		foreach ($members as $m) {
			$row = [
				'uid' => $m['uid'],
				'name' => $m['name'],
				'roleName' => $m['roleName'],
				'roleLabel' => $m['roleLabel'],
				'deptName' => $m['deptName'],
			];
			switch ($m['roleId']) {
				case 'gm':
				case 'gm_assist':
				case 'ops':
				case 'channel':
					$hq[] = $row;
					break;
				case 'director':
					if ($m['dept2'] !== '' && isset($depts[$m['dept2']])) {
						$depts[$m['dept2']]['directors'][] = $row;
					} else {
						$unassigned[] = $row;
					}
					break;
				case 'supervisor':
					if ($m['dept2'] !== '' && isset($depts[$m['dept2']]['children'][$m['dept3']])) {
						$depts[$m['dept2']]['children'][$m['dept3']]['supervisors'][] = $row;
					} else {
						$unassigned[] = $row;
					}
					break;
				case 'am':
					if ($m['dept2'] !== '' && isset($depts[$m['dept2']]['children'][$m['dept3']])) {
						$depts[$m['dept2']]['children'][$m['dept3']]['members'][] = $row;
					} elseif ($m['dept2'] !== '' && isset($depts[$m['dept2']])) {
						$depts[$m['dept2']]['members'][] = $row;
					} else {
						$unassigned[] = $row;
					}
					break;
				default:
					$unassigned[] = $row;
			}
		}

		$list = [];
		foreach ($depts as $dept) {
			$dept['children'] = array_values($dept['children']);
			$list[] = $dept;
		}

		return new JSONResponse([
			'root' => Org::root(),
			'hq' => $hq,
			'depts' => $list,
			'unassigned' => $unassigned,
			'total' => count($members),
			'roles' => $this->roleCounts($members),
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function members(): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		return new JSONResponse(['members' => $this->staffMembers()]);
	}
}
