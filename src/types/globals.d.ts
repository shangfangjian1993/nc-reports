/**
 * Nextcloud 页面注入的全局对象（手写 TS 用）。
 *
 * legacy 区域的宽松声明在 src/legacy-split/legacy-globals.d.ts，
 * 不要合并到这里，否则会削弱严格检查。
 */

declare const OC: {
	generateUrl(path: string): string;
	requestToken?: string;
	[key: string]: unknown;
};

interface Window {
	Sentry?: { captureException(err: unknown): void };
	OCP?: { Toast?: { success(msg: string): void; error(msg: string): void } };
}
