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

### Additional Data & Retention Notes
- **Legacy MD5 Account (`user_id = 2`)**: Confirmed 1 existing student record stores a 32-character hexadecimal MD5 hash while the remaining 5 accounts store 60-character bcrypt (`$2y$`) hashes. `verifyPassword()` verifies MD5 timing-safely via `hash_equals()` and immediately upgrades the stored hash to bcrypt on the user's next successful login (verified by Playwright `tests/auth/login.spec.ts`), or the user can set a new bcrypt password via `forgot_password.php`.
- **Cascade Delete vs. Soft Deletion**: Currently, only unreviewed `Pending` complaints may be deleted by their submitter via `delete_complaint.php`, and `ON DELETE CASCADE` cleans up the initial `Pending` history row. Once an admin moves a complaint out of `Pending`, deletion is locked. If institutional policy later requires immutable audit retention even for withdrawn `Pending` complaints, introduce a `deleted_at DATETIME DEFAULT NULL` soft-delete column in a future migration rather than hard deletes.
- **Roll-Forward & Restore**:
  - Apply migrations sequentially: `001_audit_hardening.sql` → `002_enforce_tracking_token_not_null.sql`.
  - Restore from backup if ever required: `Get-Content swsc_cmp_backup.sql -Raw | & "C:\xampp\mysql\bin\mysql.exe" -u root swsc_cmp_db`.

---

## 3. Transaction & Query Integrity Improvements

- **Prepared Statements Everywhere**: Every dynamic SQL query across `login.php`, `register.php`, `forgot_password.php`, `reset_password.php`, `track.php`, `complaint_detail.php`, `edit_complaint.php`, `delete_complaint.php`, `student/*`, `teacher/*`, and `admin/*` now uses parameterized MySQLi prepared statements.
- **Transactional Complaint Creation (`createComplaintRecord`)**: Wraps complaint insertion + initial `Pending` history insert in a transaction with retry on MySQL duplicate-key error (`1062`), generating cryptographically random `CMP-XXXXXXXX` IDs + 32-char `tracking_token` while remaining 100% backward-compatible with legacy `CMP-001` IDs.
- **Transactional Admin Status Updates**: Wraps `UPDATE complaints` and `INSERT INTO complaint_status_history` in a single DB transaction.
- **Query Performance Optimizations**:
  - Reduced dashboard KPI queries from 3–4 full scans to 1 single conditional aggregation query (`SUM(status = ...)`).
  - Added server-side pagination (`LIMIT ? OFFSET ?`) to `admin/complaints.php` (20/page), `student/view.php` (15/page), and `teacher/view.php` (15/page).
  - Centralized shared filter SQL generation in `buildComplaintFilters()` used identically by `admin/complaints.php` and `admin/export.php`.
