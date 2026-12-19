# Infrastructure Modernization & Compatibility Report — SWSC CMP

**Verification Date:** 2026-12-15  
**Target Branch:** `fix/audit-hardening`

This document records empirical compatibility verification of SWSC Complaint Management Portal against currently supported, generally available PHP and MariaDB LTS releases, plus the safe data migration plan from legacy XAMPP (PHP 8.0.30 / MariaDB 10.4.32).

---

## 1. Official Vendor Support Matrix (Verified 2026-12-15)

| Component | Tested Patch Version | Official GA Release | Active / Community EOL | Selection |
|---|---|---|---|---|
| **PHP 8.5** | `8.5.13` (deploy latest 8.5.x security patch) | 2025-11-20 | Bug fixes: 2027-12-31 · Security EOL: **2029-12-31** | **Primary Target** (mature patch series, 0 warnings) |
| **PHP 8.6** | `8.6.0` (tested compatibility target) | 2026-11-19 | Bug fixes: 2028-12-31 · Security EOL: **2030-12-31** | **Verified Forward Alternative** (defer until `.1+` patches mature) |
| **MariaDB 11.8 LTS** | `11.8.10` (deploy latest 11.8.x LTS patch) | 2025-06-04 | Community LTS EOL: **2028-06-04** | **Primary Target** (full 4-cell matrix verified) |
| **MariaDB 11.4 LTS** | `11.4.14` (deploy latest 11.4.x LTS patch) | 2024-05-29 | Community LTS EOL: **2029-05-29** | **Verified Fallback LTS** (full 4-cell matrix verified; longer community EOL) |

> **Legacy Local Stack Warning:** PHP 8.0.30 and MariaDB 10.4.32 (XAMPP) are End-of-Life and must **not** be used in staging or production.

---

## 2. PHP 8.5.13 & PHP 8.6.0 Compatibility Audit

### Required Extensions (Verified Loaded)
- Required: `mysqli`, `fileinfo`, `openssl`, `mbstring`, `json`, `session`, `ctype`, `filter`, `standard` (`getimagesize()`), `tokenizer`.
- **Not required**: `gd` (image verification uses `finfo` + built-in `getimagesize()`), `PDO` (database layer uses MySQLi prepared statements exclusively).
- **PHPMailer**: `6.9.3` loaded and instantiated (`preSend()`, `SMTP::getError()`) with **0 errors, 0 warnings, 0 deprecations** under strict `error_reporting = E_ALL` on both PHP 8.5.13 and PHP 8.6.0.

### Compatibility Issues Found & Fixed
1. **`scripts/preflight.php` (`mysqli::ping()`)**: Deprecated in PHP 8.4+. Replaced with `$conn->query('SELECT 1') !== false` (works cleanly across PHP 8.0–8.6).
2. **`admin/export.php` (`fputcsv()`)**: Emitted `E_DEPRECATED: fputcsv(): the $escape parameter must be provided as its default value will change` during Playwright CSV export tests under PHP 8.5.13 and PHP 8.6.0. Fixed by explicitly passing `',', '"', ''` (RFC 4180 compliant, backward-compatible with PHP 8.0–8.6) and verified **0 warnings** on re-run.
3. **`docs/staging-templates/php-production.ini.example` & `docs/DEPLOYMENT_CHECKLIST.md` (`E_STRICT`)**: Removed deprecated `E_STRICT` constant from recommended `error_reporting = E_ALL & ~E_DEPRECATED`.
4. **`includes/db.php` (`SWSC_DB_PORT`)**: Added configurable `SWSC_DB_PORT` (default `3306`) so deployments on non-default managed database ports work without modifying source files.

---

## 3. MariaDB 11.8.10 LTS & 11.4.14 LTS Verification Matrix

All tests ran in isolated disposable MariaDB instances (`STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION`), leaving the local XAMPP MariaDB 10.4.32 instance and `swsc_cmp_db` completely untouched:

| Check | PHP 8.5.13 + MariaDB 11.8.10 | PHP 8.6.0 + MariaDB 11.8.10 | PHP 8.5.13 + MariaDB 11.4.14 | PHP 8.6.0 + MariaDB 11.4.14 |
|---|---|---|---|---|
| PHP Syntax Lint (`php -l`, strict `E_ALL`) | 41 / 41 PASS (0 warns) | 41 / 41 PASS (0 warns) | 41 / 41 PASS (0 warns) | 41 / 41 PASS (0 warns) |
| Fresh Install + Runtime Preflight (`--strict-production`, `001`–`007`, PHP `8.5`/`8.6` policy) | **PASS=17, FAIL=0** | **PASS=17, FAIL=0** | **PASS=17, FAIL=0** | **PASS=17, FAIL=0** |
| Schema Parity & Migration `001`–`007` ×2 + Signed-INT Guards (`schema_parity_test.php`) | **35 / 35 PASS** | **35 / 35 PASS** | **35 / 35 PASS** | **35 / 35 PASS** |
| Security & Reset Unit Suite (`security_unit_tests.php`) | **60 / 60 PASS** | **60 / 60 PASS** | **55 / 55 PASS** (prev) | **55 / 55 PASS** (prev) |
| DB Privilege & Strict PHP Version Policy Suite (`preflight_privilege_tests.php`) | **68 / 68 PASS** | **68 / 68 PASS** | **68 / 68 PASS** | **68 / 68 PASS** |
| Backup/Restore & Upload Migrator (`backup_restore_test.php`) | **27 / 27 PASS** | **27 / 27 PASS** | **27 / 27 PASS** | **27 / 27 PASS** |
| Playwright Full E2E Suite (0 PHP warnings) | **56 / 56 PASS** | **55 / 55 PASS** (prev) | **55 / 55 PASS** (prev) | **55 / 55 PASS** (prev) |

