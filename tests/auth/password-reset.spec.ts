import { test, expect } from '@playwright/test';
import crypto from 'crypto';
import { clearCapturedEmails, clearLoginAttempts, executeSql, queryRows, readCapturedEmails, TEST_USERS } from '../helpers/db';
import { loginAs, logout, submitComplaint } from '../helpers/auth';

test.describe('Authentication - Password Reset, Rate Limiting & Session Invalidation', () => {
  test.beforeEach(async () => {
    await clearLoginAttempts();
  });

  test('enforces cooldown, account/IP limits, hashed token storage, and invalidates existing active sessions on password reset', async ({ browser }) => {
    clearCapturedEmails();
    const target = TEST_USERS.studentB;

    // Context A: Student B logs in and maintains an active session
    const ctxA = await browser.newContext();
    const pageA = await ctxA.newPage();
    await loginAs(pageA, target.email, target.password);
    await expect(pageA).toHaveURL(/student\/dashboard\.php/);

    const versionBefore = Number((await queryRows('SELECT session_version FROM users WHERE email = ?', [target.email]))[0].session_version);

    // Context B: Request password reset for target & unknown email -> identical generic response
    const ctxB = await browser.newContext();
    const pageB = await ctxB.newPage();

    await pageB.goto('/forgot_password.php');
    await pageB.fill('input[name="email"]', 'unknown.nonexistent@test.swsc.local');
    await pageB.click('[data-testid="forgot-submit"]');
    const unknownMsg = (await pageB.locator('[data-testid="forgot-success"]').textContent())?.trim();

    await pageB.fill('input[name="email"]', target.email);
    await pageB.click('[data-testid="forgot-submit"]');
    const knownMsg = (await pageB.locator('[data-testid="forgot-success"]').textContent())?.trim();
    expect(knownMsg).toBe(unknownMsg);

    const emailsAfterFirst = readCapturedEmails().filter((m) => m.to.includes(target.email) && m.subject.includes('Password Reset'));
    expect(emailsAfterFirst.length).toBe(1);
    const rawToken = emailsAfterFirst[0].html.match(/reset_password\.php\?token=([a-f0-9]{64})/i)![1];

    // Verify DB stores SHA-256 hash rather than raw token
    const dbRow = await queryRows('SELECT reset_token FROM users WHERE email = ?', [target.email]);
    const expectedHash = crypto.createHash('sha256').update(rawToken).digest('hex');
    expect(dbRow[0].reset_token).toBe(expectedHash);
    expect(dbRow[0].reset_token).not.toBe(rawToken);

    // Cooldown enforcement: immediate second request returns same generic response,
    // does NOT overwrite active reset_token, and does NOT send a second email
    await pageB.fill('input[name="email"]', target.email);
    await pageB.click('[data-testid="forgot-submit"]');
    await expect(pageB.locator('[data-testid="forgot-success"]')).toHaveText(knownMsg!);

    const dbRowAfterCooldown = await queryRows('SELECT reset_token FROM users WHERE email = ?', [target.email]);
    expect(dbRowAfterCooldown[0].reset_token).toBe(expectedHash);
    const emailsAfterSecond = readCapturedEmails().filter((m) => m.to.includes(target.email) && m.subject.includes('Password Reset'));
    expect(emailsAfterSecond.length).toBe(1);

    // Context A is STILL valid before reset is completed
    await pageA.goto('/student/dashboard.php');
    await expect(pageA).toHaveURL(/student\/dashboard\.php/);

    // Complete password reset in Context B
    await pageB.goto(`/reset_password.php?token=${rawToken}`);
    await pageB.fill('input[name="password"]', 'NewResetPass9');
    await pageB.fill('input[name="password_confirm"]', 'NewResetPass9');
    await pageB.click('[data-testid="reset-submit"]');
    await expect(pageB.locator('[data-testid="reset-success"]')).toBeVisible();

    // Verify session_version incremented
    const versionAfter = Number((await queryRows('SELECT session_version FROM users WHERE email = ?', [target.email]))[0].session_version);
    expect(versionAfter).toBe(versionBefore + 1);

    // Context A's previously active session MUST now be rejected immediately!
    await pageA.goto('/student/dashboard.php');
    await expect(pageA).toHaveURL(/login\.php/);
    await expect(pageA.locator('[data-testid="login-error"]')).toContainText('invalidated');

    // Fresh login with new password succeeds
    await loginAs(pageB, target.email, 'NewResetPass9');
    await expect(pageB).toHaveURL(/student\/dashboard\.php/);
    await logout(pageB);

    // Token cannot be reused
    const reuseResp = await pageB.goto(`/reset_password.php?token=${rawToken}`);
    expect(reuseResp?.status()).toBe(400);
    await expect(pageB.locator('[data-testid="reset-invalid"]')).toBeVisible();

    // Restore original password for downstream tests
    await clearLoginAttempts();
    clearCapturedEmails();
    await pageB.goto('/forgot_password.php');
    await pageB.fill('input[name="email"]', target.email);
    await pageB.click('[data-testid="forgot-submit"]');
    const restoreMail = readCapturedEmails().find((m) => m.to.includes(target.email));
    const restoreToken = restoreMail!.html.match(/reset_password\.php\?token=([a-f0-9]{64})/i)![1];
    await pageB.goto(`/reset_password.php?token=${restoreToken}`);
    await pageB.fill('input[name="password"]', target.password);
    await pageB.fill('input[name="password_confirm"]', target.password);
    await pageB.click('[data-testid="reset-submit"]');
    await expect(pageB.locator('[data-testid="reset-success"]')).toBeVisible();

    await ctxA.close();
    await ctxB.close();
  });

  test('enforces account hourly limit and IP-wide hourly limit on forgot_password.php', async ({ page }) => {
    const email = TEST_USERS.studentB.email;
    await clearLoginAttempts();
    clearCapturedEmails();

    // Seed 5 past requests (>60s ago, within 1 hour) for studentB to trigger account hourly limit
    for (let i = 0; i < 5; i++) {
      await executeSql(
        "INSERT INTO password_reset_requests (email, ip_address, requested_at) VALUES (?, '198.51.100.10', DATE_SUB(NOW(), INTERVAL 10 MINUTE))",
        [email]
      );
    }

    await page.goto('/forgot_password.php');
    await page.fill('input[name="email"]', email);
    await page.click('[data-testid="forgot-submit"]');
    await expect(page.locator('[data-testid="forgot-success"]')).toBeVisible();
    expect(readCapturedEmails().length).toBe(0);

    // Seed 15 requests for local client IP to trigger IP-wide HTTP 429 throttle
    for (let i = 0; i < 15; i++) {
      await executeSql(
        "INSERT INTO password_reset_requests (email, ip_address, requested_at) VALUES (?, '127.0.0.1', DATE_SUB(NOW(), INTERVAL 5 MINUTE))",
        [`flood${i}@test.swsc.local`]
      );
    }
    await page.fill('input[name="email"]', 'another@test.swsc.local');
    await page.click('[data-testid="forgot-submit"]');
    await expect(page.locator('[data-testid="forgot-error"]')).toContainText('Too many password reset requests');

    await clearLoginAttempts();
  });

  test('admin password reset invalidates active user sessions and anonymization preserves complaint history', async ({ browser }) => {
    // Create a disposable student account who submits a complaint
    const disposableEmail = `retention.student.${Date.now()}@test.swsc.local`;
    const ctxUser = await browser.newContext();
    const pageUser = await ctxUser.newPage();

    await pageUser.goto('/register.php');
    await pageUser.fill('input[name="full_name"]', 'Retention Test Student');
    await pageUser.fill('input[name="email"]', disposableEmail);
    await pageUser.fill('input[name="phone"]', '9841666777');
    await pageUser.fill('input[name="password"]', 'RetainPass1');
    await pageUser.click('[data-testid="register-submit"]');
    await expect(pageUser).toHaveURL(/student\/dashboard\.php/);

    const tid = await submitComplaint(pageUser, 'student', {
      title: 'Complaint Must Survive Account Anonymization',
      description: 'Audit record retention test.',
      priority: 'Medium',
    });
    const uid = Number((await queryRows('SELECT user_id FROM users WHERE email = ?', [disposableEmail]))[0].user_id);

    // Admin triggers Reset & Sign Out in separate context
    const ctxAdmin = await browser.newContext();
    const pageAdmin = await ctxAdmin.newPage();
    await loginAs(pageAdmin, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await pageAdmin.goto('/admin/users.php');

    pageAdmin.once('dialog', (d) => d.accept());
    await pageAdmin.click(`[data-testid="admin-reset-user-${uid}"]`);
    await expect(pageAdmin.locator('[data-testid="admin-users-success"]')).toContainText('sessions invalidated');

    // User's previously active session is immediately rejected
    await pageUser.goto('/student/dashboard.php');
    await expect(pageUser).toHaveURL(/login\.php/);
    await expect(pageUser.locator('[data-testid="login-error"]')).toContainText('invalidated');

    // Admin anonymizes/deactivates the disposable user -> complaints & history MUST remain intact
    pageAdmin.once('dialog', (d) => d.accept());
    await pageAdmin.click(`[data-testid="admin-anonymize-user-${uid}"]`);
    await expect(pageAdmin.locator('[data-testid="admin-users-success"]')).toContainText('preserved');

    const compRows = await queryRows('SELECT complaint_id FROM complaints WHERE tracking_id = ?', [tid]);
    expect(compRows.length).toBe(1);
    const histRows = await queryRows('SELECT history_id FROM complaint_status_history WHERE complaint_id = ?', [Number(compRows[0].complaint_id)]);
    expect(histRows.length).toBeGreaterThanOrEqual(1);

    // Anonymized user cannot log in
    await pageUser.goto('/login.php');
    await pageUser.fill('input[name="email"]', disposableEmail);
    await pageUser.fill('input[name="password"]', 'RetainPass1');
    await pageUser.click('[data-testid="login-submit"]');
    await expect(pageUser.locator('[data-testid="login-error"]')).toBeVisible();

    await logout(pageAdmin);
    await ctxUser.close();
    await ctxAdmin.close();
  });

  test('rejects invalid and expired reset tokens cleanly', async ({ page }) => {
    const resInvalid = await page.goto('/reset_password.php?token=0000000000000000000000000000000000000000000000000000000000000000');
    expect(resInvalid?.status()).toBe(400);
    await expect(page.locator('[data-testid="reset-invalid"]')).toBeVisible();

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

  test('ensures two concurrent POST reset attempts with the same token succeed exactly once and invalidate prior sessions', async ({ browser }) => {
    await clearLoginAttempts();
    clearCapturedEmails();
    const target = TEST_USERS.studentB;

    // Context S: existing active session that must be invalidated once reset wins
    const ctxSession = await browser.newContext();
    const pageSession = await ctxSession.newPage();
    await loginAs(pageSession, target.email, target.password);
    await expect(pageSession).toHaveURL(/student\/dashboard\.php/);

    const versionBefore = Number((await queryRows('SELECT session_version FROM users WHERE email = ?', [target.email]))[0].session_version);

    // Issue fresh reset token
    const ctx1 = await browser.newContext();
    const ctx2 = await browser.newContext();
    const page1 = await ctx1.newPage();
    const page2 = await ctx2.newPage();

    await page1.goto('/forgot_password.php');
    await page1.fill('input[name="email"]', target.email);
    await page1.click('[data-testid="forgot-submit"]');
    const resetMail = readCapturedEmails().find((m) => m.to.includes(target.email) && m.subject.includes('Password Reset'));
    expect(resetMail).toBeDefined();
    const rawToken = resetMail!.html.match(/reset_password\.php\?token=([a-f0-9]{64})/i)![1];

    // Both browser contexts load the reset form BEFORE either submits (getting valid CSRF tokens)
    await page1.goto(`/reset_password.php?token=${rawToken}`);
    await page2.goto(`/reset_password.php?token=${rawToken}`);
    const csrf1 = await page1.locator('input[name="csrf_token"]').inputValue();
    const csrf2 = await page2.locator('input[name="csrf_token"]').inputValue();

    // Fire two concurrent POST requests using the exact same reset token
    const [resp1, resp2] = await Promise.all([
      ctx1.request.post(`/reset_password.php?token=${rawToken}`, {
        form: {
          csrf_token: csrf1,
          token: rawToken,
          password: 'ConcurrentPass1',
          password_confirm: 'ConcurrentPass1',
        },
      }),
      ctx2.request.post(`/reset_password.php?token=${rawToken}`, {
        form: {
          csrf_token: csrf2,
          token: rawToken,
          password: 'ConcurrentPass2',
          password_confirm: 'ConcurrentPass2',
        },
      }),
    ]);

    const statuses = [resp1.status(), resp2.status()].sort((a, b) => a - b);
    expect(statuses).toEqual([200, 400]);

    const bodies = [await resp1.text(), await resp2.text()];
    const successMatches = bodies.filter((b) => b.includes('data-testid="reset-success"')).length;
    const invalidMatches = bodies.filter((b) => b.includes('data-testid="reset-invalid"')).length;
    expect(successMatches).toBe(1);
    expect(invalidMatches).toBe(1);

    // session_version incremented exactly once and token cleared
    const afterRow = await queryRows('SELECT reset_token, session_version FROM users WHERE email = ?', [target.email]);
    expect(afterRow[0].reset_token).toBeNull();
    expect(Number(afterRow[0].session_version)).toBe(versionBefore + 1);

    // Existing session in Context S is immediately invalidated
    await pageSession.goto('/student/dashboard.php');
    await expect(pageSession).toHaveURL(/login\.php/);
    await expect(pageSession.locator('[data-testid="login-error"]')).toContainText('invalidated');

    // Restore original password for studentB
    await clearLoginAttempts();
    clearCapturedEmails();
    await page1.goto('/forgot_password.php');
    await page1.fill('input[name="email"]', target.email);
    await page1.click('[data-testid="forgot-submit"]');
    const restoreMail = readCapturedEmails().find((m) => m.to.includes(target.email));
    const restoreToken = restoreMail!.html.match(/reset_password\.php\?token=([a-f0-9]{64})/i)![1];
    await page1.goto(`/reset_password.php?token=${restoreToken}`);
    await page1.fill('input[name="password"]', target.password);
    await page1.fill('input[name="password_confirm"]', target.password);
    await page1.click('[data-testid="reset-submit"]');
    await expect(page1.locator('[data-testid="reset-success"]')).toBeVisible();

    await ctxSession.close();
    await ctx1.close();
    await ctx2.close();
  });

  test('preserves already-delivered public reset link across repeated post-cooldown requests and simultaneous POSTs', async ({ browser }) => {
    await clearLoginAttempts();
    clearCapturedEmails();
    const target = TEST_USERS.studentB;

    // Reset user's token state cleanly before test
    await executeSql(
      "UPDATE users SET reset_token = NULL, reset_expires = NULL, reset_email_sent = 0, reset_delivery_state = 'none', reset_requested_at = NULL WHERE email = ?",
      [target.email]
    );

    // 1. Fire two simultaneous POST requests to forgot_password.php from two browser contexts
    const ctx1 = await browser.newContext();
    const ctx2 = await browser.newContext();
    const p1 = await ctx1.newPage();
    const p2 = await ctx2.newPage();

    await p1.goto('/forgot_password.php');
    await p2.goto('/forgot_password.php');
    const csrf1 = await p1.locator('input[name="csrf_token"]').inputValue();
    const csrf2 = await p2.locator('input[name="csrf_token"]').inputValue();

    const [r1, r2] = await Promise.all([
      ctx1.request.post('/forgot_password.php', { form: { csrf_token: csrf1, email: target.email } }),
      ctx2.request.post('/forgot_password.php', { form: { csrf_token: csrf2, email: target.email } }),
    ]);
    expect(r1.status()).toBe(200);
    expect(r2.status()).toBe(200);

    const firstMails = readCapturedEmails().filter((m) => m.to.includes(target.email) && m.subject.includes('Password Reset'));
    expect(firstMails.length).toBe(1);
    const rawToken = firstMails[0].html.match(/reset_password\.php\?token=([a-f0-9]{64})/i)![1];
    const expectedHash = crypto.createHash('sha256').update(rawToken).digest('hex');

    const dbRow1 = await queryRows('SELECT reset_token, reset_email_sent, reset_delivery_state FROM users WHERE email = ?', [target.email]);
    expect(dbRow1[0].reset_token).toBe(expectedHash);
    expect(Number(dbRow1[0].reset_email_sent)).toBe(1);
    expect(dbRow1[0].reset_delivery_state).toBe('sent');

    // 2. Clear rate-limit cooldown table to simulate a repeat request >60s later while token is STILL unexpired & delivered
    await clearLoginAttempts();
    await p1.goto('/forgot_password.php');
    await p1.fill('input[name="email"]', target.email);
    await p1.click('[data-testid="forgot-submit"]');
    await expect(p1.locator('[data-testid="forgot-success"]')).toBeVisible();

    // Must NOT overwrite valid delivered token or send a second email
    const mailsAfterRepeat = readCapturedEmails().filter((m) => m.to.includes(target.email) && m.subject.includes('Password Reset'));
    expect(mailsAfterRepeat.length).toBe(1);
    const dbRow2 = await queryRows('SELECT reset_token, reset_delivery_state FROM users WHERE email = ?', [target.email]);
    expect(dbRow2[0].reset_token).toBe(expectedHash);
    expect(dbRow2[0].reset_delivery_state).toBe('sent');

    // Original delivered token still works cleanly and resets state to 'none'
    await p1.goto(`/reset_password.php?token=${rawToken}`);
    await p1.fill('input[name="password"]', target.password);
    await p1.fill('input[name="password_confirm"]', target.password);
    await p1.click('[data-testid="reset-submit"]');
    await expect(p1.locator('[data-testid="reset-success"]')).toBeVisible();

    const dbRowAfterConsume = await queryRows('SELECT reset_token, reset_delivery_state FROM users WHERE email = ?', [target.email]);
    expect(dbRowAfterConsume[0].reset_token).toBeNull();
    expect(dbRowAfterConsume[0].reset_delivery_state).toBe('none');

    // 3. Simultaneous admin reset POSTs for the same user -> only 1 email sent, session_version incremented once
    clearCapturedEmails();
    const targetRow = await queryRows('SELECT user_id, session_version FROM users WHERE email = ?', [target.email]);
    const targetUid = Number(targetRow[0].user_id);
    const svBefore = Number(targetRow[0].session_version);

    const ctxA1 = await browser.newContext();
    const ctxA2 = await browser.newContext();
    const pa1 = await ctxA1.newPage();
    const pa2 = await ctxA2.newPage();
    await loginAs(pa1, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await loginAs(pa2, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await pa1.goto('/admin/users.php');
    await pa2.goto('/admin/users.php');
    const aCsrf1 = await pa1.locator('input[name="csrf_token"]').first().inputValue();
    const aCsrf2 = await pa2.locator('input[name="csrf_token"]').first().inputValue();

    await Promise.all([
      ctxA1.request.post('/admin/users.php', { form: { csrf_token: aCsrf1, action: 'admin_reset_password', target_user_id: String(targetUid) } }),
      ctxA2.request.post('/admin/users.php', { form: { csrf_token: aCsrf2, action: 'admin_reset_password', target_user_id: String(targetUid) } }),
    ]);

    const adminMails = readCapturedEmails().filter((m) => m.to.includes(target.email) && m.subject.includes('Password Reset'));
    expect(adminMails.length).toBe(1);
    const svAfter = Number((await queryRows('SELECT session_version FROM users WHERE user_id = ?', [targetUid]))[0].session_version);
    expect(svAfter).toBe(svBefore + 1);

    // Clean up pending token
    await executeSql(
      "UPDATE users SET reset_token = NULL, reset_expires = NULL, reset_email_sent = 0, reset_delivery_state = 'none', reset_requested_at = NULL WHERE user_id = ?",
      [targetUid]
    );

    await ctx1.close();
    await ctx2.close();
    await ctxA1.close();
    await ctxA2.close();
  });

  test('preserves unexpired pending reset (>2 min old), keeps token on failed validation, and supports audited manual admin invalidation', async ({ browser }) => {
    await clearLoginAttempts();
    clearCapturedEmails();
    const target = TEST_USERS.studentB;
    const rawPending = 'b'.repeat(64);
    const pendingHash = crypto.createHash('sha256').update(rawPending).digest('hex');

    // Seed an unexpired 'pending' (uncertain) token requested 15 minutes ago (>2 min stale threshold)
    await executeSql(
      "UPDATE users SET reset_token = ?, reset_expires = DATE_ADD(NOW(), INTERVAL 45 MINUTE), reset_email_sent = 0, reset_delivery_state = 'pending', reset_requested_at = DATE_SUB(NOW(), INTERVAL 15 MINUTE) WHERE email = ?",
      [pendingHash, target.email]
    );

    const ctxPub = await browser.newContext();
    const pPub = await ctxPub.newPage();

    // 1. Public forgot_password.php returns generic success, sends 0 emails, and preserves the >2m pending token
    await pPub.goto('/forgot_password.php');
    await pPub.fill('input[name="email"]', target.email);
    await pPub.click('[data-testid="forgot-submit"]');
    await expect(pPub.locator('[data-testid="forgot-success"]')).toBeVisible();
    expect(readCapturedEmails().length).toBe(0);

    const afterPub = await queryRows('SELECT reset_token, reset_delivery_state FROM users WHERE email = ?', [target.email]);
    expect(afterPub[0].reset_token).toBe(pendingHash);
    expect(afterPub[0].reset_delivery_state).toBe('pending');

    // 2. Failed password-reset validation (password mismatch) MUST NOT clear the active token
    await pPub.goto(`/reset_password.php?token=${rawPending}`);
    await pPub.fill('input[name="password"]', 'ValidPass1');
    await pPub.fill('input[name="password_confirm"]', 'DifferentPass2');
    await pPub.click('[data-testid="reset-submit"]');
    await expect(pPub.locator('[data-testid="reset-error"]')).toContainText('do not match');

    const afterBadReset = await queryRows('SELECT reset_token, reset_delivery_state FROM users WHERE email = ?', [target.email]);
    expect(afterBadReset[0].reset_token).toBe(pendingHash);
    expect(afterBadReset[0].reset_delivery_state).toBe('pending');

    // 3. Admin reset attempt preserves the uncertain pending token and offers explicit audited manual invalidation
    const ctxAdmin = await browser.newContext();
    const pAdmin = await ctxAdmin.newPage();
    const uid = Number((await queryRows('SELECT user_id FROM users WHERE email = ?', [target.email]))[0].user_id);

    await loginAs(pAdmin, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await pAdmin.goto('/admin/users.php');
    pAdmin.once('dialog', (d) => d.accept());
    await pAdmin.click(`[data-testid="admin-reset-user-${uid}"]`);

    await expect(pAdmin.locator('[data-testid="admin-users-success"]')).toHaveCount(0);
    await expect(pAdmin.locator('[data-testid="admin-users-warning"]')).toContainText('uncertain delivery confirmation');
    await expect(pAdmin.locator('[data-testid="admin-force-invalidate-reset-btn"]')).toBeVisible();
    expect(readCapturedEmails().length).toBe(0);

    const afterAdmRetry = await queryRows('SELECT reset_token FROM users WHERE user_id = ?', [uid]);
    expect(afterAdmRetry[0].reset_token).toBe(pendingHash);

    // 4. Explicit audited manual invalidation clears pending token cleanly
    pAdmin.once('dialog', (d) => d.accept());
    await pAdmin.click('[data-testid="admin-force-invalidate-reset-btn"]');
    await expect(pAdmin.locator('[data-testid="admin-users-warning"]')).toContainText('manually invalidated');

    const afterManual = await queryRows('SELECT reset_token, reset_delivery_state FROM users WHERE user_id = ?', [uid]);
    expect(afterManual[0].reset_token).toBeNull();
    expect(afterManual[0].reset_delivery_state).toBe('none');

    await logout(pAdmin);
    await ctxPub.close();
    await ctxAdmin.close();
  });
});
