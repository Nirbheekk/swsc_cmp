import { test, expect } from '@playwright/test';
import { TEST_USERS } from '../helpers/db';
import { loginAs, logout } from '../helpers/auth';

test.describe('Teacher - Role Access Enforcement', () => {
  test('blocks teacher from accessing student and admin pages via direct URLs', async ({ page }) => {
    await loginAs(page, TEST_USERS.teacherA.email, TEST_USERS.teacherA.password);

    for (const forbidden of [
      '/student/dashboard.php',
      '/student/complaint.php',
      '/student/view.php',
      '/admin/dashboard.php',
      '/admin/complaints.php',
      '/admin/view_complaint.php?id=1',
      '/admin/mail_test.php',
    ]) {
      await page.goto(forbidden);
      await expect(page).toHaveURL(/teacher\/dashboard\.php/);
    }
    await logout(page);
  });
});
