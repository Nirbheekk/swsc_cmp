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

### `migrations/004_fix_complaints_user_fk.sql`
- **Purpose**: Safely replace any legacy `ON DELETE CASCADE` foreign key on `complaints.user_id` with `ON DELETE SET NULL` by dynamically querying single-table `information_schema.REFERENTIAL_CONSTRAINTS` metadata (no hardcoded constraint name, no cross-table `information_schema` join).
- **No-Op Safety**: On databases already using `ON DELETE SET NULL` (including live `swsc_cmp_db` and fresh `database.sql` installs), the existing constraint (`complaints_ibfk_1`) is left untouched.
- **Verification**:
  - **Old CASCADE clone**: Dynamically dropped custom `legacy_custom_cascade_fk`, made `user_id` nullable, added `fk_complaints_user_set_null` (`ON DELETE SET NULL`), passed idempotent second run; deleting a user left complaints intact with `user_id = NULL`, category intact, and `complaint_status_history` intact.
  - **Existing SET NULL clone & live `swsc_cmp_db`**: Left `complaints_ibfk_1` untouched; live counts verified unchanged (`users: 6`, `complaints: 8`, `categories: 13`, `complaint_status_history: 1`).
- **Rollback**: Restore pre-migration SQL backup, or (only if no `NULL` `user_id` rows exist) drop `fk_complaints_user_set_null`, set `user_id INT NOT NULL`, and re-add `ON DELETE CASCADE`.

### `migrations/005_public_resolution_message.sql`
- **Purpose**: Separate staff-only internal remarks (`complaints.resolution_remarks`, `complaint_status_history.remarks`) from optional public/submitter updates (`complaints.public_resolution_message`, `complaint_status_history.public_message`), and add `users.reset_email_sent` to track reset email delivery status.
- **Data Preservation**: Existing `resolution_remarks` remain strictly internal and untouched (never copied into `public_resolution_message`).
- **Verification**:
  - Fresh `database.sql` + migration 005: PASS.
  - Pre-005 clone + idempotent double-run: PASS (`users: 6`, `categories: 13`, `complaints: 8`, `complaint_status_history: 1`, `internal_preserved: 3`, `public_copied: 0`, `complaints_ibfk_1 -> SET NULL` preserved).
  - Live `swsc_cmp_db`: PASS (exact counts preserved, `internal_preserved: 3`, `public_copied: 0`).
- **Rollback**: Restore `swsc_cmp_db_pre005_<ts>.sql`, or run `ALTER TABLE complaints DROP COLUMN IF EXISTS public_resolution_message; ALTER TABLE complaint_status_history DROP COLUMN IF EXISTS public_message; ALTER TABLE users DROP COLUMN IF EXISTS reset_email_sent;`.

### `migrations/006_reset_delivery_state.sql`
- **Purpose**: Add an explicit password-reset delivery state machine (`users.reset_delivery_state ENUM('none','pending','sent','failed') NOT NULL DEFAULT 'none'`) and claim timestamp (`users.reset_requested_at DATETIME DEFAULT NULL`) while preserving backward-compatible `users.reset_email_sent`. Allows atomic non-blocking delivery claims so repeated or concurrent public/admin reset requests never overwrite an active delivered or in-flight reset token and never hold DB transactions open during SMTP I/O.
- **Data Preservation**: Idempotently backfills `reset_delivery_state = 'sent'` only for unexpired active rows with `reset_email_sent = 1`. Preserves all users, categories, complaints, internal remarks, public messages, attachments, foreign keys, and status history.
- **Verification**:
  - Fresh `database.sql` + migration 006: PASS (zero schema drift).
  - Pre-006 live backup clone + active-token backfill check + idempotent double-run: PASS (`users: 6`, `categories: 13`, `complaints: 8`, `complaint_status_history: 1`, `reset_delivery_state='sent'` backfilled cleanly, FKs preserved).
  - Live `swsc_cmp_db`: PASS (exact counts preserved: `users=6, categories=13, complaints=8, complaint_status_history=1`).
