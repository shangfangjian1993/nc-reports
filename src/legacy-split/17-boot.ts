// @ts-nocheck
// 迁移中：本模块是从单文件 JS 原样拆出来的，参数已补显式注解，
// 但内部仍有大量动态用法未类型化。逐个模块收紧后再删掉这行。
/**
 * 由 src/legacy/app.js 拆分生成（17-boot）。
 * 行为与拆分前一致；类型标注待后续逐步补。
 *
 * init() 按原始顺序执行所有顶层语句（守卫、初始化、start()），
 * 必须在全部模块加载完之后调用（见 src/app.ts）。
 */





import { shared } from '../state/shared';
import { CAN, root, state, view } from './01-shell';
import { renderDashboard } from './06-dashboard';
import { renderReports } from './08-weekly-report';
import { renderProjects } from './10-project-list';
import { renderProject } from './11-project-detail';
import { renderTeam } from './12-team';
import { renderSettings } from './14-settings';
import { syncSetHead } from './15-members';
import { decorateView } from './16-motion';
export function init() {
	if (!root) {
		return;
	}
	if (!view) {
		return;
	}
	state.manager = CAN.team;
	state.teamWeek = (function () {
		var w = new URLSearchParams(window.location.search).get('week') || '';
		return /^\d{4}-W\d{2}$/.test(w) ? w : '';
	})();
	if (window.addEventListener) {
		window.addEventListener('resize', function () {
			if (state.page === 'settings') {
				syncSetHead();
			}
		});
	}
	if (window.MutationObserver) {
		var entered = false;
		var observer = new MutationObserver(function () {
			if (entered || view.querySelector('.mrf-loading') as HTMLElement) {
				return;
			}
			entered = true;
			decorateView();
		});
		observer.observe(view, {childList: true});
	}
	start();
}















export function start() {
	if (state.page === 'dashboard') {
		renderDashboard();
	} else if (state.page === 'reports') {
		renderReports();
	} else if (state.page === 'projects') {
		renderProjects();
	} else if (state.page === 'project') {
		renderProject(state.projectId);
	} else if (state.page === 'team') {
		renderTeam();
	} else if (state.page === 'settings') {
		renderSettings();
	}
}
