import { test, expect } from '@playwright/test';
import { queryRows, TEST_USERS } from '../helpers/db';
import { loginAs, logout, submitComplaint } from '../helpers/auth';

test.describe('Security - IDOR Prevention', () => {
  test('prevents cross-user viewing, editing, and deleting of complaints via ID tampering', async ({ page }) => {
    // Student A creates a private complaint
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    const tid = await submitComplaint(page, 'student', {
      title: 'Private IDOR Target',
      description: 'Confidential content belonging to Student A.',
      priority: 'Medium',
    });
    await logout(page);

    const rows = await queryRows('SELECT complaint_id FROM complaints WHERE tracking_id = ?', [tid]);
    const compId = Number(rows[0].complaint_id);

    // Student B attempts direct view, edit, and delete of Student A's complaint
    await loginAs(page, TEST_USERS.studentB.email, TEST_USERS.studentB.password);

    await page.goto(`/complaint_detail.php?id=${compId}`);
    await expect(page).toHaveURL(/student\/view\.php/);
    await expect(page.locator('[data-testid="flash-error"]')).toContainText('permission');

    await page.goto(`/edit_complaint.php?id=${compId}`);
    await expect(page).toHaveURL(/student\/view\.php/);
    await expect(page.locator('[data-testid="flash-error"]')).toContainText('permission');

    const csrf = await page.locator('form[action="../logout.php"] input[name="csrf_token"]').inputValue();
    await page.request.post('/delete_complaint.php', {
      form: { csrf_token: csrf, id: String(compId) },
    });

    const verify = await queryRows('SELECT title FROM complaints WHERE complaint_id = ?', [compId]);
    expect(verify.length).toBe(1);
    expect(verify[0].title).toBe('Private IDOR Target');

    await logout(page);
  });
});
