# Database & MySQL Audit Report — SWSC Complaint Management Portal

## 1. Live Database vs `database.sql` Findings

Inspection of the existing `swsc_cmp_db` MariaDB 10.4.32 instance alongside `database.sql` uncovered the following issues:

1. **Duplicate Category Prevention Missing**: `categories.category_name` lacked a `UNIQUE` constraint and `database.sql` used plain `INSERT INTO`, meaning re-importing `database.sql` created duplicate categories and failed on duplicate admin email.
2. **Stale `resolved_at` Data Anomaly**: Existing row `CMP-001` in `swsc_cmp_db` had `status = 'Pending'` with `resolved_at = '2026-08-20 20:54:18'`, proving that reopening a resolved complaint left misleading resolution timestamps.
3. **Guessable Sequential Tracking IDs & Concurrency Race**: `generateTrackingId()` relied on `SELECT MAX(complaint_id) + 1`, vulnerable to concurrent duplicate collisions and sequential enumeration (`CMP-001`, `CMP-002`, ...).
4. **Missing Auditability & Rate-Limiting Tables**: No `complaint_status_history` table existed to track status transitions or reopened complaint history, and no `login_attempts` table existed for brute-force throttling.
5. **Missing Query Indexes**: `complaints` had no indexes on `(user_id, status)`, `(status)`, `(priority)`, or `(created_at)`; `users` had no index on `(reset_token)` or `(role)`.
6. **Missing `updated_at` & `tracking_token` Columns**: `complaints` had no last-modified timestamp and no separate unguessable public tracking token.
7. **Legacy Relative Upload Paths**: Complaints submitted via student/teacher forms stored `../uploads/...` while edited complaints stored `uploads/...`.
8. **Repeated Dashboard Queries & Unpaginated Lists**: Dashboards ran 3–4 separate `COUNT(*)` queries instead of single conditional aggregation queries, and complaint tables fetched unbounded rows.

---

## 2. Schema Changes & Safe Migrations

All changes were implemented in two forward-only, idempotent migration scripts and mirrored in `database.sql` for fresh installs:

