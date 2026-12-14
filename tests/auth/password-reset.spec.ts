import { test, expect } from '@playwright/test';
import crypto from 'crypto';
import { clearCapturedEmails, executeSql, queryRows, readCapturedEmails, TEST_USERS } from '../helpers/db';
import { loginAs, logout } from '../helpers/auth';

test.describe('Authentication - Password Reset', () => {
  test('completes full forgot-password and reset-password workflow with hashed token storage', async ({ page }) => {
    clearCapturedEmails();
    const target = TEST_USERS.studentB;

    await page.goto('/forgot_password.php');
    await page.fill('input[name="email"]', target.email);
    await page.click('[data-testid="forgot-submit"]');
    await expect(page.locator('[data-testid="forgot-success"]')).toBeVisible();

    const emails = readCapturedEmails();
    const resetMail = emails.find((m) => m.to.includes(target.email) && m.subject.includes('Password Reset'));
    expect(resetMail).toBeDefined();

    const match = resetMail!.html.match(/reset_password\.php\?token=([a-f0-9]{64})/i);
    expect(match).not.toBeNull();
    const rawToken = match![1];

    // Verify DB stores SHA-256 hash rather than raw token
    const dbRow = await queryRows('SELECT reset_token FROM users WHERE email = ?', [target.email]);
    const expectedHash = crypto.createHash('sha256').update(rawToken).digest('hex');
    expect(dbRow[0].reset_token).toBe(expectedHash);
    expect(dbRow[0].reset_token).not.toBe(rawToken);

    // Complete password reset
    await page.goto(`/reset_password.php?token=${rawToken}`);
    await page.fill('input[name="password"]', 'NewResetPass9');
    await page.fill('input[name="password_confirm"]', 'NewResetPass9');
    await page.click('[data-testid="reset-submit"]');
    await expect(page.locator('[data-testid="reset-success"]')).toBeVisible();

    // Login with new password succeeds
    await loginAs(page, target.email, 'NewResetPass9');
    await expect(page).toHaveURL(/student\/dashboard\.php/);
    await logout(page);

    // Token cannot be reused
    await page.goto(`/reset_password.php?token=${rawToken}`);
    await expect(page.locator('[data-testid="reset-invalid"]')).toBeVisible();

    // Restore studentB's original password for downstream tests
    await page.goto('/forgot_password.php');
    clearCapturedEmails();
    await page.fill('input[name="email"]', target.email);
    await page.click('[data-testid="forgot-submit"]');
    const restoreMail = readCapturedEmails().find((m) => m.to.includes(target.email));
    const restoreToken = restoreMail!.html.match(/reset_password\.php\?token=([a-f0-9]{64})/i)![1];
    await page.goto(`/reset_password.php?token=${restoreToken}`);
    await page.fill('input[name="password"]', target.password);
    await page.fill('input[name="password_confirm"]', target.password);
    await page.click('[data-testid="reset-submit"]');
    await expect(page.locator('[data-testid="reset-success"]')).toBeVisible();
  });

  test('rejects invalid and expired reset tokens cleanly', async ({ page }) => {
    const resInvalid = await page.goto('/reset_password.php?token=0000000000000000000000000000000000000000000000000000000000000000');
    expect(resInvalid?.status()).toBe(400);
    await expect(page.locator('[data-testid="reset-invalid"]')).toBeVisible();

    // Inject an expired token for studentB
    const expiredRaw = 'a'.repeat(64);
    const expiredHash = crypto.createHash('sha256').update(expiredRaw).digest('hex');
    await executeSql(
      'UPDATE users SET reset_token = ?, reset_expires = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE email = ?',
      [expiredHash, TEST_USERS.studentB.email]
    );

    const resExpired = await page.goto(`/reset_password.php?token=${expiredRaw}`);
    expect(resExpired?.status()).toBe(400);
    await expect(page.locator('[data-testid="reset-invalid"]')).toBeVisible();

    await executeSql('UPDATE users SET reset_token = NULL, reset_expires = NULL WHERE email = ?', [TEST_USERS.studentB.email]);
  });
});
