// @ts-nocheck
// 迁移中：本模块是从单文件 JS 原样拆出来的，参数已补显式注解，
// 但内部仍有大量动态用法未类型化。逐个模块收紧后再删掉这行。
/**
 * 由 src/legacy/app.js 拆分生成（16-motion）。
 * 行为与拆分前一致；类型标注待后续逐步补。
 */




import { num } from '../utils/format';
import { view } from './01-shell';
import { start } from './17-boot';
export var REDUCE = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
function countUp(el?: any) {
	var node = el.firstChild;
	if (!node || node.nodeType !== 3) {
		return;
	}
	var raw = node.nodeValue;
	var m = /^(\s*)([\d,]+)([\s\S]*)$/.exec(raw);
	if (!m) {
		return;
	}
	var target = parseInt(m![2].replace(/,/g, ''), 10);
	if (!isFinite(target) || target < 100) {
		return;
	}
	var start = 0;
	var dur = 520;
	node.nodeValue = m[1] + '0' + m[3];
	function frame(now?: any) {
		if (!start) {
			start = now;
		}
		var p = Math.min(1, (now - start) / dur);
		var eased = 1 - Math.pow(1 - p, 3);
		node.nodeValue = m![1] + num(Math.round(target * eased)) + m![3];
		if (p < 1) {
			window.requestAnimationFrame(frame);
		} else {
			node.nodeValue = raw;
		}
	}
	window.requestAnimationFrame(frame);
}
export function decorateView() {
	if (REDUCE) {
		return;
	}
	Array.prototype.forEach.call(view.children, function (el?: any, i?: any) {
		el.style.setProperty('--i', String(Math.min(i, 6)));
	});
	view.classList.add('is-enter');

	view.querySelectorAll('.mrf-kpi > b, .mrf-setstats b, .mrf-sumbar b').forEach(countUp);

	view.querySelectorAll('.mrf-bar i').forEach(function (bar?: any) {
		var target = bar.style.width;
		if (!target) {
			return;
		}
		bar.style.width = '0%';
		window.requestAnimationFrame(function () {
			window.requestAnimationFrame(function () {
				bar.style.width = target;
			});
		});
	});

	// 动画结束后摘掉标记，后续局部重绘不再整页闪一下
	window.setTimeout(function () {
		view.classList.remove('is-enter');
	}, 900);
}
