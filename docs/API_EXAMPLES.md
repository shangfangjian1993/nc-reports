# API 调用示例

基于 OpenAPI 3.0 规范（`reports/openapi.yaml`）的常见调用示例，包含 `curl` 和 TypeScript 两种形式。

基础路径：`https://nextcloud.example.com/apps/reports/api`  
当前规范版本：v1（所有示例均使用 `/api/v1/` 路径）

---

## 1. 认证

所有业务接口需携带 Nextcloud 会话 Cookie 与 `requesttoken` 请求头。`requesttoken` 可从页面 `<meta name="requesttoken">` 中获取。

```bash
# 示例：获取请求令牌（浏览器控制台）
document.querySelector('meta[name="requesttoken"]').getAttribute('content')
```

---

## 2. 周报 API

### 2.1 保存或提交周报

**curl**

```bash
curl -X POST https://nextcloud.example.com/apps/reports/api/v1/report \
  -H "Content-Type: application/json" \
  -H "requesttoken: <your_request_token>" \
  -H "Cookie: <your_nextcloud_session_cookie>" \
  -d '{
    "weekKey": "2026-W49",
    "mood": "正常",
    "investAmount": 120,
    "leaseCount": 2,
    "approveCount": 1,
    "visitCount": 5,
    "visitText": "客户A: 沟通进展\n客户B: 推进合同",
    "leaseText": "项目A 起租 50万",
    "doneText": "完成需求文档",
    "planText": "下周拜访客户C",
    "riskText": "项目B 逾期风险",
    "needText": "需要法务支持",
    "nextLeaseCount": 1,
    "nextLeaseAmount": 50,
    "nextLeaseText": "项目C 预计下周起租",
    "submit": 0
  }'
```

**TypeScript（自动生成客户端）**

```ts
import { reportApiSaveReport } from "@/api/v1/generated-client";

const result = await reportApiSaveReport({
  weekKey: "2026-W49",
  mood: "正常",
  investAmount: 120,
  leaseCount: 2,
  approveCount: 1,
  visitCount: 5,
  visitText: "客户A: 沟通进展",
  submit: 0,
});
// result: { ok: boolean; report: Report; lock: object; updatedAt: number }
```

### 2.2 获取我的周报列表

**curl**

```bash
curl "https://nextcloud.example.com/apps/reports/api/v1/reports?limit=12" \
  -H "requesttoken: <your_request_token>" \
  -H "Cookie: <your_nextcloud_session_cookie>"
```

**TypeScript**

```ts
import { reportApiMyReports } from "@/api/v1/generated-client";

const result = await reportApiMyReports({ limit: 12 });
// result: { reports: Report[] }
```

---

## 3. 项目 API

### 3.1 新建或更新项目

**curl**

```bash
curl -X POST https://nextcloud.example.com/apps/reports/api/v1/project \
  -H "Content-Type: application/json" \
  -H "requesttoken: <your_request_token>" \
  -H "Cookie: <your_nextcloud_session_cookie>" \
  -d '{
    "name": "租赁项目A",
    "description": "金融租赁台账项目",
    "status": "active",
    "bizType": "direct",
    "amount": 1000000,
    "termMonths": 12,
    "rate": 5.5,
    "stage": "initiate",
    "deptId": "dept_001"
  }'
```

**TypeScript**

```ts
import { projectApiSaveProject } from "@/api/v1/generated-client";

const result = await projectApiSaveProject({
  name: "租赁项目A",
  status: "active",
  bizType: "direct",
  amount: 1000000,
});
// result: { ok: boolean; project: Project }
```

### 3.2 获取项目详情

**curl**

```bash
curl "https://nextcloud.example.com/apps/reports/api/v1/project/123" \
  -H "requesttoken: <your_request_token>" \
  -H "Cookie: <your_nextcloud_session_cookie>"
```

**TypeScript**

```ts
import { projectApiProjectDetail } from "@/api/v1/generated-client";

const result = await projectApiProjectDetail({ id: 123 });
// result: {
//   project: Project;
//   tasks: Task[];
//   members: object[];
//   canEdit: boolean;
//   canDelete: boolean;
//   canManage: boolean;
//   audit: AuditEntry[];
//   timeline: object[];
// }
```

### 3.3 推进项目阶段

**curl**

```bash
curl -X POST "https://nextcloud.example.com/apps/reports/api/v1/project/123/stage?stage=approve&note=合同已签署" \
  -H "requesttoken: <your_request_token>" \
  -H "Cookie: <your_nextcloud_session_cookie>"
```

**TypeScript**

```ts
import { projectApiMoveStage } from "@/api/v1/generated-client";

const result = await projectApiMoveStage({
  id: 123,
  stage: "approve",
  note: "合同已签署",
});
```

### 3.4 删除项目（软删除）

**curl**

```bash
curl -X DELETE "https://nextcloud.example.com/apps/reports/api/v1/project/123" \
  -H "requesttoken: <your_request_token>" \
  -H "Cookie: <your_nextcloud_session_cookie>"
```

