import fs from 'fs';
import path from 'path';
import { PROJECT_ROOT, clearCapturedEmails } from './db';

const UPLOADS_SNAPSHOT = path.join(PROJECT_ROOT, 'test-results', '.uploads-before.json');

export default async function globalTeardown(): Promise<void> {
  const uploadsDir = path.join(PROJECT_ROOT, 'uploads');
  if (fs.existsSync(UPLOADS_SNAPSHOT) && fs.existsSync(uploadsDir)) {
    const before = new Set<string>(JSON.parse(fs.readFileSync(UPLOADS_SNAPSHOT, 'utf-8')));
    for (const file of fs.readdirSync(uploadsDir)) {
      if (!before.has(file) && file !== '.htaccess' && file !== '.gitkeep') {
        try {
          fs.unlinkSync(path.join(uploadsDir, file));
        } catch {
          // ignore cleanup race
        }
      }
    }
    fs.unlinkSync(UPLOADS_SNAPSHOT);
  }
  clearCapturedEmails();
}
