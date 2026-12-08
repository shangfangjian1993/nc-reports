/** 明细行处理工具 - 替代 app.js 中的 bindRows / collectRows / fillRows 等 */

import type { RowData, RowsData } from '../types';
import { esc, uid } from './helpers';

/** 单行 HTML 模板 */
export function rowHtml(cols: string[], index: number, fieldName: string): string {
  const cells = cols.map((c, i) => `<td class="mrf-cell"><input type="text" class="mrf-input" name="${fieldName}[${index}][${i}]" value="${esc(c)}"></td>`).join('');
  return `<tr data-row="${index}">${cells}<td class="mrf-cell mrf-cell-act"><button type="button" class="mrf-row-del" title="删除" aria-label="删除这一行">✕</button></td></tr>`;
}

/** 空行模板 */
export function emptyRowHtml(colCount: number, fieldName: string): string {
  const cells = Array.from({ length: colCount }, (_, i) => `<td class="mrf-cell"><input type="text" class="mrf-input" name="${fieldName}[__INDEX__][${i}]"></td>`).join('');
  return `<tr class="mrf-row-template" style="display:none;">${cells}<td class="mrf-cell mrf-cell-act"><button type="button" class="mrf-row-del" title="删除" aria-label="删除这一行">✕</button></td></tr>`;
}

/** 表格头部 */
export function tableHeadHtml(headers: string[]): string {
  const ths = headers.map((h) => `<th>${esc(h)}</th>`).join('');
  return `<thead><tr>${ths}<th class="mrf-cell-act"></th></tr></thead>`;
}

/** 绑定单个明细表单 */
export function bindRows(
  container: HTMLElement,
  fieldName: string,
  headers: string[],
  onChange?: () => void
): void {
  const tbody = container.querySelector('tbody');
  if (!tbody) return;

  // 删除按钮
  tbody.addEventListener('click', (e) => {
    const delBtn = (e.target as HTMLElement).closest('.mrf-row-del');
    if (delBtn) {
      const tr = delBtn.closest('tr');
      tr?.remove();
      updateRowIndexes(tbody, fieldName);
      onChange?.();
    }
  });

  // 输入变化
  tbody.addEventListener('input', () => onChange?.());
  tbody.addEventListener('change', () => onChange?.());

  // 粘贴处理（多行粘贴自动拆分成行）
  tbody.addEventListener('paste', (e) => {
    const target = (e.target as HTMLElement).closest('.mrf-input');
    if (!target) return;
    const text = e.clipboardData?.getData('text') || '';
    const lines = text.trim().split(/\r?\n/).filter((l) => l.trim());
    if (lines.length <= 1) return;

    e.preventDefault();
    const startTr = target.closest('tr');
    const startIndex = startTr ? Array.from(tbody.rows).indexOf(startTr as HTMLTableRowElement) : -1;
    const cols = headers.length;

    lines.forEach((line, i) => {
      const cells = line.split('\t');
      if (i === 0) {
        // 第一行填入当前行
        cells.forEach((c, j) => {
          const input = startTr?.querySelector(`[name="${fieldName}[${startIndex}][${j}]"]`) as HTMLInputElement;
          if (input) input.value = c;
        });
      } else {
        // 后续行插入新行
        const newTr = document.createElement('tr');
        newTr.dataset.row = String(startIndex + i);
        newTr.innerHTML = cells.map((c, j) => `<td class="mrf-cell"><input type="text" class="mrf-input" name="${fieldName}[${startIndex + i}][${j}]" value="${esc(c)}"></td>`).join('')
          + `<td class="mrf-cell mrf-cell-act"><button type="button" class="mrf-row-del" title="删除" aria-label="删除这一行">✕</button></td>`;
        const refTr = tbody.rows[startIndex + i] || null;
        tbody.insertBefore(newTr, refTr);
      }
    });
    updateRowIndexes(tbody, fieldName);
    onChange?.();
  });
}

