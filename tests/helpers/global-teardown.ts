import fs from 'fs';
import os from 'os';
import path from 'path';
import { clearCapturedEmails } from './db';

const PRIVATE_TEST_UPLOAD_DIR =
  process.env.SWSC_UPLOAD_STORAGE_DIR || path.join(os.tmpdir(), 'swsc_cmp_pw_private_uploads');

export default async function globalTeardown(): Promise<void> {
  if (fs.existsSync(PRIVATE_TEST_UPLOAD_DIR)) {
    fs.rmSync(PRIVATE_TEST_UPLOAD_DIR, { recursive: true, force: true });
  }
  clearCapturedEmails();
}
