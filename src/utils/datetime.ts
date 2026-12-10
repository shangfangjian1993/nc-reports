/**
 * 日期 / 时间格式化。
 *
 * 从 legacy 原样搬来，语义不要改：fmtDate 返回 MM/DD，fmtStamp/ymd 返回 YYYY-MM-DD。
 */

export function fmtDate(value?: string | null): string {
	if (!value) {
		return '';
	}
	var parts = String(value).slice(0, 10).split('-');
	if (parts.length !== 3) {
		return value;
	}
	return parts[1] + '/' + parts[2];
}

export function fmtStamp(ts?: number | null): string {
	if (!ts) {
		return '';
	}
	var d = new Date(ts * 1000);
	var m = ('0' + (d.getMonth() + 1)).slice(-2);
	var day = ('0' + d.getDate()).slice(-2);
	return d.getFullYear() + '-' + m + '-' + day;
}

export function today(): string {
	var d = new Date();
	var m = ('0' + (d.getMonth() + 1)).slice(-2);
	var day = ('0' + d.getDate()).slice(-2);
	return d.getFullYear() + '-' + m + '-' + day;
}

export function isOverdue(value?: string | null): boolean {
	// 原实现返回「空值本身或布尔」，三个调用点都只当布尔用，这里显式转布尔
	return !!(value && String(value).slice(0, 10) < today());
}

export function ymd(d: Date): string {
	var m = String(d.getMonth() + 1);
	var day = String(d.getDate());
	if (m.length < 2) {
		m = '0' + m;
	}
	if (day.length < 2) {
		day = '0' + day;
	}
	return d.getFullYear() + '-' + m + '-' + day;
}

export function timeAgo(ts?: number | null): string {
	if (!ts) {
		return '未知时间';
	}
	var diff = Math.floor(Date.now() / 1000 - ts);
	if (diff < 60) {
		return diff + ' 秒前';
	}
	if (diff < 3600) {
		return Math.floor(diff / 60) + ' 分钟前';
	}
	if (diff < 86400) {
		return Math.floor(diff / 3600) + ' 小时前';
	}
	if (diff < 604800) {
		return Math.floor(diff / 86400) + ' 天前';
	}
	return new Date(ts * 1000).toLocaleDateString();
}

/**
 * ISO 周次的起止时间（Unix 秒）：'2026-W49' → 周一 00:00 到周日 23:59:59（本地时区）。
 * 格式不对返回 null。
 */
export function isoWeekRange(key?: string | null): { from: number; to: number } | null {
	var m = /^(\d{4})-W(\d{2})$/.exec(String(key || ''));
	if (!m) {
		return null;
	}
	var year = parseInt(m[1]!, 10);
	var week = parseInt(m[2]!, 10);
	if (week < 1 || week > 53) {
		return null;
	}
	// ISO 周：第 1 周是包含 1 月 4 日的那一周
	var jan4 = new Date(year, 0, 4);
	var dow = (jan4.getDay() + 6) % 7; // 周一=0
	var monday = new Date(year, 0, 4 - dow + (week - 1) * 7);
	monday.setHours(0, 0, 0, 0);
	var from = Math.floor(monday.getTime() / 1000);
	return { from: from, to: from + 7 * 86400 - 1 };
}