/** 更新所有行的 data-row 和 name 属性 */
function updateRowIndexes(tbody: HTMLTableSectionElement, fieldName: string): void {
  Array.from(tbody.rows).forEach((tr, idx) => {
    tr.dataset.row = String(idx);
    tr.querySelectorAll('input').forEach((input, colIdx) => {
      input.name = `${fieldName}[${idx}][${colIdx}]`;
    });
  });
}

/** 添加一行 */
export function addRow(container: HTMLElement, fieldName: string, headers: string[]): void {
  const tbody = container.querySelector('tbody');
  if (!tbody) return;
  const idx = tbody.rows.length;
  const tr = document.createElement('tr');
  tr.dataset.row = String(idx);
  tr.innerHTML = headers.map((_, i) => `<td class="mrf-cell"><input type="text" class="mrf-input" name="${fieldName}[${idx}][${i}]"></td>`).join('')
    + `<td class="mrf-cell mrf-cell-act"><button type="button" class="mrf-row-del" title="删除" aria-label="删除这一行">✕</button></td>`;
  tbody.appendChild(tr);
}

/** 从 DOM 收集行数据 */
export function collectRowsData(container: HTMLElement, fieldName: string): RowData[] {
  const tbody = container.querySelector('tbody');
  if (!tbody) return [];
  const rows: RowData[] = [];
  tbody.querySelectorAll('tr[data-row]').forEach((tr) => {
    const cols: string[] = [];
    tr.querySelectorAll(`[name^="${fieldName}["]`).forEach((input) => {
      cols.push((input as HTMLInputElement).value);
    });
    if (cols.some((c) => c.trim())) {
      rows.push({ cols });
    }
  });
  return rows;
}

/** 从 DOM 收集所有字段的行数据 */
export function collectAllRows(form: HTMLFormElement, fieldNames: string[]): RowsData {
  const data: Partial<RowsData> = {};
  fieldNames.forEach((name) => {
    const container = form.querySelector(`[data-rows="${name}"]`);
    if (container) {
      data[name as keyof RowsData] = collectRowsData(container as HTMLElement, name);
    }
  });
  return data as RowsData;
}

/** 回填行数据 */
export function fillRowsData(container: HTMLElement, fieldName: string, rows: RowData[]): void {
  const tbody = container.querySelector('tbody');
  if (!tbody) return;
  tbody.innerHTML = '';
  rows.forEach((row, idx) => {
    const tr = document.createElement('tr');
    tr.dataset.row = String(idx);
    tr.innerHTML = row.cols.map((c, i) => `<td class="mrf-cell"><input type="text" class="mrf-input" name="${fieldName}[${idx}][${i}]" value="${esc(c)}"></td>`).join('')
      + `<td class="mrf-cell mrf-cell-act"><button type="button" class="mrf-row-del" title="删除" aria-label="删除这一行">✕</button></td>`;
    tbody.appendChild(tr);
  });
}

/** 按行数回填（如「按行数填入家数」） */
export function fillByRowCount(
  container: HTMLElement,
  fieldName: string,
  count: number,
  valueGetter: (index: number) => string
): void {
  const tbody = container.querySelector('tbody');
  if (!tbody) return;
  const existingRows = tbody.rows.length;
  if (count <= existingRows) return; // 已有足够行不覆盖

  for (let i = existingRows; i < count; i++) {
    const tr = document.createElement('tr');
    tr.dataset.row = String(i);
    const inputs = Array.from(tbody.rows[0]?.querySelectorAll('input') || []).map((input, colIdx) =>
      `<td class="mrf-cell"><input type="text" class="mrf-input" name="${fieldName}[${i}][${colIdx}]" value="${esc(valueGetter(i))}"></td>`
    ).join('');
    tr.innerHTML = inputs + `<td class="mrf-cell mrf-cell-act"><button type="button" class="mrf-row-del" title="删除" aria-label="删除这一行">✕</button></td>`;
    tbody.appendChild(tr);
  }
}