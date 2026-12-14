import { test, expect } from '@playwright/test';
import { clearCapturedEmails, queryRows, readCapturedEmails, TEST_USERS } from '../helpers/db';
import { loginAs, logout, submitComplaint } from '../helpers/auth';

test.describe('Admin - Status Transitions & resolved_at Integrity', () => {
  test('transitions Pending -> Under Review -> In Progress -> Resolved -> In Progress (reopen) and manages resolved_at + history + emails', async ({ page }) => {
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    const tid = await submitComplaint(page, 'student', {
      title: 'Lifecycle Status Test',
      description: 'Testing full admin status transitions.',
      priority: 'High',
    });
    await logout(page);

    const rows = await queryRows('SELECT complaint_id FROM complaints WHERE tracking_id = ?', [tid]);
    const compId = Number(rows[0].complaint_id);

    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await page.goto(`/admin/view_complaint.php?id=${compId}`);

    // 1. Pending -> Under Review
    clearCapturedEmails();
    await page.selectOption('[data-testid="status-select"]', 'Under Review');
    await page.fill('[data-testid="remarks-input"]', 'Assigned to IT committee.');
    await page.click('[data-testid="status-submit"]');
    await expect(page.locator('[data-testid="admin-update-success"]')).toBeVisible();
    await expect(page.locator('[data-testid="admin-current-status"]')).toContainText('Under Review');

    let dbState = await queryRows('SELECT status, resolved_at FROM complaints WHERE complaint_id = ?', [compId]);
    expect(dbState[0].status).toBe('Under Review');
    expect(dbState[0].resolved_at).toBeNull();
    expect(readCapturedEmails().some((m) => m.to.includes(TEST_USERS.studentA.email) && m.html.includes('Under Review'))).toBe(true);

    // 2. Under Review -> In Progress
    await page.selectOption('[data-testid="status-select"]', 'In Progress');
    await page.fill('[data-testid="remarks-input"]', 'Technician working on repair.');
    await page.click('[data-testid="status-submit"]');
    await expect(page.locator('[data-testid="admin-current-status"]')).toContainText('In Progress');

    // 3. In Progress -> Resolved (resolved_at MUST be set)
    await page.selectOption('[data-testid="status-select"]', 'Resolved');
    await page.fill('[data-testid="remarks-input"]', 'Issue completely fixed.');
    await page.click('[data-testid="status-submit"]');
    await expect(page.locator('[data-testid="admin-current-status"]')).toContainText('Resolved');

    dbState = await queryRows('SELECT status, resolved_at FROM complaints WHERE complaint_id = ?', [compId]);
    expect(dbState[0].status).toBe('Resolved');
    expect(dbState[0].resolved_at).not.toBeNull();
    await expect(page.locator('[data-testid="admin-resolved-at"]')).not.toContainText('Not resolved');

    // 4. Reopen: Resolved -> In Progress (resolved_at MUST be cleared, history preserved)
    await page.selectOption('[data-testid="status-select"]', 'In Progress');
    await page.fill('[data-testid="remarks-input"]', 'Reopened after recurrence.');
    await page.click('[data-testid="status-submit"]');
    await expect(page.locator('[data-testid="admin-current-status"]')).toContainText('In Progress');

    dbState = await queryRows('SELECT status, resolved_at FROM complaints WHERE complaint_id = ?', [compId]);
    expect(dbState[0].status).toBe('In Progress');
    expect(dbState[0].resolved_at).toBeNull();
    await expect(page.locator('[data-testid="admin-resolved-at"]')).toContainText('Not resolved');

    const histRows = await queryRows('SELECT old_status, new_status FROM complaint_status_history WHERE complaint_id = ?', [compId]);
    expect(histRows.length).toBeGreaterThanOrEqual(5); // initial Pending + 4 transitions

    await logout(page);
  });
});
