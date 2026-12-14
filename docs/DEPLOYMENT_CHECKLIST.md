# Production Deployment Checklist — SWSC Complaint Management Portal

## 1. Immediate Credential & Secret Hygiene
- [ ] **Rotate the Gmail App Password** previously stored in local `includes/mail_config.php`.
- [ ] **Change the default admin password** (`admin@swsc.edu.np` / `admin123`) immediately upon first login.
- [ ] Configure production secrets via Apache/OS environment variables (`SWSC_DB_*`, `SWSC_MAIL_*`, `SWSC_BASE_URL`) rather than storing plaintext files in the web root.
- [ ] Confirm `includes/mail_config.php`, `.env`, `logs/*.log`, and `node_modules/` are never committed to Git.

## 2. Database Preparation
- [ ] Back up the existing production database (`mysqldump`) to an off-server location.
- [ ] Create a dedicated least-privilege MySQL user (`SELECT, INSERT, UPDATE, DELETE` on `swsc_cmp_db` only — do not use `root` in production).
- [ ] Apply `migrations/001_audit_hardening.sql` (for existing databases) or import `database.sql` (for fresh installs).
- [ ] Verify all tables (`users`, `categories`, `complaints`, `complaint_status_history`, `login_attempts`) and indexes exist.

## 3. Web Server, HTTPS & PHP Hardening
- [ ] Enable HTTPS with a valid TLS certificate and redirect all HTTP traffic to HTTPS (enables automatic `Secure` session cookies and `Strict-Transport-Security` header).
- [ ] Ensure `AllowOverride All` (or equivalent VirtualHost directives) enforces `.htaccess` rules in root, `includes/`, `logs/`, `migrations/`, and `uploads/`.
- [ ] Verify HTTP 403/404 responses for direct requests to `/includes/db.php`, `/includes/mail_config.php`, `/logs/mail_errors.log`, `/.git/HEAD`, `/database.sql`, and `/migrations/`.
- [ ] Set production `php.ini` flags:
  - `display_errors = Off`
  - `log_errors = On`
  - `expose_php = Off`
  - `upload_max_filesize = 4M`
  - `post_max_size = 8M`
  - `date.timezone = Asia/Kathmandu`
- [ ] Verify filesystem permissions: `uploads/` and `logs/` writable by the web server user, no execute permission on uploaded files.
- [ ] Remove development/test artifacts (`tests/`, `node_modules/`, `playwright-report/`, `test-results/`) from the production deployment package.

## 4. Post-Deployment Verification
- [ ] Run `php -l` across all deployed PHP files.
- [ ] Verify HTTPS response headers (`Content-Security-Policy`, `X-Frame-Options`, `X-Content-Type-Options`, `Strict-Transport-Security`, `Referrer-Policy`).
- [ ] Log in as Admin → **Email Settings** → send a live test email and confirm inbox delivery.
- [ ] Submit a test student complaint with an image, confirm Tracking ID lookup on `track.php` hides personal info, update status as Admin, export CSV, and confirm `logs/app_errors.log` remains empty.
- [ ] Schedule automated daily MySQL backups and periodic log rotation for `logs/app_errors.log` and `logs/mail_errors.log`.
