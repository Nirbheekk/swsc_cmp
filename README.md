# SWSC Complaint Management Portal

A web-based complaint management portal for **Southwestern State College, Kathmandu**. Students and teachers can submit complaints with image evidence, choose anonymous submission, track progress by Tracking ID, and receive automated email updates. Administrators review, filter, update statuses with audit history, and export sanitized CSV reports.

---

## 1. Technology Stack

- **Backend**: PHP 8.5 LTS target (tested on PHP 8.5.13 & PHP 8.6.0; backward-compatible with PHP 8.0+)
- **Database**: MariaDB 11.8 LTS primary / MariaDB 11.4 LTS fallback (InnoDB, `utf8mb4`, MySQLi prepared statements)
- **Frontend**: HTML5, CSS3, Bootstrap 5.3, Bootstrap Icons 1.10
- **Email**: PHPMailer 6.9 (SMTP with TLS/SSL + test log transport)
- **Web Server**: Apache (XAMPP) with hardened `.htaccess` rules
- **Automated QA**: Playwright Test (TypeScript)

---

## 2. Requirements

- **Staging / Production**: PHP **8.5.13** (primary) or PHP **8.6.0** (verified alternative), MariaDB **11.8.10 LTS** (primary) or MariaDB **11.4.14 LTS** (fallback), Apache 2.4+ or Nginx + PHP-FPM
- **Local Legacy Dev**: XAMPP (Apache 2.4+, PHP 8.0+, MariaDB 10.4+ — local dev only, EOL for production)
- PHP extensions: `mysqli`, `fileinfo`, `openssl`, `mbstring`, `json`, `session`, `ctype`, `filter`, `standard` (`getimagesize()`), `tokenizer` (`gd` and `PDO` are **not** required)
- Node.js 18+ and npm (for Playwright automated tests)
- An SMTP account (e.g., Gmail with 2-Step Verification and an App Password) for production email delivery

---

## 3. Installation Instructions

1. **Clone or copy** the repository into your Apache web root (e.g. `C:\xampp\htdocs\swsc_cmp`).
2. **Start Apache and MySQL** from the XAMPP Control Panel.
3. **Ensure Apache `.htaccess` support is enabled** (`AllowOverride All` on the document root in `httpd.conf`).
4. **Verify uploads and logs permissions**: ensure `uploads/` and `logs/` are writable by the PHP/Apache process.
5. **Open the application**: <http://localhost/swsc_cmp>

---

## 4. Database Setup

### Fresh Installation

