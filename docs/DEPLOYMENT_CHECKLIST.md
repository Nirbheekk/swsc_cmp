# Deployment Checklist — SWSC Complaint Management Portal

This guide covers **Local Development**, **Staging**, **Production Server Configuration (Root and Subdirectory)**, **Preflight Verification**, **Backup & Restoration**, and the **Human Handover Go-Live Checklist**.

---

## 1. Manual Configuration Required Before Any Non-Local Deployment

The production ZIP (`dist/swsc_cmp-production-FINAL.zip`) deliberately omits secrets and runtime data. Configure these manually on the target host:

1. **Environment variables** (preferred — set in Apache VirtualHost `SetEnv`, Nginx `fastcgi_param`, systemd unit, or container env):
   - Database: `SWSC_DB_HOST`, `SWSC_DB_PORT` (default `3306`), `SWSC_DB_USER`, `SWSC_DB_PASS`, `SWSC_DB_NAME`
   - Mail: `SWSC_MAIL_HOST`, `SWSC_MAIL_PORT`, `SWSC_MAIL_USERNAME`, `SWSC_MAIL_PASSWORD`, `SWSC_MAIL_ENCRYPTION` (`tls`/`ssl`), `SWSC_MAIL_FROM_ADDRESS` (or `SWSC_MAIL_FROM`), `SWSC_MAIL_FROM_NAME`, `SWSC_MAIL_MODE=smtp`, `SWSC_ADMIN_EMAILS`, `SWSC_BASE_URL` (PHPMailer strictly enforces TLS certificate validation: `verify_peer=true`, `verify_peer_name=true`, `allow_self_signed=false`).
   - Private attachment storage (MUST be outside public web root): `SWSC_UPLOAD_STORAGE_DIR` (e.g. `/var/lib/swsc_cmp/uploads` or `C:\swsc_cmp_storage\uploads`)
   - Timezone & session: `SWSC_TIMEZONE=Asia/Kathmandu`, `SWSC_SESSION_TIMEOUT=1800`, `SWSC_SESSION_COOKIE_SECURE=true`, `SWSC_SESSION_COOKIE_PATH=/` (or `/swsc_cmp/` for subdirectory deployments)
2. **Writable runtime directories** (keep application PHP/CSS/JS read-only to the web server user where practical):
   - `SWSC_UPLOAD_STORAGE_DIR` (outside web root): owner/group writable (`0750`), uploaded files (`0640`), no execute bit.
   - `logs/`: writable by PHP/web server (`0750`), blocked from direct HTTP access.
3. **Default admin password**: change `admin@swsc.edu.np` (`admin123`) immediately before exposing the server — the default password is never acceptable in staging or production.
4. **Separate Runtime vs. Migration Database Accounts** (the PHP web application runtime account must **never** be a database administrator or hold DDL/global grants):
   ```sql
   -- 1. Runtime web application account (SELECT, INSERT, UPDATE, DELETE on swsc_cmp_db ONLY)
   CREATE USER 'swsc_app'@'localhost' IDENTIFIED BY '<strong-unique-runtime-password>';
   GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO 'swsc_app'@'localhost';

   -- 2. Separate temporary/controlled migration account (never configured in PHP web runtime)
   --    Exact privileges needed by migrations 001-007:
   --    SELECT/INSERT/UPDATE/DELETE (data backfills & validation), CREATE/ALTER/INDEX/REFERENCES (tables, columns, FKs),
   --    DROP (required by migrations 004 & 007 when replacing legacy foreign keys)
   CREATE USER 'swsc_migrator'@'localhost' IDENTIFIED BY '<strong-unique-migration-password>';
   GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, DROP
     ON `swsc_cmp_db`.* TO 'swsc_migrator'@'localhost';

   FLUSH PRIVILEGES;
   ```
   Forbidden for the runtime account (flagged as `[FAIL]` by `scripts/preflight.php`): any global privilege other than `USAGE` (`SELECT`, `INSERT`, `UPDATE`, `DELETE`, `ALL PRIVILEGES`, `SUPER`, `FILE`, `PROCESS`, `CREATE USER`, `CREATE`, `DROP`, `SHUTDOWN`, `RELOAD`, `REPLICATION*`, `BINLOG MONITOR`, MySQL 8 dynamic admin privileges), `WITH GRANT OPTION`, `PROXY`, unverified `ROLE` grants, cross-database grants, and database-level DDL/routine grants (`CREATE`, `ALTER`, `DROP`, `INDEX`, `REFERENCES`, `TRIGGER`, `EVENT`, `CREATE ROUTINE`, `ALTER ROUTINE`, `EXECUTE`).

