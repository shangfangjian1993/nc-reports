/** 应用入口点 - 初始化所有模块 */

import { initWizard } from './components/wizard';
import { initHistory } from './components/history';
import { toast, initToastStyles } from './utils/toast';
import { initToastStyles as initToastStylesAlias } from './utils/toast';

/** 全局错误捕获上报 */
function setupGlobalErrorReporting(): void {
  const sentryDsn = (window as Window & { SENTRY_DSN?: string }).SENTRY_DSN;
  if (!sentryDsn) return;

  // 使用 const 断言让 TypeScript 知道这是非空字符串
  const dsn: string = sentryDsn;

  function reportError(err: Error | null, source: string): void {
    if (!err) return;
    console.error(err);
    const mrfEl = document.querySelector('#mrf') as HTMLElement | null;
    fetch(dsn, {
      method: 'POST',
      body: JSON.stringify({
        err: err.stack || err.message || String(err),
        src: source,
        u: mrfEl?.dataset?.uid || '',
        url: location.href,
        ua: navigator.userAgent,
      }),
      keepalive: true,
    }).catch(() => {});
  }

  window.addEventListener('error', (e) => reportError(e.error, 'global'));
  window.addEventListener('unhandledrejection', (e) => reportError(e.reason instanceof Error ? e.reason : new Error(String(e.reason)), 'promise'));
}

/** DOM 就绪后初始化 */
document.addEventListener('DOMContentLoaded', () => {
  // 初始化 Toast 样式
  initToastStyles();

  // 全局错误上报
  setupGlobalErrorReporting();

  // 初始化向导
  initWizard();

  // 初始化历史/回收站
  initHistory();

  // 标记应用就绪
  document.documentElement.classList.add('mrf-ready');
});

/** 导出供调试用 */
declare global {
  interface Window {
    __MRF_DEBUG__: {
      getState: () => unknown;
      toast: typeof import('./utils/toast').toast;
    };
  }
  interface ImportMetaEnv {
    readonly DEV: boolean;
  }
  interface ImportMeta {
    readonly env: ImportMetaEnv;
  }
}

if (import.meta.env?.DEV) {
  window.__MRF_DEBUG__ = {
    getState: () => import('./state/store').then((m) => m.getState()),
    toast,
  };
}