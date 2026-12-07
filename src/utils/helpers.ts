/** 工具函数 - 从 app.js 迁移并类型化 */

/** HTML 转义 */
export function esc(value: unknown): string {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

// 数字格式化只有一个实现（format.ts）：0 与空值都显示「—」，这是全站口径。
// 这里转发是给旧调用点用的，新代码请直接 import from './format'。
export { num, numUnit } from './format';

/** 时间戳格式化：HH:MM:SS */
export function stamp(): string {
  return new Date().toLocaleTimeString('zh-CN', { hour12: false });
}

// 相对时间同样只保留 datetime.ts 的实现（与线上一致）。
export { timeAgo } from './datetime';

/** 生成唯一 ID */
export function uid(): string {
  return `${Date.now()}_${Math.random().toString(36).slice(2, 9)}`;
}

/** 防抖 */
export function debounce<T extends (...args: unknown[]) => void>(
  fn: T,
  delay: number
): T & { cancel: () => void } {
  let timer: ReturnType<typeof setTimeout> | null = null;
  const debounced = ((...args: unknown[]) => {
    if (timer) clearTimeout(timer);
    timer = setTimeout(() => fn(...args), delay);
  }) as T & { cancel: () => void };
  debounced.cancel = () => {
    if (timer) clearTimeout(timer);
  };
  return debounced;
}

/** 节流 */
export function throttle<T extends (...args: unknown[]) => void>(
  fn: T,
  limit: number
): T & { cancel: () => void } {
  let inThrottle = false;
  const throttled = ((...args: unknown[]) => {
    if (!inThrottle) {
      fn(...args);
      inThrottle = true;
      setTimeout(() => (inThrottle = false), limit);
    }
  }) as T & { cancel: () => void };
  throttled.cancel = () => {
    inThrottle = false;
  };
  return throttled;
}

/** 深拷贝 */
export function deepClone<T>(obj: T): T {
  return JSON.parse(JSON.stringify(obj));
}

/** 安全获取嵌套属性 */
export function get<T>(obj: Record<string, unknown>, path: string, defaultValue: T): T {
  return path.split('.').reduce((o: unknown, k) => (o as Record<string, unknown>)?.[k], obj) as T ?? defaultValue;
}

/** 类名拼接 */
export function cls(...args: (string | boolean | null | undefined | Record<string, boolean>)[]): string {
  return args
    .flatMap((a) => {
      if (typeof a === 'string') return a;
      if (typeof a === 'object' && a !== null) return Object.entries(a).filter(([, v]) => v).map(([k]) => k);
      return [];
    })
    .filter(Boolean)
    .join(' ');
}

/** 格式化文件大小 */
export function formatBytes(bytes: number, decimals = 2): string {
  if (bytes === 0) return '0 B';
  const k = 1024;
  const sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
  const i = Math.floor(Math.log(bytes) / Math.log(k));
  return `${parseFloat((bytes / Math.pow(k, i)).toFixed(decimals))} ${sizes[i]}`;
}

/** 复制到剪贴板 */
export async function copyToClipboard(text: string): Promise<boolean> {
  try {
    await navigator.clipboard.writeText(text);
    return true;
  } catch {
    // 降级方案
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.style.position = 'fixed';
    textarea.style.opacity = '0';
    document.body.appendChild(textarea);
    textarea.select();
    try {
      document.execCommand('copy');
      return true;
    } catch {
      return false;
    } finally {
      document.body.removeChild(textarea);
    }
  }
}

/** 下载文件 */
export function downloadFile(content: string, filename: string, mimeType = 'text/plain'): void {
  const blob = new Blob([content], { type: mimeType });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
  URL.revokeObjectURL(url);
}

/** 获取 URL 参数 */
export function getUrlParam(name: string): string | null {
  return new URLSearchParams(window.location.search).get(name);
}

/** 设置 URL 参数（不刷新页面） */
export function setUrlParam(name: string, value: string | null): void {
  const url = new URL(window.location.href);
  if (value === null) {
    url.searchParams.delete(name);
  } else {
    url.searchParams.set(name, value);
  }
  window.history.replaceState(null, '', url.toString());
}