1. Open phpMyAdmin (<http://localhost/phpmyadmin>) or the MySQL CLI.
2. Import [`database.sql`](database.sql):
   ```powershell
   & "C:\xampp\mysql\bin\mysql.exe" -u root < database.sql
   ```
   This creates `swsc_cmp_db`, tables (`users`, `categories`, `complaints`, `complaint_status_history`, `login_attempts`), indexes, foreign keys, and idempotent seed records.

### Upgrading an Existing Database (Migrations)

Do **not** drop your existing database. Back it up first, then apply the forward-only, idempotent migrations in order:

```powershell
# 1. Backup existing database
& "C:\xampp\mysql\bin\mysqldump.exe" -u root swsc_cmp_db --result-file=swsc_cmp_backup.sql

# 2. Apply migrations in order
Get-Content migrations\001_audit_hardening.sql -Raw | & "C:\xampp\mysql\bin\mysql.exe" -u root swsc_cmp_db
Get-Content migrations\002_enforce_tracking_token_not_null.sql -Raw | & "C:\xampp\mysql\bin\mysql.exe" -u root swsc_cmp_db
Get-Content migrations\003_security_remediation.sql -Raw | & "C:\xampp\mysql\bin\mysql.exe" -u root swsc_cmp_db
Get-Content migrations\004_fix_complaints_user_fk.sql -Raw | & "C:\xampp\mysql\bin\mysql.exe" -u root swsc_cmp_db
Get-Content migrations\005_public_resolution_message.sql -Raw | & "C:\xampp\mysql\bin\mysql.exe" -u root swsc_cmp_db
Get-Content migrations\006_reset_delivery_state.sql -Raw | & "C:\xampp\mysql\bin\mysql.exe" -u root swsc_cmp_db
Get-Content migrations\007_normalize_category_foreign_key.sql -Raw | & "C:\xampp\mysql\bin\mysql.exe" -u root swsc_cmp_db
```

### Production Preflight & Staging SMTP Checker

Run the read-only CLI preflight script before deploying to staging or production (never prints secrets or modifies data; blocked over HTTP via `scripts/.htaccess` and `PHP_SAPI !== 'cli'`):

```powershell
# Standard runtime least-privilege check
& "C:\xampp\php\php.exe" scripts\preflight.php

# Strict production readiness check (runtime DB policy)
& "C:\xampp\php\php.exe" scripts\preflight.php --strict-production

# Verify a separate temporary migration DB account
& "C:\xampp\php\php.exe" scripts\preflight.php --db-policy=migration

# Explicit opt-in staging SMTP delivery check (approved test mailbox only)
& "C:\xampp\php\php.exe" scripts\preflight.php --send-test-email=approved-test@example.com
```

### Building Clean Release Archives (Dev/Audit vs. Production)

Never zip the working directory directly (which could bundle untracked local credentials, logs, or `node_modules/`). Build verified archives strictly from tracked Git source:

```powershell
# Full development / audit archive (includes tests & audit reports)
powershell -ExecutionPolicy Bypass -File scripts\build_release_zip.ps1

# Minimal production deployment archive (runtime PHP/CSS/JS, migrations, mail_config.example.php, DEPLOYMENT_CHECKLIST.md only)
powershell -ExecutionPolicy Bypass -File scripts\build_production_zip.ps1
```

Both scripts build via `git archive` and programmatically audit every ZIP entry to ensure `.git/`, `includes/mail_config.php`, `.env*`, logs, runtime uploads, `node_modules/`, test artifacts, and SQL backups are excluded.

### Restore from Backup

```powershell
Get-Content swsc_cmp_backup.sql -Raw | & "C:\xampp\mysql\bin\mysql.exe" -u root swsc_cmp_db
```

The migrations preserve all existing user, category, complaint, and status-history rows, add `tracking_token` (`NOT NULL UNIQUE`), `updated_at`, `users.session_version`, `users.is_active`, `users.anonymized_at`, `complaint_status_history`, `login_attempts`, `teacher_invitations`, `password_reset_requests`, and `tracking_rate_limits`, and align `complaints.user_id` with `ON DELETE SET NULL` retention.

---

## 5. Environment Configuration

All database, mail, timezone, and session settings can be configured via environment variables (recommended for production) without editing tracked files:

| Variable | Default | Purpose |
|---|---|---|
| `SWSC_DB_HOST` | `localhost` | MySQL/MariaDB hostname |
| `SWSC_DB_PORT` | `3306` | MySQL/MariaDB port |
| `SWSC_DB_USER` | `root` | MySQL/MariaDB username (use least-privilege runtime user in staging/prod) |
| `SWSC_DB_PASS` | *(empty)* | MySQL password |
| `SWSC_DB_NAME` | `swsc_cmp_db` | Database name |
| `SWSC_TIMEZONE` | `Asia/Kathmandu` | PHP timezone |
| `SWSC_SESSION_TIMEOUT` | `1800` | Idle session timeout in seconds |
| `SWSC_SESSION_COOKIE_PATH` | `/` | Session cookie path (set e.g. `/swsc_cmp/` for subdirectory deployments) |
| `SWSC_SESSION_COOKIE_SECURE` | *(auto HTTPS)* | Force `Secure` session cookie flag (`true` behind TLS/reverse proxy) |
| `SWSC_BASE_URL` | `http://localhost/swsc_cmp` | Public base URL used in email links |
| `SWSC_MAIL_MODE` | `smtp` | `smtp` (production), `log` (test capture), `fail` (definite failure), `uncertain` (uncertain timeout/drop simulation) |
| `SWSC_MAIL_HOST` | `smtp.gmail.com` | SMTP server host |
| `SWSC_MAIL_PORT` | `587` | SMTP port (`587` TLS / `465` SSL) |
| `SWSC_MAIL_SMTP_AUTH` | `true` | Enable SMTP authentication |
| `SWSC_MAIL_USERNAME` | — | SMTP login username |
| `SWSC_MAIL_PASSWORD` | — | SMTP password / Gmail App Password |
| `SWSC_MAIL_ENCRYPTION` | `tls` | `tls` or `ssl` (also supports legacy `SWSC_MAIL_SMTP_SECURE`) |
| `SWSC_MAIL_FROM` | — | Sender address |
| `SWSC_MAIL_FROM_NAME` | `SWSC Complaint Portal` | Sender display name |
| `SWSC_ADMIN_EMAILS` | `admin@swsc.edu.np` | Comma-separated admin alert recipients |
| `SWSC_RESET_COOLDOWN_SECONDS` | `60` | Minimum cooldown between reset emails per account |
| `SWSC_RESET_MAX_PER_ACCOUNT` | `5` | Maximum password reset requests per account per hour |
| `SWSC_RESET_MAX_PER_IP` | `15` | Maximum password reset requests per IP per hour |
| `SWSC_TRACK_MAX_INVALID` | `10` | Maximum invalid public tracking lookups per IP per 15 min |
| `SWSC_TRACK_MAX_TOTAL` | `30` | Maximum total public tracking lookups per IP per 15 min |
| `SWSC_UPLOAD_STORAGE_DIR` | `<parent-of-webroot>/swsc_cmp_storage/uploads` | Private attachment storage directory strictly **outside** the public web root |

---

## 6. Email Configuration

1. For production, set the `SWSC_MAIL_*` environment variables in your server/VirtualHost configuration.
2. For local XAMPP development, copy `includes/mail_config.example.php` to `includes/mail_config.php` and fill in your SMTP details.
3. `includes/mail_config.php` is git-ignored and blocked from direct HTTP access by `includes/.htaccess`.
4. Verify delivery via **Admin Dashboard → Email Settings → Send Test Email**. Failures are recorded in `logs/mail_errors.log` with secrets redacted.

> **Security Note**: Never commit `includes/mail_config.php` or real SMTP passwords to version control. Rotate any credentials previously stored in local backups or archives.

---

## 7. Default Admin Setup

| Role | Email | Initial Password |
|---|---|---|
| Admin | `admin@swsc.edu.np` | `admin123` |

> **Immediately change the default admin password** after first login in any non-local environment. Legacy MD5 accounts are transparently migrated to bcrypt on next login.

---

## 8. Security Highlights & Recommendations

- **Registration & Role Isolation**: Public registration (`register.php`) strictly creates `student` accounts and rejects crafted `role=teacher` / `role=admin` submissions. Teacher accounts are onboarded exclusively through administrator-issued, SHA-256 hashed, single-use, 24-hour invitations (`admin/users.php` → `accept_invite.php`).
- **Authentication & Sessions**: `password_hash()` / `password_verify()` (bcrypt), legacy MD5 auto-upgrade, 8+ char alphanumeric password policy, fail-closed DB-backed login throttling (`login_attempts`), SHA-256 hashed password reset tokens with cooldown + account/IP rate limits (`password_reset_requests`), immediate cross-session invalidation via `users.session_version` on password reset and admin reset, `HttpOnly` + `SameSite=Lax` + conditional `Secure` cookies, idle session expiration.
- **Public Tracking**: Separates human-readable Reference IDs (`CMP-XXXXXXXX`) from 128-bit Private Tracking Tokens (`tracking_token`). Short Reference IDs cannot retrieve complaints publicly; lookups require POST + CSRF + 32-char token + IP rate limiting (`tracking_rate_limits`), with `Cache-Control: no-store` and `Referrer-Policy: no-referrer`.
- **Authorization & Retention**: Server-side `checkRole()`, ownership checks (`user_id = ?`), safe admin user anonymization (`is_active = 0`, `anonymized_at`) preserving complaint and status-history audit trails.
- **Strict CSP & Pinned CDN SRI**: `Content-Security-Policy` contains **no `'unsafe-inline'`** for scripts or styles; inline handlers/styles moved to `js/app.js` and `css/style.css`; pinned Bootstrap 5.3.0 & Bootstrap Icons 1.10.0 CDN tags include verified SHA-384 `integrity` + `crossorigin="anonymous"`.
- **CSRF, XSS, SQLi, Uploads & CSV**: POST-only `csrfCheck()`, centralized `e()` escaping, 100% prepared statements, `handleImageUpload()` (`finfo`, `getimagesize()`, 2 MB cap, double-extension block), `sanitizeCsvCell()` formula defense, and `.htaccess` denial on internal directories.

---

## 9. Private Attachment Storage & Migration

- Allowed formats: JPEG (`.jpg`, `.jpeg`), PNG (`.png`), GIF (`.gif`), WebP (`.webp`), up to **2 MB**.
- Attachments are stored **outside the public web root** in `SWSC_UPLOAD_STORAGE_DIR` (failing safely if configured inside the web root or unwritable) with randomized filenames (`0640` permissions, `0750` directory).
- Direct HTTP access to `uploads/` is denied (`uploads/.htaccess` → `Require all denied`). All attachments are served through `attachment.php?id=<complaint_id>` after authentication and owner/admin authorization, with `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`.
- To copy legacy attachments from `uploads/` into private storage non-destructively:
  ```powershell
  & "C:\xampp\php\php.exe" scripts\migrate_uploads_to_private.php --dry-run
  & "C:\xampp\php\php.exe" scripts\migrate_uploads_to_private.php
  ```
- Include `SWSC_UPLOAD_STORAGE_DIR` in your encrypted off-host backup schedule alongside database dumps.

---

## 10. Running PHP Validation & Security Unit Tests

Run syntax validation across all application PHP files:

```powershell
Get-ChildItem -Recurse -Filter "*.php" | Where-Object { $_.FullName -notmatch '\\mailer\\|\\node_modules\\' } | ForEach-Object { & "C:\xampp\php\php.exe" -l $_.FullName }
```

Run the PHP security unit test suite, database privilege policy tests, and disposable backup/restore + upload-migrator drill against isolated databases:

```powershell
& "C:\xampp\php\php.exe" tests\unit\security_unit_tests.php
& "C:\xampp\php\php.exe" tests\unit\preflight_privilege_tests.php
& "C:\xampp\php\php.exe" tests\unit\schema_parity_test.php
& "C:\xampp\php\php.exe" tests\unit\backup_restore_test.php
```

---

## 11. Playwright Installation & Automated Tests

The automated test suite runs against a dedicated **`swsc_cmp_test_db`** database and a local PHP test server (`SWSC_MAIL_MODE=log`), so it never modifies real production data or sends external emails.

### Install Dependencies

```powershell
npm.cmd install
.\node_modules\.bin\playwright.cmd install chromium
```

### Run Tests

```powershell
npm.cmd test
```

Optional environment overrides:
- `BASE_URL` (default: `http://127.0.0.1:8089`)
- `APACHE_BASE_URL` (default: `http://localhost/swsc_cmp`, used for `.htaccess` direct-access checks)
- `SWSC_DB_NAME` (default: `swsc_cmp_test_db`)
- `PHP_BIN` (default: `C:\xampp\php\php.exe`)

### View HTML Test Report

```powershell
npm.cmd run test:report
```

---

## 12. Production Deployment Instructions

See [`docs/DEPLOYMENT_CHECKLIST.md`](docs/DEPLOYMENT_CHECKLIST.md) for the complete pre-deployment and post-deployment checklist (HTTPS/HSTS, credential rotation, `php.ini` hardening, database privileges, backups, and monitoring).

---

## 13. Audit & Technical Documentation

- [`docs/PROJECT_ARCHITECTURE.md`](docs/PROJECT_ARCHITECTURE.md) — Entry points, workflows, and shared dependency map
- [`docs/SECURITY_AUDIT.md`](docs/SECURITY_AUDIT.md) — Security findings, mitigations, and verification
- [`docs/BUG_FIX_REPORT.md`](docs/BUG_FIX_REPORT.md) — Discovered bugs, root causes, and applied fixes
- [`docs/DATABASE_AUDIT.md`](docs/DATABASE_AUDIT.md) — Schema review, migrations, and query optimizations
- [`docs/PLAYWRIGHT_TEST_REPORT.md`](docs/PLAYWRIGHT_TEST_REPORT.md) — Automated test execution report and screenshots
- [`docs/DEPLOYMENT_CHECKLIST.md`](docs/DEPLOYMENT_CHECKLIST.md) — Production go-live checklist
- [`docs/INFRASTRUCTURE_COMPATIBILITY.md`](docs/INFRASTRUCTURE_COMPATIBILITY.md) — Verified PHP 8.5/8.6 & MariaDB 11.8/11.4 LTS compatibility matrix and MariaDB 10.4 migration plan
- [`docs/staging-templates/STAGING_RUNBOOK.md`](docs/staging-templates/STAGING_RUNBOOK.md) — Staging deployment runbook and safe configuration templates

---

## 14. Troubleshooting

- **Emails not delivered**: Check **Admin → Email Settings** and review `logs/mail_errors.log`. Verify `SWSC_MAIL_PASSWORD` / `MAIL_PASSWORD` is a valid 16-character Gmail App Password and port `587` (TLS) is open outbound. Anonymous complaints intentionally skip submitter emails.
- **Password reset link says expired immediately**: Ensure `SWSC_TIMEZONE` matches your database timezone. Both `forgot_password.php` and `reset_password.php` now use MySQL `NOW()` consistently to eliminate timezone skew.
- **Image upload rejected**: Ensure the file is a real JPEG/PNG/GIF/WebP under 2 MB without double extensions (e.g., `file.php.png`).
- **403 Invalid Security Token**: Reload the form page so a fresh CSRF token is generated and ensure browser cookies are enabled.
