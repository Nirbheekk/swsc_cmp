import { test, expect } from '@playwright/test';
import { TEST_USERS } from '../helpers/db';
import { loginAs, logout } from '../helpers/auth';

test.describe('Student - Dashboard', () => {
  test('displays student dashboard stats and navigation actions', async ({ page }) => {
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    await expect(page).toHaveURL(/student\/dashboard\.php/);
    await expect(page.locator('.dashboard-header')).toContainText(TEST_USERS.studentA.name);
    await expect(page.locator('[data-testid="stat-total"]')).toBeVisible();
    await expect(page.locator('[data-testid="stat-pending"]')).toBeVisible();
    await expect(page.locator('[data-testid="stat-resolved"]')).toBeVisible();
    await expect(page.locator('a[href="complaint.php"]')).toBeVisible();
    await expect(page.locator('a[href="view.php"]')).toBeVisible();
    await logout(page);
  });
});
