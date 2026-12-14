import { test, expect } from '@playwright/test';
import { queryRows, TEST_USERS } from '../helpers/db';
import { createOversizedPngBuffer, createValidPngBuffer, loginAs, logout } from '../helpers/auth';

test.describe('Security - File Upload Validation & Path Traversal', () => {
  test.beforeEach(async ({ page }) => {
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
  });

  test.afterEach(async ({ page }) => {
    if (!page.url().includes('login.php')) {
      await logout(page);
    }
  });

  test('blocks PHP script upload, MIME-spoofed file, double-extension file, and oversized upload', async ({ page }) => {
    const attemptUpload = async (
      title: string,
      file: { name: string; mimeType: string; buffer: Buffer }
    ) => {
      await page.goto('/student/complaint.php');
      await page.fill('input[name="title"]', title);
      await page.fill('textarea[name="description"]', 'Upload security test.');
      await page.setInputFiles('input[name="image"]', file);
      await page.click('[data-testid="complaint-submit"]');
      await expect(page.locator('[data-testid="complaint-error"]')).toBeVisible();
    };

    // 1. Direct PHP file
    await attemptUpload('Malicious PHP Upload', {
      name: 'shell.php',
      mimeType: 'application/x-php',
      buffer: Buffer.from('<?php echo "pwned"; ?>'),
    });

    // 2. Spoofed PNG extension with PHP payload content
    await attemptUpload('MIME Spoofed Upload', {
      name: 'fake.png',
      mimeType: 'image/png',
      buffer: Buffer.from('<?php echo "not a real png"; ?>'),
    });

    // 3. Double-extension file (even with real PNG bytes)
    await attemptUpload('Double Extension Upload', {
      name: 'avatar.php.png',
      mimeType: 'image/png',
      buffer: createValidPngBuffer(),
    });

    // 4. Path traversal filename with fake payload
    await attemptUpload('Traversal Upload', {
      name: '../../evil.php',
      mimeType: 'application/octet-stream',
      buffer: Buffer.from('<?php echo 1; ?>'),
    });

    // 5. Oversized file (>2 MB)
    await attemptUpload('Oversized Upload Security', {
      name: 'oversized.png',
      mimeType: 'image/png',
      buffer: createOversizedPngBuffer(),
    });

    // Verify NONE of the rejected attempts created a complaint row
    const rows = await queryRows(
      'SELECT complaint_id FROM complaints WHERE title IN (?, ?, ?, ?, ?)',
      [
        'Malicious PHP Upload',
        'MIME Spoofed Upload',
        'Double Extension Upload',
        'Traversal Upload',
        'Oversized Upload Security',
      ]
    );
    expect(rows.length).toBe(0);
  });
});
