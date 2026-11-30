<?php

declare(strict_types=1);

namespace OCA\MsflReport\Controller;

use OCA\MsflReport\AppInfo\Application;
use OCA\MsflReport\Db\ProjectMapper;
use OCA\MsflReport\Service\Org;
use OCA\MsflReport\Service\Role;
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
		private ProjectMapper $projectMapper,
	) {
		parent::__construct($appName, $request);
	}

	private function isStaff(): bool {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return false;
		}
		$uid = $user->getUID();
		if ($this->groupManager->isAdmin($uid)) {
			return true;
		}
		$mine = array_map([Settings::class, 'norm'], $this->groupManager->getUserGroupIds($user));
		foreach (Settings::staffGroups() as $group) {
			if (in_array(Settings::norm($group), $mine, true)) {
				return true;
			}
		}
		return false;
	}

	private function baseParams(string $page): array {
		$user = $this->userSession->getUser();
		$groups = $user === null ? [] : $this->groupManager->getUserGroupIds($user);
		$gmGroup = Role::groupOf('gm');
		if ($user !== null && $this->groupManager->isAdmin($user->getUID()) && $gmGroup !== ''
			&& !in_array(Settings::norm($gmGroup), array_map([Settings::class, 'norm'], $groups), true)) {
			$groups[] = $gmGroup;
		}
		$role = $user === null
			? [
				'id' => Role::NONE, 'name' => '未登录', 'level' => 0, 'scope' => 'none', 'duty' => '',
				'dept3' => '', 'dept2' => '', 'scopeLabel' => '无', 'label' => '未登录', 'uid' => '',
				'displayName' => '', 'deptLabel' => '', 'hint' => '未登录',
				'can' => ['team' => false, 'create' => false, 'edit' => 'none', 'delete' => false, 'review' => false],
			]
			: Role::context($groups);
		$role['uid'] = $user?->getUID() ?? '';
		$role['displayName'] = $user?->getDisplayName() ?? '';
		$role['hint'] = Role::scopeHint($role);
		$canConfigure = $user !== null && (
			$this->groupManager->isAdmin($user->getUID())
			|| in_array($role['id'], ['gm', 'gm_assist'], true)
		);

		return [
			'page' => $page,
			'allowed' => $this->isStaff(),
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
			'roles' => Role::catalog(),
			'groupPlan' => Role::groupPlan(),
			'canReview' => !empty($role['can']['review']),
			'canTeam' => !empty($role['can']['team']),
			'canCreate' => !empty($role['can']['create']),
			'canConfigure' => $canConfigure,
			'isAdmin' => $user !== null && $this->groupManager->isAdmin($user->getUID()),
			'urls' => [
				'dashboard' => $this->urlGenerator->linkToRoute('reports.page.overview'),
				'reports' => $this->urlGenerator->linkToRoute('reports.page.report'),
				'projects' => $this->urlGenerator->linkToRoute('reports.page.projects'),
				'team' => $this->urlGenerator->linkToRoute('reports.page.team'),
				'review' => $this->urlGenerator->linkToRoute('reports.page.review'),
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
	 * 组织与角色：本部 → 省 → 省内部 → 信审团队。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function team(): TemplateResponse {
		return new TemplateResponse(Application::APP_ID, 'main', $this->baseParams('team'));
	}

	/**
	 * 信审工作台：只有带信审权限的角色能进。
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function review(): TemplateResponse|RedirectResponse {
		$params = $this->baseParams('review');
		if (empty($params['canReview'])) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('reports.page.overview'));
		}
		return new TemplateResponse(Application::APP_ID, 'main', $params);
	}

	/**
	 * 组织与岗位设置：部门树、组名映射可视化配置。
	 * 只有管理员与总经理/助理能进，其他人 303 回概览。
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
	public function project(int $id): TemplateResponse {		$params = $this->baseParams('project');
		$params['projectId'] = $id;
		$project = $this->projectMapper->findById($id);
		$params['projectName'] = $project?->getName() ?? '';
		return new TemplateResponse(Application::APP_ID, 'main', $params);
	}
}
