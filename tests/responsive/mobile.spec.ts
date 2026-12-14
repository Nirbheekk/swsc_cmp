import { test, expect } from '@playwright/test';
import { TEST_USERS } from '../helpers/db';
import { loginAs, logout } from '../helpers/auth';

const MOBILE_VIEWPORTS = [
  { name: '360px', width: 360, height: 800 },
  { name: '390px', width: 390, height: 844 },
];

for (const vp of MOBILE_VIEWPORTS) {
  test.describe(`Responsive - Mobile (${vp.name})`, () => {
    test.use({ viewport: { width: vp.width, height: vp.height } });

    test(`renders public, student, and admin pages without horizontal overflow or console errors at ${vp.name}`, async ({ page }) => {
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

      for (const pathUrl of ['/index.php', '/login.php', '/register.php', '/track.php']) {
        await page.goto(pathUrl);
        await assertNoOverflow(pathUrl);
      }

      // Verify mobile navbar toggler works on home page
      await page.goto('/index.php');
      await expect(page.locator('.navbar-toggler')).toBeVisible();
      await page.locator('.navbar-toggler').click();
      await expect(page.locator('#homeNav a[href="login.php"]')).toBeVisible();

      await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
      await assertNoOverflow('/student/dashboard.php');
      await page.goto('/student/complaint.php');
      await assertNoOverflow('/student/complaint.php');
      await page.goto('/student/view.php');
      await assertNoOverflow('/student/view.php');
      await logout(page);

      await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
      await assertNoOverflow('/admin/dashboard.php');
      await page.goto('/admin/complaints.php');
      await assertNoOverflow('/admin/complaints.php');
      if (vp.width === 390) {
        await page.screenshot({ path: 'docs/screenshots/mobile-admin-complaints.png', fullPage: true });
      }
      await logout(page);

      expect(consoleErrors).toEqual([]);
      expect(failedLocalRequests).toEqual([]);
    });
  });
}
