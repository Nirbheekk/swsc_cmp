import { Page, expect } from '@playwright/test';

export async function loginAs(page: Page, email: string, password: string): Promise<void> {
  await page.goto('/login.php');
  await page.fill('input[name="email"]', email);
  await page.fill('input[name="password"]', password);
  await page.click('[data-testid="login-submit"]');
  await expect(page).not.toHaveURL(/login\.php/);
}

export async function logout(page: Page): Promise<void> {
  const logoutBtn = page.locator('[data-testid="logout-btn"]');
  if (!(await logoutBtn.isVisible())) {
    const toggler = page.locator('.navbar-toggler');
    if (await toggler.isVisible()) {
      await toggler.click();
    }
  }
  await logoutBtn.click();
  await expect(page).toHaveURL(/login\.php/);
}

/** Generate a minimal valid 1x1 PNG buffer (no external fixture file needed) */
export function createValidPngBuffer(): Buffer {
  // Valid 1x1 red pixel PNG
  return Buffer.from(
    '89504e470d0a1a0a0000000d4948445200000001000000010802000000907753de' +
    '0000000c4944415408d763f8cfc000000301010018dd8db00000000049454e44ae426082',
    'hex'
  );
}

/** Generate an oversized (>2.2 MB) PNG-like buffer to test size rejection */
export function createOversizedPngBuffer(): Buffer {
  const validHeader = createValidPngBuffer();
  const padding = Buffer.alloc(2.2 * 1024 * 1024, 0x00);
  return Buffer.concat([validHeader, padding]);
}

export async function submitComplaintWithToken(
  page: Page,
  role: 'student' | 'teacher',
  data: {
    title: string;
    description: string;
    priority?: 'Low' | 'Medium' | 'High';
    anonymous?: boolean;
    file?: { name: string; mimeType: string; buffer: Buffer };
  }
): Promise<{ trackingId: string; trackingToken: string }> {
  await page.goto(`/${role}/complaint.php`);
  await page.fill('input[name="title"]', data.title);
  await page.fill('textarea[name="description"]', data.description);
  if (data.priority) {
    await page.selectOption('select[name="priority"]', data.priority);
  }
  if (data.anonymous) {
    await page.check('input[name="is_anonymous"]');
  }
  if (data.file) {
    await page.setInputFiles('input[name="image"]', data.file);
  }
  await page.click('[data-testid="complaint-submit"]');
  const trackingEl = page.locator('[data-testid="created-tracking-id"]');
  const tokenEl = page.locator('[data-testid="created-tracking-token"]');
  await expect(trackingEl).toBeVisible();
  await expect(tokenEl).toBeVisible();
  return {
    trackingId: (await trackingEl.textContent())?.trim() || '',
    trackingToken: (await tokenEl.textContent())?.trim() || '',
  };
}

export async function submitComplaint(
  page: Page,
  role: 'student' | 'teacher',
  data: {
    title: string;
    description: string;
    priority?: 'Low' | 'Medium' | 'High';
    anonymous?: boolean;
    file?: { name: string; mimeType: string; buffer: Buffer };
  }
): Promise<string> {
  const res = await submitComplaintWithToken(page, role, data);
  return res.trackingId;
}
