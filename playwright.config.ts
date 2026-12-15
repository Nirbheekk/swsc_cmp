import { defineConfig, devices, chromium } from '@playwright/test';
import fs from 'fs';
import os from 'os';
import path from 'path';

const phpBin = process.env.PHP_BIN || 'C:\\xampp\\php\\php.exe';
const testPort = process.env.SWSC_TEST_PORT || '8089';
const baseURL = process.env.BASE_URL || `http://127.0.0.1:${testPort}`;
const privateUploadTestDir = process.env.SWSC_UPLOAD_STORAGE_DIR || path.join(os.tmpdir(), 'swsc_cmp_pw_private_uploads');

function resolveChromiumExecutable(): string | undefined {
  if (process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH) {
    return process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH;
  }
  const expected = chromium.executablePath();
  if (fs.existsSync(expected)) {
    return undefined;
  }
  // Fallback to an already-installed Playwright Chromium cache on Windows/Linux/macOS
  const cacheDir =
    process.env.PLAYWRIGHT_BROWSERS_PATH ||
    (process.env.LOCALAPPDATA ? path.join(process.env.LOCALAPPDATA, 'ms-playwright') : '');
  if (cacheDir && fs.existsSync(cacheDir)) {
    const dirs = fs
      .readdirSync(cacheDir)
      .filter((d) => /^chromium-\d+$/.test(d))
      .sort()
      .reverse();
    for (const d of dirs) {
      const winExe = path.join(cacheDir, d, 'chrome-win64', 'chrome.exe');
      if (fs.existsSync(winExe)) return winExe;
      const winExeOld = path.join(cacheDir, d, 'chrome-win', 'chrome.exe');
      if (fs.existsSync(winExeOld)) return winExeOld;
      const linuxExe = path.join(cacheDir, d, 'chrome-linux', 'chrome');
      if (fs.existsSync(linuxExe)) return linuxExe;
    }
  }
  return undefined;
}

const resolvedExecutablePath = resolveChromiumExecutable();

export default defineConfig({
  testDir: './tests',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  timeout: 30000,
  expect: {
    timeout: 8000,
  },
  reporter: [
    ['list'],
    ['html', { open: 'never', outputFolder: 'playwright-report' }],
    ['json', { outputFile: 'test-results/results.json' }],
  ],
  globalSetup: require.resolve('./tests/helpers/global-setup'),
  globalTeardown: require.resolve('./tests/helpers/global-teardown'),
  use: {
    baseURL,
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
    trace: 'retain-on-failure',
    launchOptions: resolvedExecutablePath ? { executablePath: resolvedExecutablePath } : undefined,
  },
  webServer: {
    command: `"${phpBin}" -S 127.0.0.1:${testPort} -t .`,
    url: `${baseURL}/index.php`,
    reuseExistingServer: false,
    timeout: 20000,
    env: {
      ...process.env,
      SWSC_DB_HOST: process.env.SWSC_DB_HOST || 'localhost',
      SWSC_DB_PORT: process.env.SWSC_DB_PORT || '3306',
      SWSC_DB_USER: process.env.SWSC_DB_USER || 'root',
      SWSC_DB_PASS: process.env.SWSC_DB_PASS || '',
      SWSC_DB_NAME: process.env.SWSC_DB_NAME || 'swsc_cmp_test_db',
      SWSC_MAIL_MODE: process.env.SWSC_MAIL_MODE || 'log',
      SWSC_BASE_URL: baseURL,
      SWSC_ADMIN_EMAILS: 'admin@test.swsc.local',
      SWSC_SESSION_TIMEOUT: '1800',
      SWSC_UPLOAD_STORAGE_DIR: privateUploadTestDir,
    },
  },
  projects: [
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'] },
    },
  ],
});
