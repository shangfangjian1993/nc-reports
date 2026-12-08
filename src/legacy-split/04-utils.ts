// @ts-nocheck




import { num } from '../utils/format';
import { esc } from '../utils/helpers';
import { url } from '../utils/url';
import { kpiNum } from '../utils/ui';
import { view } from './01-shell';

export { url, kpiNum };
import { start } from './17-boot';
export function setToolbar(title?: any, meta?: any, actionLabel?: any, metaText?: any, midHtml?: any) {
	var start = document.getElementById('mrf-tb-start') as HTMLElement;
	var mid = document.getElementById('mrf-tb-mid') as HTMLElement;
	var end = document.getElementById('mrf-tb-end') as HTMLElement;
	var bar = document.getElementById('mrf-toolbar') as HTMLElement;
	if (!start || !end) {
		return;
	}
	// 页面自带工具栏时（如设置页的 .mrf-sethead）传空，
	// 整个工具栏隐藏，避免叠两层。
	// actionLabel / metaText 为纯文本，内部自动 esc()；
	// midHtml 为工具栏中间的搜索/筛选控件，仅允许已转义的静态片段。
	if (bar) {
		bar.classList.toggle('is-empty',
			!title && !meta && !actionLabel && !metaText && !midHtml);
	}
	// 1.33.6：手机上导航收进抽屉，标题栏得一直告诉用户「现在在哪页」——页面自己不给标题时（设置页），
	// 用左栏当前项的名字补一个，只在窄屏显示（宽屏这行仍按原样隐藏，外观不变）
	var navCur = document.querySelector('#mrf-nav .mrf-nav-nav .mrf-nav-link.is-active .app-navigation-entry__name') as HTMLElement;
	var fallback = !title && navCur ? navCur.textContent.trim() : '';
	start.innerHTML = (title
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
export function api(path?: any, method?: any, body?: any, retried?: any) {
	var opts = {
		method: method || 'GET',
		credentials: 'same-origin',
		headers: { requesttoken: OC.requestToken }
	};
	if (body) {
		(opts.headers as any)['Content-Type'] = 'application/json';
		opts.body = JSON.stringify(body);
	}
	return fetch(OC.generateUrl('/apps/reports' + path), opts).then(function (res?: any) {
		return res.text().then(function (text?: any) {
			var data = null;
			try {
				data = text ? JSON.parse(text) : null;
			} catch (e) {
				data = null;
			}
			if (!res.ok) {
				// 敏感操作需要重新验证密码：弹框 → 验证 → 自动重试一次
				if (res.status === 403 && data && data.error === 'reauth-required' && !retried) {
					return askPassword().then(function (ok?: any) {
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
function askPassword() {
	return new Promise(function (resolve?: any) {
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
		var form = back.querySelector('form') as HTMLElement;
		var msg = back.querySelector('[data-msg]') as HTMLElement;
		function close(v?: any) {
			back.classList.add('is-out');
			document.removeEventListener('keydown', onKey);
			window.setTimeout(function () {
				back.remove();
			}, 160);
			resolve(v);
		}
		back!.querySelector('[data-cancel]').addEventListener('click', function () {
			close(false);
		});
		back.addEventListener('click', function (e?: any) {
			if (e.target === back) {
				close(false);
			}
		});
		form.addEventListener('submit', function (e?: any) {
			e.preventDefault();
			var btn = form.querySelector('button[type="submit"]') as HTMLElement;
			var pwd = form.password.value;
			if (!pwd) {
				return;
			}
			btn.disabled = true;
			msg.textContent = '正在验证…';
			fetch(OC.generateUrl('/apps/reports/api/v1/reauth'), {
				method: 'POST',
				credentials: 'same-origin',
				headers: { requesttoken: OC.requestToken, 'Content-Type': 'application/json' },
				body: JSON.stringify({ password: pwd })
			}).then(function (res?: any) {
				return res.json().then(function (data?: any) {
					if (!res.ok) {
						throw new Error((data && data.message) || ('HTTP ' + res.status));
					}
					close(true);
				});
			}).catch(function (err?: any) {
				btn.disabled = false;
				msg.textContent = err.message || '验证失败';
			});
		});
		// Escape 关闭 + Tab 焦点陷阱（与 confirmDialog 一致）
		function onKey(e?: any) {
			if (e.key === 'Escape') {
				close(false);
				return;
			}
			if (e.key === 'Tab') {
				var focusables = Array.prototype.filter.call(
					form.querySelectorAll('button, input, [href], [tabindex]:not([tabindex="-1"])'),
					function (el?: any) { return !el.disabled && el.offsetParent !== null; }
				);
				if (!focusables.length) {
					return;
				}
				var first = focusables[0];
				var last = focusables[focusables.length - 1];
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
			var inp = form.password;
			if (inp) {
				inp.focus();
			}
		}, 30);
	});
}
/**
 * 页面级加载失败：给一句原因 + 「重试」按钮。
 * 网络抖一下时用户不用手动刷新整个浏览器。
 */
export function loadError(err?: any, retry?: any) {
	var msg = String((err && err.message) || err || '未知错误');
	view.innerHTML = '<div class="mrf-empty mrf-loadfail">'
		+ '<p>加载失败：' + esc(msg) + '</p>'
		+ '<button type="button" class="mrf-btn" data-retry>重试</button>'
		+ '</div>';
	var btn = view.querySelector('[data-retry]') as HTMLElement;
	if (btn && typeof retry === 'function') {
		btn.addEventListener('click', retry);
	}
}
export function toast(message?: any, isError?: any) {
	// 1.33.5：Nextcloud 原生提示条（OCP.Toast = @nextcloud/dialogs 的 showSuccess / showError）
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
