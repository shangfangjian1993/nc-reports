/* 溢出探针：找出横向溢出的元素，并报告网格列数。
   改样式后跑一遍，确认没有 OVF。 */
(function () {
	'use strict';
	if (!new URLSearchParams(location.search).get('probe')) {
		return;
	}
	function run() {
		var out = [];
		var root = document.getElementById('mrf');
		if (!root) {
			return;
		}
		var de = document.documentElement;
		var vw = de.clientWidth;
		out.push('viewport=' + vw + ' inner=' + window.innerWidth
			+ ' docScroll=' + de.scrollWidth + ' mrfW=' + Math.round(root.getBoundingClientRect().width));

		// 文档级横向滚动
		if (de.scrollWidth > vw + 1) {
			out.push('OVF-DOC +' + Math.round(de.scrollWidth - vw));
			var wide = [];
			document.querySelectorAll('body *').forEach(function (el) {
				var r = el.getBoundingClientRect();
				if (r.right > vw + 1) {
					wide.push((el.className || el.tagName) + ' right=' + Math.round(r.right));
				}
			});
			wide.slice(0, 6).forEach(function (w) {
				out.push('   > ' + w);
			});
		}

		// 面板内部溢出（内容比容器宽）
		var worst = 0;
		document.querySelectorAll('#mrf *').forEach(function (el) {
			if (el.scrollWidth <= el.clientWidth + 1 || el.clientWidth <= 0) {
				return;
			}
			// overflow hidden/clip 的元素是有意截断的，不算溢出
			var ox = window.getComputedStyle(el).overflowX;
			if (ox === 'hidden' || ox === 'clip' || ox === 'auto' || ox === 'scroll') {
				return;
			}
			// 溢出是不是只由 fixed 定位的后代（如手机端向导底栏）造成的：
			// fixed 元素贴的是视口，不是这个容器，视觉上没有溢出，不算
			// 超出的后代如果本身在 fixed 定位的祖先里（如手机端向导底栏的按钮），
			// 它贴的是视口，不是这个容器，视觉上没有溢出
			var er = el.getBoundingClientRect();
			var realOver = false;
			el.querySelectorAll('*').forEach(function (d) {
				var dr = d.getBoundingClientRect();
				if (dr.width === 0 || dr.right <= er.right + 1) return;
				var n = d, inFixed = false;
				while (n && n !== el) {
					if (window.getComputedStyle(n).position === 'fixed') { inFixed = true; break; }
					n = n.parentElement;
				}
				if (!inFixed) realOver = true;
			});
			if (!realOver) {
				return;
			}
			var over = el.scrollWidth - el.clientWidth;
			if (over > worst) {
				worst = over;
			}
			out.push('OVF ' + (el.className || el.tagName) + ' +' + Math.round(over)
				+ ' (scroll ' + el.scrollWidth + ' > client ' + el.clientWidth + ')');
		});
		if (worst === 0) {
			out.push('OK-no-overflow');
		}

		['mrf-kpis', 'mrf-metrics', 'mrf-wizard-steps', 'mrf-three'].forEach(function (cls) {
			var el = document.querySelector('.' + cls);
			if (!el) {
				return;
			}
			var cols = window.getComputedStyle(el).gridTemplateColumns;
			out.push('GRID ' + cls + ' cols=' + (cols ? cols.split(' ').length : '?'));
		});

		var box = document.createElement('pre');
		box.id = 'mrf-probe';
		box.style.cssText = 'position:fixed;left:0;bottom:0;z-index:99999;background:rgba(0,0,0,.82);color:#0f0;'
			+ 'font:12px/1.5 monospace;padding:8px;margin:0;max-width:100%;white-space:pre-wrap';
		box.textContent = out.join('\n');
		document.body.appendChild(box);
	}
	if (document.readyState === 'complete') {
		setTimeout(run, 300);
	} else {
		window.addEventListener('load', function () { setTimeout(run, 300); });
	}
})();
