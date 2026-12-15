import { test, expect } from '@playwright/test';
import crypto from 'crypto';
import { clearCapturedEmails, executeSql, queryRows, readCapturedEmails, TEST_USERS } from '../helpers/db';
import { loginAs, logout } from '../helpers/auth';

test.describe('Authentication - Registration & Admin Teacher Provisioning', () => {
  test('opens homepage with valid branding, favicon, and navigation', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.goto('/index.php');
    await expect(page.locator('h1')).toContainText('Complaint Management Portal');
    await expect(page.locator('body')).toContainText('Southwestern State College');
    await expect(page.locator('a[href="register.php"]').first()).toBeVisible();
    await expect(page.locator('a[href="track.php"]').first()).toBeVisible();

    const icoResp = await page.request.get('/favicon.ico');
    expect(icoResp.status()).toBe(200);
    const svgResp = await page.request.get('/favicon.svg');
    expect(svgResp.status()).toBe(200);

    expect(errors).toEqual([]);
  });

  test('public registration form restricts self-registration to students only and sends welcome email', async ({ page }) => {
    clearCapturedEmails();
    const email = `new.student.${Date.now()}@test.swsc.local`;

    await page.goto('/register.php');
    // Role selector must NOT exist on public registration
    await expect(page.locator('select[name="role"]')).toHaveCount(0);

    await page.fill('input[name="full_name"]', 'New Student One');
    await page.fill('input[name="email"]', email);
    await page.fill('input[name="phone"]', '9841222333');
    await page.fill('input[name="password"]', 'SecurePass1');
    await page.click('[data-testid="register-submit"]');

    await expect(page).toHaveURL(/student\/dashboard\.php/);
    await expect(page.locator('.dashboard-header')).toContainText('New Student One');

    const rows = await queryRows('SELECT role FROM users WHERE email = ?', [email]);
    expect(rows.length).toBe(1);
    expect(rows[0].role).toBe('student');

    const emails = readCapturedEmails();
    expect(emails.some((m) => m.to.includes(email) && m.subject.includes('Welcome'))).toBeTruthy();

    await executeSql('DELETE FROM users WHERE email = ?', [email]);
  });

  test('blocks crafted POST requests attempting teacher or admin self-registration', async ({ page }) => {
    await page.goto('/register.php');
    const csrf = await page.locator('input[name="csrf_token"]').inputValue();

    for (const badRole of ['teacher', 'admin']) {
      const email = `tamper.${badRole}.${Date.now()}@test.swsc.local`;
      const resp = await page.request.post('/register.php', {
        form: {
          csrf_token: csrf,
          full_name: `Tamper ${badRole}`,
          email,
          phone: '9841000222',
          role: badRole,
          password: 'ValidPass123',
        },
      });
      expect(resp.status()).toBe(400);

      const rows = await queryRows('SELECT user_id FROM users WHERE email = ?', [email]);
      expect(rows.length).toBe(0);
    }
  });

  test('blocks duplicate email registration without creating second user', async ({ page }) => {
    await page.goto('/register.php');
    await page.fill('input[name="full_name"]', 'Duplicate Student');
    await page.fill('input[name="email"]', 'studenta@test.swsc.local');
    await page.fill('input[name="phone"]', '9841999999');
    await page.fill('input[name="password"]', 'ValidPass123');
    await page.click('[data-testid="register-submit"]');

    await expect(page).toHaveURL(/register\.php/);
    await expect(page.locator('[data-testid="register-error"]')).toBeVisible();

    const rows = await queryRows('SELECT COUNT(*) AS cnt FROM users WHERE email = ?', ['studenta@test.swsc.local']);
    expect(Number(rows[0].cnt)).toBe(1);
  });

  test('rejects invalid email and weak password', async ({ page }) => {
    await page.goto('/register.php');
    await page.fill('input[name="full_name"]', 'Invalid User');
    await page.fill('input[name="email"]', 'not-an-email');
    await page.fill('input[name="phone"]', '9841000111');
    await page.fill('input[name="password"]', 'ValidPass123');
    await page.click('[data-testid="register-submit"]');
    await expect(page.locator('[data-testid="register-error"]')).toContainText('valid email');

    await page.fill('input[name="email"]', `weak.${Date.now()}@test.swsc.local`);
    await page.fill('input[name="password"]', '12345');
    await page.click('[data-testid="register-submit"]');
    await expect(page.locator('[data-testid="register-error"]')).toContainText('at least 8 characters');
  });

  test('provisions teacher only via admin single-use hashed invitation and blocks non-admin access', async ({ page }) => {
    // Non-admin (student) cannot access /admin/users.php or invite teachers
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    await page.goto('/admin/users.php');
    await expect(page).toHaveURL(/student\/dashboard\.php/);
    await logout(page);

    // Admin invites a new teacher
    clearCapturedEmails();
    const invitedEmail = `invited.teacher.${Date.now()}@test.swsc.local`;
    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await page.goto('/admin/users.php');
    await page.fill('[data-testid="invite-name-input"]', 'Invited Faculty Member');
    await page.fill('[data-testid="invite-email-input"]', invitedEmail);
    await page.fill('[data-testid="invite-phone-input"]', '9841777888');
    await page.click('[data-testid="invite-teacher-btn"]');
    await expect(page.locator('[data-testid="admin-users-success"]')).toContainText(invitedEmail);
    await logout(page);

    // Extract single-use token from captured invitation email and verify DB stores only SHA-256 hash
    const inviteMail = readCapturedEmails().find((m) => m.to.includes(invitedEmail) && m.subject.includes('Teacher Account Invitation'));
    expect(inviteMail).toBeDefined();
    const match = inviteMail!.html.match(/accept_invite\.php\?token=([a-f0-9]{64})/i);
    expect(match).not.toBeNull();
    const rawToken = match![1];

    const invRow = await queryRows('SELECT token_hash, used_at FROM teacher_invitations WHERE email = ?', [invitedEmail]);
    expect(invRow.length).toBe(1);
    expect(invRow[0].token_hash).toBe(crypto.createHash('sha256').update(rawToken).digest('hex'));
    expect(invRow[0].token_hash).not.toBe(rawToken);
    expect(invRow[0].used_at).toBeNull();

    // Teacher sets own password via accept_invite.php
    await page.goto(`/accept_invite.php?token=${rawToken}`);
    await page.fill('input[name="password"]', 'InvitedPass9');
    await page.fill('input[name="password_confirm"]', 'InvitedPass9');
    await page.click('[data-testid="invite-submit"]');
    await expect(page.locator('[data-testid="invite-success"]')).toBeVisible();

    // Token is strictly single-use
    const reuseResp = await page.goto(`/accept_invite.php?token=${rawToken}`);
    expect(reuseResp?.status()).toBe(400);
    await expect(page.locator('[data-testid="invite-invalid"]')).toBeVisible();

    // Invited teacher logs in and lands on teacher dashboard
    await loginAs(page, invitedEmail, 'InvitedPass9');
    await expect(page).toHaveURL(/teacher\/dashboard\.php/);
    await logout(page);

    await executeSql('DELETE FROM teacher_invitations WHERE email = ?', [invitedEmail]);
    await executeSql('DELETE FROM users WHERE email = ?', [invitedEmail]);
  });

  test('prevents concurrent activation of one teacher invitation and rejects expired invitations', async ({ page, browser }) => {
    clearCapturedEmails();
    const raceEmail = `race.teacher.${Date.now()}@test.swsc.local`;

    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await page.goto('/admin/users.php');
    await page.fill('[data-testid="invite-name-input"]', 'Race Teacher');
    await page.fill('[data-testid="invite-email-input"]', raceEmail);
    await page.click('[data-testid="invite-teacher-btn"]');
    await expect(page.locator('[data-testid="admin-users-success"]')).toContainText(raceEmail);
    await logout(page);

    const inviteMail = readCapturedEmails().find((m) => m.to.includes(raceEmail));
    expect(inviteMail).toBeDefined();
    const rawToken = inviteMail!.html.match(/accept_invite\.php\?token=([a-f0-9]{64})/i)![1];

    const ctx1 = await browser.newContext();
    const ctx2 = await browser.newContext();
    const p1 = await ctx1.newPage();
    const p2 = await ctx2.newPage();

    await p1.goto(`/accept_invite.php?token=${rawToken}`);
    await p2.goto(`/accept_invite.php?token=${rawToken}`);
    const csrf1 = await p1.locator('input[name="csrf_token"]').inputValue();
    const csrf2 = await p2.locator('input[name="csrf_token"]').inputValue();

    const [r1, r2] = await Promise.all([
      ctx1.request.post(`/accept_invite.php?token=${rawToken}`, {
        form: { csrf_token: csrf1, token: rawToken, password: 'RaceTeacher1', password_confirm: 'RaceTeacher1' },
      }),
      ctx2.request.post(`/accept_invite.php?token=${rawToken}`, {
        form: { csrf_token: csrf2, token: rawToken, password: 'RaceTeacher2', password_confirm: 'RaceTeacher2' },
      }),
    ]);

    expect([r1.status(), r2.status()].sort((a, b) => a - b)).toEqual([200, 400]);
    const bodies = [await r1.text(), await r2.text()];
    expect(bodies.filter((b) => b.includes('data-testid="invite-success"')).length).toBe(1);
    expect(bodies.filter((b) => b.includes('data-testid="invite-invalid"')).length).toBe(1);

    const createdUsers = await queryRows('SELECT user_id, role FROM users WHERE email = ?', [raceEmail]);
    expect(createdUsers.length).toBe(1);
    expect(createdUsers[0].role).toBe('teacher');

    // Expired invitation rejected cleanly
    const expRaw = 'b'.repeat(64);
    const expHash = crypto.createHash('sha256').update(expRaw).digest('hex');
    await executeSql(
      "INSERT INTO teacher_invitations (full_name, email, token_hash, expires_at) VALUES ('Expired Teacher', 'expired.tch@test.swsc.local', ?, DATE_SUB(NOW(), INTERVAL 2 HOUR))",
      [expHash]
    );
    const expResp = await page.goto(`/accept_invite.php?token=${expRaw}`);
    expect(expResp?.status()).toBe(400);
    await expect(page.locator('[data-testid="invite-invalid"]')).toBeVisible();

    await executeSql('DELETE FROM teacher_invitations WHERE email IN (?, ?)', [raceEmail, 'expired.tch@test.swsc.local']);
    await executeSql('DELETE FROM users WHERE email = ?', [raceEmail]);
    await ctx1.close();
    await ctx2.close();
  });
});
