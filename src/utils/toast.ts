/** Toast 通知工具 - 替代 app.js 中的 toast() */

type ToastType = 'info' | 'success' | 'warning' | 'error';

interface ToastOptions {
  duration?: number;
  onClose?: () => void;
}

const TOAST_CONTAINER_ID = 'mrf-toast-container';
const DEFAULT_DURATION = 3000;

/** 确保容器存在 */
function getContainer(): HTMLElement {
  let container = document.getElementById(TOAST_CONTAINER_ID);
  if (!container) {
    container = document.createElement('div');
    container.id = TOAST_CONTAINER_ID;
    container.style.cssText = `
      position: fixed;
      bottom: 24px;
      right: 24px;
      z-index: 9999;
      display: flex;
      flex-direction: column;
      gap: 8px;
      pointer-events: none;
      max-width: 360px;
    `;
    document.body.appendChild(container);
  }
  return container;
}

/** 显示 Toast */
export function toast(
  message: string,
  type: ToastType = 'info',
  options: ToastOptions = {}
): { close: () => void } {
  const { duration = DEFAULT_DURATION, onClose } = options;
  const container = getContainer();

  const el = document.createElement('div');
  el.style.cssText = `
    padding: 12px 16px;
    border-radius: 8px;
    box-shadow: 0 4px 16px rgba(0,0,0,.15);
    font-size: 14px;
    line-height: 1.5;
    color: #fff;
    background: ${type === 'error' ? '#b42318' : type === 'warning' ? '#a85b00' : type === 'success' ? '#2f7d4a' : '#00679e'};
    animation: mrf-toast-in .2s ease-out;
    pointer-events: auto;
    cursor: pointer;
  `;
  el.textContent = message;
  el.setAttribute('role', 'alert');
  el.setAttribute('aria-live', 'polite');

  // 点击关闭
  el.addEventListener('click', close);

  container.appendChild(el);

  // 入场动画
  requestAnimationFrame(() => {
    el.style.transform = 'translateX(0)';
    el.style.opacity = '1';
  });

  let closed = false;
  function close() {
    if (closed) return;
    closed = true;
    el.style.transition = 'transform .2s ease-in, opacity .2s ease-in';
    el.style.transform = 'translateX(120%)';
    el.style.opacity = '0';
    setTimeout(() => {
      el.remove();
      onClose?.();
    }, 200);
  }

  // 自动关闭
  let timer: ReturnType<typeof setTimeout>;
  if (duration > 0) {
    timer = setTimeout(close, duration);
  }

  return {
    close: () => {
      clearTimeout(timer);
      close();
    },
  };
}

/** 便捷方法 */
export const toastInfo = (msg: string, opt?: ToastOptions) => toast(msg, 'info', opt);
export const toastSuccess = (msg: string, opt?: ToastOptions) => toast(msg, 'success', opt);
export const toastWarning = (msg: string, opt?: ToastOptions) => toast(msg, 'warning', opt);
export const toastError = (msg: string, opt?: ToastOptions) => toast(msg, 'error', opt);

/** 注入动画样式（只需调用一次） */
export function initToastStyles(): void {
  if (document.getElementById('mrf-toast-styles')) return;
  const style = document.createElement('style');
  style.id = 'mrf-toast-styles';
  style.textContent = `
    @keyframes mrf-toast-in {
      from { transform: translateX(120%); opacity: 0; }
      to { transform: translateX(0); opacity: 1; }
    }
    @media (prefers-reduced-motion: reduce) {
      @keyframes mrf-toast-in { from { opacity: 0; } to { opacity: 1; } }
    }
  `;
  document.head.appendChild(style);
}