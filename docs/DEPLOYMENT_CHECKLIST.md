# Deployment Checklist — SWSC Complaint Management Portal

This guide separates **Local Development**, **Staging**, and **Production** setup requirements, including both Apache and Nginx server protections.

---

## 1. Manual Configuration Required Before Any Non-Local Deployment

The production ZIP (`dist/swsc_cmp-production-<sha>.zip`) deliberately omits secrets and runtime data. Configure these manually on the target host:

1. **Environment variables** (preferred — set in Apache VirtualHost `SetEnv`, Nginx `fastcgi_param`, systemd unit, or container env):
   - Database: `SWSC_DB_HOST`, `SWSC_DB_USER`, `SWSC_DB_PASS`, `SWSC_DB_NAME`
   - Mail: `SWSC_MAIL_HOST`, `SWSC_MAIL_PORT`, `SWSC_MAIL_USERNAME`, `SWSC_MAIL_PASSWORD`, `SWSC_MAIL_ENCRYPTION` (`tls`/`ssl`), `SWSC_MAIL_FROM`, `SWSC_MAIL_FROM_NAME`, `SWSC_MAIL_MODE=smtp`, `SWSC_ADMIN_EMAILS`, `SWSC_BASE_URL`
   - Private attachment storage (MUST be outside public web root): `SWSC_UPLOAD_STORAGE_DIR` (e.g. `/var/lib/swsc_cmp/uploads` or `C:\swsc_cmp_storage\uploads`)
   - Timezone & session: `SWSC_TIMEZONE=Asia/Kathmandu`, `SWSC_SESSION_TIMEOUT=1800`
2. **Writable directories**:
   - `SWSC_UPLOAD_STORAGE_DIR` (outside web root): owner writable (`0750`), files (`0640`), no execute bit.
   - `logs/`: writable by PHP/web user (`0750`), blocked from HTTP access.
3. **Default admin password**: change `admin@swsc.edu.np` (`admin123`) immediately after first login.

---

## 2. Local Development (XAMPP)

1. Place repository under `C:\xampp\htdocs\swsc_cmp` and start Apache + MariaDB.
2. Confirm `AllowOverride All` on `C:/xampp/htdocs` in `httpd.conf`.
3. Import `database.sql` for a fresh DB, or back up `swsc_cmp_db` and apply migrations `001` through `005` in order.
4. For existing uploads under `uploads/`, run `php scripts/migrate_uploads_to_private.php --dry-run` then `php scripts/migrate_uploads_to_private.php`.
5. Run verification:
   - `php -l` across all `.php` files
   - `& "C:\xampp\php\php.exe" tests\unit\security_unit_tests.php`
   - `npm.cmd test`

---

## 3. Staging Deployment

1. **Rotate Credentials First**: Revoke the previously exposed Gmail App Password in Google Account Security and issue fresh staging SMTP credentials.
2. **Deploy Production Archive**: Build via `powershell -ExecutionPolicy Bypass -File scripts\build_production_zip.ps1` and extract to the staging web root.
3. **Database**: Back up existing staging DB, apply migrations `001`→`005` in order, and verify row counts match.
4. **Private Storage**: Create `SWSC_UPLOAD_STORAGE_DIR` outside the web root with `0750` permissions; run `scripts/migrate_uploads_to_private.php` if migrating legacy uploads.
5. **End-to-End Staging Checks**:
   - Verify HTTPS + HSTS + `Secure` cookies + strict CSP without `'unsafe-inline'`.
   - Confirm HTTP 403/404 on `/includes/db.php`, `/includes/mail_config.example.php`, `/logs/`, `/migrations/`, `/uploads/`, `/.git/`, `/database.sql`.
   - Execute **Admin → Email Settings → Send Test Email** against an approved staging mailbox and confirm live SMTP delivery.
   - Verify `attachment.php?id=<id>` allows owner + admin and denies unauthenticated / unrelated users.
   - Verify internal `resolution_remarks` never appear on `track.php` or `complaint_detail.php`, while explicit `public_resolution_message` displays cleanly.

---

## 4. Production Server Hardening (Apache & Nginx)

### Apache
- Ensure `AllowOverride All` enforces `.htaccess` in root, `includes/`, `logs/`, `migrations/`, `mailer/`, and `uploads/` (`Require all denied`), or port those rules into your VirtualHost block.

### Equivalent Nginx Protections (Required — Nginx Ignores `.htaccess`)
```nginx
# Block dotfiles, VCS metadata, SQL files, backups, logs, and config templates
location ~* (?:/\.|\.(?:sql|log|bak|env|md|ps1|zip)$|mail_config.*\.php$) {
    deny all;
    return 403;
}

# Block all direct access to internal, legacy upload, log, and migration directories
location ~* ^/(?:includes|logs|migrations|uploads|mailer|scripts|docs)/ {
    deny all;
    return 403;
}

# Pass environment variables to PHP-FPM cleanly (never store secrets inside web root)
location ~ \.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_param SWSC_UPLOAD_STORAGE_DIR /var/lib/swsc_cmp/uploads;
    fastcgi_pass unix:/run/php/php8.2-fpm.sock;
}
```

### Production Go-Live Checklist
- [ ] Compromised local Gmail App Password revoked and replaced via `SWSC_MAIL_*` env vars.
- [ ] Default admin password (`admin123`) changed.
- [ ] Least-privilege MySQL user created (`SELECT, INSERT, UPDATE, DELETE` on `swsc_cmp_db` only; no `root`).
- [ ] Deployed from `dist/swsc_cmp-production-<sha>.zip` (zero `tests/`, `node_modules/`, screenshots, or dev configs in web root).
- [ ] Valid TLS certificate + HTTP→HTTPS 301 redirect enabled.
- [ ] `SWSC_UPLOAD_STORAGE_DIR` resides outside public web root (`0750`) and is included in encrypted off-host backups.
- [ ] `php.ini` hardened (`display_errors=Off`, `log_errors=On`, `expose_php=Off`, `upload_max_filesize=4M`, `post_max_size=8M`, `date.timezone=Asia/Kathmandu`).
- [ ] Automated daily MySQL + private attachment backups configured and **restore-tested**.
- [ ] Live SMTP delivery verified end-to-end (welcome, complaint received with private tracking token, status update, password reset, teacher invitation).
