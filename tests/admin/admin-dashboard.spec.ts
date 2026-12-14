import { test, expect } from '@playwright/test';
import { queryRows, TEST_USERS } from '../helpers/db';
import { loginAs, logout } from '../helpers/auth';

test.describe('Admin - Dashboard', () => {
  test('displays accurate complaint statistics matching database counts', async ({ page }) => {
    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await expect(page).toHaveURL(/admin\/dashboard\.php/);

    const dbStats = await queryRows(
      `SELECT COUNT(*) AS total,
              COALESCE(SUM(status = 'Pending'), 0) AS pending,
              COALESCE(SUM(status = 'Resolved'), 0) AS resolved,
              COALESCE(SUM(priority = 'High' AND status NOT IN ('Resolved', 'Rejected')), 0) AS high_open
       FROM complaints`
    );

    await expect(page.locator('[data-testid="stat-total"]')).toHaveText(String(dbStats[0].total));
    await expect(page.locator('[data-testid="stat-pending"]')).toHaveText(String(dbStats[0].pending));
    await expect(page.locator('[data-testid="stat-high"]')).toHaveText(String(dbStats[0].high_open));
    await expect(page.locator('[data-testid="stat-resolved"]')).toHaveText(String(dbStats[0].resolved));
    await logout(page);
  });
});
