import { test, expect } from './fixtures';

test.describe('设置页面', () => {
  test.beforeEach(async ({ loginPage, settingsPage }) => {
    await loginPage.goto();
    await loginPage.login(process.env.TEST_ADMIN || 'admin', process.env.TEST_ADMIN_PASS || 'adminpass');
    await settingsPage.goto();
  });

  test('显示设置页面', async ({ settingsPage }) => {
    await expect(settingsPage.page.locator('#mrf-view')).toBeVisible();
  });

  test('Sentry DSN 配置', async ({ settingsPage }) => {
    const testDsn = 'https://test@example.com/123';
    await settingsPage.setSentryDSN(testDsn);
    await expect(settingsPage.page.locator('.mrf-toast')).toContainText('已保存');
  });
});