---

## 2. Local Development (XAMPP)

1. Place repository under `C:\xampp\htdocs\swsc_cmp` and start Apache + MariaDB.
2. Confirm `AllowOverride All` on `C:/xampp/htdocs` in `httpd.conf`.
3. Import `database.sql` for a fresh DB, or back up `swsc_cmp_db` and apply migrations `001` through `007` in order.
4. For existing uploads under `uploads/`, run `php scripts/migrate_uploads_to_private.php --dry-run` then `php scripts/migrate_uploads_to_private.php`.
5. Run verification:
   - `php -l` across all `.php` files
   - `& "C:\xampp\php\php.exe" tests\unit\security_unit_tests.php`
   - `& "C:\xampp\php\php.exe" tests\unit\backup_restore_test.php`
   - `& "C:\xampp\php\php.exe" scripts\preflight.php`
   - `npm.cmd test`

---

## 3. Staging Deployment & Preflight Check

1. **Rotate Credentials First**: Revoke the previously exposed local Gmail App Password in Google Account Security and issue fresh staging SMTP credentials.
2. **Deploy Production Archive**: Build via `powershell -ExecutionPolicy Bypass -File scripts\build_production_zip.ps1 -OutputPath dist\swsc_cmp-production-FINAL.zip`, verify its SHA-256 checksum, and extract to the staging web root.
3. **Database**: Back up existing staging DB, apply migrations `001`→`007` in order, and verify row counts and `complaints.category_id NOT NULL` + `ON DELETE RESTRICT` parity match.
4. **Private Storage**: Create `SWSC_UPLOAD_STORAGE_DIR` outside the web root (`0750`); run `scripts/migrate_uploads_to_private.php` if migrating legacy uploads (verifies SHA-256 checksums and resolves destination collisions safely without deleting originals).
5. **Run CLI Production Preflight**:
   ```bash
   # Verify runtime DB account & strict production checks
   php scripts/preflight.php --strict-production

   # Verify separate migration DB account before applying schema migrations
   php scripts/preflight.php --db-policy=migration

   # Explicit opt-in live staging SMTP verification (approved test inbox only):
   php scripts/preflight.php --send-test-email=approved-staging-inbox@example.com
   ```
   - `[FAIL]`: Hard policy violation (e.g., unsupported PHP version outside `8.5.x` / `8.6.x` GA in `--strict-production`, default `admin123` password, global or DDL DB grants on runtime account, missing required runtime DML grant, missing migrations or non-canonical category ID types, unwritable private storage).
   - **Forced Default-Admin Rotation (`change_password.php`)**: Any admin account still holding the seeded default `admin123` hash is intercepted on login and on every protected route (`admin/*`, `attachment.php`, `complaint_detail.php`, `edit_complaint.php`, `delete_complaint.php`) and forced to rotate to a strong unique password before portal access is permitted (increments `session_version`, invalidates concurrent sessions, clears pending reset tokens, sends `Cache-Control: no-store`).
   - **Strict PHP Version Policy (`includes/php_version_policy.php`)**: `--strict-production` parses versions using strict SemVer 2.0.0 (`MAJOR.MINOR.PATCH[-PRERELEASE][+BUILD]`) and passes **only** stable GA releases on **PHP 8.5.x** (recommended for initial staging) or **PHP 8.6.x**. Valid build metadata after `+` (e.g., `8.5.13+build.1`) does not make a stable release a prerelease and passes; **any** prerelease suffix after `-` (regardless of name, e.g. `-rc1`, `-alpha1`, `-foo`, `-custom`, `-preview`), unsupported release lines (`< 8.5`, `8.7+`), and malformed version strings fail `--strict-production` with nonzero exit code and remediation guidance. Non-strict local development runs emit `[WARNING]` on legacy/prerelease/unvalidated versions and `[FAIL]` on malformed or `< 8.0` versions (never claiming strict-production readiness).
   - `[NOT VERIFIED]`: Grant inspection could not complete (e.g., `SHOW GRANTS` denied) — **never treated as PASS**; run the printed manual `SHOW GRANTS FOR '<user>'@'<host>';` SQL as a DBA to verify.
   - `[NOT TESTED]`: Live SMTP test was not invoked. Note that SMTP acceptance confirms only that the mail server accepted the message for processing; it does not prove final inbox delivery.
   - Confirm `scripts/preflight.php` returns HTTP 403 over the web server.