**TypeScript**

```ts
import { projectApiDeleteProject } from "@/api/v1/generated-client";

await projectApiDeleteProject({ id: 123 });
```

---

## 4. 任务 API

### 4.1 新建或更新任务

**curl**

```bash
curl -X POST https://nextcloud.example.com/apps/reports/api/v1/task \
  -H "Content-Type: application/json" \
  -H "requesttoken: <your_request_token>" \
  -H "Cookie: <your_nextcloud_session_cookie>" \
  -d '{
    "projectId": 123,
    "title": "跟进合同签署",
    "description": "与客户A确认合同条款",
    "assigneeId": "am_zhangsan",
    "status": "todo",
    "priority": 1,
    "dueDate": "2024-12-31"
  }'
```

**TypeScript**

```ts
import { taskApiSaveTask } from "@/api/v1/generated-client";

const result = await taskApiSaveTask({
  projectId: 123,
  title: "跟进合同签署",
  assigneeId: "am_zhangsan",
  status: "todo",
  priority: 1,
});
```

### 4.2 修改任务状态

**curl**

```bash
curl -X POST "https://nextcloud.example.com/apps/reports/api/v1/task/456/status?status=doing" \
  -H "requesttoken: <your_request_token>" \
  -H "Cookie: <your_nextcloud_session_cookie>"
```

**TypeScript**

```ts
import { taskApiMoveTask } from "@/api/v1/generated-client";

await taskApiMoveTask({ id: 456, status: "doing" });
```

---

## 5. 组织与设置 API

### 5.1 获取组织架构

**curl**

```bash
curl "https://nextcloud.example.com/apps/reports/api/v1/org" \
  -H "requesttoken: <your_request_token>" \
  -H "Cookie: <your_nextcloud_session_cookie>"
```

**TypeScript**

```ts
import { orgApiOrgChart } from "@/api/v1/generated-client";

const result = await orgApiOrgChart();
// result: { orgChart: object[] }
```

### 5.2 保存组织设置

**curl**

```bash
curl -X POST https://nextcloud.example.com/apps/reports/api/v1/settings \
  -H "Content-Type: application/json" \
  -H "requesttoken: <your_request_token>" \
  -H "Cookie: <your_nextcloud_session_cookie>" \
  -d '{
    "orgExcludeRoles": ["信审经理"],
    "excludeGroups": ["信审组"],
    "reviewerGroups": ["审核组"],
    "sentryDsn": "https://xxx@sentry.io/123"
  }'
```

**TypeScript**

```ts
import { settingsSave } from "@/api/v1/generated-client";

await settingsSave({
  body: {
    orgExcludeRoles: ["信审经理"],
    excludeGroups: ["信审组"],
  },
});
```

---

## 6. 系统 API

### 6.1 公开健康检查（无需认证）

```bash
curl -i https://nextcloud.example.com/apps/reports/api/v1/health
# HTTP/1.1 200 OK
# Content-Type: application/json
# {"ok":true}
```

### 6.2 就绪检查（无需认证）

```bash
curl -i https://nextcloud.example.com/apps/reports/api/v1/ready
# HTTP/1.1 200 OK
```

---

## 7. 常见错误码

| 状态码 | 错误码（`error` 字段） | 含义 |
|--------|------------------------|------|
| 400 | `bad-request` | 参数错误 |
| 400 | `bad-stage` | 项目阶段无效 |
| 400 | `note-required` | 阶段回退必须填写原因 |
| 400 | `future-week` | 周次不能晚于本周 |
| 400 | `no-report-duty` | 你的岗位不需要填写周报 |
| 400 | `bad-assignee` | 只能指派给可见项目的业务人员 |
| 403 | `denied` | 权限不足 |
| 403 | `reauth-required` | 需要重新确认密码 |
| 404 | `not-found` | 资源不存在 |
| 404 | `project-not-found` | 项目不存在 |
| 404 | `task-not-found` | 任务不存在 |
| 409 | `concurrency-conflict` | 并发冲突，请刷新后重试 |
| 429 | `rate-limited` | 请求过于频繁 |

---

## 8. TypeScript 类型导入

所有自动生成的类型与方法均位于 `src/api/v1/generated-client.ts`，基于 OpenAPI 规范自动生成，**禁止手动修改**：

```ts
// 类型
import type { Report, Project, Task, AuditEntry } from "@/api/v1/generated-client";

// 方法
import {
  reportApiSaveReport,
  projectApiProjectDetail,
  taskApiMoveTask,
} from "@/api/v1/generated-client";
```

如接口有变更，请重新运行：

```bash
cd /path/to/nc-reports
php scripts/generate-api-client.php reports/openapi.yaml src/api/v1/generated-client.ts
```

---

## 9. 完整规范

完整的 OpenAPI 3.0 规范文件：`reports/openapi.yaml`  
在线交互式文档（部署后）：`https://<your-domain>/apps/reports/api/v1/docs`  
GitHub Pages 部署版本：`https://<user>.github.io/nc-reports/`
