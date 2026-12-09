import { CAN, root, state, view } from './01-shell';
import { renderDashboard } from './06-dashboard';
import { renderReports } from './08-weekly-report';
import { renderProjects } from './10-project-list';
import { renderProject } from './11-project-detail';
import { renderTeam } from './12-team';
import { renderSettings } from './14-settings';
import { syncSetHead } from './15-members';
import { decorateView } from './16-motion';

export function init(): void {
	if (!root) {
		return;
	}
	const v = view;
	if (!v) {
		return;
	}
	state.manager = CAN.team;
	state.teamWeek = (function () {
		var w = new URLSearchParams(window.location.search).get('week') || '';
		return /^\d{4}-W\d{2}$/.test(w) ? w : '';
	})();
	window.addEventListener('resize', function () {
		if (state.page === 'settings') {
			syncSetHead();
		}
	});
	if (window.MutationObserver) {
		var entered = false;
		var observer = new MutationObserver(function () {
			if (entered || v.querySelector('.mrf-loading')) {
				return;
			}
			entered = true;
			decorateView();
		});
		observer.observe(v, { childList: true });
	}
	start();
}

const ROUTES: Record<string, () => void> = {
	dashboard: renderDashboard,
	reports: renderReports,
	projects: renderProjects,
	project: () => renderProject(state.projectId),
	team: renderTeam,
	settings: renderSettings,
};

export function start(): void {
	const route = ROUTES[state.page];
	if (route) {
		route();
	}
}