### Password-Reset Uncertain Delivery Operations
- An unexpired `pending` (in-flight, SMTP timeout, post-transmission connection drop, or failed post-SMTP DB finalization) reset token is **never automatically replaced** until `reset_expires <= NOW()`.
- Only a **confirmed definite SMTP failure** (e.g., auth failure, invalid recipient, refused connect, explicit 4xx/5xx server rejection) marks state `failed`, clears the unusable token, and enables immediate retry.
- If an administrator must clear an unexpired uncertain `pending` reset before its 1-hour expiry, confirm first that the user did not receive the email, then use the explicit, CSRF-protected, audited **Manually Invalidate Uncertain Reset** action in `admin/users.php`.
6. **End-to-End Staging Checks**:
   - Verify HTTPS + HSTS + `Secure`/`HttpOnly`/`SameSite=Lax` cookies + strict CSP without `'unsafe-inline'`.
   - Confirm HTTP 403/404 on `/includes/db.php`, `/includes/mail_config.example.php`, `/logs/`, `/migrations/`, `/uploads/`, `/scripts/preflight.php`, `/.git/`, `/database.sql`.
   - Verify `attachment.php?id=<id>` allows owner + admin and denies unauthenticated / unrelated users.
   - Verify internal `resolution_remarks` never appear on `track.php`, `complaint_detail.php`, or emails, while explicit `public_resolution_message` displays cleanly.

---

## 4. Production Server Hardening (Apache & Nginx — Root and Subdirectory)

### PHP (`php.ini`) Required Settings
- `display_errors = Off`
- `display_startup_errors = Off`
- `log_errors = On`
- `error_reporting = E_ALL & ~E_DEPRECATED` (omit `E_STRICT`, deprecated in PHP 8.4+)
- `expose_php = Off`
- `session.use_strict_mode = 1`
- `session.use_only_cookies = 1`
- `session.cookie_httponly = 1`
- `session.cookie_secure = 1` (HTTPS production)
- `session.cookie_samesite = Lax`
- `upload_max_filesize = 4M`
- `post_max_size = 8M`
- `memory_limit = 128M`
- `max_execution_time = 30`
- `date.timezone = Asia/Kathmandu`
- Supported Runtime Stack (empirically verified): **PHP 8.5.13** (primary) or **PHP 8.6.0** (alternative), **MariaDB 11.8.10 LTS** (primary) or **MariaDB 11.4.14 LTS** (fallback). See [`INFRASTRUCTURE_COMPATIBILITY.md`](INFRASTRUCTURE_COMPATIBILITY.md) for full matrix and MariaDB 10.4 migration steps.
- Extensions: `mysqli`, `fileinfo`, `openssl`, `mbstring`, `json`, `session`, `ctype`, `filter`, `standard`, `tokenizer` (`gd` and `PDO` not required)

