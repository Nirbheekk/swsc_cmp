import { test, expect } from '@playwright/test';
import { TEST_USERS } from '../helpers/db';
import { loginAs, logout } from '../helpers/auth';

test.describe('Teacher - Dashboard', () => {
  test('opens teacher dashboard with stats and teacher branding', async ({ page }) => {
    await loginAs(page, TEST_USERS.teacherA.email, TEST_USERS.teacherA.password);
    await expect(page).toHaveURL(/teacher\/dashboard\.php/);
    await expect(page.locator('.dashboard-header.teacher')).toContainText(TEST_USERS.teacherA.name);
    await expect(page.locator('[data-testid="stat-total"]')).toBeVisible();
    await expect(page.locator('[data-testid="stat-pending"]')).toBeVisible();
    await expect(page.locator('[data-testid="stat-resolved"]')).toBeVisible();
    await logout(page);
  });
});
