import { test, expect } from '@playwright/test';
import { TEST_USERS } from '../helpers/db';
import { loginAs, logout } from '../helpers/auth';

const APACHE_BASE_URL = process.env.APACHE_BASE_URL || 'http://localhost/swsc_cmp';

test.describe('Security - Authorization, CSP, SRI & Protected File Access', () => {
  test('enforces strict role isolation across student, teacher, and admin routes', async ({ page }) => {
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    for (const url of [
      '/admin/dashboard.php',
      '/admin/complaints.php',
      '/admin/users.php',
      '/admin/mail_test.php',
      '/teacher/dashboard.php',
      '/teacher/complaint.php',
      '/teacher/view.php',
    ]) {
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
      '/migrations/003_security_remediation.sql',
    ];

    for (const relPath of protectedPaths) {
      const resp = await request.get(`${APACHE_BASE_URL}${relPath}`, { maxRedirects: 0 });
      expect([403, 404], `Expected ${relPath} to be blocked on Apache, got ${resp.status()}`).toContain(resp.status());
    }
  });

  test('emits strict CSP without unsafe-inline, verifies CDN SRI integrity, and incurs zero CSP violations in browser', async ({ page, request }) => {
    const resp = await request.get('/index.php');
    const headers = resp.headers();
    expect(headers['x-content-type-options']).toBe('nosniff');
    expect(headers['x-frame-options']).toBe('DENY');
    expect(headers['referrer-policy']).toBe('strict-origin-when-cross-origin');
    expect(headers['content-security-policy']).toContain("default-src 'self'");
    expect(headers['content-security-policy']).toContain("frame-ancestors 'none'");
    expect(headers['content-security-policy']).toContain("base-uri 'self'");
    expect(headers['content-security-policy']).not.toContain('unsafe-inline');
    expect(headers['x-powered-by']).toBeUndefined();

    const cspViolations: string[] = [];
    const consoleErrors: string[] = [];
    await page.addInitScript(() => {
      document.addEventListener('securitypolicyviolation', (e) => {
        (window as unknown as { __cspViolations: string[] }).__cspViolations =
          (window as unknown as { __cspViolations?: string[] }).__cspViolations || [];
        (window as unknown as { __cspViolations: string[] }).__cspViolations.push(
          `${e.violatedDirective}: ${e.blockedURI}`
        );
      });
    });
    page.on('console', (msg) => {
      if (msg.type() === 'error') {
        consoleErrors.push(msg.text());
      }
    });

    for (const url of ['/index.php', '/login.php', '/register.php', '/track.php']) {
      await page.goto(url);
      // Verify all external CDN stylesheets/scripts carry SHA-384 SRI and crossorigin="anonymous"
      const missingSri = await page.evaluate(() => {
        const nodes = Array.from(document.querySelectorAll('link[href^="https://"], script[src^="https://"]'));
        return nodes
          .filter((el) => !el.getAttribute('integrity')?.startsWith('sha384-') || el.getAttribute('crossorigin') !== 'anonymous')
          .map((el) => el.outerHTML);
      });
      expect(missingSri, `Missing SRI on ${url}`).toEqual([]);

      const pageViolations = await page.evaluate(
        () => (window as unknown as { __cspViolations?: string[] }).__cspViolations || []
      );
      cspViolations.push(...pageViolations);
    }

    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    for (const url of ['/admin/dashboard.php', '/admin/complaints.php', '/admin/users.php', '/admin/mail_test.php']) {
      await page.goto(url);
      const pageViolations = await page.evaluate(
        () => (window as unknown as { __cspViolations?: string[] }).__cspViolations || []
      );
      cspViolations.push(...pageViolations);
    }
    await logout(page);

    expect(cspViolations).toEqual([]);
    expect(consoleErrors).toEqual([]);
  });
});
