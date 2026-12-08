/** 统一 API 客户端 - 替代 app.js 中的 api() 函数 */

const API_BASE = '/apps/reports/api';

interface RequestOptions extends RequestInit {
  params?: Record<string, string | number | boolean | undefined>;
}

class ApiClient {
  private requestToken: string;

  constructor() {
    this.requestToken = this.getRequestToken();
  }

  private getRequestToken(): string {
    // 从页面获取 NC requesttoken
    const meta = document.querySelector('meta[name="requesttoken"]');
    return meta?.getAttribute('content') || '';
  }

  private buildUrl(endpoint: string, params?: RequestOptions['params']): string {
    const url = new URL(`${API_BASE}${endpoint}`, window.location.origin);
    if (params) {
      Object.entries(params).forEach(([key, value]) => {
        if (value !== undefined && value !== null) {
          url.searchParams.set(key, String(value));
        }
      });
    }
    return url.toString();
  }

  private async request<T>(endpoint: string, options: RequestOptions = {}): Promise<T> {
    const { params, headers, ...init } = options;

    const defaultHeaders: HeadersInit = {
      'Content-Type': 'application/json',
      'requesttoken': this.requestToken,
      'Accept': 'application/json',
    };

    const response = await fetch(this.buildUrl(endpoint, params), {
      ...init,
      headers: { ...defaultHeaders, ...headers },
      credentials: 'same-origin',
    });

    // 刷新 requesttoken（NC 可能在响应头返回新的）
    const newToken = response.headers.get('requesttoken');
    if (newToken) {
      this.requestToken = newToken;
    }

    if (!response.ok) {
      let errorMessage = `HTTP ${response.status}`;
      try {
        const errorData = await response.json();
        errorMessage = errorData.message || errorData.error || errorMessage;
      } catch {
        // 忽略解析错误
      }
      const error = new Error(errorMessage) as Error & { status: number; response?: Response };
      error.status = response.status;
      error.response = response;
      throw error;
    }

    // 204 No Content
    if (response.status === 204) {
      return undefined as T;
    }

    return response.json() as Promise<T>;
  }

  /** GET 请求 */
  get<T>(endpoint: string, params?: RequestOptions['params']): Promise<T> {
    return this.request<T>(endpoint, { method: 'GET', params });
  }

  /** POST 请求 */
  post<T>(endpoint: string, body: unknown, params?: RequestOptions['params']): Promise<T> {
    return this.request<T>(endpoint, {
      method: 'POST',
      body: JSON.stringify(body),
      params,
    });
  }

  /** DELETE 请求 */
  delete<T>(endpoint: string, params?: RequestOptions['params']): Promise<T> {
    return this.request<T>(endpoint, { method: 'DELETE', params });
  }
}

/** 单例导出 */
export const api = new ApiClient();

/** 便捷方法 */
export const apiGet = <T>(endpoint: string, params?: RequestOptions['params']) => api.get<T>(endpoint, params);
export const apiPost = <T>(endpoint: string, body: unknown, params?: RequestOptions['params']) => api.post<T>(endpoint, body, params);
export const apiDelete = <T>(endpoint: string, params?: RequestOptions['params']) => api.delete<T>(endpoint, params);