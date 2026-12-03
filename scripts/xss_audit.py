#!/usr/bin/env python3
"""
前端 XSS 审计脚本（辅助人工核对，非自动化结论）。

扫描 reports/js/app.js 中所有 `innerHTML = ...` 赋值：
- 若赋值表达式直接含 `esc(`，标记「疑似已转义」
- 若赋值是固定字符串字面量，标记「静态 HTML」
- 其余（如 `view.innerHTML = html;`，html 在前面拼接）标记「需人工审计：右侧变量需追溯拼接源」

用法：
    python3 scripts/xss_audit.py
"""

import re
import sys

PATH = 'reports/js/app.js'


def main() -> None:
    src = open(PATH, encoding='utf-8').read()
    lines = src.split('\n')

    # 找出所有 innerHTML 赋值行（含 `el.innerHTML = ...`）
    pattern = re.compile(r'([\w\.\[\]]+)\.innerHTML\s*=')

    findings = []
    for i, line in enumerate(lines, start=1):
        m = pattern.search(line)
        if not m:
            continue
        target = m.group(1)
        rhs = line[m.end():].strip()
        # 去掉行尾分号和注释
        rhs = rhs.split('//')[0].rstrip().rstrip(';').strip()

        if 'esc(' in rhs:
            tag = '已转义(esc)'
        elif rhs.startswith("'") or rhs.startswith('"') or rhs.startswith('`'):
            tag = '静态字面量'
        elif rhs == '':
            tag = '跨行赋值（右侧在下一行）'
        else:
            tag = '需人工审计：右侧变量'

        findings.append((i, target, rhs[:90], tag))

    print(f'共 {len(findings)} 处 innerHTML 赋值：\n')
    for i, target, rhs, tag in findings:
        print(f'{i:5d}  {target}.innerHTML = {rhs}   [{tag}]')

    manual = [f for f in findings if f[3].startswith('需人工') or f[3].startswith('跨行')]
    print(f'\n=== 建议人工重点核对（{len(manual)} 处）===')
    for i, target, rhs, tag in manual:
        print(f'{i:5d}  {target}.innerHTML = {rhs}')


if __name__ == '__main__':
    main()
