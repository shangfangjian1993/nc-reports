import { test, expect } from './fixtures';

test.describe('项目管理', () => {
  test.beforeEach(async ({ loginPage, projectPage }) => {
    await loginPage.goto();
    await loginPage.login(process.env.TEST_USER || 'testuser', process.env.TEST_PASS || 'testpass');
    await projectPage.goto();
  });

  test('显示项目列表', async ({ projectPage }) => {
    await expect(projectPage.page.locator('.mrf-prow')).toHaveCountGreaterThan(0);
  });

  test('创建新项目', async ({ projectPage }) => {
    const projectName = `测试项目_${Date.now()}`;
    await projectPage.createProject({
      name: projectName,
      client: '测试客户',
      dept: 'hb1'
    });
    await expect(projectPage.page.locator('.mrf-toast')).toContainText('已保存');
  });

  test('项目行交互', async ({ projectPage }) => {
    const firstRow = projectPage.page.locator('.mrf-prow').first();
    await expect(firstRow).toBeVisible();

    // 点击查看详情
    await firstRow.click();
    await projectPage.page.waitForSelector('.mrf-projhead');
  });
});