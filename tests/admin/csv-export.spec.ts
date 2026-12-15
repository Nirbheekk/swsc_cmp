import { test, expect } from '@playwright/test';
import { TEST_USERS } from '../helpers/db';
import { loginAs, logout, submitComplaint } from '../helpers/auth';

test.describe('Admin - CSV Export & Formula Injection Defense', () => {
  test('exports filtered CSV safely and neutralizes formula injection payloads', async ({ page }) => {
    // Submit a complaint containing spreadsheet formula payloads
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    const tid = await submitComplaint(page, 'student', {
      title: '=CMD|\' /C calc\'!A0 Formula Title',
      description: '+1+1@SUM(1,2) formula description',
      priority: 'High',
      anonymous: true,
    });
    await logout(page);

    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await page.goto('/admin/complaints.php?priority=High');

    const [download] = await Promise.all([
      page.waitForEvent('download'),
      page.click('[data-testid="export-csv-btn"]'),
    ]);

    const stream = await download.createReadStream();
    const chunks: Buffer[] = [];
    for await (const chunk of stream!) {
      chunks.push(Buffer.from(chunk));
    }
    const csvContent = Buffer.concat(chunks).toString('utf-8');

    expect(csvContent).toContain('"Tracking ID",Title,Description');
    expect(csvContent).toContain('"Internal Admin Remarks","Public Resolution Message"');
    expect(csvContent).toContain(tid);
    // Formula cells MUST be prefixed with a leading single quote
    expect(csvContent).toContain(`"'=CMD|`);
    expect(csvContent).toContain(`"'+1+1@SUM(1,2)`);
    // Anonymous submitter email must NOT be exported
    const targetLine = csvContent.split(/\r?\n/).find((l) => l.includes(tid)) || '';
    expect(targetLine).toContain('Anonymous');
    expect(targetLine).not.toContain(TEST_USERS.studentA.email);

    await logout(page);
  });

  test('blocks unauthorized non-admin CSV export attempts', async ({ page }) => {
    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    await page.goto('/student/view.php');
    const csrf = await page.locator('form[action="../logout.php"] input[name="csrf_token"]').inputValue();

    const resp = await page.request.post('/admin/export.php', {
      form: { csrf_token: csrf },
      maxRedirects: 0,
    });
    expect([302, 403]).toContain(resp.status());
    await logout(page);
  });
});
