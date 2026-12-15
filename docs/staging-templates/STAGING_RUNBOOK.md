# SWSC CMP — Staging Deployment & Operational Validation Runbook

Use this runbook when provisioning and validating a dedicated staging server prior to requesting production approval.

---

## 1. Prerequisites (Human Inputs Required Before Staging Begins)

1. Dedicated staging hostname with valid TLS certificate (`https://<STAGING_HOSTNAME>`).
2. Dedicated staging database (`<STAGING_DB_NAME>`) completely isolated from local/production `swsc_cmp_db`.
3. Two separate database accounts created from [`staging-db-setup.sql.example`](staging-db-setup.sql.example):
   - Runtime account (`SELECT, INSERT, UPDATE, DELETE` on `<STAGING_DB_NAME>.*` only).
   - Temporary migration account (`SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, DROP` on `<STAGING_DB_NAME>.*` only).
4. Private attachment directory (`<STAGING_PRIVATE_STORAGE_DIR>`) strictly outside the web root (`0750` dir, `0640` files).
5. Previously exposed local Gmail App Password **revoked** in Google Account Security; fresh staging SMTP credentials provisioned via environment variables only.
6. One approved staging test inbox (`<APPROVED_STAGING_TEST_INBOX>`) — never send test emails to real users.

---

## 2. Deploy Verified Production Archive

1. Verify archive integrity before upload/extraction:
   - Archive: `dist/swsc_cmp-production-FINAL.zip` (verify current release SHA-256 against the release report before extracting)
2. Extract into `<STAGING_WEB_ROOT>` (either directly as VirtualHost root by placing the contents of `swsc_cmp/` at `<STAGING_WEB_ROOT>`, or as a subdirectory `<STAGING_WEB_ROOT>/swsc_cmp` with `SWSC_BASE_URL=https://<STAGING_HOSTNAME>/swsc_cmp` and `SWSC_SESSION_COOKIE_PATH=/swsc_cmp/`) with read-only permissions on PHP/CSS/JS; make only `logs/` and `<STAGING_PRIVATE_STORAGE_DIR>` writable by the PHP user.
3. Configure Apache ([`apache-vhost.conf.example`](apache-vhost.conf.example)) or Nginx ([`nginx-site.conf.example`](nginx-site.conf.example)) and PHP ([`php-production.ini.example`](php-production.ini.example)).
4. Import `database.sql` (or apply migrations `001`→`007` in order) using `<STAGING_MIGRATOR_DB_USER>`, then lock/revoke the migration account.
5. Immediately change the default administrator password (`admin@swsc.edu.np`) to a strong unique staging password.

---

## 3. Mandatory Staging Validation Gates

### Gate A — Strict Preflight (Must Exit 0 with `FAIL=0, NOT VERIFIED=0`)
```bash
# With runtime env vars loaded:
php scripts/preflight.php --strict-production
```
Confirm:
- `[PASS] Database Privileges (runtime)`
- `[PASS] Default Admin Password`
- `[PASS] PHP Error & Exposure Settings`
- `[PASS] HTTPS & Base URL`
- `[PASS] Session Cookie Secure Flag`
- `[PASS] Private Upload Storage`

### Gate B — Live Staging SMTP Verification (Acceptance + Actual Mailbox Receipt)
```bash
php scripts/preflight.php --strict-production --send-test-email=<APPROVED_STAGING_TEST_INBOX>
```
Record separately:
1. SMTP acceptance (`[PASS] Live SMTP Delivery Test`).
2. Actual email receipt in `<APPROVED_STAGING_TEST_INBOX>` (headers, sender, SPF/DKIM/TLS).
3. Workflow emails: password reset, teacher invitation, complaint submission & public resolution update, admin reset.
4. Failure tests: invalid SMTP password (definite failure -> retryable), simulated timeout (`SWSC_MAIL_MODE=uncertain` -> token preserved), and confirm zero credentials/tokens appear in `logs/`.

### Gate C — HTTPS, Headers & Access Denial Probes
Verify live HTTP responses from `https://<STAGING_HOSTNAME>`:
- `http://<STAGING_HOSTNAME>/` returns `301` → `https://<STAGING_HOSTNAME>/`.
- `Strict-Transport-Security`, `Content-Security-Policy` (no `'unsafe-inline'`), `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy` present; `X-Powered-By` absent.
- `Set-Cookie` includes `Secure; HttpOnly; SameSite=Lax`.
- Direct HTTP requests to `/includes/db.php`, `/includes/mail_config.example.php`, `/logs/`, `/migrations/`, `/uploads/`, `/scripts/preflight.php`, `/database.sql` all return `403` or `404`.

### Gate D — End-to-End Staging Workflows & Negative Authorization
Run disposable student, teacher (via admin invitation), and admin workflows on staging, verifying:
- Attachment upload, MIME/`getimagesize()` validation, owner/admin download via `attachment.php?id=`, denial for unrelated/unauthenticated users, `Cache-Control: private, no-store`, `nosniff`.
- Internal `resolution_remarks` never visible on `track.php`, `complaint_detail.php`, or emails; explicit `public_resolution_message` visible when entered.
- Password reset single-use consumption + old session invalidation; CSV export formula-injection neutralization.

### Gate E — Host Backup & Restoration Verification
Perform a real backup of `<STAGING_DB_NAME>` + `<STAGING_PRIVATE_STORAGE_DIR>`, restore into a separate disposable staging DB + temporary directory, verify table counts, foreign keys (`ON DELETE SET NULL`), attachment SHA-256 checksums, ownership, and internal/public message separation, and verify encrypted off-host backup retention.

### Gate F — Log Audit & Production Approval Gate
Inspect `logs/app_errors.log`, `logs/mail_errors.log`, `logs/security.log`, and web server error logs to confirm zero PHP warnings/fatals, zero SQL errors, zero secret/token leaks, and zero exposed paths. Only after Gates A–F all pass may staging be marked **STAGING VERIFIED — READY FOR PRODUCTION APPROVAL**.
