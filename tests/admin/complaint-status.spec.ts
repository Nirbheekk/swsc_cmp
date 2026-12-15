import { test, expect } from '@playwright/test';
import { clearCapturedEmails, clearLoginAttempts, queryRows, readCapturedEmails, TEST_USERS } from '../helpers/db';
import { loginAs, logout, submitComplaintWithToken } from '../helpers/auth';

test.describe('Admin - Status Transitions, Remarks Privacy & resolved_at Integrity', () => {
  test('transitions Pending -> Under Review -> In Progress -> Resolved -> In Progress (reopen) and separates internal remarks from public resolution messages', async ({ page }) => {
    await clearLoginAttempts();
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    const created = await submitComplaintWithToken(page, 'student', {
      title: 'Lifecycle Status Test',
      description: 'Testing full admin status transitions.',
      priority: 'High',
    });
    const tid = created.trackingId;
    const token = created.trackingToken;
    await logout(page);

    const rows = await queryRows('SELECT complaint_id FROM complaints WHERE tracking_id = ?', [tid]);
    const compId = Number(rows[0].complaint_id);

    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await page.goto(`/admin/view_complaint.php?id=${compId}`);

    // 1. Pending -> Under Review with INTERNAL remarks only (NO public message)
    clearCapturedEmails();
    const internalSecret = 'INTERNAL_STAFF_ONLY_NOTE_88421';
    await page.selectOption('[data-testid="status-select"]', 'Under Review');
    await page.fill('[data-testid="remarks-input"]', internalSecret);
    await page.fill('[data-testid="public-message-input"]', '');
    await page.click('[data-testid="status-submit"]');
    await expect(page.locator('[data-testid="admin-update-success"]')).toBeVisible();
    await expect(page.locator('[data-testid="admin-current-status"]')).toContainText('Under Review');
    await expect(page.locator('[data-testid="admin-remarks-display"]')).toContainText(internalSecret);

    let dbState = await queryRows('SELECT status, resolved_at, resolution_remarks, public_resolution_message FROM complaints WHERE complaint_id = ?', [compId]);
    expect(dbState[0].status).toBe('Under Review');
    expect(dbState[0].resolved_at).toBeNull();
    expect(dbState[0].resolution_remarks).toBe(internalSecret);
    expect(dbState[0].public_resolution_message).toBeNull();

    // Status update email must NOT contain internal remarks
    const statusEmails = readCapturedEmails().filter((m) => m.to.includes(TEST_USERS.studentA.email) && m.html.includes('Under Review'));
    expect(statusEmails.length).toBeGreaterThan(0);
    expect(statusEmails[0].html).not.toContain(internalSecret);
    await logout(page);

    // Public tracking must NOT expose internal remarks
    await page.goto('/track.php');
    await page.fill('[data-testid="tracking-input"]', token);
    await page.click('[data-testid="tracking-submit"]');
    await expect(page.locator('[data-testid="tracking-result"]')).toBeVisible();
    await expect(page.locator('[data-testid="tracking-result"]')).not.toContainText(internalSecret);
    await expect(page.locator('[data-testid="tracked-public-message"]')).toHaveCount(0);

    // Student detail view must NOT expose internal remarks (neither in card nor history)
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    await page.goto(`/complaint_detail.php?id=${compId}`);
    await expect(page.locator('[data-testid="complaint-detail-card"]')).not.toContainText(internalSecret);
    await logout(page);

    // 2. Under Review -> In Progress -> Resolved with BOTH internal remark and explicit public message
    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await page.goto(`/admin/view_complaint.php?id=${compId}`);

    await page.selectOption('[data-testid="status-select"]', 'In Progress');
    await page.fill('[data-testid="remarks-input"]', 'Technician assigned internally.');
    await page.click('[data-testid="status-submit"]');
    await expect(page.locator('[data-testid="admin-current-status"]')).toContainText('In Progress');

    const publicSafeMsg = 'The classroom issue has been repaired and verified.';
    await page.selectOption('[data-testid="status-select"]', 'Resolved');
    await page.fill('[data-testid="remarks-input"]', internalSecret);
    await page.fill('[data-testid="public-message-input"]', publicSafeMsg);
    await page.click('[data-testid="status-submit"]');
    await expect(page.locator('[data-testid="admin-current-status"]')).toContainText('Resolved');

    dbState = await queryRows('SELECT status, resolved_at, public_resolution_message FROM complaints WHERE complaint_id = ?', [compId]);
    expect(dbState[0].status).toBe('Resolved');
    expect(dbState[0].resolved_at).not.toBeNull();
    expect(dbState[0].public_resolution_message).toBe(publicSafeMsg);
    await expect(page.locator('[data-testid="admin-resolved-at"]')).not.toContainText('Not resolved');

    // 4. Reopen: Resolved -> In Progress (resolved_at MUST be cleared, history preserved)
    await page.selectOption('[data-testid="status-select"]', 'In Progress');
    await page.fill('[data-testid="remarks-input"]', `${internalSecret} reopened`);
    await page.fill('[data-testid="public-message-input"]', publicSafeMsg);
    await page.click('[data-testid="status-submit"]');
    await expect(page.locator('[data-testid="admin-current-status"]')).toContainText('In Progress');

    dbState = await queryRows('SELECT status, resolved_at FROM complaints WHERE complaint_id = ?', [compId]);
    expect(dbState[0].status).toBe('In Progress');
    expect(dbState[0].resolved_at).toBeNull();
    await expect(page.locator('[data-testid="admin-resolved-at"]')).toContainText('Not resolved');

    const histRows = await queryRows('SELECT old_status, new_status FROM complaint_status_history WHERE complaint_id = ?', [compId]);
    expect(histRows.length).toBeGreaterThanOrEqual(5);
    await logout(page);

    // Public tracking now shows explicit public message ONLY, never internal staff note
    await page.goto('/track.php');
    await page.fill('[data-testid="tracking-input"]', token);
    await page.click('[data-testid="tracking-submit"]');
    await expect(page.locator('[data-testid="tracked-public-message"]')).toContainText(publicSafeMsg);
    await expect(page.locator('[data-testid="tracking-result"]')).not.toContainText(internalSecret);

    // Student detail view shows explicit public message ONLY, never internal staff note
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    await page.goto(`/complaint_detail.php?id=${compId}`);
    await expect(page.locator('[data-testid="detail-public-message"]')).toContainText(publicSafeMsg);
    await expect(page.locator('[data-testid="complaint-detail-card"]')).not.toContainText(internalSecret);
    await logout(page);
  });
});
