/**
 * 跨模块共享的可变状态：这些变量会被整体重新赋值（不是只改属性），
 * 无法用 ESM 的 import 绑定共享，所以放进一个持有对象。
 */
export const shared: {
	SET: Record<string, any> | null;
	LINK_PROJECTS: any[];
} = {
	SET: null,
	LINK_PROJECTS: []
};
