import { test, expect } from '@playwright/test';
import fs from 'fs';
import os from 'os';
import path from 'path';
import { executeSql, queryRows, TEST_USERS } from '../helpers/db';
import { createValidPngBuffer, loginAs, logout, submitComplaint } from '../helpers/auth';

const PRIVATE_UPLOAD_DIR =
  process.env.SWSC_UPLOAD_STORAGE_DIR || path.join(os.tmpdir(), 'swsc_cmp_pw_private_uploads');
const APACHE_BASE_URL = process.env.APACHE_BASE_URL || 'http://localhost/swsc_cmp';

test.describe('Security - Private Attachment Authorization & Serving', () => {
  test('enforces strict role/owner access, blocks unauthenticated & traversal requests, and validates MIME & missing files', async ({ page, browser, request }) => {
    // Student A uploads a private image attachment
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    const tid = await submitComplaint(page, 'student', {
      title: 'Private Attachment Auth Test',
      description: 'Attachment must only be accessible to owner and admin.',
      priority: 'High',
      file: { name: 'secret-evidence.png', mimeType: 'image/png', buffer: createValidPngBuffer() },
    });

    const rows = await queryRows('SELECT complaint_id, image_path FROM complaints WHERE tracking_id = ?', [tid]);
    const compId = Number(rows[0].complaint_id);
    const storedPath = String(rows[0].image_path);
    expect(storedPath).toMatch(/^private\/\d+_[a-f0-9]+\.png$/);

    // 1. Owner (Student A) can fetch attachment with strict headers
    const ownerResp = await page.request.get(`/attachment.php?id=${compId}`);
    expect(ownerResp.status()).toBe(200);
    expect(ownerResp.headers()['content-type']).toBe('image/png');
    expect(ownerResp.headers()['x-content-type-options']).toBe('nosniff');
    expect(ownerResp.headers()['cache-control']).toContain('private');
    expect(ownerResp.headers()['cache-control']).toContain('no-store');
    expect(ownerResp.headers()['content-disposition']).toContain(`complaint_${compId}.png`);
    await logout(page);

    // 2. Unauthenticated request is denied (HTTP 403)
    const anonCtx = await browser.newContext();
    const unauthResp = await anonCtx.request.get(`/attachment.php?id=${compId}`);
    expect(unauthResp.status()).toBe(403);
    await anonCtx.close();

    // 3. Unrelated student (Student B) is denied (HTTP 403)
    await loginAs(page, TEST_USERS.studentB.email, TEST_USERS.studentB.password);
    const otherStudentResp = await page.request.get(`/attachment.php?id=${compId}`);
    expect(otherStudentResp.status()).toBe(403);
    await logout(page);

    // 4. Unrelated teacher (Teacher A) is denied (HTTP 403)
    await loginAs(page, TEST_USERS.teacherA.email, TEST_USERS.teacherA.password);
    const teacherResp = await page.request.get(`/attachment.php?id=${compId}`);
    expect(teacherResp.status()).toBe(403);
    await logout(page);

    // 5. Administrator can access attachment (HTTP 200) and view it in admin/view_complaint.php
    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    const adminResp = await page.request.get(`/attachment.php?id=${compId}`);
    expect(adminResp.status()).toBe(200);
    expect(adminResp.headers()['content-type']).toBe('image/png');

    await page.goto(`/admin/view_complaint.php?id=${compId}`);
    const adminImg = page.locator('[data-testid="admin-detail-image"]');
    await expect(adminImg).toBeVisible();
    expect(await adminImg.getAttribute('src')).toBe(`../attachment.php?id=${compId}`);

    // 6. Path traversal attempts are rejected (HTTP 400)
    for (const badUrl of [
      '/attachment.php?id=../../includes/db.php',
      `/attachment.php?id=${compId}&file=../../includes/db.php`,
      `/attachment.php?id=${compId}&path=../includes/mail_config.php`,
      '/attachment.php?id=0',
    ]) {
      const badResp = await page.request.get(badUrl);
      expect(badResp.status(), `Expected 400 for ${badUrl}`).toBe(400);
    }

    // 7. Unsupported file type placed in private storage is rejected (HTTP 415)
    const bogusName = '9999999999_fakeinvalid.png';
    fs.writeFileSync(path.join(PRIVATE_UPLOAD_DIR, bogusName), '<?php echo "not an image"; ?>', 'utf-8');
    await executeSql('UPDATE complaints SET image_path = ? WHERE complaint_id = ?', [`private/${bogusName}`, compId]);
    const invalidMimeResp = await page.request.get(`/attachment.php?id=${compId}`);
    expect(invalidMimeResp.status()).toBe(415);
    expect(await invalidMimeResp.text()).not.toContain('<?php');
    fs.unlinkSync(path.join(PRIVATE_UPLOAD_DIR, bogusName));

    // 8. Missing file returns safe HTTP 404 without exposing filesystem paths
    const missingResp = await page.request.get(`/attachment.php?id=${compId}`);
    expect(missingResp.status()).toBe(404);
    const missingBody = await missingResp.text();
    expect(missingBody).not.toContain(PRIVATE_UPLOAD_DIR);
    expect(missingBody).not.toContain('xampp');

    // Restore original path
    await executeSql('UPDATE complaints SET image_path = ? WHERE complaint_id = ?', [storedPath, compId]);
    await logout(page);

    // 9. Direct public HTTP access to legacy uploads/ directory on Apache is denied (HTTP 403)
    const directUploadsResp = await request.get(`${APACHE_BASE_URL}/uploads/.gitkeep`, { maxRedirects: 0 });
    expect([403, 404]).toContain(directUploadsResp.status());
  });
});
