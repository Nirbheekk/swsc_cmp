import { test, expect } from '@playwright/test';
import fs from 'fs';
import os from 'os';
import path from 'path';
import { queryRows, TEST_USERS } from '../helpers/db';
import { createValidPngBuffer, loginAs, logout, submitComplaint } from '../helpers/auth';

const PRIVATE_UPLOAD_DIR =
  process.env.SWSC_UPLOAD_STORAGE_DIR || path.join(os.tmpdir(), 'swsc_cmp_pw_private_uploads');

test.describe('Student - Complaint Delete', () => {
  test('deletes own Pending complaint + private image and blocks deleting another student complaint', async ({ page }) => {
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    const tid = await submitComplaint(page, 'student', {
      title: 'Complaint To Delete',
      description: 'Will be deleted by owner.',
      file: { name: 'del.png', mimeType: 'image/png', buffer: createValidPngBuffer() },
    });

    const rows = await queryRows('SELECT complaint_id, image_path FROM complaints WHERE tracking_id = ?', [tid]);
    const compId = Number(rows[0].complaint_id);
    const imgFilename = String(rows[0].image_path).replace(/^private\//, '');
    const imgAbsPath = path.join(PRIVATE_UPLOAD_DIR, imgFilename);
    expect(fs.existsSync(imgAbsPath)).toBe(true);
    await logout(page);

    // Student B attempts to POST delete_complaint.php for Student A's complaint
    await loginAs(page, TEST_USERS.studentB.email, TEST_USERS.studentB.password);
    await page.goto('/student/view.php');
    // Fetch CSRF token from logout form
    const csrf = await page.locator('form[action="../logout.php"] input[name="csrf_token"]').inputValue();
    await page.request.post('/delete_complaint.php', {
      form: { csrf_token: csrf, id: String(compId) },
    });
    const stillExists = await queryRows('SELECT complaint_id FROM complaints WHERE complaint_id = ?', [compId]);
    expect(stillExists.length).toBe(1);
    await logout(page);

    // Student A deletes own Pending complaint via UI
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    await page.goto('/student/view.php');
    page.once('dialog', (dialog) => dialog.accept());
    await page.locator(`[data-testid="complaint-row-${compId}"] button[type="submit"]`).click();

    await expect(page.locator('[data-testid="flash-success"]')).toContainText('deleted successfully');
    const afterDel = await queryRows('SELECT complaint_id FROM complaints WHERE complaint_id = ?', [compId]);
    expect(afterDel.length).toBe(0);
    expect(fs.existsSync(imgAbsPath)).toBe(false);
    await logout(page);
  });
});