### Apache (Root `/` or Subdirectory `/portal`)
- Ensure `AllowOverride All` enforces `.htaccess` in root, `includes/`, `logs/`, `migrations/`, `mailer/`, `uploads/`, and `scripts/` (`Require all denied`). Because each protected directory ships its own `.htaccess`, subdirectory deployments (e.g., `/portal` or `/swsc_cmp`) stay protected regardless of mount path.
- Set `SWSC_BASE_URL=https://complaints.swsc.edu.np` (or `https://swsc.edu.np/portal`) and `SWSC_SESSION_COOKIE_PATH=/portal/` when mounted in a subdirectory.
- Enforce HTTP → HTTPS `301` redirect in VirtualHost; the app automatically emits `Strict-Transport-Security: max-age=31536000; includeSubDomains` over HTTPS.

### Equivalent Nginx Protections (Required — Nginx Ignores `.htaccess`)
Works for both root (`/`) and subdirectory (`/portal/`) deployments by matching directory boundaries with `(?:^|/portal)/`:
```nginx
# Block dotfiles, VCS metadata, SQL files, backups, logs, scripts, and config templates
location ~* (?:/\.|\.(?:sql|log|bak|env|md|ps1|zip)$|mail_config.*\.php$) {
    deny all;
    return 403;
}

# Block all direct access to internal, legacy upload, log, migration, and CLI script directories
# (prefix with /portal if deployed in a subdirectory)
location ~* ^(?:/portal)?/(?:includes|logs|migrations|uploads|mailer|scripts|docs)/ {
    deny all;
    return 403;
}

# Pass environment variables to PHP-FPM cleanly (never store secrets inside web root)
location ~ \.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_param SWSC_BASE_URL https://complaints.swsc.edu.np;
    fastcgi_param SWSC_UPLOAD_STORAGE_DIR /var/lib/swsc_cmp/uploads;
    fastcgi_param SWSC_SESSION_COOKIE_SECURE true;
    # Replace <VERSION> with your installed PHP-FPM socket version (e.g., /run/php/php8.5-fpm.sock for PHP 8.5.x)
    fastcgi_pass unix:/run/php/php<VERSION>-fpm.sock;
}
```

---

## 5. Backup and Restoration Procedure

### What Must Be Backed Up Together
1. **Database**: consistent snapshot via `mysqldump --single-transaction --routines --triggers`.
2. **Private attachments**: full encrypted copy of `SWSC_UPLOAD_STORAGE_DIR` (outside web root).
3. **Configuration**: encrypted backup of environment variables / server VirtualHost config (never stored in Git).
4. **Migration level**: record the latest applied SQL migration number (`007_normalize_category_foreign_key.sql`).

### Backup Commands
```bash
TS=$(date +%Y%m%d_%H%M%S)
mysqldump -u swsc_backup -p --single-transaction --routines --triggers swsc_cmp_db > /secure/backups/swsc_db_${TS}.sql
tar -czf /secure/backups/swsc_uploads_${TS}.tar.gz -C /var/lib/swsc_cmp uploads
sha256sum /secure/backups/swsc_db_${TS}.sql /secure/backups/swsc_uploads_${TS}.tar.gz > /secure/backups/swsc_${TS}.sha256
```

### Restoration & Verification Commands
```bash
# 1. Verify checksums
sha256sum -c /secure/backups/swsc_${TS}.sha256

# 2. Restore database into clean target DB
mysql -u root -p swsc_cmp_db < /secure/backups/swsc_db_${TS}.sql

# 3. Restore private attachment directory with strict permissions
mkdir -p /var/lib/swsc_cmp/uploads
tar -xzf /secure/backups/swsc_uploads_${TS}.tar.gz -C /var/lib/swsc_cmp
chown -R www-data:www-data /var/lib/swsc_cmp/uploads
chmod 0750 /var/lib/swsc_cmp/uploads && find /var/lib/swsc_cmp/uploads -type f -exec chmod 0640 {} +

# 4. Run preflight to confirm DB connectivity, migrations 001-007, and private storage
php scripts/preflight.php --strict-production
```