- **Rollback**:
  1. Preferred: restore pre-006 SQL backup (`swsc_cmp_db_pre006_backup.sql`).
  2. Targeted DDL rollback (removes delivery-state metadata only; does not affect passwords or complaints):
     ```sql
     ALTER TABLE users DROP COLUMN IF EXISTS reset_requested_at;
     ALTER TABLE users DROP COLUMN IF EXISTS reset_delivery_state;
     ```

### `migrations/007_normalize_category_foreign_key.sql`
- **Canonical Policy Decision**: `categories.category_id` (signed `INT`) and `complaints.category_id` (signed `INT NOT NULL`) with `FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE RESTRICT ON UPDATE RESTRICT`.
  - **Rationale**: Every complaint requires a valid category on creation/edit (`validateCategoryExists()`), and institutional reporting/governance requires preserving category classifications rather than silently nulling them out on accidental category deletion. Deleting a category referenced by one or multiple complaints is blocked (`errno 1451`); administrators must reassign complaints before deleting a referenced category. Deleting an unreferenced category is permitted.
  - **Why non-INT parent/child schemas are rejected before DDL**: Step 5 normalizes `complaints.category_id` to canonical signed `INT NOT NULL`. If both `categories.category_id` and `complaints.category_id` happen to match as `BIGINT`, `SMALLINT`, or `INT UNSIGNED`, a simple type-equality check would let execution proceed past Step 4 (`DROP FOREIGN KEY`, which implicitly commits in MariaDB) and then fail when re-adding the FK. Therefore, Steps 1c–1d inspect `information_schema.COLUMNS` and require **both** `categories.category_id` and `complaints.category_id` to be canonical signed `INT` (`DATA_TYPE IN ('int','integer')` and not `UNSIGNED`) **before** any DDL executes, reporting the offending table, column, actual type/signedness, and expected `int_signed`.
- **Safety, Exact Column-Mapped Verification & Partial-Failure Recovery**:
  - **No false transactional DDL claim**: MariaDB/MySQL `ALTER TABLE` statements implicitly commit and cannot be rolled back with `ROLLBACK`. Always take a verified backup before applying.
  - Uses `information_schema.KEY_COLUMN_USAGE` together with `information_schema.REFERENTIAL_CONSTRAINTS` (scoped strictly to `DATABASE()` via single-table lookups) to verify the exact child/parent column mapping (`complaints.category_id -> categories.category_id`), canonical signed `INT` types on both columns, `DELETE_RULE = 'RESTRICT'`, and `UPDATE_RULE = 'RESTRICT'`.
  - Rejects unsupported or ambiguous schema states **before** any DDL without dropping unrelated constraints: missing `complaints.category_id`, missing `categories.category_id`, non-canonical types/signedness (`INT UNSIGNED`, `BIGINT`, `BIGINT UNSIGNED`, `SMALLINT`, or signed/type mismatches), composite FKs, FKs on `complaints.category_id` targeting the wrong table/column, unrelated `complaints` columns referencing `categories`, multiple duplicate category FKs, and `NULL` or orphaned `category_id` rows.
  - Pure no-op on fresh installs and already-normalized DBs regardless of constraint name (never drops an existing valid `RESTRICT`/`RESTRICT` FK).
  - Runs independent post-DDL verification asserting canonical signed `INT` on both `categories.category_id` and `complaints.category_id`, `IS_NULLABLE = 'NO'`, exactly 1 single-column `complaints.category_id -> categories.category_id` FK, `DELETE_RULE = 'RESTRICT'`, `UPDATE_RULE = 'RESTRICT'`, and 0 unexpected category-related FKs.
  - **Partial-failure recovery**: If execution is interrupted after dropping the legacy FK (Step 4) and before enforcing `NOT NULL` / adding `RESTRICT` (Steps 5–6), re-running `007_normalize_category_foreign_key.sql` detects the partial state and safely completes migration to canonical parity (or restore the pre-007 SQL backup).
