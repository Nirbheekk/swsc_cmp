import { test, expect } from '@playwright/test';
import { TEST_USERS } from '../helpers/db';
import { loginAs, logout, submitComplaint } from '../helpers/auth';

test.describe('Admin - Complaint Management & Filtering', () => {
  test('filters complaints by status, priority, and role accurately', async ({ page }) => {
    // Seed a teacher High-priority complaint and a student Low-priority complaint
    await loginAs(page, TEST_USERS.teacherA.email, TEST_USERS.teacherA.password);
    const teacherTid = await submitComplaint(page, 'teacher', {
      title: 'Filter Test Teacher High',
      description: 'Teacher high priority item.',
      priority: 'High',
    });
    await logout(page);

    await loginAs(page, TEST_USERS.studentA.email, TEST_USERS.studentA.password);
    const studentTid = await submitComplaint(page, 'student', {
      title: 'Filter Test Student Low',
      description: 'Student low priority item.',
      priority: 'Low',
    });
    await logout(page);

    await loginAs(page, TEST_USERS.admin.email, TEST_USERS.admin.password);
    await page.goto('/admin/complaints.php');

    // Filter by role = teacher & priority = High
    await page.selectOption('[data-testid="filter-status"]', 'Pending');
    await page.selectOption('[data-testid="filter-priority"]', 'High');
    await page.selectOption('[data-testid="filter-role"]', 'teacher');
    await page.click('[data-testid="filter-submit"]');

    const table = page.locator('[data-testid="admin-complaints-table"]');
    await expect(table).toContainText(teacherTid);
    await expect(table).not.toContainText(studentTid);

    // Filter by role = student & priority = Low
    await page.selectOption('[data-testid="filter-priority"]', 'Low');
    await page.selectOption('[data-testid="filter-role"]', 'student');
    await page.click('[data-testid="filter-submit"]');

    await expect(table).toContainText(studentTid);
    await expect(table).not.toContainText(teacherTid);

    await logout(page);
  });
});
