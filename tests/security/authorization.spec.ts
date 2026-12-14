import { test, expect } from '@playwright/test';
import { TEST_USERS } from '../helpers/db';
import { loginAs, logout } from '../helpers/auth';

const APACHE_BASE_URL = process.env.APACHE_BASE_URL || 'http://localhost/swsc_cmp';

test.describe('Security - Authorization & Protected File Access', () => {
  test('enforces strict role isolation across student, teacher, and admin routes', async ({ page }) => {
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    for (const url of ['/admin/dashboard.php', '/admin/complaints.php', '/admin/mail_test.php', '/teacher/dashboard.php', '/teacher/complaint.php', '/teacher/view.php']) {
      await page.goto(url);
      await expect(page).toHaveURL(/student\/dashboard\.php/);
    }
    await logout(page);

    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    for (const url of ['/student/dashboard.php', '/teacher/dashboard.php']) {
      await page.goto(url);
      await expect(page).toHaveURL(/admin\/dashboard\.php/);
    }
    await logout(page);
  });

  test('blocks direct HTTP access to protected configs, logs, git metadata, and SQL files on Apache', async ({ request }) => {
    const protectedPaths = [
      '/includes/db.php',
      '/includes/mail_config.php',
      '/includes/mail_config.example.php',
      '/logs/mail_errors.log',
      '/.git/HEAD',
      '/database.sql',
      '/migrations/001_audit_hardening.sql',
    ];

    for (const relPath of protectedPaths) {
      const resp = await request.get(`${APACHE_BASE_URL}${relPath}`, { maxRedirects: 0 });
      expect([403, 404], `Expected ${relPath} to be blocked on Apache, got ${resp.status()}`).toContain(resp.status());
    }
  });

  test('emits baseline security headers on responses', async ({ request }) => {
    const resp = await request.get('/index.php');
    const headers = resp.headers();
    expect(headers['x-content-type-options']).toBe('nosniff');
    expect(headers['x-frame-options']).toBe('DENY');
    expect(headers['referrer-policy']).toBe('strict-origin-when-cross-origin');
    expect(headers['content-security-policy']).toContain("default-src 'self'");
    expect(headers['x-powered-by']).toBeUndefined();
  });
});
