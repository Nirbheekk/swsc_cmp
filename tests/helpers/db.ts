import mysql, { Connection, RowDataPacket } from 'mysql2/promise';
import fs from 'fs';
import path from 'path';
import { execFileSync } from 'child_process';

export const PROTECTED_DATABASES = [
  'swsc_cmp_db',
  'swsc_cmp_db_restore_test',
  'swsc_cmp_db_app_test',
] as const;

export const TEST_DB_NAME = process.env.SWSC_DB_NAME || 'swsc_cmp_test_db';

export function assertNotProtectedDatabase(dbName: string): void {
  if ((PROTECTED_DATABASES as readonly string[]).includes(dbName.trim().toLowerCase())) {
    throw new Error(`REFUSING to target or drop protected database: ${dbName}`);
  }
}
export const DB_CONFIG = {
  host: process.env.SWSC_DB_HOST || 'localhost',
  port: Number(process.env.SWSC_DB_PORT || 3306),
  user: process.env.SWSC_DB_USER || 'root',
  password: process.env.SWSC_DB_PASS || '',
  database: TEST_DB_NAME,
  multipleStatements: true,
};

export const PHP_BIN = process.env.PHP_BIN || 'C:\\xampp\\php\\php.exe';
export const PROJECT_ROOT = path.resolve(__dirname, '..', '..');

export const TEST_USERS = {
  admin: {
    name: 'Test Admin',
    email: 'admin@test.swsc.local',
    password: 'AdminPass123',
    phone: '01-5550001',
    role: 'admin',
  },
  studentA: {
    name: 'Student Alpha',
    email: 'studenta@test.swsc.local',
    password: 'StudentPass1',
    phone: '9841000001',
    role: 'student',
  },
  studentB: {
    name: 'Student Beta',
    email: 'studentb@test.swsc.local',
    password: 'StudentPass2',
    phone: '9841000002',
    role: 'student',
  },
  teacherA: {
    name: 'Teacher Alpha',
    email: 'teachera@test.swsc.local',
    password: 'TeacherPass1',
    phone: '9841000003',
    role: 'teacher',
  },
  teacherB: {
    name: 'Teacher Beta',
    email: 'teacherb@test.swsc.local',
    password: 'TeacherPass2',
    phone: '9841000004',
    role: 'teacher',
  },
  legacyMd5: {
    name: 'Legacy MD5 User',
    email: 'legacymd5@test.swsc.local',
    password: 'LegacyPass1',
    phone: '9841000005',
    role: 'student',
  },
};

export function phpHashPassword(password: string): string {
  return execFileSync(PHP_BIN, ['-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', password], {
    encoding: 'utf-8',
  }).trim();
}

export async function getDbConnection(): Promise<Connection> {
  assertNotProtectedDatabase(TEST_DB_NAME);
  return mysql.createConnection(DB_CONFIG);
}

export async function resetAndSeedTestDatabase(): Promise<void> {
  assertNotProtectedDatabase(TEST_DB_NAME);
  const adminConn = await mysql.createConnection({
    host: DB_CONFIG.host,
    port: DB_CONFIG.port,
    user: DB_CONFIG.user,
    password: DB_CONFIG.password,
    multipleStatements: true,
  });

  try {
    const schemaPath = path.join(PROJECT_ROOT, 'database.sql');
    const rawSql = fs.readFileSync(schemaPath, 'utf-8');
    const testSql = rawSql.replace(/swsc_cmp_db/g, TEST_DB_NAME);

    await adminConn.query(`DROP DATABASE IF EXISTS \`${TEST_DB_NAME}\`;`);
    await adminConn.query(testSql);

    // Clear default seed admin so only controlled test users exist in swsc_cmp_test_db
    await adminConn.query(`USE \`${TEST_DB_NAME}\`; DELETE FROM complaints; DELETE FROM users;`);

    const users = [
      TEST_USERS.admin,
      TEST_USERS.studentA,
      TEST_USERS.studentB,
      TEST_USERS.teacherA,
      TEST_USERS.teacherB,
    ];

    for (const u of users) {
      const hash = phpHashPassword(u.password);
      await adminConn.execute(
        'INSERT INTO users (full_name, email, password, phone, role) VALUES (?, ?, ?, ?, ?)',
        [u.name, u.email, hash, u.phone, u.role]
      );
    }

    // Seed legacy MD5 account to verify transparent upgrade to bcrypt on login
    const md5Hash = execFileSync(PHP_BIN, ['-r', 'echo md5($argv[1]);', '--', TEST_USERS.legacyMd5.password], {
      encoding: 'utf-8',
    }).trim();
    await adminConn.execute(
      'INSERT INTO users (full_name, email, password, phone, role) VALUES (?, ?, ?, ?, ?)',
      [TEST_USERS.legacyMd5.name, TEST_USERS.legacyMd5.email, md5Hash, TEST_USERS.legacyMd5.phone, TEST_USERS.legacyMd5.role]
    );
  } finally {
    await adminConn.end();
  }
}

export async function clearLoginAttempts(): Promise<void> {
  const conn = await getDbConnection();
  try {
    await conn.execute('DELETE FROM login_attempts');
    await conn.execute('DELETE FROM password_reset_requests');
    await conn.execute('DELETE FROM tracking_rate_limits');
  } finally {
    await conn.end();
  }
}

export type SqlParam = string | number | boolean | null;

export async function queryRows<T extends RowDataPacket = RowDataPacket>(
  sql: string,
  params: SqlParam[] = []
): Promise<T[]> {
  const conn = await getDbConnection();
  try {
    const [rows] = await conn.execute<T[]>(sql, params);
    return rows;
  } finally {
    await conn.end();
  }
}

export async function executeSql(sql: string, params: SqlParam[] = []): Promise<void> {
  const conn = await getDbConnection();
  try {
    await conn.execute(sql, params);
  } finally {
    await conn.end();
  }
}

export interface CapturedEmail {
  timestamp: string;
  to: string[];
  subject: string;
  html: string;
  text: string;
}

export function clearCapturedEmails(): void {
  const logFile = path.join(PROJECT_ROOT, 'logs', 'test_emails.jsonl');
  if (fs.existsSync(logFile)) {
    fs.unlinkSync(logFile);
  }
}

export function readCapturedEmails(): CapturedEmail[] {
  const logFile = path.join(PROJECT_ROOT, 'logs', 'test_emails.jsonl');
  if (!fs.existsSync(logFile)) {
    return [];
  }
  const lines = fs.readFileSync(logFile, 'utf-8').split(/\r?\n/).filter(Boolean);
  return lines.map((line) => JSON.parse(line) as CapturedEmail);
}
