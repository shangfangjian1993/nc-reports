import { esc } from '../utils/helpers';

interface DialogInput {
	label?: string;
	placeholder?: string;
	required?: boolean;
	requiredText?: string;
	name?: string;
}

interface DialogOptions {
	title?: string;
	body?: string;
	okText?: string;
	cancelText?: string;
	danger?: boolean;
	input?: DialogInput;
}

interface ToastActionOptions {
	actionText?: string;
	onAction?: () => void;
	error?: boolean;
	ms?: number;
}

export function confirmDialog(opt?: DialogOptions): Promise<false | true | Record<string, string>> {
	opt = opt || {};
	return new Promise(function (resolve) {
		var back = document.createElement('div');
		back.className = 'mrf-dialog-back';
		var fieldHtml = '';
		if (opt.input) {
			fieldHtml = '<label class="mrf-dialog-field">'
				+ '<span>' + esc(opt.input.label || '说明') + '</span>'
				+ '<textarea rows="3" data-input placeholder="' + esc(opt.input.placeholder || '') + '"></textarea>'
				+ '<em class="mrf-dialog-warn" data-warn></em>'
				+ '</label>';
		}
		var titleId = 'mrf-dialog-title-' + Date.now();
		back.innerHTML = '<div class="mrf-dialog" role="dialog" aria-modal="true" aria-labelledby="' + titleId + '">'
			+ '<button type="button" class="mrf-dialog-close" data-cancel aria-label="关闭" title="关闭">'
			+ '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19,6.41L17.59,5L12,10.59L6.41,5L5,6.41L10.59,12L5,17.59L6.41,19L12,13.41L17.59,19L19,17.59L13.41,12L19,6.41Z"/></svg>'
			+ '</button>'
			+ '<h2 class="mrf-dialog-title" id="' + titleId + '">' + esc(opt.title || '确认操作') + '</h2>'
			+ '<div class="mrf-dialog-body">'
			+ (opt.body ? '<p class="mrf-dialog-text">' + esc(opt.body) + '</p>' : '')
			+ fieldHtml
			+ '</div>'
			+ '<div class="mrf-dialog-foot">'
			+ '<button type="button" class="mrf-btn ghost" data-cancel>' + esc(opt.cancelText || '取消') + '</button>'
			+ '<button type="button" class="mrf-btn' + (opt.danger ? ' danger' : '') + '" data-ok>'
			+ esc(opt.okText || '确定') + '</button>'
			+ '</div></div>';
		document.body.appendChild(back);

		function close(v: false | true | Record<string, string>) {
			back.classList.add('is-out');
			window.setTimeout(function () {
				back.remove();
			}, 160);
			document.removeEventListener('keydown', onKey);
			resolve(v);
		}
		function onKey(e: KeyboardEvent) {
			if (e.key === 'Escape') {
				close(false);
				return;
			}
			if (e.key === 'Tab') {
				var focusables = Array.prototype.filter.call(
					back.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'),
					function (el: HTMLElement) { return !(el as HTMLButtonElement).disabled && el.offsetParent !== null; }
				) as HTMLElement[];
				if (!focusables.length) {
					return;
				}
				var first = focusables[0];
				var last = focusables[focusables.length - 1];
				var active = document.activeElement;
				if (e.shiftKey && (active === first || !back.contains(active))) {
					e.preventDefault();
					last.focus();
				} else if (!e.shiftKey && active === last) {
					e.preventDefault();
					first.focus();
				}
			}
		}
		document.addEventListener('keydown', onKey);
		back.querySelector('[data-ok]')!.addEventListener('click', function () {
			var box = back.querySelector('[data-input]') as HTMLTextAreaElement | null;
			if (!box) {
				close(true);
				return;
			}
			var val = box.value.trim();
			if (opt!.input!.required && !val) {
				var warn = back.querySelector('[data-warn]') as HTMLElement | null;
				if (warn) {
					warn.textContent = opt!.input!.requiredText || '这一项必填。';
				}
				box.classList.add('is-bad');
				box.focus();
				return;
			}
			var out: Record<string, string> = {};
			out[opt!.input!.name || 'note'] = val;
			close(out);
		});
		Array.prototype.forEach.call(back.querySelectorAll('[data-cancel]'), function (el: HTMLElement) {
			el.addEventListener('click', function () {
				close(false);
			});
		});
		back.addEventListener('click', function (e) {
			if (e.target === back) {
				close(false);
			}
		});
		window.setTimeout(function () {
			var box = back.querySelector('[data-input]') as HTMLElement | null;
			if (box) {
				box.focus();
				return;
			}
			var ok = back.querySelector('[data-ok]') as HTMLElement | null;
			if (ok) {
				ok.focus();
			}
		}, 30);
	});
}

export function toastAction(message: string, opt?: ToastActionOptions): () => void {
	opt = opt || {};
	if (window.OCP && window.OCP.Toast && typeof (window.OCP.Toast as any).message === 'function') {
		try {
			var node = document.createElement('span');
			node.className = 'mrf-toast-node';
			var txt = document.createElement('span');
			txt.textContent = message;
			node.appendChild(txt);
			var ncToast: any = null;
			var hasAction = opt.actionText && typeof opt.onAction === 'function';
			if (hasAction) {
				var undo = document.createElement('button');
				undo.type = 'button';
				undo.className = 'toast-undo-button';
				undo.textContent = opt.actionText!;
				undo.addEventListener('click', function (ev) {
					ev.stopPropagation();
					opt!.onAction!();
					if (ncToast && ncToast.hideToast) {
						ncToast.hideToast();
					}
				});
				node.appendChild(undo);
			}
			ncToast = (window.OCP.Toast as any).message(node, {
				type: opt.error ? 'toast-error' : (hasAction ? 'toast-undo' : 'toast-success'),
				timeout: opt.ms || (hasAction ? 6000 : 7000)
			});
			return function () {
				if (ncToast && ncToast.hideToast) {
					ncToast.hideToast();
				}
			};
		} catch (e) {
			// 原生接口异常时退回下面的自绘提示条
		}
	}
	var el = document.createElement('div');
	el.className = 'mrf-toast' + (opt.error ? ' is-error' : '') + ' has-action';
	el.innerHTML = '<span>' + esc(message) + '</span>';
	var btn: HTMLButtonElement | null = null;
	if (opt.actionText && typeof opt.onAction === 'function') {
		btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'mrf-toast-action';
		btn.textContent = opt.actionText;
		btn.addEventListener('click', function () {
			opt!.onAction!();
			dismiss();
		});
		el.appendChild(btn);
	}
	var timer: ReturnType<typeof setTimeout>;
	function dismiss() {
		window.clearTimeout(timer);
		el.classList.add('is-out');
		window.setTimeout(function () {
			el.remove();
		}, 220);
	}
	document.body.appendChild(el);
	timer = window.setTimeout(dismiss, opt.ms || (btn ? 6000 : 2200));
	return dismiss;
}
