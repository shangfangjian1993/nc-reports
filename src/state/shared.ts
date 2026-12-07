/**
 * 跨模块共享的可变状态：这些变量会被整体重新赋值（不是只改属性），
 * 无法用 ESM 的 import 绑定共享，所以放进一个持有对象。
 *
 * 值来自接口响应，结构在 legacy 里是动态使用的，先按 any 处理；
 * 随对应模块类型化时再收窄。
 */
export const shared: Record<'SET' | 'LINK_PROJECTS' | 'ROSTER' | 'HEALTH', any> = {
	SET: null,
	LINK_PROJECTS: [],
	ROSTER: null,
	HEALTH: null
};
