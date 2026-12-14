import { test, expect } from '@playwright/test';
import { spawn } from 'child_process';
import fs from 'fs';
import path from 'path';
import { clearCapturedEmails, PHP_BIN, PROJECT_ROOT, queryRows, readCapturedEmails, TEST_DB_NAME, TEST_USERS } from '../helpers/db';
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

      await context.close();
    } finally {
      proc.kill();
    }
  });
});
