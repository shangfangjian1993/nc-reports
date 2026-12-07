import { test, expect } from './fixtures';

test.describe('团队周报视图', () => {
  test.beforeEach(async ({ loginPage, teamPage }) => {
    await loginPage.goto();
    await loginPage.login(process.env.TEST_USER || 'testuser', process.env.TEST_PASS || 'testpass');
    await teamPage.goto();
  });

  test('显示团队提交统计', async ({ teamPage }) => {
    const submitted = await teamPage.getSubmittedCount();
    expect(submitted).toBeTruthy();
  });

  test('显示未提交人员', async ({ teamPage }) => {
    const pending = await teamPage.getPendingUsers();
    expect(pending).toBeGreaterThanOrEqual(0);
  });

  test('切换周次', async ({ teamPage }) => {
    // 点击上一周
    await teamPage.page.click('[data-teamweek]:not([disabled])');
    await teamPage.page.waitForTimeout(500);
    await expect(teamPage.page.locator('#mrf-team')).toBeVisible();
  });
});