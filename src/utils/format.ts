/**
 * 数字 / 金额格式化。
 *
 * 这些函数是从 legacy 实现 1:1 搬过来的，语义必须保持一致：
 * num() 对 0 和空值都返回「—」（全站空值口径），不要顺手改成显示 0。
 * 注意 src/utils/helpers.ts 里的同名重写版语义不同（0 会显示成 "0"），
 * 那是迁移中的另一套实现，接线上前必须对齐。
 */

/** 千分位；0 与空值都显示「—」 */
export function num(value: unknown): string {
  if (!value) {
    return '—';
  }
  return Number(value).toLocaleString('zh-CN');
}

/** 带单位的数字：空值只写「—」，不出现「— 万」 */
export function numUnit(value: unknown, unit: string): string {
  return value ? num(value) + unit : '—';
}

/** 与 num 同口径（旧名字，调用点很多，先保留） */
export function wan(value: unknown): string {
  return num(value) === '—' ? '—' : num(value);
}

/** 金额：0 也显示 0（合计、差额这类必须显示真实数字的地方用） */
export function amt(value: unknown): string {
  return Number(value || 0).toLocaleString('zh-CN');
}