### `migrations/001_audit_hardening.sql`
- **No Data Loss**: Tested first on a full backup clone (`swsc_cmp_mig_test`), re-run twice to verify idempotency, then applied to `swsc_cmp_db`. All 6 users, 13 categories, and 8 complaints were preserved intact.
- **`complaints` Additions**:
  - `tracking_token VARCHAR(32) DEFAULT NULL UNIQUE` (backfilled for existing rows)
  - `updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
  - Indexes: `idx_complaints_user_status (user_id, status)`, `idx_complaints_status (status)`, `idx_complaints_priority (priority)`, `idx_complaints_created_at (created_at)`
- **`users` Additions**:
  - Indexes: `idx_users_role (role)`, `idx_users_reset_token (reset_token)`
- **`categories` Additions**:
  - Safe duplicate remap + cleanup before adding `UNIQUE KEY uq_category_name (category_name)`
  - `INSERT IGNORE` in `database.sql` seed statements
- **New Table `complaint_status_history`**:
  - Tracks `complaint_id`, `old_status`, `new_status`, `changed_by`, `remarks`, `changed_at` with `ON DELETE CASCADE` for complaints and `ON DELETE SET NULL` for actor users.
  - Migrated `CMP-001`'s historical resolution timestamp into `complaint_status_history` before clearing `complaints.resolved_at = NULL`.
- **New Table `login_attempts`**:
  - Tracks `(email, ip_address, attempted_at)` with composite lookup indexes to enforce 5-attempt/15-min rate limiting and automatic 24-hour pruning.

### `migrations/002_enforce_tracking_token_not_null.sql`
- Defensively backfills any NULL/empty `tracking_token`, then alters `complaints.tracking_token` to `VARCHAR(32) NOT NULL` while preserving the `UNIQUE` index.
- Verified twice on a clone of `swsc_cmp_db` before applying cleanly to `swsc_cmp_db` (all 8 live complaints preserved with non-null 32-character tokens).

### `migrations/003_security_remediation.sql`
- **Purpose**: Support session invalidation on password reset, admin-only teacher invitations, password-reset & public-tracking rate limiting, and safe user account anonymization/retention.
- **Tables & Columns Added/Modified**:
  - `users`: added `session_version INT UNSIGNED NOT NULL DEFAULT 1`, `is_active TINYINT(1) NOT NULL DEFAULT 1`, `anonymized_at DATETIME DEFAULT NULL`.
  - `teacher_invitations`: new table (`invite_id`, `full_name`, `email`, `phone`, `token_hash UNIQUE`, `invited_by FK ON DELETE SET NULL`, `expires_at`, `used_at`, `created_at`).
  - `password_reset_requests`: new table (`request_id`, `email`, `ip_address`, `requested_at`, composite email/IP time indexes).
  - `tracking_rate_limits`: new table (`attempt_id`, `ip_address`, `was_valid`, `attempted_at`, composite IP/validity/time indexes).
  - `complaints.user_id`: `MODIFY COLUMN user_id INT DEFAULT NULL` to align with `ON DELETE SET NULL` retention (`database.sql` updated identically).
- **Pre/Post Live `swsc_cmp_db` Counts**: `users: 6 → 6`, `categories: 13 → 13`, `complaints: 8 → 8`, `complaint_status_history: 1 → 1`, `login_attempts: 0 → 0`.
- **Rollback Procedure**:
  1. Preferred: restore the pre-migration SQL backup (`Get-Content swsc_cmp_db_backup_<ts>.sql -Raw | & "C:\xampp\mysql\bin\mysql.exe" -u root swsc_cmp_db`).
  2. Targeted schema rollback (only if no new invitations need retention):
     ```sql
     DROP TABLE IF EXISTS tracking_rate_limits, password_reset_requests, teacher_invitations;
     ALTER TABLE users DROP COLUMN IF EXISTS anonymized_at, DROP COLUMN IF EXISTS is_active, DROP COLUMN IF EXISTS session_version;
     ```

---

## 2B. Institutional Data Retention & Deletion Policy

| Entity / Table | Retention & Deletion Policy | Rationale |
|---|---|---|
| **Users (`users`)** | Prefer **deactivation & anonymization** (`admin/users.php`: `is_active = 0`, `anonymized_at = NOW()`, scrub name/email/phone, increment `session_version`) over hard deletion. If a user row is ever hard-deleted, `complaints.user_id` uses `ON DELETE SET NULL`. | Preserves institutional complaint records and audit trail without retaining former users' personal contact details. |
| **Complaints (`complaints`)** | Owners may delete only their own unreviewed `Pending` complaints. Once an administrator transitions a complaint out of `Pending`, deletion is locked. | Prevents destruction of complaints under active review or after resolution. |
| **Status History (`complaint_status_history`)** | Immutable append-only audit log for every creation and status transition. `changed_by` uses `ON DELETE SET NULL` so admin account removal never erases history; `complaint_id` cascades only when an unreviewed `Pending` complaint is withdrawn. | Maintains accountability across reopened complaints and administrative reviews. |
| **Uploaded Evidence (`uploads/`)** | Stored with random filenames; removed only after the corresponding DB `UPDATE` (replacement) or `DELETE` (Pending withdrawal) commits. | Prevents broken references and orphaned files. |
| **Login Attempts (`login_attempts`)** | Rolling 24-hour retention (auto-pruned non-blockingly). | Sufficient for 15-minute brute-force throttling without long-term IP storage. |
| **Password Reset Data (`users.reset_token`, `password_reset_requests`)** | Only SHA-256 token hashes stored; 1-hour TTL; cleared on use or expiry; request logs auto-pruned after 24 hours. | Eliminates usable secrets at rest and bounds PII retention. |
| **Teacher Invitations (`teacher_invitations`)** | Only SHA-256 token hashes stored; 24-hour TTL; single-use (`used_at` timestamp kept for onboarding audit). | Provides auditable record of who invited each faculty member without storing usable tokens. |
| **Public Tracking Rate Limits (`tracking_rate_limits`)** | Rolling 24-hour retention (auto-pruned non-blockingly); stores IP + validity flag only (never tracking tokens). | Throttles token guessing without logging secret tokens. |
| **Application & Security Logs (`logs/`)** | Blocked from HTTP via `logs/.htaccess`; passwords/secrets redacted; rotate periodically in production (30–90 days). | Supports incident diagnosis without secret disclosure. |

### Additional Data Notes
- **Legacy MD5 Account (`user_id = 2`)**: Confirmed 1 existing student record stores a 32-character hexadecimal MD5 hash while the remaining 5 accounts store 60-character bcrypt (`$2y$`) hashes. `verifyPassword()` verifies MD5 timing-safely via `hash_equals()` and immediately upgrades the stored hash to bcrypt on next login (verified by Playwright `tests/auth/login.spec.ts`), or the user can reset via `forgot_password.php`.
- **Roll-Forward & Restore**:
  - Apply migrations sequentially: `001_audit_hardening.sql` → `002_enforce_tracking_token_not_null.sql` → `003_security_remediation.sql`.
  - Restore from backup if required: `Get-Content swsc_cmp_backup.sql -Raw | & "C:\xampp\mysql\bin\mysql.exe" -u root swsc_cmp_db`.

---

## 3. Transaction & Query Integrity Improvements

- **Prepared Statements Everywhere**: Every dynamic SQL query across `login.php`, `register.php`, `forgot_password.php`, `reset_password.php`, `track.php`, `complaint_detail.php`, `edit_complaint.php`, `delete_complaint.php`, `student/*`, `teacher/*`, and `admin/*` now uses parameterized MySQLi prepared statements.
- **Transactional Complaint Creation (`createComplaintRecord`)**: Wraps complaint insertion + initial `Pending` history insert in a transaction with retry on MySQL duplicate-key error (`1062`), generating cryptographically random `CMP-XXXXXXXX` IDs + 32-char `tracking_token` while remaining 100% backward-compatible with legacy `CMP-001` IDs.
- **Transactional Admin Status Updates**: Wraps `UPDATE complaints` and `INSERT INTO complaint_status_history` in a single DB transaction.
- **Query Performance Optimizations**:
  - Reduced dashboard KPI queries from 3–4 full scans to 1 single conditional aggregation query (`SUM(status = ...)`).
  - Added server-side pagination (`LIMIT ? OFFSET ?`) to `admin/complaints.php` (20/page), `student/view.php` (15/page), and `teacher/view.php` (15/page).
  - Centralized shared filter SQL generation in `buildComplaintFilters()` used identically by `admin/complaints.php` and `admin/export.php`.
