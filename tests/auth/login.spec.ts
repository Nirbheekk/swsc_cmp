import { test, expect } from '@playwright/test';
import { spawn } from 'child_process';
import { clearLoginAttempts, getDbConnection, PHP_BIN, phpHashPassword, PROJECT_ROOT, queryRows, TEST_DB_NAME, TEST_USERS } from '../helpers/db';
import { loginAs } from '../helpers/auth';

test.describe('Authentication - Login & Session', () => {
  test.beforeEach(async () => {
    await clearLoginAttempts();
  });

  test('logs in with valid student credentials and sets HttpOnly session cookie', async ({ page, context }) => {
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    await expect(page).toHaveURL(/student\/dashboard\.php/);

    const cookies = await context.cookies();
    const sess = cookies.find((c) => c.name === 'PHPSESSID');
    expect(sess).toBeDefined();
    expect(sess?.httpOnly).toBe(true);
    expect(sess?.sameSite).toBe('Lax');
  });

  test('rejects incorrect credentials without user enumeration and enforces rate limiting', async ({ page }) => {
    await page.goto('/login.php');
    await page.fill('input[name="email"]', TEST_USERS.studentA.email);
    await page.fill('input[name="password"]', 'WrongPass123');
    await page.click('[data-testid="login-submit"]');
    const errExisting = await page.locator('[data-testid="login-error"]').textContent();

    await page.fill('input[name="email"]', 'nonexistent.user@test.swsc.local');
    await page.fill('input[name="password"]', 'WrongPass123');
    await page.click('[data-testid="login-submit"]');
    const errMissing = await page.locator('[data-testid="login-error"]').textContent();

    expect(errExisting?.trim()).toBe(errMissing?.trim());

    // Trigger rate limit (5 failed attempts total for studentA)
    for (let i = 0; i < 5; i++) {
      await page.fill('input[name="email"]', TEST_USERS.studentA.email);
      await page.fill('input[name="password"]', `WrongPass${i}`);
      await page.click('[data-testid="login-submit"]');
    }
    await expect(page.locator('[data-testid="login-error"]')).toContainText('Too many failed login attempts');
    await clearLoginAttempts();
  });

  test('auto-upgrades legacy MD5 account to bcrypt on login', async ({ page }) => {
    const before = await queryRows('SELECT password FROM users WHERE email = ?', [TEST_USERS.legacyMd5.email]);
    expect(String(before[0].password).length).toBe(32);

    await loginAs(page, TEST_USERS.legacyMd5.email, TEST_USERS.legacyMd5.password);
    await expect(page).toHaveURL(/student\/dashboard\.php/);

    const after = await queryRows('SELECT password FROM users WHERE email = ?', [TEST_USERS.legacyMd5.email]);
    expect(String(after[0].password).startsWith('$2y$')).toBe(true);
  });

  test('redirects unauthenticated requests to protected pages to login', async ({ page }) => {
    for (const url of ['/student/dashboard.php', '/teacher/dashboard.php', '/admin/dashboard.php', '/admin/complaints.php', '/complaint_detail.php?id=1']) {
      await page.goto(url);
      await expect(page).toHaveURL(/login\.php/);
    }
  });

  test('enforces idle session expiration', async ({ browser }) => {
    const shortPort = 8091;
    const shortUrl = `http://127.0.0.1:${shortPort}`;
    const proc = spawn(PHP_BIN, ['-S', `127.0.0.1:${shortPort}`, '-t', PROJECT_ROOT], {
      cwd: PROJECT_ROOT,
      env: {
        ...process.env,
        SWSC_DB_NAME: TEST_DB_NAME,
        SWSC_MAIL_MODE: 'log',
        SWSC_BASE_URL: shortUrl,
        SWSC_SESSION_TIMEOUT: '5',
      },
      stdio: 'ignore',
    });

    try {
      // Wait for short-timeout server to bind
      for (let i = 0; i < 20; i++) {
        try {
          const res = await fetch(`${shortUrl}/index.php`);
          if (res.ok) break;
        } catch {
          await new Promise((r) => setTimeout(r, 200));
        }
      }

      const context = await browser.newContext({ baseURL: shortUrl });
      const page = await context.newPage();
      await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
      await expect(page).toHaveURL(/student\/dashboard\.php/);

      // Wait longer than 5s timeout
      await page.waitForTimeout(6200);
      await page.goto('/student/dashboard.php');
      await expect(page).toHaveURL(/login\.php/);
      await expect(page.locator('[data-testid="login-error"]')).toContainText('session has expired');
      await context.close();
    } finally {
      proc.kill();
    }
  });

  test('forces first-login password change for admin using default admin123 and blocks admin routes until rotated', async ({ page, browser }) => {
    const conn = await getDbConnection();
    const defaultAdminEmail = `default_admin_${Date.now()}@test.swsc.local`;
    const defaultHash = phpHashPassword('admin123');
    const rotatedPass = 'RotatedAdmin99!';
    let uid = 0;
    const secondContext = await browser.newContext();
    const secondPage = await secondContext.newPage();

    try {
      const [ins]: any = await conn.execute(
        "INSERT INTO users (full_name, email, password, phone, role, session_version, is_active) VALUES ('Default Admin Test', ?, ?, '01-5550999', 'admin', 1, 1)",
        [defaultAdminEmail, defaultHash]
      );
      uid = Number(ins.insertId);

      // Open a second concurrent session as the same default admin (must be invalidated after rotation)
      await loginAs(secondPage, defaultAdminEmail, 'admin123');
      await expect(secondPage).toHaveURL(/change_password\.php/);

      // Logging in with default admin123 must force redirect to change_password.php with Cache-Control: no-store
      await loginAs(page, defaultAdminEmail, 'admin123');
      await expect(page).toHaveURL(/change_password\.php/);
      await expect(page.locator('[data-testid="forced-password-banner"]')).toBeVisible();
      const cpResp = await page.goto('/change_password.php');
      expect(cpResp?.headers()['cache-control'] || '').toContain('no-store');

      // Direct navigation to admin routes, complaint details, and edit/delete endpoints must stay blocked until rotated
      await page.goto('/admin/dashboard.php');
      await expect(page).toHaveURL(/change_password\.php/);
      await page.goto('/admin/users.php');
      await expect(page).toHaveURL(/change_password\.php/);
      await page.goto('/complaint_detail.php?id=1');
      await expect(page).toHaveURL(/change_password\.php/);
      await page.goto('/edit_complaint.php?id=1');
      await expect(page).toHaveURL(/change_password\.php/);

      const attBlocked = await page.context().request.get('/attachment.php?id=1');
      expect(attBlocked.status()).toBe(403);

      // Forged POST without CSRF token must be rejected
      const forgedCp = await page.context().request.post('/change_password.php', {
        form: { current_password: 'admin123', new_password: rotatedPass, confirm_password: rotatedPass },
      });
      expect(forgedCp.status()).toBe(403);

      // Reusing admin123 must be rejected
      await page.fill('input[name="current_password"]', 'admin123');
      await page.fill('input[name="new_password"]', 'admin123');
      await page.fill('input[name="confirm_password"]', 'admin123');
      await page.click('[data-testid="change-password-submit"]');
      await expect(page.locator('[data-testid="change-password-error"]')).toBeVisible();

      // Setting a strong unique password rotates hash, increments session_version, invalidates second session, and unlocks admin dashboard
      await page.fill('input[name="current_password"]', 'admin123');
      await page.fill('input[name="new_password"]', rotatedPass);
      await page.fill('input[name="confirm_password"]', rotatedPass);
      await page.click('[data-testid="change-password-submit"]');
      await expect(page).toHaveURL(/admin\/dashboard\.php/);

      const [rows]: any = await conn.execute('SELECT session_version FROM users WHERE user_id = ?', [uid]);
      expect(Number(rows[0].session_version)).toBe(2);

      // Second session must be invalidated on next request
      await secondPage.goto('/admin/dashboard.php');
      await expect(secondPage).toHaveURL(/login\.php/);

      // Old default password must no longer work; rotated password succeeds directly to admin dashboard
      await page.context().clearCookies();
      await page.goto('/login.php');
      await page.fill('input[name="email"]', defaultAdminEmail);
      await page.fill('input[name="password"]', 'admin123');
      await page.click('[data-testid="login-submit"]');
      await expect(page).toHaveURL(/login\.php/);
      await expect(page.locator('[data-testid="login-error"]')).toBeVisible();

      await loginAs(page, defaultAdminEmail, rotatedPass);
      await expect(page).toHaveURL(/admin\/dashboard\.php/);
    } finally {
      await secondContext.close();
      if (uid > 0) {
        await conn.execute('DELETE FROM users WHERE user_id = ?', [uid]);
      }
      await conn.end();
    }
  });
});