### Recovery After Partial Migration Failure (MariaDB Implicit DDL Commit)
Because MariaDB/MySQL `ALTER TABLE` statements implicitly commit and cannot be rolled back inside a transaction:
1. If a migration aborts during a pre-DDL validation check (e.g., `MIGRATION_007_ABORTED_NULL_OR_ORPHANED_CATEGORY_ID_IN_COMPLAINTS`), **no schema change occurred** — fix the reported data/constraint condition and re-run the migration.
2. If a migration is interrupted mid-DDL (e.g., after dropping an old foreign key and before adding the replacement), re-run the idempotent migration script to finish resuming to canonical parity and run post-execution verification, **or** restore the verified pre-migration SQL backup (`mysql -u <MIGRATOR_USER> -p <DB_NAME> < swsc_db_<TS>.sql`) after checksum validation.
3. Encrypt all off-host backups at rest (e.g., `gpg --symmetric --cipher-algo AES256` or KMS-encrypted object storage) with a minimum 30-day daily / 12-month monthly retention policy.

> **Verification Status**: A full automated disposable backup/restoration drill (`tests/unit/backup_restore_test.php`) verified `mysqldump` → fresh DB restore + private attachment restore with exact row counts, `ON DELETE SET NULL` FK preservation, privacy-field separation, byte-for-byte SHA-256 attachment integrity, `finfo` MIME validation, and ownership resolution (**27/27 PASS**). You must still perform a restoration test on your actual production backup target after go-live.

---

## 6. Human Handover Go-Live Checklist (Required Before Production)

- [ ] **Revoke & rotate** the previously exposed local Gmail App Password in Google Account Security; set fresh SMTP credentials via `SWSC_MAIL_*` env vars.
- [ ] **Change default admin password** (`admin@swsc.edu.np` / `admin123`) and verify `php scripts/preflight.php --strict-production` reports `[PASS] Default Admin Password`.
- [ ] **Provision separate least-privilege runtime DB user** (`SELECT, INSERT, UPDATE, DELETE` on `swsc_cmp_db.*` only; no global/DDL grants) and a **separate migration DB account**; verify `php scripts/preflight.php --strict-production` reports `[PASS] Database Privileges (runtime)`.
- [ ] **Deploy from `dist/swsc_cmp-production-FINAL.zip`** after verifying its SHA-256 checksum (zero `tests/`, `node_modules/`, screenshots, or dev configs in web root).
- [ ] **Enable HTTPS + valid TLS certificate** with HTTP → HTTPS `301` redirect, `SWSC_BASE_URL=https://...`, and `SWSC_SESSION_COOKIE_SECURE=true`.
- [ ] **Configure `SWSC_UPLOAD_STORAGE_DIR`** strictly outside the public web root (`0750` dir, `0640` files) and migrate any legacy uploads with `php scripts/migrate_uploads_to_private.php`.
- [ ] **Apply Apache or Nginx server rules** blocking dotfiles, `.sql`, `.log`, `includes/`, `logs/`, `migrations/`, `uploads/`, `mailer/`, and `scripts/`.
- [ ] **Harden `php.ini`** (`display_errors=Off`, `log_errors=On`, `expose_php=Off`, `date.timezone=Asia/Kathmandu`).
- [ ] **Run live SMTP verification** on staging with `php scripts/preflight.php --send-test-email=<approved-test-inbox>` and verify end-to-end delivery for welcome, complaint received, status update, password reset, and teacher invitation emails.
- [ ] **Schedule encrypted off-host daily backups** of both MySQL and `SWSC_UPLOAD_STORAGE_DIR`, and complete one real restoration drill on the production host.
