import { test, expect } from '@playwright/test';
import { spawn } from 'child_process';
import fs from 'fs';
import path from 'path';
import { clearCapturedEmails, executeSql, PHP_BIN, PROJECT_ROOT, queryRows, readCapturedEmails, TEST_DB_NAME, TEST_USERS } from '../helpers/db';
import { loginAs, logout, submitComplaint } from '../helpers/auth';

test.describe('Admin - Email Settings & Test Delivery', () => {
  test('displays masked SMTP configuration without leaking password and sends test email', async ({ page }) => {
    clearCapturedEmails();
    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await page.goto('/admin/mail_test.php');

    await expect(page.locator('h3')).toContainText('Email Settings');
    // Must never display raw asterisks matching password length or plaintext secrets
    await expect(page.locator('body')).not.toContainText('****************');

    await page.fill('#test-email-input', 'verify.smtp@test.swsc.local');
    await page.click('[data-testid="send-test-email-btn"]');
    await expect(page.locator('[data-testid="mail-test-result"]')).toContainText('sent successfully');

    const emails = readCapturedEmails();
    expect(emails.some((m) => m.to.includes('verify.smtp@test.swsc.local') && m.subject.includes('Notification Test'))).toBe(true);
    await logout(page);
  });

  test('preserves saved complaint on mail failure, honors SWSC_MAIL_ENCRYPTION, and never logs secrets', async ({ browser }) => {
    const failPort = 8092;
    const failUrl = `http://127.0.0.1:${failPort}`;
    const sentinelSecret = 'DUMMY_SECRET_TOKEN_987654';
    const proc = spawn(PHP_BIN, ['-S', `127.0.0.1:${failPort}`, '-t', PROJECT_ROOT], {
      cwd: PROJECT_ROOT,
      env: {
        ...process.env,
        SWSC_DB_NAME: TEST_DB_NAME,
        SWSC_MAIL_MODE: 'fail',
        SWSC_MAIL_ENCRYPTION: 'ssl',
        SWSC_MAIL_PASSWORD: sentinelSecret,
        SWSC_BASE_URL: failUrl,
        SWSC_ADMIN_EMAILS: 'admin@test.swsc.local',
      },
      stdio: 'ignore',
    });

    try {
      for (let i = 0; i < 20; i++) {
        try {
          const res = await fetch(`${failUrl}/index.php`);
          if (res.ok) break;
        } catch {
          await new Promise((r) => setTimeout(r, 200));
        }
      }

      const context = await browser.newContext({ baseURL: failUrl });
      const page = await context.newPage();

      // Verify SWSC_MAIL_ENCRYPTION=ssl surfaces in Admin Email Settings and password stays hidden
      await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
      await page.goto('/admin/mail_test.php');
      await expect(page.locator('body')).toContainText('(ssl)');
      await expect(page.locator('body')).not.toContainText(sentinelSecret);
      await logout(page);

      // Verify student complaint is still saved cleanly when mail delivery fails
      await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
      const tid = await submitComplaint(page, 'student', {
        title: 'Saved Despite Mail Failure',
        description: 'Complaint persistence verified even when SMTP fails.',
        priority: 'Medium',
      });
      await expect(page.locator('.alert-warning')).toContainText('email notification could not be sent');

      const rows = await queryRows('SELECT complaint_id FROM complaints WHERE tracking_id = ?', [tid]);
      expect(rows.length).toBe(1);

      const mailLogPath = path.join(PROJECT_ROOT, 'logs', 'mail_errors.log');
      expect(fs.existsSync(mailLogPath)).toBe(true);
      const logContent = fs.readFileSync(mailLogPath, 'utf-8');
      expect(logContent).toContain('Simulated SMTP delivery failure');
      expect(logContent).not.toContain(sentinelSecret);

      // Verify admin password reset under SWSC_MAIL_MODE=fail does NOT claim success,
      // shows warning + Retry button, invalidates user sessions, clears undelivered token,
      // and logs ZERO raw reset tokens
      await logout(page);
      const targetUser = TEST_USERS.teacherB;
      const targetRowBefore = await queryRows('SELECT user_id, session_version FROM users WHERE email = ?', [targetUser.email]);
      const targetUid = Number(targetRowBefore[0].user_id);
      const versionBefore = Number(targetRowBefore[0].session_version);

      await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
      await page.goto('/admin/users.php');
      page.once('dialog', (d) => d.accept());
      await page.click(`[data-testid="admin-reset-user-${targetUid}"]`);

      await expect(page.locator('[data-testid="admin-users-success"]')).toHaveCount(0);
      await expect(page.locator('[data-testid="admin-users-warning"]')).toContainText('could not be delivered');
      await expect(page.locator('[data-testid="admin-reset-retry-btn"]')).toBeVisible();

      // Clicking retry button under continued SMTP failure still warns without false success
      await page.click('[data-testid="admin-reset-retry-btn"]');
      await expect(page.locator('[data-testid="admin-users-success"]')).toHaveCount(0);
      await expect(page.locator('[data-testid="admin-users-warning"]')).toContainText('could not be delivered');

      const targetRowAfterFail = await queryRows('SELECT session_version, reset_token, reset_email_sent FROM users WHERE user_id = ?', [targetUid]);
      expect(Number(targetRowAfterFail[0].session_version)).toBeGreaterThanOrEqual(versionBefore + 1);
      expect(targetRowAfterFail[0].reset_token).toBeNull();
      expect(Number(targetRowAfterFail[0].reset_email_sent)).toBe(0);

      // Invalid recipient email on target account is rejected cleanly without false success
      const origEmail = targetUser.email;
      await executeSql("UPDATE users SET email = 'not-a-valid-email' WHERE user_id = ?", [targetUid]);
      await page.goto('/admin/users.php');
      page.once('dialog', (d) => d.accept());
      await page.click(`[data-testid="admin-reset-user-${targetUid}"]`);
      await expect(page.locator('[data-testid="admin-users-error"]')).toContainText('valid email address');
      await executeSql('UPDATE users SET email = ? WHERE user_id = ?', [origEmail, targetUid]);

      // Verify no 64-hex raw reset token was written into logs
      for (const logFile of ['app_errors.log', 'mail_errors.log', 'security.log']) {
        const fullLog = path.join(PROJECT_ROOT, 'logs', logFile);
        if (fs.existsSync(fullLog)) {
          const text = fs.readFileSync(fullLog, 'utf-8');
          expect(text).not.toMatch(/reset_password\.php\?token=[a-f0-9]{64}/i);
        }
      }

      await context.close();
    } finally {
      proc.kill();
    }
  });

  test('admin reset retry succeeds once mail recovers and repeated clicks do not invalidate an already-delivered link', async ({ page }) => {
    clearCapturedEmails();
    const targetUser = TEST_USERS.teacherB;
    const row = await queryRows('SELECT user_id FROM users WHERE email = ?', [targetUser.email]);
    const targetUid = Number(row[0].user_id);

    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await page.goto('/admin/users.php');

    // First reset succeeds under SWSC_MAIL_MODE=log
    page.once('dialog', (d) => d.accept());
    await page.click(`[data-testid="admin-reset-user-${targetUid}"]`);
    await expect(page.locator('[data-testid="admin-users-success"]')).toContainText('password reset link sent');

    const firstTokenRow = await queryRows('SELECT reset_token, reset_email_sent FROM users WHERE user_id = ?', [targetUid]);
    expect(firstTokenRow[0].reset_token).not.toBeNull();
    expect(Number(firstTokenRow[0].reset_email_sent)).toBe(1);
    const firstHash = String(firstTokenRow[0].reset_token);

    // Second click while active link is already delivered must NOT overwrite the valid reset_token
    page.once('dialog', (d) => d.accept());
    await page.click(`[data-testid="admin-reset-user-${targetUid}"]`);
    await expect(page.locator('[data-testid="admin-users-warning"]')).toContainText('already delivered');

    const secondTokenRow = await queryRows('SELECT reset_token FROM users WHERE user_id = ?', [targetUid]);
    expect(String(secondTokenRow[0].reset_token)).toBe(firstHash);

    await logout(page);

    // Original delivered link still works
    const resetMail = readCapturedEmails().find((m) => m.to.includes(targetUser.email) && m.subject.includes('Password Reset'));
    expect(resetMail).toBeDefined();
    const rawToken = resetMail!.html.match(/reset_password\.php\?token=([a-f0-9]{64})/i)![1];
    await page.goto(`/reset_password.php?token=${rawToken}`);
    await page.fill('input[name="password"]', targetUser.password);
    await page.fill('input[name="password_confirm"]', targetUser.password);
    await page.click('[data-testid="reset-submit"]');
    await expect(page.locator('[data-testid="reset-success"]')).toBeVisible();
  });
});
