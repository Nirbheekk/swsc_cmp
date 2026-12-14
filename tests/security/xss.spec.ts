import { test, expect } from '@playwright/test';
import { clearLoginAttempts, queryRows, TEST_USERS } from '../helpers/db';
import { loginAs, logout, submitComplaintWithToken } from '../helpers/auth';

test.describe('Security - XSS & SQL Injection Defense', () => {
  test.beforeEach(async () => {
    await clearLoginAttempts();
  });

  test('neutralizes stored XSS in complaint fields and admin remarks without script execution', async ({ page }) => {
    let dialogTriggered = false;
    page.on('dialog', async (d) => {
      dialogTriggered = true;
      await d.dismiss();
    });

    const xssTitle = '<script>alert("xss-title")</script><b>XSS Test</b>';
    const xssDesc = '<img src=x onerror="alert(1)"> Safe Description';

    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    const created = await submitComplaintWithToken(page, 'student', {
      title: xssTitle,
      description: xssDesc,
      priority: 'Low',
    });

    const rows = await queryRows('SELECT complaint_id FROM complaints WHERE tracking_id = ?', [created.trackingId]);
    const compId = Number(rows[0].complaint_id);

    await page.goto('/student/view.php');
    await expect(page.locator('body')).toContainText('<script>alert("xss-title")</script>');
    await page.goto(`/complaint_detail.php?id=${compId}`);
    await expect(page.locator('[data-testid="detail-description"]')).toContainText('<img src=x');
    await logout(page);

    // Admin adds XSS payload in remarks
    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await page.goto(`/admin/view_complaint.php?id=${compId}`);
    await page.selectOption('[data-testid="status-select"]', 'Under Review');
    await page.fill('[data-testid="remarks-input"]', '"><script>alert("xss-remarks")</script>');
    await page.click('[data-testid="status-submit"]');
    await expect(page.locator('[data-testid="admin-remarks-display"]')).toContainText('<script>alert("xss-remarks")</script>');
    await logout(page);

    // Reflected XSS check on track.php query parameter
    await page.goto('/track.php?tracking_id=%22%3E%3Cscript%3Ealert(1)%3C/script%3E');
    await expect(page.locator('[data-testid="tracking-query-notice"]')).toBeVisible();

    // Verify stored XSS also safe on public tracking page via POST with private tracking token
    await page.fill('[data-testid="tracking-input"]', created.trackingToken);
    await page.click('[data-testid="tracking-submit"]');
    await expect(page.locator('[data-testid="tracking-result"]')).toContainText('<script>alert("xss-title")</script>');

    expect(dialogTriggered).toBe(false);
  });

  test('blocks SQL injection payloads in login, tracking, and admin filters', async ({ page }) => {
    // Login SQLi
    await page.goto('/login.php');
    await page.fill('input[name="email"]', "' OR '1'='1' -- ");
    await page.fill('input[name="password"]', "' OR '1'='1");
    await page.click('[data-testid="login-submit"]');
    await expect(page).toHaveURL(/login\.php/);
    await expect(page.locator('[data-testid="login-error"]')).toBeVisible();

    // Tracking SQLi
    await page.goto('/track.php');
    await page.fill('[data-testid="tracking-input"]', "' OR 1=1 -- ");
    await page.click('[data-testid="tracking-submit"]');
    await expect(page.locator('[data-testid="tracking-not-found"]')).toBeVisible();

    // Admin filter SQLi
    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await page.goto("/admin/complaints.php?status=' OR 1=1 --&priority=High' UNION SELECT 1--&q=' OR 1=1 --");
    await expect(page.locator('[data-testid="admin-complaints-table"]')).toBeVisible();
    await logout(page);
  });
});
