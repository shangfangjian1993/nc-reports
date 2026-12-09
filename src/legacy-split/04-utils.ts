import { esc } from '../utils/helpers';
import { url } from '../utils/url';
import { kpiNum } from '../utils/ui';
import { view } from './01-shell';

export { url, kpiNum };

const API_BASE = '/apps/reports';

export function setToolbar(title?: string, meta?: string, actionLabel?: string, metaText?: string, midHtml?: string): void {
	var tbStart = document.getElementById('mrf-tb-start') as HTMLElement | null;
	var mid = document.getElementById('mrf-tb-mid') as HTMLElement | null;
	var end = document.getElementById('mrf-tb-end') as HTMLElement | null;
	var bar = document.getElementById('mrf-toolbar') as HTMLElement | null;
	if (!tbStart || !end) {
		return;
	}
	if (bar) {
		bar.classList.toggle('is-empty',
			!title && !meta && !actionLabel && !metaText && !midHtml);
	}
	var navCur = document.querySelector('#mrf-nav .mrf-nav-nav .mrf-nav-link.is-active .app-navigation-entry__name') as HTMLElement | null;
	var fallback = !title && navCur ? (navCur.textContent || '').trim() : '';
	tbStart.innerHTML = (title
		? '<span class="mrf-toolbar-title">' + esc(title) + '</span>'
		: (fallback ? '<span class="mrf-toolbar-title mrf-only-narrow">' + esc(fallback) + '</span>' : ''))
		+ (meta ? '<span class="mrf-toolbar-meta">' + esc(meta) + '</span>' : '')
		+ (metaText ? '<span class="mrf-toolbar-meta">' + esc(metaText) + '</span>' : '');
	if (mid) {
		mid.innerHTML = midHtml || '';
	}
	end.innerHTML = (actionLabel
		? '<button type="button" class="mrf-btn sm" data-toolbar-action>' + esc(actionLabel) + '</button>'
		: '');
}

export function api(path: string, method?: string, body?: Record<string, unknown> | null, retried?: boolean): Promise<any> {
	if (typeof OC === 'undefined' || !OC.requestToken) {
		return Promise.reject(new Error('Nextcloud 框架未加载，请刷新页面'));
	}
	var opts: RequestInit = {
		method: method || 'GET',
		credentials: 'same-origin',
		headers: { requesttoken: OC.requestToken as string }
	};
	if (body) {
		(opts.headers as Record<string, string>)['Content-Type'] = 'application/json';
		opts.body = JSON.stringify(body);
	}
	return fetch(OC.generateUrl(API_BASE + path), opts).then(function (res) {
		return res.text().then(function (text) {
			var data: any = null;
			try {
				data = text ? JSON.parse(text) : null;
			} catch (e) {
				data = null;
			}
			if (!res.ok) {
				if (res.status === 403 && data && data.error === 'reauth-required' && !retried) {
					return askPassword().then(function (ok) {
						if (!ok) {
							throw new Error('已取消');
						}
						return api(path, method, body, true);
					});
				}
				var detail = data && Array.isArray(data.messages) && data.messages.length
					? data.messages.join('；')
					: (data && (data.error || data.message));
				throw new Error(detail || ('HTTP ' + res.status));
			}
			return data;
		});
	});
}

