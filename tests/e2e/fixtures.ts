import { test as base } from '@playwright/test';

interface TestFixtures {
  loginPage: LoginPage;
  reportPage: ReportPage;
  teamPage: TeamPage;
  projectPage: ProjectPage;
  settingsPage: SettingsPage;
}

class LoginPage {
  constructor(private page: any) {}

  async goto() {
    await this.page.goto('/apps/reports/');
  }

  async login(username: string, password: string) {
    await this.page.fill('#user', username);
    await this.page.fill('#password', password);
    await this.page.click('#submit');
    await this.page.waitForURL('**/apps/reports/**');
  }
}

class ReportPage {
  constructor(private page: any) {}

  async goto() {
    await this.page.goto('/apps/reports/report');
    await this.page.waitForSelector('#mrf-report-form');
  }

  async fillVisitCount(count: number) {
    await this.page.fill('[name="visitCount"]', String(count));
  }

  async fillVisitText(text: string) {
    await this.page.fill('[name="visitText"]', text);
  }

  async fillInvestAmount(amount: number) {
    await this.page.fill('[name="investAmount"]', String(amount));
  }

  async fillLeaseCount(count: number) {
    await this.page.fill('[name="leaseCount"]', String(count));
  }

  async fillLeaseText(text: string) {
    await this.page.fill('[name="leaseText"]', text);
  }

  async fillDoneText(text: string) {
    await this.page.fill('[name="doneText"]', text);
  }

  async fillPlanText(text: string) {
    await this.page.fill('[name="planText"]', text);
  }

  async fillNextLeaseCount(count: number) {
    await this.page.fill('[name="nextLeaseCount"]', String(count));
  }

  async fillNextLeaseAmount(amount: number) {
    await this.page.fill('[name="nextLeaseAmount"]', String(amount));
  }

  async goToStep(step: number) {
    await this.page.click(`[data-step-go="${step}"]`);
    await this.page.waitForSelector(`[data-step-panel="${step}"]:not([hidden])`);
  }

  async nextStep() {
    await this.page.click('[data-step-next]');
    await this.page.waitForTimeout(300);
  }

  async prevStep() {
    await this.page.click('[data-step-prev]');
    await this.page.waitForTimeout(300);
  }

  async preview() {
    await this.goToStep(4);
  }

  async saveDraft() {
    await this.page.click('[data-submit="0"]');
    await this.page.waitForSelector('.mrf-toast:not(.is-error)');
  }

  async submit() {
    await this.page.click('[data-submit="1"]');
    await this.page.waitForSelector('.mrf-toast:not(.is-error)');
  }

  async getAutoSaveStatus() {
    return this.page.textContent('#mrf-autosave');
  }

  async waitForAutoSave() {
    await this.page.waitForFunction(() => {
      const el = document.querySelector('#mrf-autosave');
      return el && el.textContent?.includes('已自动保存');
    });
  }

  async addVisitRow(data: { client: string; contact: string; conclusion: string; project: string }) {
    const container = this.page.locator('[data-rows="visitText"]');
    await container.locator('.mrf-rowadd').click();
    const rows = container.locator('tbody tr[data-row]');
    const lastRow = rows.last();
    await lastRow.locator('input').nth(0).fill(data.client);
    await lastRow.locator('input').nth(1).fill(data.contact);
    await lastRow.locator('input').nth(2).fill(data.conclusion);
    await lastRow.locator('input').nth(3).fill(data.project);
  }

  async addProjectRow(data: { project: string; amount: string; count: string; stage: string }) {
    const container = this.page.locator('[data-rows="leaseText"]');
    await container.locator('.mrf-rowadd').click();
    const rows = container.locator('tbody tr[data-row]');
    const lastRow = rows.last();
    await lastRow.locator('input').nth(0).fill(data.project);
    await lastRow.locator('input').nth(1).fill(data.amount);
    await lastRow.locator('input').nth(2).fill(data.count);
    await lastRow.locator('input').nth(3).fill(data.stage);
  }
}

class TeamPage {
  constructor(private page: any) {}

  async goto() {
    // 团队提交面板（#mrf-team）由 loadTeam() 渲染在「每周汇报 / 团队周报」页（/report），
    // /team 是组织架构图页（1.50 起已收管理视角），上面没有这些元素。
    // 等 .mrf-team-num 而不是空容器 #mrf-team：后者带「加载中…」占位先出现，
    // 直接读 .mrf-team-num b 会与 loadTeam 的异步填充竞态。
    await this.page.goto('/apps/reports/report');
    await this.page.waitForSelector('#mrf-team .mrf-team-num');
  }

  async getSubmittedCount() {
    return this.page.textContent('.mrf-team-num b');
  }

  async getPendingUsers() {
    return this.page.locator('.mrf-teamdept .is-warn').count();
  }
}

class ProjectPage {
  constructor(private page: any) {}

  async goto() {
    await this.page.goto('/apps/reports/projects');
    await this.page.waitForSelector('.mrf-prow');
  }

  async createProject(data: { name: string; client: string; dept: string }) {
    await this.page.click('[data-create-project]');
    await this.page.fill('[name="name"]', data.name);
    await this.page.fill('[name="clientName"]', data.client);
    await this.page.selectOption('[name="deptId"]', data.dept);
    await this.page.click('[data-submit-project]');
    await this.page.waitForSelector('.mrf-toast:not(.is-error)');
  }
}

class SettingsPage {
  constructor(private page: any) {}

  async goto() {
    await this.page.goto('/apps/reports/settings');
    await this.page.waitForSelector('#mrf-view');
  }

  async setSentryDSN(dsn: string) {
    await this.page.fill('[name="sentry_dsn"]', dsn);
    await this.page.click('[data-save-sentry-dsn]');
    await this.page.waitForSelector('.mrf-toast:not(.is-error)');
  }
}

export const test = base.extend<TestFixtures>({
  loginPage: async ({ page }, use) => {
    await use(new LoginPage(page));
  },
  reportPage: async ({ page }, use) => {
    await use(new ReportPage(page));
  },
  teamPage: async ({ page }, use) => {
    await use(new TeamPage(page));
  },
  projectPage: async ({ page }, use) => {
    await use(new ProjectPage(page));
  },
  settingsPage: async ({ page }, use) => {
    await use(new SettingsPage(page));
  },
});

export { expect } from '@playwright/test';