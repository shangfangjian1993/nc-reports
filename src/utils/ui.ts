/** 通用 UI 片段（纯函数，返回 HTML 字符串）。
 *
 * 从 legacy 原样搬来：转义口径、空值处理都不要改。
 */

import { esc } from './helpers';
import { num } from './format';

export function emptyState(title: string, desc?: string, actionLabel?: string): string {
	var html = '<div class="mrf-empty-state">'
		+ '<div class="mrf-empty-mark" aria-hidden="true">∅</div>'
		+ '<b>' + esc(title) + '</b>'
		+ (desc ? '<p>' + esc(desc) + '</p>' : '');
	if (actionLabel) {
		html += '<div class="mrf-empty-act"><button type="button" class="mrf-btn" data-empty-action>' + esc(actionLabel) + '</button></div>';
	}
	html += '</div>';
	return html;
}

export function pagerHtml(page: number, pages: number, total: number, unit: string, attr: string): string {
	if (pages <= 1) {
		return '';
	}
	return '<div class="mrf-pager">'
		+ '<button type="button" class="mrf-btn ghost sm" data-' + attr + '="1"'
		+ (page <= 1 ? ' disabled' : '') + '>上一页</button>'
		+ '<span>第 ' + page + ' / ' + pages + ' 页 · 共 ' + total + ' ' + unit + '</span>'
		+ '<button type="button" class="mrf-btn ghost sm" data-' + attr + '="' + (page + 1) + '"'
		+ (page >= pages ? ' disabled' : '') + '>下一页</button>'
		+ '</div>';
}

export function sortBarHtml(defs: Array<{ key: string; label: string }>, current: string, attr: string): string {
	var html = '<div class="mrf-sortbar">';
	defs.forEach(function (d) {
		html += '<button type="button" class="mrf-fbtn' + (current === d.key ? ' is-on' : '') + '"'
			+ ' data-' + attr + '="' + d.key + '">' + esc(d.label) + '</button>';
	});
	return html + '</div>';
}

export function splitRows(text?: string | null): string[][] {
	var out: string[][] = [];
	String(text || '').split(/\r?\n/).forEach(function (line) {
		var s = line.replace(/^\s*[-*·•]\s*/, '').trim();
		if (!s) {
			return;
		}
		if (s.indexOf('\t') >= 0) {
			out.push(s.split('\t'));
		} else if (/\s+[\/／]\s+/.test(s)) {
			out.push(s.split(/\s+[\/／]\s+/));
		} else {
			out.push([s]);
		}
	});
	return out;
}

export function delta(cur: number | string, prev: number | string, unit?: string): string {
	cur = Number(cur || 0);
	prev = Number(prev || 0);
	var diff = cur - prev;
	var cls = 'flat';
	if (diff > 0) {
		cls = 'up';
	} else if (diff < 0) {
		cls = 'down';
	}
	var pct = prev === 0 ? null : Math.round(diff * 100 / Math.abs(prev));
	var text = pct === null
		? (diff === 0 ? '持平' : (diff > 0 ? '+' : '') + num(diff))
		: (diff > 0 ? '+' : '') + pct + '%';
	var label = diff === 0 ? '与上周持平'
		: (diff > 0 ? '较上周增加 ' : '较上周减少 ') + num(Math.abs(diff)) + (unit || '');
	return '<span class="mrf-delta ' + cls + '" title="' + esc(label) + '" aria-label="' + esc(label) + '">'
		+ esc(text) + '</span>';
}

export function kpiNum(value: unknown, unit?: string): string {
	var v = Number(value || 0);
	if (!v) {
		return '<b class="is-empty">—</b>';
	}
	return '<b>' + num(v) + (unit ? '<small>' + unit + '</small>' : '') + '</b>';
}
