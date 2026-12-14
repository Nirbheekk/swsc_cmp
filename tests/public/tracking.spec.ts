import { test, expect } from '@playwright/test';
import { clearLoginAttempts, queryRows, TEST_USERS } from '../helpers/db';
import { createValidPngBuffer, loginAs, logout, submitComplaintWithToken } from '../helpers/auth';

test.describe('Public Tracking - Private Token & Rate Limiting', () => {
  test.beforeEach(async () => {
    await clearLoginAttempts();
  });

  test('requires 128-bit private tracking token, blocks short tracking ID lookup, protects privacy, and throttles invalid attempts', async ({ page }) => {
    // Create one standard complaint (with attachment) and one anonymous complaint as Student A
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    const std = await submitComplaintWithToken(page, 'student', {
      title: 'Public Track Standard Complaint',
      description: 'Private detailed description with student info 9841000001',
      priority: 'High',
      anonymous: false,
      file: { name: 'evidence.png', mimeType: 'image/png', buffer: createValidPngBuffer() },
    });
    const anon = await submitComplaintWithToken(page, 'student', {
      title: 'Public Track Anonymous Complaint',
      description: 'Anonymous issue details',
      priority: 'Low',
      anonymous: true,
    });
    await logout(page);

    // 1. Verify formats: short reference ID + 128-bit (32 hex) private token
    expect(std.trackingId).toMatch(/^CMP-[A-F0-9]{8}$/);
    expect(std.trackingToken).toMatch(/^[a-f0-9]{32}$/);
    expect(anon.trackingToken).toMatch(/^[a-f0-9]{32}$/);

    // 2. GET query string lookup MUST NOT disclose complaint details
    await page.goto(`/track.php?token=${std.trackingToken}`);
    await expect(page.locator('[data-testid="tracking-result"]')).toHaveCount(0);
    await expect(page.locator('[data-testid="tracking-query-notice"]')).toBeVisible();

    // 3. Submitting short Reference ID alone via POST MUST NOT retrieve complaint
    await page.goto('/track.php');
    await page.fill('[data-testid="tracking-input"]', std.trackingId);
    await page.click('[data-testid="tracking-submit"]');
    await expect(page.locator('[data-testid="tracking-result"]')).toHaveCount(0);
    await expect(page.locator('[data-testid="tracking-not-found"]')).toBeVisible();

    // 4. Valid 32-char Private Tracking Token retrieves standard complaint while hiding PII/description/image
    await page.fill('[data-testid="tracking-input"]', std.trackingToken);
    await page.click('[data-testid="tracking-submit"]');

    const resultBox = page.locator('[data-testid="tracking-result"]');
    await expect(resultBox).toBeVisible();
    await expect(resultBox).toContainText('Public Track Standard Complaint');
    await expect(resultBox).toContainText(std.trackingId);
    await expect(resultBox).toContainText('Pending');
    await expect(resultBox).toContainText('Identity Protected');
    await expect(resultBox).not.toContainText(TEST_USERS.studentA.name);
    await expect(resultBox).not.toContainText(TEST_USERS.studentA.email);
    await expect(resultBox).not.toContainText(TEST_USERS.studentA.phone);
    await expect(resultBox).not.toContainText('Private detailed description');
    await expect(resultBox.locator('img')).toHaveCount(0);

    // 5. Valid 32-char Private Tracking Token for anonymous complaint shows Anonymous with zero PII
    await page.fill('[data-testid="tracking-input"]', anon.trackingToken);
    await page.click('[data-testid="tracking-submit"]');
    await expect(resultBox).toContainText('Anonymous');
    await expect(resultBox).not.toContainText(TEST_USERS.studentA.name);
    await expect(resultBox).not.toContainText(TEST_USERS.studentA.email);

    // 6. Verify existing DB complaint token works cleanly
    const dbRow = await queryRows('SELECT tracking_id, tracking_token FROM complaints WHERE tracking_id = ?', [std.trackingId]);
    expect(dbRow[0].tracking_token).toBe(std.trackingToken);

    // 7. Repeated invalid attempts trigger IP rate limiting (HTTP 429)
    await clearLoginAttempts();
    await page.goto('/track.php');
    for (let i = 0; i < 10; i++) {
      await page.fill('[data-testid="tracking-input"]', `0000000000000000000000000000000${i}`);
      await page.click('[data-testid="tracking-submit"]');
      await expect(page.locator('[data-testid="tracking-not-found"]')).toBeVisible();
    }
    await page.fill('[data-testid="tracking-input"]', 'ffffffffffffffffffffffffffffffff');
    await page.click('[data-testid="tracking-submit"]');
    await expect(page.locator('[data-testid="tracking-rate-limited"]')).toContainText('Too many tracking lookup attempts');

    await clearLoginAttempts();

    // 8. Unauthenticated attempt to open complaint_detail.php redirects to login
    await page.goto('/complaint_detail.php?id=1');
    await expect(page).toHaveURL(/login\.php/);
  });
});
