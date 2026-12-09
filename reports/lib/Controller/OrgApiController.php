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
		RoleStore $roleStore,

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

	/**
	 * 组织架构：一级本部、各省（含三级部门）、未配置人员。
	 * 信审组不是业务岗位，不在这里出现。
	 * 全收管理视角（canViewTeam）：组织架构与岗位构成不再对普通员工开放。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function orgChart(): JSONResponse {
		if (!$this->isStaff()) {
			return $this->denied();
		}
		if (!Policy::canViewTeam($this->me())) {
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
			$placed = false;
			// 兼岗的人在每个岗位的位置上各出现一次
			foreach (($m['roles'] ?? []) ?: [['id' => $m['roleId'], 'name' => $m['roleName'], 'dept3' => $m['dept3'], 'dept2' => $m['dept2']]] as $r) {
				$row = [
					'uid' => $m['uid'],
					'name' => $m['name'],
					'roleName' => $r['name'],
					'roleLabel' => $m['roleLabel'],
					'deptName' => $m['deptName'],
				];
				$d2 = (string)($r['dept2'] ?? '');
				$d3 = (string)($r['dept3'] ?? '');
				switch ($r['id']) {
					case 'gm':
					case 'gm_assist':
					case 'ops':
					case 'channel':
						$hq[] = $row;
						$placed = true;
						break;
					case 'director':
						if ($d2 !== '' && isset($depts[$d2])) {
							$depts[$d2]['directors'][] = $row;
							$placed = true;
						}
						break;
					case 'supervisor':
						if ($d2 !== '' && isset($depts[$d2]['children'][$d3])) {
							$depts[$d2]['children'][$d3]['supervisors'][] = $row;
							$placed = true;
						}
						break;
					case 'am':
						if ($d2 !== '' && isset($depts[$d2]['children'][$d3])) {
							$depts[$d2]['children'][$d3]['members'][] = $row;
							$placed = true;
						} elseif ($d2 !== '' && isset($depts[$d2])) {
							$depts[$d2]['members'][] = $row;
							$placed = true;
						}
						break;
				}
			}
			if (!$placed) {
				$unassigned[] = [
					'uid' => $m['uid'],
					'name' => $m['name'],
					'roleName' => $m['roleName'],
					'roleLabel' => $m['roleLabel'],
					'deptName' => $m['deptName'],
				];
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
		// 全量成员名单（含岗位与部门归属）属于组织数据，同收管理视角。
		// 任务指派的候选名单走项目详情的 assignableMembers，不受此影响。
		if (!Policy::canViewTeam($this->me())) {
			return $this->denied();
		}
		return new JSONResponse(['members' => $this->staffMembers()]);
	}
}
