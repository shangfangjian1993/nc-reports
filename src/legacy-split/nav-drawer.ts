/**
 * 响应式导航抽屉：宽屏常驻，窄屏（<1024px）收进汉堡菜单。
 * 支持触摸滑动开关、Escape 关闭、N 键切换、焦点管理。
 *
 * 从 01-shell.ts 拆出，由 01-shell 在模块加载时调用 initNavDrawer()。
 */

export function initNavDrawer(): void {
	var nav = document.getElementById('mrf-nav') as HTMLElement | null;
	var btn = document.getElementById('mrf-nav-toggle') as HTMLElement | null;
	var content = document.getElementById('mrf-nav-content') as HTMLElement | null;
	if (!nav || !btn || !content || !window.matchMedia) {
		return;
	}
	var mq = window.matchMedia('(max-width: 1023px)');
	var open = false;

	function apply() {
		var mobile = mq.matches;
		var shown = !mobile || open;
		nav!.classList.toggle('mrf-nav--open', mobile && open);
		nav!.classList.toggle('app-navigation--close', !shown);
		btn!.setAttribute('aria-expanded', shown ? 'true' : 'false');
		var label = shown ? '关闭导航' : '打开导览[n]';
		btn!.setAttribute('aria-label', label);
		btn!.setAttribute('title', label);
		if (shown) {
			content!.removeAttribute('inert');
			content!.removeAttribute('aria-hidden');
			(content as any).inert = false;
		} else {
			content!.setAttribute('inert', '');
			content!.setAttribute('aria-hidden', 'true');
			(content as any).inert = true;
		}
	}
	function setOpen(v: boolean) {
		open = !!v;
		apply();
	}

	btn.addEventListener('click', function (e) {
		e.stopPropagation();
		setOpen(!open);
	});
	Array.prototype.forEach.call(nav.querySelectorAll('.mrf-nav-link'), function (a: HTMLElement) {
		a.addEventListener('click', function () {
			if (mq.matches) {
				setOpen(false);
			}
		});
	});
	document.addEventListener('click', function (e: MouseEvent) {
		if (mq.matches && open && !nav!.contains(e.target as Node)) {
			setOpen(false);
		}
	});
	document.addEventListener('keydown', function (e: KeyboardEvent) {
		if (!mq.matches) {
			return;
		}
		if (e.key === 'Escape' && open && !document.querySelector('.mrf-dialog-back')) {
			setOpen(false);
			btn!.focus();
			return;
		}
		var t = e.target as HTMLElement | null;
		var typing = t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName));
		if ((e.key === 'n' || e.key === 'N') && !typing && !e.ctrlKey && !e.metaKey && !e.altKey
			&& !document.querySelector('.mrf-dialog-back')) {
			setOpen(!open);
		}
	});

	function inXScroll(el: HTMLElement | null): boolean {
		for (var n = el; n && n !== document.body; n = n.parentElement) {
			if (n.scrollWidth > n.clientWidth + 1) {
				var ox = window.getComputedStyle(n).overflowX;
				if (ox === 'auto' || ox === 'scroll') {
					return true;
				}
			}
		}
		return false;
	}
	var sx: number | null = null;
	var sy = 0;
	var sScroll = false;
	document.addEventListener('touchstart', function (e: TouchEvent) {
		if (!mq.matches || e.touches.length !== 1) {
			sx = null;
			return;
		}
		sx = e.touches[0]!.clientX;
		sy = e.touches[0]!.clientY;
		sScroll = inXScroll(e.target as HTMLElement | null);
	}, { passive: true });
	document.addEventListener('touchend', function (e: TouchEvent) {
		if (sx === null || !e.changedTouches.length) {
			return;
		}
		var dx = e.changedTouches[0]!.clientX - sx;
		var dy = e.changedTouches[0]!.clientY - sy;
		var startX = sx;
		sx = null;
		if (Math.abs(dx) < 70 || Math.abs(dx) < Math.abs(dy)) {
			return;
		}
		if (dx > 0 && !open && startX < 150 && !sScroll) {
			setOpen(true);
		} else if (dx < 0 && open) {
			setOpen(false);
		}
	}, { passive: true });

	var onChange = function () {
		open = false;
		apply();
	};
	if (mq.addEventListener) {
		mq.addEventListener('change', onChange);
	} else if ((mq as any).addListener) {
		(mq as any).addListener(onChange);
	}
	apply();
}
