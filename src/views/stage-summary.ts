/** 概览的「阶段分布」面板。 */

import { STAGES } from '../utils/stage';
import { num } from '../utils/format';

export function stageSummary(port: any): string {
	var by = (port && port.byStage) || {};
	var total = 0;
	Object.keys(by).forEach(function (k) {
		total += by[k].count;
	});
	if (!total) {
		return '';
	}
	var html = '<section class="mrf-panel">';
	html += '<div class="mrf-panel-head"><h2>阶段分布</h2></div>';
	// 1.33.7：每行加一条 NC 原生进度条外观的条，长度 = 金额 / 各阶段最大金额
	var maxAmt = 0;
	Object.keys(by).forEach(function (k) {
		maxAmt = Math.max(maxAmt, by[k].count ? (by[k].amount || 0) : 0);
	});
	html += '<div class="mrf-panel-body"><div class="mrf-dist has-bar">';
	STAGES.forEach(function (s) {
		var item = by[s.key];
		if (!item || !item.count) {
			return;
		}
		var pct = maxAmt > 0 ? Math.round((item.amount || 0) / maxAmt * 1000) / 10 : 0;
		html += '<div class="mrf-dist-row is-stage-' + s.key + '"><span>' + s.label + '</span>'
			+ '<b>' + item.count + '</b>'
			+ '<em>' + num(item.amount) + ' 万</em>'
			+ '<span class="mrf-dist-bar" role="presentation"><i style="width:' + pct + '%"></i></span></div>';
	});
	html += '</div></div></section>';
	return html;
}
