/** 提交差额：优先用后端 submitGaps，没有时在前端按同样的规则算。 */

export function gapsOf(depts: any[], gapData?: any): { gap: number; groups: any[] } {
	if (gapData && gapData.groups) {
		return gapData;
	}
	let groups: any[] = [];
	const byId: Record<string, any> = {};
	var row = function (d: any) {
		var due = d.due === undefined ? d.members : d.due;
		var sub = Math.min(due, d.submitted || 0);
		return { id: d.id, name: d.name, due: due, submitted: sub, gap: due - sub, children: [] };
	};
	(depts || []).forEach(function (d) {
		if (d.level === 2) {
			byId[d.id] = row(d);
			groups.push(byId[d.id]);
		}
	});
	(depts || []).forEach(function (d) {
		if (d.level === 3 && byId[d.parent]) {
			var c = row(d);
			if (c.gap > 0) {
				byId[d.parent].children.push(c);
			}
		}
	});
	groups = groups.filter(function (g) {
		return g.gap > 0;
	});
	var gap = 0;
	groups.forEach(function (g) { gap += g.gap; });
	return { gap: gap, groups: groups };
}
