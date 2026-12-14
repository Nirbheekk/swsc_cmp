import { test, expect } from '@playwright/test';
import { TEST_USERS } from '../helpers/db';
import { loginAs, logout } from '../helpers/auth';

test.describe('Authentication - Logout', () => {
  test('logs out cleanly via CSRF-protected POST and invalidates session', async ({ page }) => {
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    await expect(page).toHaveURL(/student\/dashboard\.php/);

    // GET logout.php must NOT log the user out
    await page.goto('/logout.php');
    await page.goto('/student/dashboard.php');
    await expect(page).toHaveURL(/student\/dashboard\.php/);

    // Proper POST logout via navbar button
    await logout(page);
    await expect(page).toHaveURL(/login\.php/);

    // Protected page must now redirect back to login
    await page.goto('/student/dashboard.php');
    await expect(page).toHaveURL(/login\.php/);
  });
});
