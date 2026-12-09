import { num } from '../utils/format';
import { view } from './01-shell';

export const REDUCE: boolean = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

function countUp(el: Element): void {
	const node = el.firstChild;
	if (!node || node.nodeType !== 3) {
		return;
	}
	const raw = node.nodeValue || '';
	const m = /^(\s*)([\d,]+)([\s\S]*)$/.exec(raw);
	if (!m) {
		return;
	}
	const target = parseInt(m[2]!.replace(/,/g, ''), 10);
	if (!isFinite(target) || target < 100) {
		return;
	}
	let startTime = 0;
	const dur = 520;
	node.nodeValue = m[1] + '0' + m[3];
	function frame(now: number): void {
		if (!startTime) {
			startTime = now;
		}
		const p = Math.min(1, (now - startTime) / dur);
		const eased = 1 - Math.pow(1 - p, 3);
		node!.nodeValue = m![1] + num(Math.round(target * eased)) + m![3];
		if (p < 1) {
			window.requestAnimationFrame(frame);
		} else {
			node!.nodeValue = raw;
		}
	}
	window.requestAnimationFrame(frame);
}

export function decorateView(): void {
	const v = view;
	if (REDUCE || !v) {
		return;
	}
	Array.prototype.forEach.call(v.children, function (el: HTMLElement, i: number) {
		el.style.setProperty('--i', String(Math.min(i, 6)));
	});
	v.classList.add('is-enter');

	v.querySelectorAll('.mrf-kpi > b, .mrf-setstats b, .mrf-sumbar b').forEach(countUp);

	v.querySelectorAll<HTMLElement>('.mrf-bar i').forEach(function (bar) {
		const target = bar.style.width;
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

	window.setTimeout(function () {
		v.classList.remove('is-enter');
	}, 900);
}
