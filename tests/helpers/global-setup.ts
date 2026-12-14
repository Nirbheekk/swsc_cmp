import fs from 'fs';
import path from 'path';
import { PROJECT_ROOT, clearCapturedEmails, resetAndSeedTestDatabase } from './db';

const UPLOADS_SNAPSHOT = path.join(PROJECT_ROOT, 'test-results', '.uploads-before.json');

export default async function globalSetup(): Promise<void> {
  // Record pre-existing files in uploads/ so teardown only cleans up test-created uploads
  const uploadsDir = path.join(PROJECT_ROOT, 'uploads');
  const existing = fs.existsSync(uploadsDir) ? fs.readdirSync(uploadsDir) : [];
  fs.mkdirSync(path.dirname(UPLOADS_SNAPSHOT), { recursive: true });
  fs.writeFileSync(UPLOADS_SNAPSHOT, JSON.stringify(existing), 'utf-8');

  clearCapturedEmails();
  await resetAndSeedTestDatabase();
}
