import { test, expect } from '@playwright/test';
import { clearCapturedEmails, queryRows, readCapturedEmails, TEST_USERS } from '../helpers/db';
import { createOversizedPngBuffer, createValidPngBuffer, loginAs, logout, submitComplaint } from '../helpers/auth';

test.describe('Student - Complaint Creation', () => {
  test.beforeEach(async ({ page }) => {
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
  });

  test.afterEach(async ({ page }) => {
    if (!page.url().includes('login.php')) {
      await logout(page);
    }
  });

  test('submits a standard complaint and sends user + admin notifications', async ({ page }) => {
    clearCapturedEmails();
    const tid = await submitComplaint(page, 'student', {
      title: 'Broken fan in Room 204',
      description: 'Ceiling fan makes loud noise during lectures.',
      priority: 'Medium',
    });
    expect(tid).toMatch(/^CMP-[A-F0-9]{8}$/);

    const emails = readCapturedEmails();
    expect(emails.some((m) => m.to.includes(TEST_USERS.studentA.email) && m.subject.includes(tid))).toBeTruthy();
    expect(emails.some((m) => m.to.includes(TEST_USERS.admin.email) && m.subject.includes(tid))).toBeTruthy();
  });

  test('submits a complaint with a valid image and renders attachment on detail page', async ({ page }) => {
    const tid = await submitComplaint(page, 'student', {
      title: 'Wi-Fi router unplugged',
      description: 'Lab 2 access point power adapter is damaged.',
      priority: 'High',
      file: { name: 'router.png', mimeType: 'image/png', buffer: createValidPngBuffer() },
    });

    const rows = await queryRows('SELECT complaint_id, image_path FROM complaints WHERE tracking_id = ?', [tid]);
    expect(rows.length).toBe(1);
    expect(String(rows[0].image_path)).toMatch(/^private\/\d+_[a-f0-9]+\.png$/);

    await page.goto(`/complaint_detail.php?id=${rows[0].complaint_id}`);
    const img = page.locator('[data-testid="detail-image"]');
    await expect(img).toBeVisible();
    const imgSrc = await img.getAttribute('src');
    expect(imgSrc).toBe(`attachment.php?id=${rows[0].complaint_id}`);
    const naturalWidth = await img.evaluate((el: HTMLImageElement) => el.naturalWidth);
    expect(naturalWidth).toBeGreaterThan(0);
  });

  test('submits an anonymous complaint without emailing the student', async ({ page }) => {
    clearCapturedEmails();
    const tid = await submitComplaint(page, 'student', {
      title: 'Anonymous Canteen Hygiene Issue',
      description: 'Water dispenser near canteen needs cleaning.',
      priority: 'Low',
      anonymous: true,
    });
    expect(tid).toMatch(/^CMP-[A-F0-9]{8}$/);

    const emails = readCapturedEmails();
    expect(emails.some((m) => m.to.includes(TEST_USERS.studentA.email))).toBeFalsy();
    expect(emails.some((m) => m.to.includes(TEST_USERS.admin.email) && m.subject.includes(tid))).toBeTruthy();
  });

  test('rejects missing required fields and oversized image (>2 MB)', async ({ page }) => {
    await page.goto('/student/complaint.php');
    await page.fill('input[name="title"]', '');
    await page.fill('textarea[name="description"]', '');
    await page.click('[data-testid="complaint-submit"]');
    await expect(page.locator('[data-testid="complaint-error"]')).toContainText('Title is required');

    // Oversized image (>2 MB) must be rejected loudly, NOT silently saved without attachment
    await page.fill('input[name="title"]', 'Oversized Image Test');
    await page.fill('textarea[name="description"]', 'Should fail due to oversized file.');
    await page.setInputFiles('input[name="image"]', {
      name: 'huge.png',
      mimeType: 'image/png',
      buffer: createOversizedPngBuffer(),
    });
    await page.click('[data-testid="complaint-submit"]');
    await expect(page.locator('[data-testid="complaint-error"]')).toContainText('2 MB');

    const rows = await queryRows('SELECT complaint_id FROM complaints WHERE title = ?', ['Oversized Image Test']);
    expect(rows.length).toBe(0);
  });
});
