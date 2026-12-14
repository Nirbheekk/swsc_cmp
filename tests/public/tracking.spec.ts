import { test, expect } from '@playwright/test';
import { TEST_USERS } from '../helpers/db';
import { createValidPngBuffer, loginAs, logout, submitComplaint } from '../helpers/auth';

test.describe('Public Tracking', () => {
  test('tracks valid complaints while protecting submitter privacy and blocking sequential guessing', async ({ page }) => {
    // Create one standard complaint (with attachment) and one anonymous complaint as Student A
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    const standardTid = await submitComplaint(page, 'student', {
      title: 'Public Track Standard Complaint',
      description: 'Private detailed description with student info 9841000001',
      priority: 'High',
      anonymous: false,
      file: { name: 'evidence.png', mimeType: 'image/png', buffer: createValidPngBuffer() },
    });
    const anonTid = await submitComplaint(page, 'student', {
      title: 'Public Track Anonymous Complaint',
      description: 'Anonymous issue details',
      priority: 'Low',
      anonymous: true,
    });
    await logout(page);

    // 1. Verify non-sequential format (CMP-XXXXXXXX hex)
    expect(standardTid).toMatch(/^CMP-[A-F0-9]{8}$/);
    expect(anonTid).toMatch(/^CMP-[A-F0-9]{8}$/);

    // 2. Search standard complaint publicly -> shows status/title/remarks, hides name/email/phone/image/description
    await page.goto('/track.php');
    await page.fill('[data-testid="tracking-input"]', standardTid);
    await page.click('[data-testid="tracking-submit"]');

    const resultBox = page.locator('[data-testid="tracking-result"]');
    await expect(resultBox).toBeVisible();
    await expect(resultBox).toContainText('Public Track Standard Complaint');
    await expect(resultBox).toContainText('Pending');
    await expect(resultBox).toContainText('Identity Protected');
    await expect(resultBox).not.toContainText(TEST_USERS.studentA.name);
    await expect(resultBox).not.toContainText(TEST_USERS.studentA.email);
    await expect(resultBox).not.toContainText(TEST_USERS.studentA.phone);
    await expect(resultBox).not.toContainText('Private detailed description');
    await expect(resultBox.locator('img')).toHaveCount(0);

    // 3. Search anonymous complaint publicly -> shows Anonymous, no personal data
    await page.fill('[data-testid="tracking-input"]', anonTid);
    await page.click('[data-testid="tracking-submit"]');
    await expect(resultBox).toContainText('Anonymous');
    await expect(resultBox).not.toContainText(TEST_USERS.studentA.name);
    await expect(resultBox).not.toContainText(TEST_USERS.studentA.email);

    // 4. Invalid tracking ID
    await page.fill('[data-testid="tracking-input"]', 'CMP-INVALID99');
    await page.click('[data-testid="tracking-submit"]');
    await expect(page.locator('[data-testid="tracking-not-found"]')).toBeVisible();

    // 5. Guessing sequential IDs (CMP-001, CMP-002, CMP-003) returns not found
    for (const guess of ['CMP-001', 'CMP-002', 'CMP-003']) {
      await page.fill('[data-testid="tracking-input"]', guess);
      await page.click('[data-testid="tracking-submit"]');
      await expect(page.locator('[data-testid="tracking-not-found"]')).toBeVisible();
    }

    // 6. Unauthenticated attempt to open complaint_detail.php redirects to login
    await page.goto('/complaint_detail.php?id=1');
    await expect(page).toHaveURL(/login\.php/);
  });
});
