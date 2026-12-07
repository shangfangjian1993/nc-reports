import { test, expect } from './fixtures';

test.describe('周报填报流程', () => {
  test.beforeEach(async ({ loginPage, reportPage }) => {
    await loginPage.goto();
    await loginPage.login(process.env.TEST_USER || 'testuser', process.env.TEST_PASS || 'testpass');
    await reportPage.goto();
  });

  test('完整填报流程：三步填写 → 预览 → 提交', async ({ reportPage }) => {
    // 步骤 1：本周拜访
    await reportPage.fillVisitCount(3);
    await reportPage.fillVisitText('客户A：沟通项目进展\n客户B：推进合同签署\n客户C：新需求收集');
    await reportPage.addVisitRow({
      client: '测试客户',
      contact: '张三',
      conclusion: '已达成初步意向',
      project: '测试项目'
    });
    await reportPage.nextStep();

    // 步骤 2：项目进度
    await reportPage.fillInvestAmount(100);
    await reportPage.fillLeaseCount(2);
    await reportPage.fillLeaseText('项目A起租 50万\n项目B起租 50万');
    await reportPage.addProjectRow({
      project: '新项目',
      amount: '30',
      count: '1',
      stage: '签约'
    });
    await reportPage.fillDoneText('完成了需求文档编写\n完成了技术方案评审');
    await reportPage.nextStep();

    // 步骤 3：下周计划
    await reportPage.fillPlanText('下周计划拜访客户D\n推进项目C签约');
    await reportPage.fillNextLeaseCount(1);
    await reportPage.fillNextLeaseAmount(50);
    await reportPage.nextStep();

    // 步骤 4：预览
    await reportPage.preview();
    await expect(reportPage.page.locator('.mrf-preview-status')).toBeVisible();
    await expect(reportPage.page.locator('.mrf-preview-block')).toHaveCount(3);

    // 提交
    await reportPage.submit();
    await expect(reportPage.page.locator('.mrf-toast')).toContainText('已提交');
  });

  test('自动保存功能', async ({ reportPage }) => {
    await reportPage.fillVisitCount(5);
    await reportPage.fillVisitText('自动保存测试内容');

    // 等待自动保存触发 (1.8s 防抖)
    await reportPage.waitForAutoSave();

    const status = await reportPage.getAutoSaveStatus();
    expect(status).toContain('已自动保存');
  });

  test('步骤间跳转', async ({ reportPage }) => {
    await reportPage.fillVisitCount(1);
    await reportPage.nextStep();
    await expect(reportPage.page.locator('[data-step-panel="2"]:not([hidden])')).toBeVisible();

    await reportPage.fillInvestAmount(10);
    await reportPage.prevStep();
    await expect(reportPage.page.locator('[data-step-panel="1"]:not([hidden])')).toBeVisible();

    // 直接点击步骤条跳转
    await reportPage.goToStep(3);
    await expect(reportPage.page.locator('[data-step-panel="3"]:not([hidden])')).toBeVisible();
  });

  test('草稿保存后可继续编辑', async ({ reportPage }) => {
    await reportPage.fillVisitCount(2);
    await reportPage.fillVisitText('草稿内容');
    await reportPage.saveDraft();

    // 刷新页面
    await reportPage.page.reload();
    await reportPage.page.waitForSelector('#mrf-report-form');

    // 验证草稿内容保留
    const visitCount = await reportPage.page.inputValue('[name="visitCount"]');
    expect(visitCount).toBe('2');
  });
});