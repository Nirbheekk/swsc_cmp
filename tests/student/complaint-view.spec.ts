import { test, expect } from '@playwright/test';
import { queryRows, TEST_USERS } from '../helpers/db';
import { loginAs, logout, submitComplaint } from '../helpers/auth';

test.describe('Student - Complaint View & Details', () => {
  test('lists complaints in My Complaints and opens complaint detail view with history', async ({ page }) => {
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    const tid = await submitComplaint(page, 'student', {
      title: 'View Detail Verification',
      description: 'Detailed explanation of lab equipment issue.',
      priority: 'High',
    });

    const rows = await queryRows('SELECT complaint_id FROM complaints WHERE tracking_id = ?', [tid]);
    const compId = Number(rows[0].complaint_id);

    await page.goto('/student/view.php');
    const row = page.locator(`[data-testid="complaint-row-${compId}"]`);
    await expect(row).toContainText(tid);
    await expect(row).toContainText('View Detail Verification');

    await row.locator('a', { hasText: 'Detail' }).click();
    await expect(page).toHaveURL(new RegExp(`complaint_detail\\.php\\?id=${compId}`));
    await expect(page.locator('[data-testid="detail-title"]')).toContainText('View Detail Verification');
    await expect(page.locator('[data-testid="detail-tracking-id"]')).toContainText(tid);
    await expect(page.locator('[data-testid="detail-description"]')).toContainText('Detailed explanation of lab equipment issue.');
    await logout(page);
  });
});
