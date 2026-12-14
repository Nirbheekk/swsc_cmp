import { test, expect } from '@playwright/test';
import { clearCapturedEmails, executeSql, queryRows, readCapturedEmails } from '../helpers/db';

test.describe('Authentication - Registration', () => {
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

  test('registers a valid student, sends welcome email, and redirects to student dashboard', async ({ page }) => {
    clearCapturedEmails();
    const email = `new.student.${Date.now()}@test.swsc.local`;

    await page.goto('/register.php');
    await page.fill('input[name="full_name"]', 'New Student One');
    await page.fill('input[name="email"]', email);
    await page.fill('input[name="phone"]', '9841222333');
    await page.selectOption('select[name="role"]', 'student');
    await page.fill('input[name="password"]', 'SecurePass1');
    await page.click('[data-testid="register-submit"]');

    await expect(page).toHaveURL(/student\/dashboard\.php/);
    await expect(page.locator('.dashboard-header')).toContainText('New Student One');

    const emails = readCapturedEmails();
    expect(emails.some((m) => m.to.includes(email) && m.subject.includes('Welcome'))).toBeTruthy();

    await executeSql('DELETE FROM users WHERE email = ?', [email]);
  });

  test('registers a valid teacher and redirects to teacher dashboard', async ({ page }) => {
    const email = `new.teacher.${Date.now()}@test.swsc.local`;

    await page.goto('/register.php');
    await page.fill('input[name="full_name"]', 'New Teacher One');
    await page.fill('input[name="email"]', email);
    await page.fill('input[name="phone"]', '9841444555');
    await page.selectOption('select[name="role"]', 'teacher');
    await page.fill('input[name="password"]', 'TeacherPass9');
    await page.click('[data-testid="register-submit"]');

    await expect(page).toHaveURL(/teacher\/dashboard\.php/);
    await expect(page.locator('.dashboard-header')).toContainText('New Teacher One');

    await executeSql('DELETE FROM users WHERE email = ?', [email]);
  });

  test('blocks duplicate email registration without creating second user', async ({ page }) => {
    await page.goto('/register.php');
    await page.fill('input[name="full_name"]', 'Duplicate Student');
    await page.fill('input[name="email"]', 'studenta@test.swsc.local');
    await page.fill('input[name="phone"]', '9841999999');
    await page.selectOption('select[name="role"]', 'student');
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

  test('ignores tampered admin role during self-registration', async ({ page }) => {
    const email = `tamper.role.${Date.now()}@test.swsc.local`;
    await page.goto('/register.php');
    const csrf = await page.locator('input[name="csrf_token"]').inputValue();

    const resp = await page.request.post('/register.php', {
      form: {
        csrf_token: csrf,
        full_name: 'Tamper Attempt',
        email,
        phone: '9841000222',
        role: 'admin',
        password: 'ValidPass123',
      },
    });
    expect(resp.status()).toBeLessThan(400);

    const rows = await queryRows('SELECT role FROM users WHERE email = ?', [email]);
    expect(rows.length).toBe(1);
    expect(rows[0].role).toBe('student');

    await executeSql('DELETE FROM users WHERE email = ?', [email]);
  });
});