Zero schema modifications were required for MariaDB 11.8.10 or MariaDB 11.4.14 compatibility. `EXPLAIN` verified index usage on `idx_complaints_user_status`, `idx_complaints_created_at`, `tracking_token`, and covering index `idx_attempts_email_ip`.

---

## 4. Recommended Staging / Production Directory Layout

Because SWSC CMP entry scripts (`index.php`, `admin/*.php`, `student/*.php`, `teacher/*.php`) load `includes/` and `css/`/`js/` using relative paths (`__DIR__ . '/includes/db.php'`, `__DIR__ . '/../includes/db.php'`), **do not** relocate only `index.php` into a separate `/public` folder without rewriting all relative include paths. Instead, deploy the verified production archive as follows:

- `<APP_WEB_ROOT>` (e.g., `/var/www/swsc-cmp/current`): Extracted contents of `swsc_cmp-production-FINAL.zip` (read-only to web user except `logs/`). Apache `.htaccess` + VirtualHost or Nginx `location` blocks strictly return `403` on `includes/`, `logs/`, `migrations/`, `uploads/`, `mailer/`, `scripts/`, `docs/`, dotfiles, and `.sql`/`.log` files.
- `<PRIVATE_STORAGE_DIR>` (e.g., `/var/lib/swsc-cmp/uploads`): Private attachment storage strictly **outside** `<APP_WEB_ROOT>` (`0750` dir, `0640` files, configured via `SWSC_UPLOAD_STORAGE_DIR`).
- `<CONFIG_DIR>` (e.g., `/etc/swsc-cmp`): Protected host environment definitions (`0640`, root/web-group readable only) injected via Apache `SetEnv` or Nginx `fastcgi_param` / PHP-FPM pool `env[...]`.
- `<BACKUP_DIR>` (off-host encrypted storage): Scheduled DB dumps + private attachment archives + SHA-256 manifests.

---

## 5. Safe Data Migration Plan (MariaDB 10.4 → MariaDB 11.8 LTS / 11.4 LTS)

Do **not** execute in-place upgrades against the live database without completing steps 1–9 on an isolated target first:

1. **Freeze writes** (maintenance window) and record baseline counts (`users`, `categories`, `complaints`, `complaint_status_history`, `teacher_invitations`).
2. **Full database backup** from source MariaDB 10.4:
   ```bash
   mysqldump -u <SOURCE_BACKUP_USER> -p --single-transaction --routines --triggers --default-character-set=utf8mb4 swsc_cmp_db > swsc_cmp_10_4_snapshot.sql
   ```
3. **Full private attachment backup**:
   ```bash
   tar -czf swsc_cmp_uploads_snapshot.tar.gz -C <SOURCE_STORAGE_PARENT> uploads
   ```
4. **Checksum verification**:
   ```bash
   sha256sum swsc_cmp_10_4_snapshot.sql swsc_cmp_uploads_snapshot.tar.gz > swsc_cmp_snapshot.sha256
   sha256sum -c swsc_cmp_snapshot.sha256
   ```
5. **Provision target MariaDB 11.8 LTS (or 11.4 LTS) database & two separate accounts** using [`docs/staging-templates/staging-db-setup.sql.example`](staging-templates/staging-db-setup.sql.example).
6. **Restore snapshot into target DB** using the temporary migration account, then apply `migrations/001`–`007` sequentially (idempotent no-ops if already applied):
   ```bash
   mariadb -h <TARGET_DB_HOST> -P <TARGET_DB_PORT> -u <MIGRATOR_USER> -p <TARGET_DB_NAME> < swsc_cmp_10_4_snapshot.sql
   ```
   Lock or revoke `<MIGRATOR_USER>` immediately after migrations finish.
7. **Verify schema, row counts, and foreign keys**:
   - Confirm exact row count parity across `users`, `categories`, `complaints`, `complaint_status_history`.
   - Confirm `complaints.tracking_token` is `NOT NULL UNIQUE` and `complaints → users` FK uses `ON DELETE SET NULL`.
   - Run `php scripts/preflight.php --strict-production` with the **runtime** account and confirm `FAIL=0, NOT VERIFIED=0`.
8. **Restore private attachments & verify SHA-256 checksums** (`0750` dir, `0640` files, outside web root).
9. **Functional smoke test**: Login, attachment view via `attachment.php?id=`, public tracking by token (internal remarks hidden), status update + history, CSV export, and password reset.
10. **Rollback procedure**: Keep the MariaDB 10.4 source server intact and untouched during cutover. If any post-cutover issue occurs, switch DNS/reverse proxy back to the previous host (or restore `swsc_cmp_10_4_snapshot.sql` + `swsc_cmp_uploads_snapshot.tar.gz` after checksum verification).

### Staging Data Sanitization Rule
**Never** import real student or teacher PII into an externally accessible staging environment. Use fresh synthetic accounts and complaints for staging (`database.sql` + synthetic test rows). If a sanitized clone is ever needed, scrub `users.full_name`, `users.email`, `users.phone`, `users.password` (replace with synthetic hashes), replace `complaints.title`, `complaints.description`, `complaints.resolution_remarks`, `complaints.public_resolution_message`, and strip/replace `complaints.image_path` attachments in a disposable local copy before transferring to staging.
