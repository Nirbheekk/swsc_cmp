# Deployment Checklist — SWSC Complaint Management Portal

This guide separates **Local Development**, **Staging**, and **Production** setup requirements.

---

## 1. Local Development (XAMPP)

1. Place repository under `C:\xampp\htdocs\swsc_cmp` and start Apache + MariaDB in XAMPP Control Panel.
2. Confirm `AllowOverride All` is active on `C:/xampp/htdocs` in `httpd.conf`.
3. Import `database.sql` for a fresh database, or back up `swsc_cmp_db` and run migrations `001`, `002`, and `003` in order.
4. Copy `includes/mail_config.example.php` to `includes/mail_config.php` for local dev SMTP testing, OR set `SWSC_MAIL_MODE=log` to capture emails locally in `logs/test_emails.jsonl`.
5. Run validation:
   - PHP lint (`php -l`) across all `.php` files
   - PHP security unit tests: `& "C:\xampp\php\php.exe" tests\unit\security_unit_tests.php`
   - Playwright suite: `npm.cmd test`

---

## 2. Staging Deployment

1. **Rotate Credentials First**: Revoke the previously exposed Gmail App Password in Google Account Security and issue a fresh staging credential.
2. **Environment Variables** (set in Apache VirtualHost `SetEnv` / systemd / container env — never commit secrets):
   - `SWSC_DB_HOST`, `SWSC_DB_USER`, `SWSC_DB_PASS`, `SWSC_DB_NAME`
   - `SWSC_MAIL_HOST`, `SWSC_MAIL_PORT`, `SWSC_MAIL_USERNAME`, `SWSC_MAIL_PASSWORD`, `SWSC_MAIL_ENCRYPTION`, `SWSC_MAIL_FROM`, `SWSC_MAIL_FROM_NAME`, `SWSC_MAIL_MODE=smtp`
   - `SWSC_BASE_URL=https://staging.example.edu.np`
   - `SWSC_ADMIN_EMAILS=staging-admin@example.edu.np`
   - `SWSC_TIMEZONE=Asia/Kathmandu`
3. **Database**: Back up existing staging DB, apply `001_audit_hardening.sql`, `002_enforce_tracking_token_not_null.sql`, and `003_security_remediation.sql` in order, and confirm row counts match.
4. **Admin Account**: Change the initial `admin@swsc.edu.np` password (`admin123`) immediately.
5. **End-to-End Staging Checks**:
   - Confirm HTTPS + `Strict-Transport-Security` + `Secure` session cookies + strict CSP without `'unsafe-inline'`.
   - Confirm HTTP 403/404 on `/includes/db.php`, `/includes/mail_config.php`, `/logs/mail_errors.log`, `/.git/HEAD`, `/database.sql`, `/migrations/`.
   - Execute **Admin → Email Settings → Send Test Email** against an approved staging mailbox and confirm real SMTP delivery.
   - Invite a test teacher via **Admin → Manage Users & Invite Teacher**, activate via `accept_invite.php`, submit a test complaint, and verify public tracking requires the 32-char Private Tracking Token.

---

## 3. Production Go-Live Checklist

### Credentials & Access
- [ ] Compromised local Gmail App Password revoked and replaced with dedicated production SMTP credentials via `SWSC_MAIL_*` env vars.
- [ ] Default admin password (`admin123`) replaced with a unique high-entropy passphrase.
- [ ] Dedicated least-privilege MySQL user created (`SELECT, INSERT, UPDATE, DELETE` on `swsc_cmp_db` only; no `root` user).
- [ ] Development/test artifacts removed from production web root (`tests/`, `node_modules/`, `playwright-report/`, `test-results/`, `package*.json`, `playwright.config.ts`, `tsconfig.json`, `docs/`).

### Server, TLS & PHP Hardening
- [ ] Valid TLS certificate installed; HTTP permanently redirected (301) to HTTPS.
- [ ] Apache `.htaccess` rules enforced (`AllowOverride All`) or ported directly to VirtualHost config.
- [ ] Production `php.ini` hardened:
  - `display_errors = Off`
  - `log_errors = On`
  - `expose_php = Off`
  - `upload_max_filesize = 4M`
  - `post_max_size = 8M`
  - `date.timezone = Asia/Kathmandu`
- [ ] `uploads/` and `logs/` writable only by web server user, with script execution disabled in `uploads/`.

### Operations & Backup
- [ ] Automated daily encrypted MySQL backups (`mysqldump`) stored off-host and restore-tested.
- [ ] Log rotation configured for `logs/app_errors.log`, `logs/mail_errors.log`, and `logs/security.log`.
- [ ] Live SMTP delivery verified end-to-end (welcome, complaint received with private tracking token, status update, password reset, teacher invitation).
