/** 敏感操作二次认证模态框 */

import { getState } from '../state/store';
import { toast } from '../utils/toast';
import { esc } from '../utils/helpers';

let reauthModal: HTMLElement | null = null;
let resolvePromise: ((value: boolean) => void) | null = null;

/** 显示二次认证模态框 */
export function showReauthModal(message: string = '此操作需要再次验证身份'): Promise<boolean> {
  return new Promise((resolve) => {
    resolvePromise = resolve;

    if (reauthModal) {
      reauthModal.remove();
    }

    reauthModal = document.createElement('div');
    reauthModal.className = 'mrf-reauth-modal';
    reauthModal.innerHTML = `
      <div class="mrf-reauth-backdrop"></div>
      <div class="mrf-reauth-dialog" role="dialog" aria-modal="true" aria-labelledby="reauth-title">
        <div class="mrf-reauth-header">
          <h3 id="reauth-title">身份验证</h3>
          <button type="button" class="mrf-reauth-close" aria-label="关闭">✕</button>
        </div>
        <div class="mrf-reauth-body">
          <p>${esc(message)}</p>
          <form class="mrf-reauth-form">
            <div class="mrf-field">
              <label for="reauth-password">密码</label>
              <input type="password" id="reauth-password" name="password" autocomplete="current-password" required autofocus>
            </div>
            <div class="mrf-reauth-actions">
              <button type="button" class="mrf-btn ghost" data-cancel>取消</button>
              <button type="submit" class="mrf-btn">确认</button>
            </div>
          </form>
        </div>
      </div>
    `;

    document.body.appendChild(reauthModal);
    document.body.style.overflow = 'hidden';

    // 聚焦密码输入框
    const input = reauthModal.querySelector('#reauth-password') as HTMLInputElement;
    input?.focus();

    // 绑定事件
    reauthModal.querySelector('.mrf-reauth-close')?.addEventListener('click', () => close(false));
    reauthModal.querySelector('[data-cancel]')?.addEventListener('click', () => close(false));
    reauthModal.querySelector('.mrf-reauth-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const password = (reauthModal?.querySelector('#reauth-password') as HTMLInputElement)?.value;
      await verifyPassword(password);
    });
    reauthModal.querySelector('.mrf-reauth-backdrop')?.addEventListener('click', () => close(false));

    // ESC 关闭
    const handleEsc = (e: KeyboardEvent) => {
      if (e.key === 'Escape') close(false);
    };
    document.addEventListener('keydown', handleEsc);
    reauthModal.dataset.escHandler = '1';
  });
}

/** 关闭模态框 */
function close(result: boolean): void {
  if (!reauthModal) return;

  document.body.style.overflow = '';
  reauthModal.remove();
  reauthModal = null;

  if (resolvePromise) {
    resolvePromise(result);
    resolvePromise = null;
  }

  document.removeEventListener('keydown', handleEsc);
}

function handleEsc(e: KeyboardEvent): void {
  if (e.key === 'Escape') close(false);
}

/** 验证密码（调用后端） */
async function verifyPassword(password: string): Promise<void> {
  if (!password) {
    toast('请输入密码', 'warning');
    return;
  }

  try {
    const res = await fetch('/apps/reports/api/v1/reauth', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'requesttoken': document.querySelector('meta[name="requesttoken"]')?.getAttribute('content') || '',
      },
      credentials: 'same-origin',
      body: JSON.stringify({ password }),
    });

    if (res.ok) {
      close(true);
    } else {
      const data = await res.json().catch(() => ({}));
      toast(data.message || '密码错误', 'error');
    }
  } catch {
    toast('验证失败，请重试', 'error');
  }
}

/** 检查是否需要二次认证 */
export function needsReauth(): boolean {
  const state = getState();
  return state.can.reauthForSensitive === true;
}

/** 包装敏感操作 */
export async function withReauth<T>(action: () => Promise<T>, message?: string): Promise<T | null> {
  if (!needsReauth()) {
    return action();
  }

  const confirmed = await showReauthModal(message || '此操作需要再次验证身份');
  if (!confirmed) {
    toast('操作已取消', 'info');
    return null;
  }

  return action();
}