/** 应用入口。
 *
 * 目前完整的应用实现还在 src/legacy/app.js（原 reports/js/app.js），
 * 这里先把它作为一个模块引入；后续会把其中的功能逐个抽成 src/ 下的 TS 模块，
 * legacy 文件随之变小，直到删除。
 *
 * 注意：src/components 里的 wizard/history/reauth 是迁移中的重写版，
 * 与 legacy 实现功能重叠，在 legacy 退出前不要同时初始化，否则会双重渲染。
 */

import './styles/index.css';
import './legacy/app.js';
