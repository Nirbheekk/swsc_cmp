import { test, expect } from '@playwright/test';
import { TEST_USERS } from '../helpers/db';
import { loginAs, logout } from '../helpers/auth';

test.describe('Security - CSRF Protection', () => {
  test('rejects POST requests without CSRF token or with invalid CSRF token (HTTP 403)', async ({ page }) => {
    // Unauthenticated endpoints (login, register, forgot_password)
    const loginNoToken = await page.request.post('/login.php', {
      form: { email: TEST_USERS.studentA.email, password: TEST_USERS.studentA.password },
    });
    expect(loginNoToken.status()).toBe(403);

    const registerBadToken = await page.request.post('/register.php', {
      form: {
        csrf_token: 'invalid-token-value',
        full_name: 'CSRF Test',
        email: 'csrf@test.swsc.local',
        phone: '9841000099',
        role: 'student',
        password: 'ValidPass123',
      },
    });
    expect(registerBadToken.status()).toBe(403);

    // Authenticated endpoints (complaint creation, deletion, logout)
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);

    const createNoToken = await page.request.post('/student/complaint.php', {
      form: { category_id: '1', title: 'CSRF Injection', description: 'Blocked', priority: 'Low' },
    });
    expect(createNoToken.status()).toBe(403);

    const deleteBadToken = await page.request.post('/delete_complaint.php', {
      form: { csrf_token: 'wrong', id: '1' },
    });
    expect(deleteBadToken.status()).toBe(403);

    const logoutNoToken = await page.request.post('/logout.php', { form: {} });
    expect(logoutNoToken.status()).toBe(403);

    // Verify user is still logged in after failed CSRF logout
    await page.goto('/student/dashboard.php');
    await expect(page).toHaveURL(/student\/dashboard\.php/);
    await logout(page);
  });
});
