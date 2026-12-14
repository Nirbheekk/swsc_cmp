import { test, expect } from '@playwright/test';
import { executeSql, queryRows, TEST_USERS } from '../helpers/db';
import { createValidPngBuffer, loginAs, logout, submitComplaint } from '../helpers/auth';

test.describe('Student - Complaint Edit', () => {
  test('allows owner to edit Pending complaint, blocks editing another student or non-Pending complaint', async ({ page }) => {
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    const tid = await submitComplaint(page, 'student', {
      title: 'Original Editable Title',
      description: 'Original description body.',
      priority: 'Low',
    });

    const rows = await queryRows('SELECT complaint_id FROM complaints WHERE tracking_id = ?', [tid]);
    const compId = Number(rows[0].complaint_id);

    // Edit Pending complaint + attach image
    await page.goto(`/edit_complaint.php?id=${compId}`);
    await page.fill('input[name="title"]', 'Updated Editable Title');
    await page.fill('textarea[name="description"]', 'Updated description body.');
    await page.selectOption('select[name="priority"]', 'High');
    await page.setInputFiles('input[name="image"]', {
      name: 'updated.png',
      mimeType: 'image/png',
      buffer: createValidPngBuffer(),
    });
    await page.click('[data-testid="edit-submit"]');

    await expect(page).toHaveURL(/student\/view\.php/);
    await expect(page.locator('[data-testid="flash-success"]')).toContainText('updated successfully');
    await expect(page.locator('body')).toContainText('Updated Editable Title');

    await logout(page);

    // Student B cannot edit Student A's complaint via direct URL
    await loginAs(page, TEST_USERS.studentB.email, TEST_USERS.studentB.password);
    await page.goto(`/edit_complaint.php?id=${compId}`);
    await expect(page).toHaveURL(/student\/view\.php/);
    await expect(page.locator('[data-testid="flash-error"]')).toContainText('permission');
    await logout(page);

    // Move complaint to In Progress and verify owner can no longer edit it
    await executeSql("UPDATE complaints SET status = 'In Progress' WHERE complaint_id = ?", [compId]);
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    await page.goto(`/edit_complaint.php?id=${compId}`);
    await expect(page).toHaveURL(/student\/view\.php/);
    await expect(page.locator('[data-testid="flash-error"]')).toContainText('Pending');
    await logout(page);
  });
});