- **Verification (`tests/unit/schema_parity_test.php`, 35/35 PASS across all 4 PHP 8.5.13/8.6.0 × MariaDB 11.8.10/11.4.14 cells)**:
  - Full 8-table structural comparator (tables, columns, types, nullability, defaults, `EXTRA`, primary keys, foreign keys, referenced columns, delete/update rules, indexes, and unique constraints): **0 material diffs** between fresh `database.sql` and legacy 10.4 + `001`–`007` ×2 (ignoring only InnoDB's auto-created `INDEX:user_id` on migrated `complaints`).
  - Critical negative proofs (every rejected case snapshots the schema before and after Migration 007 and verifies **0 schema diffs** and intact FKs): matching `INT UNSIGNED`+`INT UNSIGNED`, matching `BIGINT`+`BIGINT`, matching `BIGINT UNSIGNED`+`BIGINT UNSIGNED`, matching `SMALLINT`+`SMALLINT`, `INT`+`BIGINT`, `INT UNSIGNED`+`INT`, missing parent/child columns, unrelated column referencing `categories`, wrong referenced column (`categories.alt_key`), composite FK, duplicate category FKs, NULL `category_id`, and orphaned `category_id` all abort cleanly before any DDL; wrong `DELETE_RULE` (`CASCADE`) and wrong `UPDATE_RULE` (`CASCADE`) are cleanly normalized; arbitrary valid FK constraint names are preserved untouched; comparator mutation proof confirms drift detection fails loudly.
  - Simulated partial DDL failure (interrupted after dropping legacy FK) -> re-run `007` recovers cleanly to 0 diffs; multi-complaint category deletion (3 rows) blocked (`errno 1451`) on both fresh & upgraded DBs.
  - Live `swsc_cmp_db`: untouched per safety rules; apply `007` during staging/production upgrade window after backup.
- **Rollback**: Restore pre-007 SQL backup (or manually drop `fk_complaints_category_restrict`, set `category_id INT DEFAULT NULL`, and re-add `ON DELETE SET NULL`).

---

## 2B. Institutional Data Retention, Deactivation & Privacy Scope

> **Important Distinction — Account Deactivation & Profile Scrubbing vs. Complete Personal-Data Erasure**:
> The administrator action in `admin/users.php` (**Deactivate & Scrub Profile**) disables login (`is_active = 0`), increments `session_version` to revoke all active sessions, records `anonymized_at`, and scrubs account-level profile fields (`users.full_name`, `users.email`, `users.phone`). It intentionally does **not** automatically erase complaint content or evidence.
>
> Personal information may still exist inside:
> - `complaints.title` and `complaints.description` (e.g., student ID numbers, room numbers, names entered by the complainant)
> - `complaints.resolution_remarks` and `complaint_status_history.remarks`
> - `uploads/*` image attachments (e.g., screenshots or photos containing faces or IDs)
>
> Because SWSC retains complaint records and audit trails for institutional governance and dispute resolution, full personal-data erasure requires an explicit, manual administrative review and redaction procedure rather than automated deletion.

| Entity / Table | Retention & Deletion Policy | Rationale |
|---|---|---|
| **Users (`users`)** | Prefer **Account Deactivation & Profile Scrubbing** (`admin/users.php`) over hard deletion. If a user row is ever hard-deleted, `complaints.user_id` uses `ON DELETE SET NULL`. | Disables account access and removes profile contact details while keeping institutional complaint records intact. |
| **Complaints (`complaints`)** | Owners may delete only their own unreviewed `Pending` complaints. Once an administrator transitions a complaint out of `Pending`, deletion is locked. | Prevents destruction of complaints under active review or after resolution. |
| **Status History (`complaint_status_history`)** | Immutable append-only audit log for every creation and status transition. `changed_by` uses `ON DELETE SET NULL` so admin account removal never erases history; `complaint_id` cascades only when an unreviewed `Pending` complaint is withdrawn. | Maintains accountability across reopened complaints and administrative reviews. |
| **Uploaded Evidence (`SWSC_UPLOAD_STORAGE_DIR`)** | Stored outside the web root with random filenames (`0640`); served via authenticated `attachment.php?id=`; removed only after DB `UPDATE` (replacement) or `DELETE` (Pending withdrawal) commits. | Prevents public exposure, broken references, and orphaned files. |
| **Login Attempts (`login_attempts`)** | Rolling 24-hour retention (auto-pruned non-blockingly). | Sufficient for 15-minute brute-force throttling without long-term IP storage. |
| **Password Reset Data (`users.reset_token`, `password_reset_requests`)** | Only SHA-256 token hashes stored; 1-hour TTL; atomically consumed on use; request logs auto-pruned after 24 hours. | Eliminates usable secrets at rest and bounds PII retention. |
| **Teacher Invitations (`teacher_invitations`)** | Only SHA-256 token hashes stored; 24-hour TTL; single-use (`used_at` timestamp kept for onboarding audit). | Provides auditable record of who invited each faculty member without storing usable tokens. |
| **Public Tracking Rate Limits (`tracking_rate_limits`)** | Rolling 24-hour retention (auto-pruned non-blockingly); stores IP + validity flag only (never tracking tokens). | Throttles token guessing without logging secret tokens. |
| **Application & Security Logs (`logs/`)** | Blocked from HTTP via `logs/.htaccess`; passwords/secrets redacted; rotate periodically in production (30–90 days). | Supports incident diagnosis without secret disclosure. |

### Additional Data Notes
- **Legacy MD5 Account (`user_id = 2`)**: Confirmed 1 existing student record stores a 32-character hexadecimal MD5 hash while the remaining 5 accounts store 60-character bcrypt (`$2y$`) hashes. `verifyPassword()` verifies MD5 timing-safely via `hash_equals()` and immediately upgrades the stored hash to bcrypt on next login (verified by Playwright `tests/auth/login.spec.ts`), or the user can reset via `forgot_password.php`.
- **Roll-Forward & Restore**:
  - Apply migrations sequentially: `001_audit_hardening.sql` → `002_enforce_tracking_token_not_null.sql` → `003_security_remediation.sql` → `004_fix_complaints_user_fk.sql` → `005_public_resolution_message.sql` → `006_reset_delivery_state.sql` → `007_normalize_category_foreign_key.sql`.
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

---

## 4. Runtime vs. Migration Database Account Separation

The PHP application runtime account must **never** receive global administrative privileges or schema-modifying DDL permissions:

| Account Role | Scope | Allowed Privileges | Verification Policy |
|---|---|---|---|
| **Runtime (`swsc_app`)** | `` `swsc_cmp_db`.* `` only (+ global `USAGE`) | `SELECT, INSERT, UPDATE, DELETE` | `php scripts/preflight.php --db-policy=runtime` |
| **Migration (`swsc_migrator`)** | `` `swsc_cmp_db`.* `` only (+ global `USAGE`) | `SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, DROP` (temporary/controlled use only) | `php scripts/preflight.php --db-policy=migration` |

Exact privilege requirements by migration:
- `001_audit_hardening.sql`: `CREATE, ALTER, INDEX, SELECT, INSERT, UPDATE, DELETE`
- `002_enforce_tracking_token_not_null.sql`: `ALTER, UPDATE`
- `003_security_remediation.sql`: `CREATE, ALTER, REFERENCES`
- `004_fix_complaints_user_fk.sql`: `ALTER, REFERENCES, DROP` (for dropping a legacy `ON DELETE CASCADE` foreign key when present)
- `005_public_resolution_message.sql`: `ALTER`
- `006_reset_delivery_state.sql`: `ALTER, UPDATE`
- `007_normalize_category_foreign_key.sql`: `SELECT, ALTER, REFERENCES, DROP` (drops legacy `ON DELETE SET NULL` category FK before enforcing `NOT NULL` + `ON DELETE RESTRICT`)
