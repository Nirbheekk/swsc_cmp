import { test, expect } from '@playwright/test';
import { TEST_USERS } from '../helpers/db';
import { loginAs, logout } from '../helpers/auth';

const DESKTOP_VIEWPORTS = [
  { name: '1366px', width: 1366, height: 768 },
  { name: '1920px', width: 1920, height: 1080 },
];

for (const vp of DESKTOP_VIEWPORTS) {
  test.describe(`Responsive - Desktop (${vp.name})`, () => {
    test.use({ viewport: { width: vp.width, height: vp.height } });

    test(`renders public and admin workflows cleanly at ${vp.name}`, async ({ page }) => {
      const consoleErrors: string[] = [];
      const failedLocalRequests: string[] = [];

      page.on('pageerror', (e) => consoleErrors.push(e.message));
      page.on('response', (res) => {
        if (res.url().startsWith('http://127.0.0.1') && res.status() >= 400) {
          failedLocalRequests.push(`${res.status()} ${res.url()}`);
        }
      });

      const assertNoOverflow = async (label: string) => {
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
        expect(overflow, `Horizontal overflow detected on ${label} at ${vp.name}`).toBe(false);
      };

      await page.goto('/index.php');
      await assertNoOverflow('/index.php');
      if (vp.width === 1366) {
        await page.screenshot({ path: 'docs/screenshots/desktop-home.png', fullPage: true });
      }

      await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
      await assertNoOverflow('/admin/dashboard.php');
      if (vp.width === 1366) {
        await page.screenshot({ path: 'docs/screenshots/desktop-admin-dashboard.png', fullPage: true });
      }
      await page.goto('/admin/complaints.php');
      await assertNoOverflow('/admin/complaints.php');
      await page.goto('/admin/mail_test.php');
      await assertNoOverflow('/admin/mail_test.php');
      await logout(page);

      expect(consoleErrors).toEqual([]);
      expect(failedLocalRequests).toEqual([]);
    });
  });
}
