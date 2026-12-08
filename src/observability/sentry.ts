/**
 * Sentry 前端错误上报。
 *
 * DSN 由 main.php 注入到 window.SENTRY_DSN（没配置就完全不上报）。
 *
 * 这个模块必须在 legacy 应用之前 import：ES 模块按 import 顺序求值，
 * 先初始化 Sentry，应用启动阶段的错误才能被捕获。
 */
import * as Sentry from '@sentry/browser';

declare global {
	interface Window {
		SENTRY_DSN?: string;
	}
}

/** 当前登录人（#mrf 上的 data-uid），用于在 Sentry 里定位到人 */
function currentUid(): string {
	const el = document.querySelector('#mrf') as HTMLElement | null;
	return el?.dataset?.uid || '';
}

const dsn = typeof window === 'undefined' ? '' : (window.SENTRY_DSN || '');

if (dsn) {
	Sentry.init({
		dsn,
		// 只收错误，不做性能采样
		tracesSampleRate: 0,
		// 浏览器插件 / 布局抖动产生的噪音
		ignoreErrors: [
			'ResizeObserver loop limit exceeded',
			'ResizeObserver loop completed with undelivered notifications',
		],
		beforeSend(event) {
			const uid = currentUid();
			if (uid) {
				event.user = { id: uid };
			}
			return event;
		},
	});
}

export { Sentry };
