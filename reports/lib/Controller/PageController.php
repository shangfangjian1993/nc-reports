<?php

declare(strict_types=1);

namespace OCA\MsflReport\Controller;

use OCA\MsflReport\AppInfo\Application;
use OCA\MsflReport\Service\Org;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\RoleStore;
use OCA\MsflReport\Service\Settings;
use OCA\MsflReport\Service\Week;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

class PageController extends Controller {

	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private IGroupManager $groupManager,
		private IURLGenerator $urlGenerator,
		private RoleStore $roleStore,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * 访问判定：admin / 成员池成员 → allowed；信审组成员 → excluded。
	 */
	private function access(): array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return ['allowed' => false, 'excluded' => false];
		}
		$uid = $user->getUID();
		$groups = $this->groupManager->getUserGroupIds($user);
		if (Role::isExcluded($groups)) {
			return ['allowed' => false, 'excluded' => true];
		}
		if ($this->groupManager->isAdmin($uid)) {
			return ['allowed' => true, 'excluded' => false];
		}
		$mine = array_map([Settings::class, 'norm'], $groups);
		foreach (Settings::staffGroups() as $group) {
			if (in_array(Settings::norm($group), $mine, true)) {
				return ['allowed' => true, 'excluded' => false];
			}
		}
		return ['allowed' => false, 'excluded' => false];
	}

	private function baseParams(string $page): array {
		$user = $this->userSession->getUser();
		$isAdmin = $user !== null && $this->groupManager->isAdmin($user->getUID());
		$groups = $user === null ? [] : $this->groupManager->getUserGroupIds($user);
		$role = $user === null
			? [
				'id' => Role::NONE, 'name' => '未登录', 'level' => 0, 'scope' => 'none', 'duty' => '',
				'dept3' => '', 'dept2' => '', 'scopeLabel' => '无', 'label' => '未登录', 'uid' => '',
				'displayName' => '', 'deptLabel' => '', 'hint' => '未登录',
				'can' => ['team' => false, 'create' => false, 'edit' => 'none', 'delete' => false, 'configure' => false],
			]
			: Role::context($groups, $isAdmin, $this->roleStore->forUser($user->getUID()));
		$role['uid'] = $user?->getUID() ?? '';
		$role['displayName'] = $user?->getDisplayName() ?? '';
		$role['hint'] = Role::scopeHint($role);
		$access = $this->access();

		return [
			'page' => $page,
			'allowed' => $access['allowed'],
			'excluded' => $access['excluded'],
			'isManager' => !empty($role['can']['team']),
			'uid' => $user?->getUID() ?? '',
			'displayName' => $user?->getDisplayName() ?? '',
			'weekKey' => Week::current(),
			'weekLabel' => Week::label(Week::current()),
			'org' => Org::toJson(),
			'myDept3' => $role['dept3'],
			'myDept2' => $role['dept2'],
			'myDeptLabel' => $role['deptLabel'],
			'myRole' => $role,
			// 岗位目录（含权限位明细）只随管理视角下发；普通员工页面不再携带 data-roles
			'roles' => !empty($role['can']['team']) ? Role::catalog() : [],
			'canTeam' => !empty($role['can']['team']),
			'canCreate' => !empty($role['can']['create']),
			'canConfigure' => !empty($role['can']['configure']),
			'canEditRoles' => $isAdmin,
			'isAdmin' => $isAdmin,
			'creditDept' => Settings::creditDept(),
			'urls' => [
				'dashboard' => $this->urlGenerator->linkToRoute('reports.page.overview'),
				'reports' => $this->urlGenerator->linkToRoute('reports.page.report'),
				'projects' => $this->urlGenerator->linkToRoute('reports.page.projects'),
				'team' => $this->urlGenerator->linkToRoute('reports.page.team'),
				'settings' => $this->urlGenerator->linkToRoute('reports.page.settings'),
			],
		];
	}

	/**
	 * 应用根路径：统一跳转到概览页，保证 /apps/reports/ 始终可用。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): RedirectResponse {
		return new RedirectResponse($this->urlGenerator->linkToRoute('reports.page.overview'));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function overview(): TemplateResponse {
		return new TemplateResponse(Application::APP_ID, 'main', $this->baseParams('dashboard'));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function report(): TemplateResponse {
		return new TemplateResponse(Application::APP_ID, 'main', $this->baseParams('reports'));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function projects(): TemplateResponse {
		return new TemplateResponse(Application::APP_ID, 'main', $this->baseParams('projects'));
	}

	/**
	 * 组织与角色：本部 → 省 → 省内部。
	 * 只收管理视角（canViewTeam），其他人 303 回概览——组织架构在 Nextcloud 用户管理里另可查询。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function team(): TemplateResponse|RedirectResponse {
		$params = $this->baseParams('team');
		if (empty($params['canTeam'])) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('reports.page.overview'));
		}
		return new TemplateResponse(Application::APP_ID, 'main', $params);
	}

	/**
	 * 组织与岗位设置：部门树、组名映射可视化配置。
	 * 只有系统管理员与总经理/助理能进，其他人 303 回概览。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function settings(): TemplateResponse|RedirectResponse {
		$params = $this->baseParams('settings');
		if (empty($params['canConfigure'])) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('reports.page.overview'));
		}
		return new TemplateResponse(Application::APP_ID, 'main', $params);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function project(int $id): TemplateResponse {
		$params = $this->baseParams('project');
		// 页面壳只带 id，项目内容由前端调 /api/v1/project/{id} 拉取（权限在接口层判断）
		$params['projectId'] = $id;
		return new TemplateResponse(Application::APP_ID, 'main', $params);
	}
}
