import { test, expect } from '@playwright/test';
import { TEST_USERS } from '../helpers/db';
import { loginAs, logout } from '../helpers/auth';

const TABLET_VIEWPORTS = [
  { name: '768px', width: 768, height: 1024 },
  { name: '1024px', width: 1024, height: 768 },
];

for (const vp of TABLET_VIEWPORTS) {
  test.describe(`Responsive - Tablet (${vp.name})`, () => {
    test.use({ viewport: { width: vp.width, height: vp.height } });

    test(`renders key workflows cleanly without horizontal overflow at ${vp.name}`, async ({ page }) => {
      const consoleErrors: string[] = [];
      page.on('pageerror', (e) => consoleErrors.push(e.message));

      const assertNoOverflow = async (label: string) => {
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
        expect(overflow, `Horizontal overflow detected on ${label} at ${vp.name}`).toBe(false);
      };

      await page.goto('/index.php');
      await assertNoOverflow('/index.php');
      await page.goto('/track.php');
      await assertNoOverflow('/track.php');

      await loginAs(page, TEST_USERS.teacherA.email, TEST_USERS.teacherA.password);
      await assertNoOverflow('/teacher/dashboard.php');
      await page.goto('/teacher/view.php');
      await assertNoOverflow('/teacher/view.php');
      if (vp.width === 768) {
        await page.screenshot({ path: 'docs/screenshots/tablet-teacher-view.png', fullPage: true });
      }
      await logout(page);

      expect(consoleErrors).toEqual([]);
    });
  });
}