function askPassword(): Promise<boolean> {
	return new Promise(function (resolve) {
		var back = document.createElement('div');
		back.className = 'mrf-dialog-back';
		back.innerHTML = '<form class="mrf-dialog" role="dialog" aria-modal="true">'
			+ '<h3>确认身份</h3>'
			+ '<p>这个操作会改配置或删除数据，请再输入一次登录密码。</p>'
			+ '<input type="password" name="password" autocomplete="current-password" placeholder="登录密码" required>'
			+ '<p class="mrf-hint" data-msg></p>'
			+ '<div class="mrf-dialog-foot">'
			+ '<button type="button" class="mrf-btn ghost" data-cancel>取消</button>'
			+ '<button type="submit" class="mrf-btn">确认</button>'
			+ '</div></form>';
		document.body.appendChild(back);
		var form = back.querySelector('form') as HTMLFormElement;
		var msg = back.querySelector('[data-msg]') as HTMLElement;
		function close(v: boolean) {
			back.classList.add('is-out');
			document.removeEventListener('keydown', onKey);
			window.setTimeout(function () {
				back.remove();
			}, 160);
			resolve(v);
		}
		back.querySelector('[data-cancel]')!.addEventListener('click', function () {
			close(false);
		});
		back.addEventListener('click', function (e) {
			if (e.target === back) {
				close(false);
			}
		});
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var btn = form.querySelector('button[type="submit"]') as HTMLButtonElement;
			var pwd = (form.elements.namedItem('password') as HTMLInputElement).value;
			if (!pwd) {
				return;
			}
			btn.disabled = true;
			msg.textContent = '正在验证…';
			fetch(OC.generateUrl(API_BASE + '/api/v1/reauth'), {
				method: 'POST',
				credentials: 'same-origin',
				headers: { requesttoken: OC.requestToken as string, 'Content-Type': 'application/json' },
				body: JSON.stringify({ password: pwd })
			}).then(function (res) {
				return res.json().then(function (data: any) {
					if (!res.ok) {
						throw new Error((data && data.message) || ('HTTP ' + res.status));
					}
					close(true);
				});
			}).catch(function (err: Error) {
				btn.disabled = false;
				msg.textContent = err.message || '验证失败';
			});
		});
		function onKey(e: KeyboardEvent) {
			if (e.key === 'Escape') {
				close(false);
				return;
			}
			if (e.key === 'Tab') {
				var focusables = Array.prototype.filter.call(
					form.querySelectorAll('button, input, [href], [tabindex]:not([tabindex="-1"])'),
					function (el: HTMLElement) { return !(el as HTMLButtonElement).disabled && el.offsetParent !== null; }
				) as HTMLElement[];
				if (!focusables.length) {
					return;
				}
				var first = focusables[0]!;
				var last = focusables[focusables.length - 1]!;
				var active = document.activeElement;
				if (e.shiftKey && active === first) {
					e.preventDefault();
					last.focus();
				} else if (!e.shiftKey && active === last) {
					e.preventDefault();
					first.focus();
				}
			}
		}
		document.addEventListener('keydown', onKey);
		window.setTimeout(function () {
			var inp = form.elements.namedItem('password') as HTMLInputElement | null;
			if (inp) {
				inp.focus();
			}
		}, 30);
	});
}

export function loadError(err: unknown, retry?: () => void): void {
	var msg = String((err instanceof Error && err.message) || err || '未知错误');
	if (!view) { return; }
	view.innerHTML = '<div class="mrf-empty mrf-loadfail">'
		+ '<p>加载失败：' + esc(msg) + '</p>'
		+ '<button type="button" class="mrf-btn" data-retry>重试</button>'
		+ '</div>';
	var btn = view.querySelector('[data-retry]') as HTMLElement | null;
	if (btn && typeof retry === 'function') {
		btn.addEventListener('click', retry);
	}
}

export function toast(message: string, isError?: boolean): void {
	if (window.OCP && window.OCP.Toast) {
		try {
			if (isError) {
				window.OCP.Toast.error(String(message));
			} else {
				window.OCP.Toast.success(String(message));
			}
			return;
		} catch (e) {
			// 退回自绘
		}
	}
	var el = document.createElement('div');
	el.className = 'mrf-toast' + (isError ? ' is-error' : '');
	el.textContent = message;
	document.body.appendChild(el);
	window.setTimeout(function () {
		el.classList.add('is-out');
		window.setTimeout(function () {
			el.remove();
		}, 220);
	}, 2200);
}
