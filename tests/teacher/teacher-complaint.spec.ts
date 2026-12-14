import { test, expect } from '@playwright/test';
import { queryRows, TEST_USERS } from '../helpers/db';
import { createValidPngBuffer, loginAs, logout, submitComplaint } from '../helpers/auth';

test.describe('Teacher - Complaint Lifecycle', () => {
  test('creates, views, edits, and deletes a teacher complaint', async ({ page }) => {
    await loginAs(page, TEST_USERS.teacherA.email, TEST_USERS.teacherA.password);
    const tid = await submitComplaint(page, 'teacher', {
      title: 'Staff Room Printer Jam',
      description: 'Printer in faculty room needs maintenance.',
      priority: 'High',
      file: { name: 'printer.png', mimeType: 'image/png', buffer: createValidPngBuffer() },
    });

    const rows = await queryRows('SELECT complaint_id FROM complaints WHERE tracking_id = ?', [tid]);
    const compId = Number(rows[0].complaint_id);

    await page.goto('/teacher/view.php');
    await expect(page.locator(`[data-testid="complaint-row-${compId}"]`)).toContainText(tid);

    // View detail
    await page.goto(`/complaint_detail.php?id=${compId}`);
    await expect(page.locator('[data-testid="detail-title"]')).toContainText('Staff Room Printer Jam');
    await expect(page.locator('[data-testid="detail-image"]')).toBeVisible();

    // Edit
    await page.goto(`/edit_complaint.php?id=${compId}`);
    await page.fill('input[name="title"]', 'Staff Room Printer Fixed Request');
    await page.click('[data-testid="edit-submit"]');
    await expect(page).toHaveURL(/teacher\/view\.php/);
    await expect(page.locator('body')).toContainText('Staff Room Printer Fixed Request');

    // Delete
    page.once('dialog', (d) => d.accept());
    await page.locator(`[data-testid="complaint-row-${compId}"] button[type="submit"]`).click();
    await expect(page.locator('[data-testid="flash-success"]')).toContainText('deleted successfully');
    await logout(page);
  });
});
