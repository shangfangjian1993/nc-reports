/** 应用入口。
 *
 * 完整实现已从原来的 reports/js/app.js（单文件 IIFE）拆到
 * src/legacy-split/ 下的 17 个 ES 模块，入口在这里统一启动。
 *
 * 注意：src/components 里的 wizard/history/reauth 是迁移中的重写版，
 * 与 legacy-split 的实现功能重叠，目前未接入，避免双重渲染。
 */

// 第一个 import：Sentry 要在 legacy 应用之前初始化，启动期的错误才能被捕获
import './observability/sentry';
import './styles/index.css';
import { init } from './legacy-split/17-boot';

init();
